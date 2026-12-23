<?php

declare(strict_types=1);

namespace Cartwright\ImapMcp\Tests\Unit\Mail\Imap;

use Cartwright\ImapMcp\Mail\Imap\ImapMailbox;
use Cartwright\ImapMcp\Mail\Imap\ResponseParser;
use Cartwright\ImapMcp\Mail\Quota;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Reading the GETQUOTAROOT responses (RFC 9208). The test mail servers report no quota, so this is checked here.
 */
#[CoversClass(ImapMailbox::class)]
#[CoversClass(ResponseParser::class)]
final class StorageQuotaTest extends TestCase
{
    public function testReadsTheStorageResourceInBytes(): void
    {
        $quota = ImapMailbox::storageQuota(self::parse([
            'QUOTAROOT INBOX ""',
            'QUOTA "" (MESSAGE 42 10000 STORAGE 480256 512000)',
        ]));

        self::assertInstanceOf(Quota::class, $quota);
        self::assertSame('', $quota->root);
        self::assertSame(480256 * 1024, $quota->usedBytes);
        self::assertSame(512000 * 1024, $quota->limitBytes);
    }

    public function testCourierStyleRoot(): void
    {
        $quota = ImapMailbox::storageQuota(self::parse(['QUOTAROOT "INBOX" "ROOT"', 'QUOTA "ROOT" (STORAGE 3 1000)']));

        self::assertNotNull($quota);
        self::assertSame('ROOT', $quota->root);
        self::assertSame(3072, $quota->usedBytes);
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function noQuota(): iterable
    {
        yield 'no QUOTA response' => [['QUOTAROOT INBOX']];
        yield 'messages only' => [['QUOTA "" (MESSAGE 1 100)']];
        yield 'zero limit' => [['QUOTA "" (STORAGE 10 0)']];
        yield 'not numbers' => [['QUOTA "" (STORAGE x y)']];
        yield 'no resource list' => [['QUOTA ""']];
    }

    /**
     * @param list<string> $lines
     */
    #[DataProvider('noQuota')]
    public function testNoUsableStorageQuotaIsNull(array $lines): void
    {
        self::assertNull(ImapMailbox::storageQuota(self::parse($lines)));
    }

    /**
     * @param list<string> $lines untagged responses without the leading "* "
     *
     * @return list<list<mixed>>
     */
    private static function parse(array $lines): array
    {
        return array_map(static fn (string $line): array => ResponseParser::parse($line . "\r\n"), $lines);
    }
}
