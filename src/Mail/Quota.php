<?php

declare(strict_types=1);

namespace Cartwright\ImapMcp\Mail;

/**
 * The account's storage quota from IMAP QUOTA (RFC 9208, GETQUOTAROOT INBOX), in bytes.
 */
final class Quota
{
    public function __construct(
        public readonly string $root,
        public readonly int $usedBytes,
        public readonly int $limitBytes,
    ) {
    }
}
