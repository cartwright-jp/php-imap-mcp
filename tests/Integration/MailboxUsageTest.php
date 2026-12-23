<?php

declare(strict_types=1);

namespace Cartwright\ImapMcp\Tests\Integration;

use Cartwright\ImapMcp\Auth\Account;
use Cartwright\ImapMcp\Mail\Deadline;
use Cartwright\ImapMcp\Mail\FolderInfo;
use Cartwright\ImapMcp\Mail\Imap\ImapMailbox;
use Cartwright\ImapMcp\Mail\MailException;
use Cartwright\ImapMcp\Policy\MailPolicy;
use Cartwright\ImapMcp\Tools\MailboxUsageTool;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Webklex\PHPIMAP\Config as WebklexConfig;
use Webklex\PHPIMAP\Connection\Protocols\ImapProtocol;

/**
 * usage and quota (mailbox_usage) against the test mail servers (Courier-IMAP and Dovecot). Each test gets fresh
 * folders. Courier-IMAP has no STATUS=SIZE and may have no QUOTA; on Dovecot the tests also run with STATUS=SIZE
 * and QUOTA treated as absent, so the fallbacks are checked on both servers.
 * Skipped when the server is not running, unless IMAP_TEST_REQUIRED=1 (set in CI).
 */
#[CoversClass(ImapMailbox::class)]
#[CoversClass(MailboxUsageTool::class)]
final class MailboxUsageTest extends TestCase
{
    private const FIXTURES = ['iso-2022-jp', 'shift_jis', 'html-only', 'attachment', 'euc-jp', 'reply'];
    /** How a server without these extensions is simulated. */
    private const WITHOUT = ['STATUS=SIZE', 'QUOTA'];

    private ?ImapProtocol $admin = null;
    private string $full = '';
    private string $empty = '';
    /** @var list<ImapMailbox> */
    private array $mailboxes = [];

    protected function setUp(): void
    {
        $this->admin = self::admin();
        if ($this->admin === null) {
            $message = 'Test mail server is not reachable. Run: docker compose up -d';
            if (getenv('IMAP_TEST_REQUIRED') === '1') {
                self::fail($message);
            }
            self::markTestSkipped($message);
        }
        // Courier-IMAP (XServer) only allows folders under "INBOX."; Dovecot keeps them at the top level.
        $prefix = self::personalNamespace($this->admin);
        $suffix = bin2hex(random_bytes(3));
        $this->full = $prefix . '容量-' . $suffix;
        $this->empty = $prefix . '空-' . $suffix;
        foreach ([$this->full, $this->empty] as $folder) {
            $this->admin->createFolder(ImapMailbox::encodeName($folder))->validatedData();
        }
        foreach (self::FIXTURES as $name) {
            $eml = (string) file_get_contents(dirname(__DIR__) . "/fixtures/mail/$name.eml");
            $this->admin->appendMessage(ImapMailbox::encodeName($this->full), $eml)->validatedData();
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->mailboxes as $mailbox) {
            $mailbox->close();
        }
        if ($this->admin !== null) {
            foreach ([$this->full, $this->empty] as $folder) {
                if ($folder !== '') {
                    try {
                        $this->admin->deleteFolder(ImapMailbox::encodeName($folder));
                    } catch (\Throwable) {
                    }
                }
            }
            $this->admin->logout();
        }
    }

    public function testCountsMessagesAndBytesWithAndWithoutStatusSize(): void
    {
        $expected = array_sum(array_map(
            static function (string $name): int {
                $eml = (string) file_get_contents(dirname(__DIR__) . "/fixtures/mail/$name.eml");

                return strlen(str_replace("\n", "\r\n", str_replace("\r\n", "\n", $eml)));
            },
            self::FIXTURES,
        ));

        $native = $this->mailbox()->usage($this->full, Deadline::in(25));
        $summed = $this->mailbox(self::WITHOUT)->usage($this->full, Deadline::in(25));

        foreach ([$native, $summed] as $usage) {
            self::assertSame($this->full, $usage->folder);
            self::assertSame(count(self::FIXTURES), $usage->messages);
            self::assertNotNull($usage->bytes);
            // The server stores CRLF line endings; allow a small difference for how it counts them.
            self::assertEqualsWithDelta($expected, $usage->bytes, 200);
        }
        self::assertSame($native->bytes, $summed->bytes, 'STATUS SIZE and the sum of RFC822.SIZE agree');
    }

