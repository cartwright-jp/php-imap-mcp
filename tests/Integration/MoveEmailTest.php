<?php

declare(strict_types=1);

namespace Cartwright\ImapMcp\Tests\Integration;

use Cartwright\ImapMcp\Auth\Account;
use Cartwright\ImapMcp\Mail\FolderInfo;
use Cartwright\ImapMcp\Mail\Imap\ImapMailbox;
use Cartwright\ImapMcp\Mail\MailException;
use Cartwright\ImapMcp\Mail\SearchCriteria;
use Cartwright\ImapMcp\Mail\UidSet;
use Cartwright\ImapMcp\Policy\MailPolicy;
use Cartwright\ImapMcp\Tools\MoveEmailTool;
use Cartwright\ImapMcp\Tools\SpecialFolders;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Webklex\PHPIMAP\Config as WebklexConfig;
use Webklex\PHPIMAP\Connection\Protocols\ImapProtocol;

/**
 * move against the test mail servers (Courier-IMAP and Dovecot). Each test gets fresh folders.
 * Skipped when the server is not running, unless IMAP_TEST_REQUIRED=1 (set in CI).
 */
#[CoversClass(ImapMailbox::class)]
#[CoversClass(SpecialFolders::class)]
#[CoversClass(MoveEmailTool::class)]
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

    /**
     * The three ways to move, each forced by ignoring the capabilities that would lead to another one.
     *
     * @return iterable<string, array{list<string>, list<string>}> capabilities to ignore, capabilities needed
     */
    public static function movePaths(): iterable
    {
        // With UIDPLUS ignored, falling back to EXPUNGE would be refused when another message is \Deleted (see
        // testMoveLeavesOtherDeletedMessagesAlone), so a move that succeeds there can only be a UID MOVE.
        yield 'UID MOVE' => [['UIDPLUS'], ['MOVE']];
        yield 'UID COPY and UID EXPUNGE' => [['MOVE'], ['UIDPLUS']];
        yield 'UID COPY and EXPUNGE' => [['MOVE', 'UIDPLUS'], []];
    }

    /**
     * @param list<string> $ignored
     * @param list<string> $needed
     */
    #[DataProvider('movePaths')]
    public function testMoveMovesOnlyTheListedUidsThatExist(array $ignored, array $needed): void
    {
        $mailbox = $this->mailboxFor($ignored, $needed);
        $validity = $mailbox->search($this->source, new SearchCriteria())->uidValidity;

        $moved = $mailbox->move($this->source, $validity, new UidSet([1, 2, 4, 999]), $this->target);

        self::assertSame(3, $moved);
        self::assertSame([3, 5, 6], $mailbox->search($this->source, new SearchCriteria())->uids);
        self::assertCount(3, $mailbox->search($this->target, new SearchCriteria())->uids);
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

    /**
     * A message another client marked \Deleted but did not expunge must survive our move.
     *
     * @param list<string> $ignored
     * @param list<string> $needed
     */
    #[DataProvider('movePaths')]
    public function testMoveLeavesOtherDeletedMessagesAlone(array $ignored, array $needed): void
    {
        $mailbox = $this->mailboxFor($ignored, $needed);
        $this->admin?->selectFolder(ImapMailbox::encodeName($this->source));
        $this->admin?->requestAndResponse('UID STORE', ['5', '+FLAGS.SILENT', '(\\Deleted)'], true);
        $validity = $mailbox->search($this->source, new SearchCriteria())->uidValidity;

        if ($needed !== []) {
            // UID MOVE and UID EXPUNGE touch only the listed message.
            self::assertSame(1, $mailbox->move($this->source, $validity, new UidSet([1]), $this->target));
            self::assertSame([2, 3, 4, 5, 6], $mailbox->search($this->source, new SearchCriteria())->uids);
            self::assertCount(1, $mailbox->search($this->target, new SearchCriteria())->uids);

            return;
        }
        // Without MOVE and UIDPLUS the server can only expunge everything marked \Deleted, so it must refuse.
        try {
            $mailbox->move($this->source, $validity, new UidSet([1]), $this->target);
            self::fail('expected MailException');
        } catch (MailException $e) {
            self::assertStringContainsString('Nothing was changed', $e->getMessage());
        }
        self::assertSame([1, 2, 3, 4, 5, 6], $mailbox->search($this->source, new SearchCriteria())->uids);
        self::assertSame([], $mailbox->search($this->target, new SearchCriteria())->uids);
    }

    public function testTheCaseOfInboxDoesNotBypassTheTrashCheck(): void
    {
        // Courier-IMAP opens INBOX.Trash as "inbox.Trash" too. On Dovecot, Trash is not under INBOX, so there this
        // only checks the plain refusal.
        $trash = $this->trashFolder();
        $asked = (string) preg_replace('/^INBOX(?=\.)/', 'inbox', $trash);
        $before = $this->mailbox->search($trash, new SearchCriteria())->uids;
        $validity = $this->mailbox->search($this->source, new SearchCriteria())->uidValidity;

        $result = $this->tool()->call(
            ['folder' => $this->source, 'uidvalidity' => $validity, 'uids' => [1], 'to_folder' => $asked],
        );

        self::assertTrue($result->isError);
        self::assertStringContainsString('trash', $result->text);
        self::assertCount(count(self::FIXTURES), $this->mailbox->search($this->source, new SearchCriteria())->uids);
        self::assertSame($before, $this->mailbox->search($trash, new SearchCriteria())->uids);
    }

    public function testTheToolMovesToTheListedFolderWhateverTheCaseOfInbox(): void
    {
        $asked = (string) preg_replace('/^INBOX(?=\.)/', 'inbox', $this->target);
        $validity = $this->mailbox->search($this->source, new SearchCriteria())->uidValidity;

        $result = $this->tool()->call(
            ['folder' => $this->source, 'uidvalidity' => $validity, 'uids' => [1, 2], 'to_folder' => $asked],
        );

        self::assertFalse($result->isError, $result->text);
        self::assertSame($this->target, $result->structured['to_folder'] ?? null);
        self::assertSame(2, $result->structured['moved'] ?? null);
        self::assertCount(2, $this->mailbox->search($this->target, new SearchCriteria())->uids);
    }

    public function testListFoldersWithoutCounts(): void
    {
        $strip = static fn (FolderInfo $f): array => [$f->name, $f->delimiter, $f->specialUse, $f->selectable];
        $with = $this->mailbox->listFolders();
        $without = $this->mailbox->listFolders(false);

        self::assertSame(array_map($strip, $with), array_map($strip, $without));
        self::assertSame(count(self::FIXTURES), SpecialFolders::find($with, $this->source)?->total);
        foreach ($without as $folder) {
            self::assertNull($folder->total);
            self::assertNull($folder->unread);
        }
    }

    public function testTheTrashFolderIsRecognised(): void
    {
        $special = new SpecialFolders($this->mailbox, self::account());
        $trash = $special->resolve($this->trashFolder());
        $target = $special->resolve($this->target);
        self::assertNotNull($trash);
        self::assertNotNull($target);
        self::assertTrue($special->isTrash($trash));
        self::assertFalse($special->isTrash($target));

        $configured = new SpecialFolders($this->mailbox, self::account($this->target));
        self::assertTrue($configured->isTrash($target));
        self::assertTrue($configured->isTrash($trash), 'the setting adds to the detected trash');
    }

    /**
     * Dovecot marks it \Trash; Courier-IMAP has no SPECIAL-USE, so it is found by its name (INBOX.Trash).
     */
    private function trashFolder(): string
    {
        foreach ($this->mailbox->listFolders(false) as $folder) {
            $parts = $folder->delimiter === null || $folder->delimiter === ''
                ? [$folder->name]
                : explode($folder->delimiter, $folder->name);
            if (end($parts) === 'Trash') {
                return $folder->name;
            }
        }
        self::fail('the test servers have a Trash folder');
    }

    private function tool(): MoveEmailTool
    {
        return new MoveEmailTool(
            $this->mailbox,
            new MailPolicy(),
            new SpecialFolders($this->mailbox, self::account()),
        );
    }

    /**
     * $this->mailbox, reopened to ignore these capabilities. Skips the test when the server lacks a needed one
     * (Courier-IMAP has no MOVE).
     *
     * @param list<string> $ignored
     * @param list<string> $needed
     */
    private function mailboxFor(array $ignored, array $needed): ImapMailbox
    {
        $lines = $this->admin?->requestAndResponse('CAPABILITY', [], true)->validatedData();
        $server = strtoupper(implode(' ', array_filter(is_array($lines) ? $lines : [], 'is_string')));
        foreach ($needed as $capability) {
            if (preg_match('/ ' . preg_quote($capability, '/') . '(?=\s)/', $server) !== 1) {
                self::markTestSkipped("The test server has no $capability");
            }
        }
        $this->mailbox->close();

        return $this->mailbox = new ImapMailbox(self::account(), 5, false, $ignored);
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
