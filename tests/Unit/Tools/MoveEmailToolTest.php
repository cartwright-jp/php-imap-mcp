<?php

declare(strict_types=1);

namespace Cartwright\ImapMcp\Tests\Unit\Tools;

use Cartwright\ImapMcp\Auth\Account;
use Cartwright\ImapMcp\Mail\FolderInfo;
use Cartwright\ImapMcp\Mail\MailException;
use Cartwright\ImapMcp\Mail\UidSet;
use Cartwright\ImapMcp\Policy\MailPolicy;
use Cartwright\ImapMcp\Tests\Support\FakeMailbox;
use Cartwright\ImapMcp\Tests\Support\MailFixtures;
use Cartwright\ImapMcp\Tools\Arguments;
use Cartwright\ImapMcp\Tools\InvalidToolArguments;
use Cartwright\ImapMcp\Tools\MoveEmailTool;
use Cartwright\ImapMcp\Tools\SpecialFolders;
use Cartwright\ImapMcp\Tools\ToolResult;
use DateTimeZone;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(MoveEmailTool::class)]
#[CoversClass(SpecialFolders::class)]
#[CoversClass(UidSet::class)]
#[CoversClass(Arguments::class)]
final class MoveEmailToolTest extends TestCase
{
    private FakeMailbox $mailbox;

    protected function setUp(): void
    {
        $this->mailbox = new FakeMailbox();
        $this->mailbox->uidValidity = ['INBOX' => 100, 'Archive' => 200, 'Trash' => 300];
        $this->mailbox->folders = [
            new FolderInfo('INBOX', '.', 'inbox', true, 3, 1),
            new FolderInfo('Archive', '.', 'archive', true, 0, 0),
            new FolderInfo('Trash', '.', 'trash', true, 0, 0),
            new FolderInfo('Container', '.', null, false, null, null),
        ];
        foreach ([1, 2, 3] as $uid) {
            $this->mailbox->summaries['INBOX'][$uid] = MailFixtures::summary($uid, 'subject ' . $uid, 'snippet');
        }
    }

    // ---- UidSet ----

    public function testUidSetSortsDeduplicatesAndJoinsRanges(): void
    {
        $set = new UidSet([7, 3, 1, 2, 3, 9, 10, 11]);

        self::assertSame([1, 2, 3, 7, 9, 10, 11], $set->uids);
        self::assertSame(7, $set->count());
        self::assertSame('1:3,7,9:11', $set->toImap());
        self::assertSame('5', (new UidSet([5]))->toImap());
    }

    /**
     * @return iterable<string, array{list<int>}>
     */
    public static function badUidSets(): iterable
    {
        yield 'empty' => [[]];
        yield 'zero' => [[0]];
        yield 'too large' => [[UidSet::MAX_UID + 1]];
    }

    /**
     * @param list<int> $uids
     */
    #[DataProvider('badUidSets')]
    public function testUidSetRejectsBadInput(array $uids): void
    {
        $this->expectException(InvalidArgumentException::class);
        new UidSet($uids);
    }

    // ---- move_email ----

    public function testMoveMovesOnlyTheListedUids(): void
    {
        $result = $this->structured($this->move()->call([
            'folder' => 'INBOX',
            'uidvalidity' => 100,
            'uids' => [1, 3, 99],
            'to_folder' => 'Archive',
        ]));

        self::assertSame(['folder' => 'INBOX', 'to_folder' => 'Archive', 'requested' => 3, 'moved' => 2], $result);
        self::assertSame([2], array_keys($this->mailbox->summaries['INBOX']));
        self::assertSame([1, 3], array_keys($this->mailbox->summaries['Archive']));
        self::assertSame([1, 3, 99], $this->mailbox->moves[0]['uids']);
    }