    public function testAnEmptyFolder(): void
    {
        foreach ([$this->mailbox(), $this->mailbox(self::WITHOUT)] as $mailbox) {
            $usage = $mailbox->usage($this->empty, Deadline::in(25));
            self::assertSame(0, $usage->messages);
            self::assertSame(0, $usage->bytes);
        }
    }

    public function testAMissingFolderIsAnError(): void
    {
        foreach ([$this->mailbox(), $this->mailbox(self::WITHOUT)] as $mailbox) {
            try {
                $mailbox->usage($this->full . '-missing', Deadline::in(25));
                self::fail('expected MailException');
            } catch (MailException $e) {
                self::assertStringContainsString('does not exist', $e->getMessage());
            }
        }
    }

    public function testSummingStopsAtTheDeadlineButStillCounts(): void
    {
        $usage = $this->mailbox(self::WITHOUT)->usage($this->full, Deadline::in(1.0));

        self::assertSame(count(self::FIXTURES), $usage->messages);
        self::assertNull($usage->bytes);
    }

    public function testQuotaIsNullOrConsistent(): void
    {
        self::assertNull($this->mailbox(self::WITHOUT)->quota(), 'no QUOTA, no quota and no error');

        $quota = $this->mailbox()->quota();
        if ($quota !== null) {
            self::assertGreaterThanOrEqual(0, $quota->usedBytes);
            self::assertGreaterThan(0, $quota->limitBytes);
        }
    }

    public function testListsTheFoldersWithoutCounts(): void
    {
        $strip = static fn (FolderInfo $f): array => [$f->name, $f->delimiter, $f->specialUse, $f->selectable];
        $with = $this->mailbox()->listFolders();
        $without = $this->mailbox()->listFolders(false);

        self::assertSame(array_map($strip, $with), array_map($strip, $without));
        self::assertSame(count(self::FIXTURES), array_column($with, 'total', 'name')[$this->full] ?? null);
        foreach ($without as $folder) {
            self::assertNull($folder->total);
            self::assertNull($folder->unread);
        }
    }

    public function testTheToolMeasuresTheAllowedFolders(): void
    {
        foreach ([[], self::WITHOUT] as $without) {
            $tool = new MailboxUsageTool(
                $this->mailbox($without),
                new MailPolicy([$this->empty, $this->full]),
                Deadline::in(25),
            );

            $result = $tool->call([]);

            self::assertFalse($result->isError, $result->text);
            $structured = $result->structured ?? [];
            self::assertSame([$this->full, $this->empty], array_column($structured['folders'], 'name'));
            self::assertSame([count(self::FIXTURES), 0], array_column($structured['folders'], 'messages'));
            self::assertFalse($structured['partial']);
            self::assertSame([], $structured['not_measured']);
            self::assertGreaterThan(0, $structured['measured_bytes']);
        }
    }

    public function testTheToolReturnsAPartialResultWhenTheBudgetIsSpent(): void
    {
        $tool = new MailboxUsageTool(
            $this->mailbox(self::WITHOUT),
            new MailPolicy([$this->full, $this->empty]),
            Deadline::in(1.0),
        );

        $result = $tool->call([]);

        self::assertFalse($result->isError, $result->text);
        $structured = $result->structured ?? [];
        self::assertTrue($structured['partial']);
        self::assertSame(0, $structured['measured_bytes']);
        self::assertEqualsCanonicalizing([$this->full, $this->empty], $structured['not_measured']);
        foreach ($structured['folders'] as $folder) {
            self::assertNull($folder['bytes']);
            self::assertNull($folder['messages']);
        }
    }

    /**
     * @param list<string> $without capabilities to treat as absent
     */
    private function mailbox(array $without = []): ImapMailbox
    {
        $mailbox = new ImapMailbox(self::account(), 5, false, $without);
        $this->mailboxes[] = $mailbox;

        return $mailbox;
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
