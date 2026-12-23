<?php

declare(strict_types=1);

namespace Cartwright\ImapMcp\Tests\Integration;

use Cartwright\ImapMcp\Auth\Account;
use Cartwright\ImapMcp\Mail\Deadline;
use Cartwright\ImapMcp\Mail\Imap\ImapMailbox;
use Cartwright\ImapMcp\Mail\SearchCriteria;
use Cartwright\ImapMcp\Policy\MailPolicy;
use Cartwright\ImapMcp\Tools\SearchEmailsTool;
use DateTimeZone;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Webklex\PHPIMAP\Config as WebklexConfig;
use Webklex\PHPIMAP\Connection\Protocols\ImapProtocol;

/**
 * search_emails larger_than_kb (IMAP SEARCH LARGER) against the test mail servers (Courier-IMAP and Dovecot).
 *
 * The messages are about 1 KB, 12 KB and 60 KB, so the thresholds sit far from every size and the test does not
 * depend on how a server counts line endings. Uses a fresh folder per run.
 * Skipped when the server is not running, unless IMAP_TEST_REQUIRED=1 (set in CI).
 */
#[CoversClass(ImapMailbox::class)]
#[CoversClass(SearchEmailsTool::class)]
final class SearchLargerThanTest extends TestCase
{
    /** name => body size in bytes */
    private const MESSAGES = ['small' => 200, 'medium' => 12 * 1024, 'large' => 60 * 1024];

    private static string $folder = '';
    /** @var array<string, int> name => UID */
    private static array $uids = [];

    private ImapMailbox $mailbox;