    public function testMoveRefusesAChangedUidValidity(): void
    {
        $result = $this->move()->call([
            'uidvalidity' => 999,
            'uids' => [1],
            'to_folder' => 'Archive',
        ]);

        self::assertTrue($result->isError);
        self::assertSame([], $this->mailbox->moves);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function badMoveArguments(): iterable
    {
        yield 'no uids' => [['uidvalidity' => 100, 'to_folder' => 'Archive']];
        yield 'empty uids' => [['uidvalidity' => 100, 'uids' => [], 'to_folder' => 'Archive']];
        yield 'wildcard' => [['uidvalidity' => 100, 'uids' => '*', 'to_folder' => 'Archive']];
        yield 'range string' => [['uidvalidity' => 100, 'uids' => ['1:*'], 'to_folder' => 'Archive']];
        yield 'zero uid' => [['uidvalidity' => 100, 'uids' => [0], 'to_folder' => 'Archive']];
        yield 'map instead of list' => [['uidvalidity' => 100, 'uids' => ['a' => 1], 'to_folder' => 'Archive']];
        yield 'too many' => [[
            'uidvalidity' => 100,
            'uids' => range(1, MoveEmailTool::MAX_UIDS + 1),
            'to_folder' => 'Archive',
        ]];
        yield 'no uidvalidity' => [['uids' => [1], 'to_folder' => 'Archive']];
        yield 'no destination' => [['uidvalidity' => 100, 'uids' => [1]]];
        yield 'unknown argument' => [['uidvalidity' => 100, 'uids' => [1], 'to_folder' => 'Archive', 'all' => true]];
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('badMoveArguments')]
    public function testMoveRejectsBadArguments(array $arguments): void
    {
        try {
            $this->move()->call($arguments);
            self::fail('expected InvalidToolArguments');
        } catch (InvalidToolArguments) {
            self::assertSame([], $this->mailbox->moves);
        }
    }

    public function testMoveToTrashIsRefusedByDefault(): void
    {
        $result = $this->move()->call(['uidvalidity' => 100, 'uids' => [1], 'to_folder' => 'Trash']);

        self::assertTrue($result->isError);
        self::assertStringContainsString('trash', $result->text);
        self::assertSame([], $this->mailbox->moves);
    }

    public function testMoveToTrashWhenAllowed(): void
    {
        $policy = new MailPolicy(denyMoveToTrash: false);
        $result = $this->structured(
            $this->move($policy)->call(['uidvalidity' => 100, 'uids' => [2], 'to_folder' => 'Trash']),
        );

        self::assertSame(1, $result['moved']);
    }

    public function testConfiguredTrashFolderIsRefusedAsWellAsTheDetectedOne(): void
    {
        // auth.oauth.folders.trash names the trash on servers without SPECIAL-USE (Courier). It adds to the
        // detected folder rather than replacing it, so a wrong setting cannot let a move into the real trash.
        $tool = $this->move(null, 'Archive');

        self::assertTrue($tool->call(['uidvalidity' => 100, 'uids' => [1], 'to_folder' => 'Archive'])->isError);
        self::assertTrue($tool->call(['uidvalidity' => 100, 'uids' => [1], 'to_folder' => 'Trash'])->isError);
        self::assertSame([], $this->mailbox->moves);
    }

    public function testConfiguredTrashFolderIsAllowedWhenTheRuleIsOff(): void
    {
        $result = $this->structured($this->move(new MailPolicy(denyMoveToTrash: false), 'Archive')->call(
            ['uidvalidity' => 100, 'uids' => [1], 'to_folder' => 'Archive'],
        ));

        self::assertSame(1, $result['moved']);
    }

    public function testMoveHonoursAllowedFoldersAndSameFolder(): void
    {
        $limited = new MailPolicy(['INBOX']);

        self::assertTrue(
            $this->move($limited)->call(['uidvalidity' => 100, 'uids' => [1], 'to_folder' => 'Archive'])->isError,
        );
        self::assertTrue(
            $this->move()->call(['uidvalidity' => 100, 'uids' => [1], 'to_folder' => 'INBOX'])->isError,
        );
        self::assertSame([], $this->mailbox->moves);
    }

    // ---- folder names (IMAP servers ignore the case of INBOX, also as a prefix) ----

    /**
     * @return iterable<string, array{string}>
     */
    public static function trashSpellings(): iterable
    {
        yield 'as listed' => ['INBOX.Trash'];
        yield 'lowercase' => ['inbox.Trash'];
        yield 'mixed case' => ['iNbOx.Trash'];
    }

    #[DataProvider('trashSpellings')]
    public function testTheCaseOfInboxDoesNotBypassTheTrashCheck(string $toFolder): void
    {
        $this->courierFolders();
        $this->mailbox->uidValidity[$toFolder] = 300; // the server opens the trash under this name too

        $result = $this->move()->call(['uidvalidity' => 100, 'uids' => [1], 'to_folder' => $toFolder]);

        self::assertTrue($result->isError);
        self::assertStringContainsString('trash', $result->text);
        self::assertSame([], $this->mailbox->moves);
    }

    public function testTheCaseOfInboxInTheTrashSettingDoesNotMatterEither(): void
    {
        $this->courierFolders();

        $result = $this->move(null, 'inbox.Papierkorb')
            ->call(['uidvalidity' => 100, 'uids' => [1], 'to_folder' => 'INBOX.Papierkorb']);

        self::assertTrue($result->isError);
        self::assertStringContainsString('trash', $result->text);
        self::assertSame([], $this->mailbox->moves);
    }

    public function testMoveUsesAndReturnsTheListedNames(): void
    {
        $this->courierFolders();

        $result = $this->structured($this->move(new MailPolicy(['INBOX', 'INBOX.Archive']))->call(
            ['folder' => 'inbox', 'uidvalidity' => 100, 'uids' => [1], 'to_folder' => 'inbox.Archive'],
        ));

        self::assertSame('INBOX', $result['folder']);
        self::assertSame('INBOX.Archive', $result['to_folder']);
        self::assertSame('INBOX', $this->mailbox->moves[0]['folder']);
        self::assertSame('INBOX.Archive', $this->mailbox->moves[0]['toFolder']);
    }

    public function testAnExactNameWinsOverOneThatDiffersInTheCaseOfInbox(): void
    {
        $upper = new FolderInfo('INBOX.a', '.', null, true);
        $lower = new FolderInfo('inbox.a', '.', null, true);

        self::assertSame($lower, SpecialFolders::find([$upper, $lower], 'inbox.a'));
        self::assertSame($upper, SpecialFolders::find([$upper, $lower], 'INBOX.a'));
        self::assertSame($upper, SpecialFolders::find([$upper, $lower], 'Inbox.a'));
    }

    /**
     * @return iterable<string, array{string, string, string}> folder, to_folder, part of the error
     */
    public static function refusedFolders(): iterable
    {
        yield 'same folder, other case' => ['INBOX', 'inbox', 'already in that folder'];
        yield 'missing destination' => ['INBOX', 'INBOX.Nowhere', "'INBOX.Nowhere' does not exist"];
        yield 'missing source' => ['INBOX.Nowhere', 'INBOX.Archive', "'INBOX.Nowhere' does not exist"];
        yield 'case differs after INBOX' => ['INBOX', 'INBOX.archive', 'does not exist'];
        yield 'INBOX is only part of the name' => ['INBOX', 'INBOXES', 'does not exist'];
        yield 'not selectable' => ['INBOX', 'INBOX.Container', 'does not exist'];
    }

    #[DataProvider('refusedFolders')]
    public function testMoveRefusesNamesThatAreNotAnotherListedFolder(string $from, string $to, string $error): void
    {
        $this->courierFolders();
        $this->mailbox->folders[] = new FolderInfo('InboxES', '.', null, true);
        $this->mailbox->uidValidity += [$from => 1, $to => 1]; // only the name check can refuse these

        $result = $this->move()->call(
            ['folder' => $from, 'uidvalidity' => 100, 'uids' => [1], 'to_folder' => $to],
        );

        self::assertTrue($result->isError);
        self::assertStringContainsString($error, $result->text);
        self::assertSame([], $this->mailbox->moves);
    }

    public function testAFolderThatIsNotAllowedLooksTheSameWhetherOrNotItExists(): void
    {
        $this->courierFolders();
        $tool = $this->move(new MailPolicy(['INBOX']));

        foreach (['INBOX.Archive', 'inbox.Archive', 'INBOX.Nowhere'] as $name) {
            $result = $tool->call(['uidvalidity' => 100, 'uids' => [1], 'to_folder' => $name]);
            self::assertTrue($result->isError);
            self::assertSame("Folder '$name' is not allowed by the server policy.", $result->text);
        }
        self::assertSame([], $this->mailbox->moves);
    }

    public function testMoveListsTheFoldersOnceWithoutCounts(): void
    {
        $this->move()->call(['uidvalidity' => 100, 'uids' => [1], 'to_folder' => 'Archive']);

        self::assertSame([false], $this->mailbox->listCalls, 'one LIST, no STATUS for each folder');
    }

    public function testEveryInputHasADescription(): void
    {
        foreach ($this->move()->definition()['inputSchema']['properties'] as $name => $property) {
            self::assertNotSame('', $property['description'] ?? '', $name);
        }
    }

    public function testMoveIsNotDestructiveAndAuditsOnlyCounts(): void
    {
        $tool = $this->move();

        self::assertFalse($tool->definition()['annotations']['destructiveHint']);
        self::assertFalse($tool->definition()['annotations']['readOnlyHint']);
        self::assertSame(
            ['folder' => 'INBOX', 'to_folder' => 'Archive', 'uids' => 2],
            $tool->auditArguments(['folder' => 'INBOX', 'uids' => [1, 2], 'to_folder' => 'Archive']),
        );
    }

    public function testMoveTurnsMailErrorsIntoToolErrors(): void
    {
        $this->mailbox->failWith = MailException::unavailable();

        self::assertTrue($this->move()->call(['uidvalidity' => 100, 'uids' => [1], 'to_folder' => 'Archive'])->isError);
    }

    // ---- helpers ----

    /**
     * Folders as on Courier-IMAP (XServer): everything under "INBOX.", and an extra trash with an unusual name.
     */
    private function courierFolders(): void
    {
        $this->mailbox->uidValidity = ['INBOX' => 100, 'INBOX.Archive' => 200, 'INBOX.Papierkorb' => 400];
        $this->mailbox->folders = [
            new FolderInfo('INBOX', '.', 'inbox', true, 3, 1),
            new FolderInfo('INBOX.Archive', '.', 'archive', true, 0, 0),
            new FolderInfo('INBOX.Trash', '.', 'trash', true, 0, 0),
            new FolderInfo('INBOX.Papierkorb', '.', null, true, 0, 0),
            new FolderInfo('INBOX.Container', '.', null, false, null, null),
        ];
    }

    private function move(?MailPolicy $policy = null, ?string $trashFolder = null): MoveEmailTool
    {
        $account = new Account(
            'default',
            'test@example.com',
            'x',
            'imap.example.com',
            993,
            'ssl',
            trashFolder: $trashFolder,
        );

        return new MoveEmailTool(
            $this->mailbox,
            $policy ?? new MailPolicy(),
            new SpecialFolders($this->mailbox, $account),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function structured(ToolResult $result): array
    {
        self::assertFalse($result->isError, $result->text);
        self::assertNotNull($result->structured);

        return $result->structured;
    }
}
