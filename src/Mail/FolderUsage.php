<?php

declare(strict_types=1);

namespace Cartwright\ImapMcp\Mail;

/**
 * How much space one folder takes: its message count and the sum of the messages' sizes (RFC822.SIZE).
 */
final class FolderUsage
{
    public function __construct(
        public readonly string $folder,
        public readonly int $messages,
        /** Sum of the message sizes in bytes; null when it was not measured because the time budget ran out. */
        public readonly ?int $bytes,
    ) {
    }
}
