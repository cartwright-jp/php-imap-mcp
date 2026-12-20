<?php

declare(strict_types=1);

namespace Cartwright\ImapMcp\Mail;

final class StagedUpload
{
    public function __construct(
        public readonly string $uploadId,
        public readonly string $filename,
        public readonly string $contentType,
        /** Decoded bytes so far (exact once the last piece, with its padding, has arrived). */
        public readonly int $bytes,
        /** Unix time after which an unused upload is deleted. */
        public readonly int $expiresAt,
    ) {
    }
}
