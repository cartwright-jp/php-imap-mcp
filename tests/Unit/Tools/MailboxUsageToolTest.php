<?php

declare(strict_types=1);

namespace Cartwright\ImapMcp\Tests\Unit\Tools;

use Cartwright\ImapMcp\Mail\Deadline;
use Cartwright\ImapMcp\Mail\FolderInfo;
use Cartwright\ImapMcp\Mail\FolderUsage;
use Cartwright\ImapMcp\Mail\MailException;
use Cartwright\ImapMcp\Mail\Quota;
use Cartwright\ImapMcp\Policy\MailPolicy;
use Cartwright\ImapMcp\Tests\Support\FakeMailbox;
use Cartwright\ImapMcp\Tools\InvalidToolArguments;
use Cartwright\ImapMcp\Tools\MailboxUsageTool;
use Cartwright\ImapMcp\Tools\ToolResult;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(MailboxUsageTool::class)]
#[CoversClass(Deadline::class)]
final class MailboxUsageToolTest extends TestCase
{
    private FakeMailbox $mailbox;
    /** The test clock, in seconds; the deadline reads it instead of the real time. */
    private float $now = 1000.0;

    protected function setUp(): void
    {
        $this->mailbox = new FakeMailbox();
        $this->mailbox->folders = [
            new FolderInfo('INBOX', '.', 'inbox', true, 3, 1),
            new FolderInfo('Archive', '.', 'archive', true, 10, 0),
            new FolderInfo('Container', '.', null, false, null, null),
            new FolderInfo('Trash', '.', 'trash', true, 4, 0),
            new FolderInfo('日本語フォルダ', '.', null, true, 7, 0),
        ];
        $this->mailbox->usage = [
            'INBOX' => new FolderUsage('INBOX', 3, 5000),
            'Archive' => new FolderUsage('Archive', 10, 90000),
            'Trash' => new FolderUsage('Trash', 4, 700),
            '日本語フォルダ' => new FolderUsage('日本語フォルダ', 7, 12000),
        ];
    }

    public function testListsEveryFolderLargestFirstWithTheQuota(): void
    {
        $this->mailbox->quota = new Quota('', 750 * 1024, 1000 * 1024);

        $result = $this->structured($this->tool()->call([]));

        self::assertSame(['used_bytes' => 768000, 'limit_bytes' => 1024000, 'used_percent' => 75.0], $result['quota']);
        self::assertSame(['Archive', '日本語フォルダ', 'INBOX', 'Trash'], array_column($result['folders'], 'name'));
        self::assertSame(
            ['name' => 'Archive', 'special_use' => 'archive', 'messages' => 10, 'bytes' => 90000],
            $result['folders'][0],
        );
        self::assertSame(107700, $result['measured_bytes']);
        self::assertFalse($result['partial']);
        self::assertSame([], $result['not_measured']);
        self::assertNotContains('Container', $this->mailbox->usageCalls, 'a \Noselect folder is not measured');
        self::assertSame([false], $this->mailbox->listCalls, 'one LIST, no STATUS for each folder');
    }

    public function testQuotaIsNullWhenTheServerReportsNone(): void
    {
        $result = $this->structured($this->tool()->call(['folder' => 'INBOX']));

        self::assertNull($result['quota']);
        self::assertSame(['INBOX'], array_column($result['folders'], 'name'));
        self::assertSame(['INBOX'], $this->mailbox->usageCalls);
        self::assertSame([false], $this->mailbox->listCalls, 'one LIST, no STATUS for each folder');
        self::assertFalse($result['partial']);
    }

    public function testStopsMeasuringWhenTheBudgetRunsLowAndSaysWhatIsMissing(): void
    {
        // Each folder takes 12 s of a 25 s budget: INBOX and Archive fit, then fewer than 2 s are left.
        $this->mailbox->onUsage = function (): void {
            $this->now += 12.0;
        };

        $result = $this->structured($this->tool(25.0)->call([]));

        self::assertSame(['INBOX', 'Archive'], $this->mailbox->usageCalls);
        self::assertTrue($result['partial']);
        self::assertSame(['Trash', '日本語フォルダ'], $result['not_measured']);
        self::assertSame(['Archive', 'INBOX', 'Trash', '日本語フォルダ'], array_column($result['folders'], 'name'));
        self::assertSame(
            ['name' => 'Trash', 'special_use' => 'trash', 'messages' => null, 'bytes' => null],
            $result['folders'][2],
            'a folder that was not measured has no count: the folder list is read without counts',
        );
        self::assertSame(95000, $result['measured_bytes']);
    }

