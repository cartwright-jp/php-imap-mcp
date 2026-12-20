<?php

declare(strict_types=1);

namespace Cartwright\ImapMcp\Tests\Unit\Mail;

use Cartwright\ImapMcp\Mail\AttachmentException;
use Cartwright\ImapMcp\Mail\StagedAttachments;
use Cartwright\ImapMcp\Mail\StagedUpload;
use Cartwright\ImapMcp\Tests\Support\TempDirectory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(StagedAttachments::class)]
#[CoversClass(StagedUpload::class)]
#[CoversClass(AttachmentException::class)]
final class StagedAttachmentsTest extends TestCase
{
    private TempDirectory $dir;
    private int $now = 1_800_000_000;

    protected function setUp(): void
    {
        $this->dir = new TempDirectory();
    }

    protected function tearDown(): void
    {
        $this->dir->remove();
    }

    public function testPiecesAreJoinedAndDecodedForTheirOwnerOnly(): void
    {
        $file = random_bytes(1000);
        $b64 = base64_encode($file);
        $store = $this->store();

        $first = $store->stage('Me@Example.com', null, 'stub.pdf', 'application/pdf', substr($b64, 0, 400));
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $first->uploadId);
        self::assertSame(300, $first->bytes);
        self::assertSame($this->now + StagedAttachments::TTL_SEC, $first->expiresAt);
        $last = $store->stage('me@example.com', $first->uploadId, 'stub.pdf', 'application/pdf', substr($b64, 400));
        self::assertSame(1000, $last->bytes);

        self::assertSame(
            ['filename' => 'stub.pdf', 'content_type' => 'application/pdf', 'data' => $file],
            $store->load('me@example.com', $first->uploadId),
        );
        // No mail address is written to the storage directory.
        foreach ($this->dir->glob('attachments/*.json') as $meta) {
            self::assertStringNotContainsString('example.com', (string) file_get_contents($meta));
        }

        $this->expectException(AttachmentException::class);
        $this->expectExceptionMessage('No staged attachment');
        $store->load('someone@example.com', $first->uploadId);
    }

    public function testBadPiecesAreRefused(): void
    {
        $store = $this->store();
        $this->assertRefused(
            fn () => $store->stage('a@example.com', null, 'x.pdf', 'application/pdf', 'not base64!'),
            'base64',
        );
        $up = $store->stage('a@example.com', null, 'x.pdf', 'application/pdf', 'QUJD');
        $this->assertRefused(
            fn () => $store->stage('a@example.com', $up->uploadId, 'y.pdf', 'application/pdf', 'QUJD'),
            'must match',
        );
        $odd = $store->stage('a@example.com', null, 'x.pdf', 'application/pdf', 'QUJ');
        $this->assertRefused(
            fn () => $store->stage('a@example.com', $odd->uploadId, 'x.pdf', 'application/pdf', 'QUJD'),
            'multiple of 4',
        );
        $padded = $store->stage('a@example.com', null, 'x.pdf', 'application/pdf', 'QQ==');
        $this->assertRefused(
            fn () => $store->stage('a@example.com', $padded->uploadId, 'x.pdf', 'application/pdf', 'QUJD'),
            'padding',
        );
        $this->assertRefused(fn () => $store->load('a@example.com', '../../etc/passwd'), 'No staged attachment');
    }

    public function testUnusedUploadsExpireAndDeleteRemovesThem(): void
    {
        $store = $this->store();
        $old = $store->stage('a@example.com', null, 'x.pdf', 'application/pdf', 'QUJD');
        $kept = $store->stage('a@example.com', null, 'y.pdf', 'application/pdf', 'QUJD');
        $store->delete($kept->uploadId);
        self::assertSame([], $this->dir->glob('attachments/' . $kept->uploadId . '.*'));

        $this->now += StagedAttachments::TTL_SEC + 1;
        $store->purgeExpired();
        self::assertSame([], $this->dir->glob('attachments/*'));
        $this->assertRefused(fn () => $store->load('a@example.com', $old->uploadId), 'expired');
    }

    public function testPendingUploadsPerAccountAreLimited(): void
    {
        $store = $this->store();
        for ($i = 0; $i < StagedAttachments::MAX_PENDING; $i++) {
            $store->stage('a@example.com', null, 'x.pdf', 'application/pdf', 'QUJD');
        }
        $this->assertRefused(
            fn () => $store->stage('a@example.com', null, 'x.pdf', 'application/pdf', 'QUJD'),
            'At most',
        );
        // Another account is not affected.
        self::assertSame(3, $store->stage('b@example.com', null, 'x.pdf', 'application/pdf', 'QUJD')->bytes);
    }

    private function store(): StagedAttachments
    {
        return new StagedAttachments($this->dir->path . '/attachments', fn (): int => $this->now);
    }

    private function assertRefused(callable $call, string $message): void
    {
        try {
            $call();
            self::fail('expected AttachmentException');
        } catch (AttachmentException $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }
    }
}
