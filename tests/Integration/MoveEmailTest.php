<?php

declare(strict_types=1);

namespace Cartwright\ImapMcp\Tests\Integration;

use Cartwright\ImapMcp\Auth\Account;
use Cartwright\ImapMcp\Mail\Imap\ImapMailbox;
use Cartwright\ImapMcp\Mail\MailException;
use Cartwright\ImapMcp\Mail\SearchCriteria;
use Cartwright\ImapMcp\Mail\UidSet;
use Cartwright\ImapMcp\Tools\SpecialFolders;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Webklex\PHPIMAP\Config as WebklexConfig;
use Webklex\PHPIMAP\Connection\Protocols\ImapProtocol;

/**
 * move against the test mail servers (Courier-IMAP and Dovecot). Each test gets fresh folders.
 * Skipped when the server is not running, unless IMAP_TEST_REQUIRED=1 (set in CI).
 */
#[CoversClass(ImapMailbox::class)]
#[CoversClass(SpecialFolders::class)]
final class MoveEmailTest extends TestCase
{
    private const FIXTURES = ['iso-2022-jp', 'shift_jis', 'html-only', 'attachment', 'euc-jp', 'reply'];

    private ?ImapProtocol $admin = null;
    private string $source = '';
    private string $target = '';
    private ImapMailbox $mailbox;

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
        $prefix = self::personalNamespace($this->admin);
        $suffix = bin2hex(random_bytes(3));
        $this->source = $prefix . '整理元-' . $suffix;
        $this->target = $prefix . '整理先-' . $suffix;
        foreach ([$this->source, $this->target] as $folder) {
            $this->admin->createFolder(ImapMailbox::encodeName($folder))->validatedData();
        }
        foreach (self::FIXTURES as $name) {
            $eml = (string) file_get_contents(dirname(__DIR__) . "/fixtures/mail/$name.eml");
            $this->admin->appendMessage(ImapMailbox::encodeName($this->source), $eml)->validatedData();
        }
        $this->mailbox = new ImapMailbox(self::account(), 5, false);
    }

    protected function tearDown(): void
    {
        if (isset($this->mailbox)) {
            $this->mailbox->close();
        }
        if ($this->admin !== null) {
            foreach ([$this->source, $this->target] as $folder) {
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

    public function testMoveMovesOnlyTheListedUidsThatExist(): void
    {
        $validity = $this->mailbox->search($this->source, new SearchCriteria())->uidValidity;

        $moved = $this->mailbox->move($this->source, $validity, new UidSet([1, 2, 4, 999]), $this->target);

        self::assertSame(3, $moved);
        self::assertSame([3, 5, 6], $this->mailbox->search($this->source, new SearchCriteria())->uids);
        self::assertCount(3, $this->mailbox->search($this->target, new SearchCriteria())->uids);
    }

    public function testMoveWithAStaleUidValidityMovesNothing(): void
    {
        $validity = $this->mailbox->search($this->source, new SearchCriteria())->uidValidity;

        try {
            $this->mailbox->move($this->source, $validity + 1, new UidSet([1]), $this->target);
            self::fail('expected MailException');
        } catch (MailException $e) {
            self::assertStringContainsString('have changed', $e->getMessage());
        }
        self::assertCount(count(self::FIXTURES), $this->mailbox->search($this->source, new SearchCriteria())->uids);
    }

    public function testMoveToAMissingFolderMovesNothing(): void
    {
        $validity = $this->mailbox->search($this->source, new SearchCriteria())->uidValidity;

        try {
            $this->mailbox->move($this->source, $validity, new UidSet([1]), $this->target . '-missing');
            self::fail('expected MailException');
        } catch (MailException $e) {
            self::assertStringContainsString('does not exist', $e->getMessage());
        }
        self::assertCount(count(self::FIXTURES), $this->mailbox->search($this->source, new SearchCriteria())->uids);
    }

    public function testMoveLeavesOtherDeletedMessagesAlone(): void
    {
        // A message another client marked \Deleted but did not expunge must survive our move.
        $this->admin?->selectFolder(ImapMailbox::encodeName($this->source));
        $this->admin?->requestAndResponse('UID STORE', ['5', '+FLAGS.SILENT', '(\\Deleted)'], true);
        $validity = $this->mailbox->search($this->source, new SearchCriteria())->uidValidity;

        try {
            self::assertSame(1, $this->mailbox->move($this->source, $validity, new UidSet([1]), $this->target));
        } catch (MailException $e) {
            // Without MOVE and UIDPLUS the server can only expunge everything marked \Deleted, so it refuses.
            self::assertStringContainsString('Nothing was changed', $e->getMessage());
            self::assertContains(1, $this->mailbox->search($this->source, new SearchCriteria())->uids);
            self::assertSame([], $this->mailbox->search($this->target, new SearchCriteria())->uids);
        }
        self::assertContains(5, $this->mailbox->search($this->source, new SearchCriteria())->uids);
    }

    public function testTheTrashFolderIsRecognised(): void
    {
        // Dovecot marks it \Trash; Courier-IMAP has no SPECIAL-USE, so it is found by its name (INBOX.Trash).
        $trash = null;
        foreach ($this->mailbox->listFolders() as $folder) {
            $parts = $folder->delimiter === null || $folder->delimiter === ''
                ? [$folder->name]
                : explode($folder->delimiter, $folder->name);
            if (end($parts) === 'Trash') {
                $trash = $folder->name;
            }
        }
        self::assertNotNull($trash, 'the test servers have a Trash folder');

        $special = new SpecialFolders($this->mailbox, self::account());
        self::assertTrue($special->isTrash($trash));
        self::assertFalse($special->isTrash($this->target));

        $configured = new SpecialFolders($this->mailbox, self::account($this->target));
        self::assertTrue($configured->isTrash($this->target));
        self::assertTrue($configured->isTrash($trash), 'the setting adds to the detected trash');
    }

    private static function account(?string $trashFolder = null): Account
    {
        return new Account(
            'default',
            'test@example.com',
            'test-password',
            self::host(),
            self::port(),
            'ssl',
            trashFolder: $trashFolder,
        );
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