    public static function setUpBeforeClass(): void
    {
        $imap = self::admin();
        if ($imap === null) {
            return;
        }
        // Courier-IMAP (XServer) only allows folders under "INBOX."; Dovecot keeps them at the top level.
        self::$folder = self::personalNamespace($imap) . '容量テスト-' . bin2hex(random_bytes(3));
        $raw = ImapMailbox::encodeName(self::$folder);
        $imap->createFolder($raw)->validatedData();
        $uid = 0;
        foreach (self::MESSAGES as $name => $bytes) {
            $imap->appendMessage($raw, self::message($name, $bytes))->validatedData();
            self::$uids[$name] = ++$uid; // a new folder starts at UID 1
        }
        $imap->logout();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$folder === '') {
            return;
        }
        $imap = self::admin();
        if ($imap !== null) {
            try {
                $imap->deleteFolder(ImapMailbox::encodeName(self::$folder));
            } catch (\Throwable) {
            }
            $imap->logout();
        }
    }

    protected function setUp(): void
    {
        if (self::$folder === '') {
            $message = 'Test mail server is not reachable. Run: docker compose up -d';
            if (getenv('IMAP_TEST_REQUIRED') === '1') {
                self::fail($message);
            }
            self::markTestSkipped($message);
        }
        $this->mailbox = new ImapMailbox(self::account(), 5, false);
    }

    protected function tearDown(): void
    {
        if (isset($this->mailbox)) {
            $this->mailbox->close();
        }
    }

    public function testLargerReturnsOnlyBiggerMessages(): void
    {
        self::assertSame(array_values(self::$uids), $this->search(null), 'no size condition');
        self::assertSame(array_values(self::$uids), $this->search(0), 'every message is larger than 0 bytes');
        self::assertSame([self::$uids['medium'], self::$uids['large']], $this->search(5 * 1024));
        self::assertSame([self::$uids['large']], $this->search(30 * 1024));
        self::assertSame([], $this->search(200 * 1024));
    }

    public function testLargerAgreesWithTheReportedSize(): void
    {
        $summaries = $this->mailbox->summaries(self::$folder, array_values(self::$uids), 10, Deadline::in(25));
        $sizes = [];
        foreach ($summaries as $summary) {
            $sizes[$summary->uid] = $summary->size;
        }
        self::assertCount(count(self::MESSAGES), $sizes);
        self::assertGreaterThan(60 * 1024, $sizes[self::$uids['large']]);

        // LARGER compares the same size that FETCH RFC822.SIZE reports.
        self::assertSame([], $this->search($sizes[self::$uids['large']] + 1024));
        self::assertSame([self::$uids['large']], $this->search($sizes[self::$uids['medium']] + 1024));
    }

    public function testLargerIsCombinedWithTheOtherConditions(): void
    {
        $medium = new SearchCriteria(subject: 'medium', largerThan: 5 * 1024);
        self::assertSame([self::$uids['medium']], $this->mailbox->search(self::$folder, $medium)->uids);

        $small = new SearchCriteria(subject: 'small', largerThan: 5 * 1024);
        self::assertSame([], $this->mailbox->search(self::$folder, $small)->uids);

        // Non-ASCII terms go with CHARSET UTF-8; LARGER must still be accepted after it.
        $japanese = new SearchCriteria(subject: '容量', largerThan: 30 * 1024);
        self::assertSame([self::$uids['large']], $this->mailbox->search(self::$folder, $japanese)->uids);
    }

    public function testToolConvertsKilobytes(): void
    {
        $tool = new SearchEmailsTool(
            $this->mailbox,
            new MailPolicy(),
            new DateTimeZone('Asia/Tokyo'),
            Deadline::in(25),
        );

        $result = $tool->call(['folder' => self::$folder, 'larger_than_kb' => 30]);

        self::assertFalse($result->isError, $result->text);
        self::assertSame(1, $result->structured['total'] ?? null);
        self::assertSame([self::$uids['large']], array_column($result->structured['emails'] ?? [], 'uid'));
    }

    /**
     * @return list<int>
     */
    private function search(?int $largerThan): array
    {
        return $this->mailbox->search(self::$folder, new SearchCriteria(largerThan: $largerThan))->uids;
    }

    private static function message(string $name, int $bytes): string
    {
        $line = str_repeat('x', 74);
        $body = implode("\r\n", array_fill(0, intdiv($bytes, 76) + 1, $line));

        return "From: sender@example.com\r\n"
            . "To: test@example.com\r\n"
            . 'Subject: =?UTF-8?B?' . base64_encode("容量 $name") . "?=\r\n"
            . "Date: Mon, 9 Nov 2026 10:15:00 +0900\r\n"
            . "Message-ID: <$name-" . bin2hex(random_bytes(4)) . "@example.com>\r\n"
            . "MIME-Version: 1.0\r\n"
            . "Content-Type: text/plain; charset=us-ascii\r\n"
            . "\r\n"
            . $body . "\r\n";
    }

    private static function account(): Account
    {
        return new Account('default', 'test@example.com', 'test-password', self::host(), self::port(), 'ssl');
    }

    private static function personalNamespace(ImapProtocol $imap): string
    {
        try {
            $lines = $imap->requestAndResponse('NAMESPACE', [], true)->validatedData();
        } catch (\Throwable) {
            return '';
        }
        foreach (is_array($lines) ? $lines : [] as $line) {
            if (is_string($line) && preg_match('/NAMESPACE \(\("([^"]*)"/', $line, $m) === 1) {
                return $m[1];
            }
        }

        return '';
    }

    private static function admin(): ?ImapProtocol
    {
        try {
            $imap = new ImapProtocol(WebklexConfig::make([]), false, 'ssl');
            $imap->setConnectionTimeout(5);
            $imap->connect(self::host(), self::port());
            $imap->login('test@example.com', 'test-password')->validatedData();

            return $imap;
        } catch (\Throwable) {
            return null;
        }
    }

    private static function host(): string
    {
        $host = getenv('IMAP_TEST_HOST');

        return is_string($host) && $host !== '' ? $host : '127.0.0.1';
    }

    private static function port(): int
    {
        $port = getenv('IMAP_TEST_PORT');

        return is_string($port) && $port !== '' ? (int) $port : 3993;
    }
}