    public function testMeasuresNothingWhenTheBudgetIsAlreadySpent(): void
    {
        $result = $this->structured($this->tool(1.5)->call([]));

        self::assertSame([], $this->mailbox->usageCalls);
        self::assertTrue($result['partial']);
        self::assertSame(['INBOX', 'Archive', 'Trash', '日本語フォルダ'], $result['not_measured']);
        self::assertSame(0, $result['measured_bytes']);
    }

    public function testAFolderCutShortByTheMailboxEndsTheMeasuring(): void
    {
        // The mailbox stopped adding up Archive's sizes for the deadline (bytes null).
        $this->mailbox->usage['Archive'] = new FolderUsage('Archive', 11, null);

        $result = $this->structured($this->tool()->call([]));

        self::assertSame(['INBOX', 'Archive'], $this->mailbox->usageCalls);
        self::assertSame(['Archive', 'Trash', '日本語フォルダ'], $result['not_measured']);
        self::assertSame(
            ['name' => 'Archive', 'special_use' => 'archive', 'messages' => 11, 'bytes' => null],
            $result['folders'][1],
        );
    }

    public function testAFolderThatFailsIsReportedAndTheOthersAreStillMeasured(): void
    {
        $this->mailbox->usage['Archive'] = MailException::folderNotFound('Archive');

        $result = $this->structured($this->tool()->call([]));

        self::assertSame(['INBOX', 'Archive', 'Trash', '日本語フォルダ'], $this->mailbox->usageCalls);
        self::assertTrue($result['partial']);
        self::assertSame(['Archive'], $result['not_measured']);
    }

    public function testALostConnectionIsAnError(): void
    {
        $this->mailbox->usage['Archive'] = MailException::unavailable();

        self::assertTrue($this->tool()->call([])->isError);
    }

    public function testAFailureOfTheOneFolderAskedForIsAnError(): void
    {
        $this->mailbox->usage['Archive'] = MailException::serverError();

        self::assertTrue($this->tool()->call(['folder' => 'Archive'])->isError);
    }

    public function testFoldersThePolicyHidesAreNeitherListedNorMeasured(): void
    {
        $policy = new MailPolicy(['INBOX', 'Trash']);

        $result = $this->structured($this->tool(policy: $policy)->call([]));

        self::assertSame(['INBOX', 'Trash'], array_column($result['folders'], 'name'));
        self::assertSame(['INBOX', 'Trash'], $this->mailbox->usageCalls);
        self::assertTrue($this->tool(policy: $policy)->call(['folder' => 'Archive'])->isError);
    }

    public function testAnUnknownOrUnselectableFolderIsAnError(): void
    {
        self::assertTrue($this->tool()->call(['folder' => 'Nope'])->isError);
        self::assertTrue($this->tool()->call(['folder' => 'Container'])->isError);
        self::assertSame([], $this->mailbox->usageCalls);
    }

    public function testMailServerFailureIsAToolError(): void
    {
        $this->mailbox->failWith = MailException::unavailable();

        self::assertTrue($this->tool()->call([])->isError);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function badArguments(): iterable
    {
        yield 'unknown argument' => [['all' => true]];
        yield 'empty folder' => [['folder' => ' ']];
        yield 'folder not a string' => [['folder' => 5]];
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('badArguments')]
    public function testRejectsBadArguments(array $arguments): void
    {
        $this->expectException(InvalidToolArguments::class);
        $this->tool()->call($arguments);
    }

    public function testIsReadOnlyAndAuditsNoSizes(): void
    {
        $tool = $this->tool();

        self::assertTrue($tool->definition()['annotations']['readOnlyHint']);
        self::assertSame(['folder' => null], $tool->auditArguments([]));
        self::assertSame(['folder' => 'INBOX'], $tool->auditArguments(['folder' => 'INBOX']));
        $result = $tool->call([]);
        self::assertSame(['folders' => 4, 'not_measured' => 0], $result->audit);
    }

    public function testTheTextContentIsTheStructuredContent(): void
    {
        $result = $this->tool()->call([]);

        self::assertSame($result->structured, json_decode($result->text, true));
    }

    private function tool(float $budget = 25.0, ?MailPolicy $policy = null): MailboxUsageTool
    {
        $deadline = Deadline::in($budget, fn (): float => $this->now);

        return new MailboxUsageTool($this->mailbox, $policy ?? new MailPolicy(), $deadline);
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
