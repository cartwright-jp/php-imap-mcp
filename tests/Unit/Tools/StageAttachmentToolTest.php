<?php

declare(strict_types=1);

namespace Cartwright\ImapMcp\Tests\Unit\Tools;

use Cartwright\ImapMcp\Auth\Account;
use Cartwright\ImapMcp\Mail\StagedAttachments;
use Cartwright\ImapMcp\Tests\Support\TempDirectory;
use Cartwright\ImapMcp\Tools\Arguments;
use Cartwright\ImapMcp\Tools\InvalidToolArguments;
use Cartwright\ImapMcp\Tools\MailOutput;
use Cartwright\ImapMcp\Tools\StageAttachmentTool;
use Cartwright\ImapMcp\Tools\ToolResult;
use DateTimeZone;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(StageAttachmentTool::class)]
#[CoversClass(StagedAttachments::class)]
#[CoversClass(Arguments::class)]
#[CoversClass(MailOutput::class)]
#[CoversClass(ToolResult::class)]
final class StageAttachmentToolTest extends TestCase
{
    private TempDirectory $dir;

    protected function setUp(): void
    {
        $this->dir = new TempDirectory();
    }

    protected function tearDown(): void
    {
        $this->dir->remove();
    }

    public function testUploadInPieces(): void
    {
        $b64 = base64_encode(random_bytes(90));
        $first = $this->structured($this->tool()->call([
            'filename' => 'Pay Stub.pdf',
            'content_type' => 'application/pdf',
            'content' => substr($b64, 0, 60),
        ]));
        $id = $first['upload_id'] ?? null;
        self::assertIsString($id);
        self::assertSame(45, $first['bytes'] ?? null);
        self::assertMatchesRegularExpression(
            '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\+09:00$/',
            (string) ($first['expires_at'] ?? ''),
        );

        $result = $this->tool()->call([
            'filename' => 'Pay Stub.pdf',
            'content_type' => 'application/pdf',
            'content' => substr($b64, 60),
            'upload_id' => $id,
        ]);
        $last = $this->structured($result);
        self::assertSame(90, $last['bytes'] ?? null);
        self::assertSame($id, $last['upload_id'] ?? null);
        self::assertSame(['upload_id' => $id, 'bytes' => 90], $result->audit);
    }

    public function testStoreProblemsAreToolErrors(): void
    {
        $result = $this->tool()->call(['filename' => 'a.pdf', 'content' => '!!!']);

        self::assertTrue($result->isError);
        self::assertStringContainsString('base64', $result->text);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('invalidArguments')]
    public function testInvalidArguments(array $arguments, string $message): void
    {
        $this->expectException(InvalidToolArguments::class);
        $this->expectExceptionMessage($message);
        $this->tool()->call($arguments);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidArguments(): iterable
    {
        yield 'path in filename' => [['filename' => '../x.pdf', 'content' => 'QUJD'], 'file name'];
        yield 'empty filename' => [['filename' => ' ', 'content' => 'QUJD'], 'file name'];
        yield 'bad content type' => [['filename' => 'a', 'content_type' => 'pdf', 'content' => 'QUJD'], 'MIME type'];
        yield 'missing content' => [['filename' => 'a.pdf'], "'content'"];
        yield 'unknown argument' => [['filename' => 'a.pdf', 'content' => 'QUJD', 'to' => 'x'], 'Unknown argument'];
    }

    public function testAuditLeavesOutTheContent(): void
    {
        $audit = $this->tool()->auditArguments(['filename' => 'a.pdf', 'content' => 'QUJDREVG', 'upload_id' => 'abc']);

        self::assertSame(
            ['filename' => 'a.pdf', 'content_type' => null, 'content_chars' => 8, 'upload_id' => 'abc'],
            $audit,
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

    private function tool(): StageAttachmentTool
    {
        return new StageAttachmentTool(
            new StagedAttachments($this->dir->path . '/attachments'),
            new Account('default', 'test@example.com', 'x', 'imap.example.com', 993, 'ssl'),
            new DateTimeZone('Asia/Tokyo'),
        );
    }
}
