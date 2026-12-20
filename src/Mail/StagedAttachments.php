<?php

declare(strict_types=1);

namespace Cartwright\ImapMcp\Mail;

/**
 * Attachments uploaded with stage_attachment and used by save_draft (SPEC.md 6).
 *
 * An MCP client may limit how much text one tool call can carry, so a file arrives as base64 pieces. Each upload
 * is two files under runtime.storage_dir/attachments: <id>.json (owner, name, type, times) and <id>.b64 (the
 * base64 text so far). An upload belongs to the account that started it, is decoded only when save_draft uses
 * it, and is deleted after that draft is saved or when it expires.
 */
final class StagedAttachments
{
    /** Decoded size limit of one upload. */
    public const MAX_BYTES = 10 * 1024 * 1024;
    /** Unused uploads are deleted after this many seconds. */
    public const TTL_SEC = 3600;
    /** Pending uploads one account may have at a time. */
    public const MAX_PENDING = 20;
    private const ID_PATTERN = '/^[0-9a-f]{32}$/';

    public function __construct(private readonly string $dir, private readonly ?\Closure $clock = null)
    {
    }

    /**
     * Starts an upload (uploadId null) or appends a base64 piece to the caller's own upload.
     *
     * @throws AttachmentException
     */
    public function stage(
        string $account,
        ?string $uploadId,
        string $filename,
        string $contentType,
        string $base64,
    ): StagedUpload {
        $this->purgeExpired();
        $piece = preg_replace('/\s+/', '', $base64) ?? '';
        if ($piece === '' || preg_match('#^[A-Za-z0-9+/]*={0,2}$#', $piece) !== 1) {
            throw new AttachmentException("'content' must be base64 text");
        }
        if ($uploadId === null) {
            if ($this->pendingFor($account) >= self::MAX_PENDING) {
                throw new AttachmentException(sprintf(
                    'At most %d staged attachments at a time; save the draft that uses them or wait for them to expire',
                    self::MAX_PENDING,
                ));
            }
            $uploadId = bin2hex(random_bytes(16));
            $meta = [
                'owner' => self::owner($account),
                'filename' => $filename,
                'content_type' => $contentType,
                'created' => $this->now(),
                'updated' => $this->now(),
                'chars' => 0,
            ];
        } else {
            $meta = $this->meta($account, $uploadId);
            if ($meta['filename'] !== $filename || $meta['content_type'] !== $contentType) {
                throw new AttachmentException("'filename' and 'content_type' must match the first piece of the upload");
            }
            $previous = (string) @file_get_contents($this->path($uploadId, 'b64'));
            if (str_contains($previous, '=')) {
                throw new AttachmentException('The upload already ended with base64 padding; start a new upload');
            }
            if ($meta['chars'] % 4 !== 0) {
                throw new AttachmentException('Every piece but the last must be a multiple of 4 base64 characters');
            }
        }
        $chars = $meta['chars'] + strlen($piece);
        if (intdiv($chars, 4) * 3 > self::MAX_BYTES) {
            throw new AttachmentException(sprintf('An attachment may be at most %d bytes', self::MAX_BYTES));
        }
        $this->ensureDir();
        if (@file_put_contents($this->path($uploadId, 'b64'), $piece, FILE_APPEND | LOCK_EX) === false) {
            throw new AttachmentException('Could not store the attachment on the server');
        }
        $meta['chars'] = $chars;
        $meta['updated'] = $this->now();
        $this->writeMeta($uploadId, $meta);

        return new StagedUpload(
            $uploadId,
            $filename,
            $contentType,
            self::decodedLength($piece, $chars),
            $meta['updated'] + self::TTL_SEC,
        );
    }

    /**
     * The decoded file of the caller's own upload.
     *
     * @return array{filename: string, content_type: string, data: string}
     *
     * @throws AttachmentException
     */
    public function load(string $account, string $uploadId): array
    {
        $this->purgeExpired();
        $meta = $this->meta($account, $uploadId);
        $data = base64_decode((string) @file_get_contents($this->path($uploadId, 'b64')), true);
        if ($data === false || $data === '') {
            throw new AttachmentException(
                sprintf("Staged attachment '%s' is not complete base64; upload it again", $uploadId),
            );
        }

        return ['filename' => $meta['filename'], 'content_type' => $meta['content_type'], 'data' => $data];
    }

    public function delete(string $uploadId): void
    {
        if (preg_match(self::ID_PATTERN, $uploadId) !== 1) {
            return;
        }
        @unlink($this->path($uploadId, 'b64'));
        @unlink($this->path($uploadId, 'json'));
    }

    /**
     * Deletes uploads that were not used within TTL_SEC.
     */
    public function purgeExpired(): void
    {
        foreach (self::files($this->dir . '/*.json') as $file) {
            $meta = json_decode((string) @file_get_contents($file), true);
            $updated = is_array($meta) && is_int($meta['updated'] ?? null) ? $meta['updated'] : 0;
            if ($updated + self::TTL_SEC < $this->now()) {
                $this->delete(basename($file, '.json'));
            }
        }
    }

    /**
     * @return array{owner: string, filename: string, content_type: string, created: int, updated: int, chars: int}
     *
     * @throws AttachmentException
     */
    private function meta(string $account, string $uploadId): array
    {
        $unknown = new AttachmentException(sprintf(
            "No staged attachment '%s'. It may have expired (after %d minutes) or been used by a saved draft; "
            . 'upload it again with stage_attachment.',
            $uploadId,
            intdiv(self::TTL_SEC, 60),
        ));
        if (preg_match(self::ID_PATTERN, $uploadId) !== 1) {
            throw $unknown;
        }
        $meta = json_decode((string) @file_get_contents($this->path($uploadId, 'json')), true);
        if (!is_array($meta) || !hash_equals((string) ($meta['owner'] ?? ''), self::owner($account))) {
            // Another account's upload is reported exactly like a missing one.
            throw $unknown;
        }
        $filename = $meta['filename'] ?? null;
        $contentType = $meta['content_type'] ?? null;
        $created = $meta['created'] ?? null;
        $updated = $meta['updated'] ?? null;
        $chars = $meta['chars'] ?? null;
        if (
            !is_string($filename) || !is_string($contentType)
            || !is_int($created) || !is_int($updated) || !is_int($chars)
        ) {
            throw $unknown;
        }

        return [
            'owner' => (string) $meta['owner'],
            'filename' => $filename,
            'content_type' => $contentType,
            'created' => $created,
            'updated' => $updated,
            'chars' => $chars,
        ];
    }

    /**
     * @param array<string, mixed> $meta
     */
    private function writeMeta(string $uploadId, array $meta): void
    {
        $json = json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false || @file_put_contents($this->path($uploadId, 'json'), $json, LOCK_EX) === false) {
            throw new AttachmentException('Could not store the attachment on the server');
        }
    }

    private function pendingFor(string $account): int
    {
        $owner = self::owner($account);
        $n = 0;
        foreach (self::files($this->dir . '/*.json') as $file) {
            $meta = json_decode((string) @file_get_contents($file), true);
            if (is_array($meta) && ($meta['owner'] ?? null) === $owner) {
                $n++;
            }
        }

        return $n;
    }

    /**
     * @return list<string>
     */
    private static function files(string $pattern): array
    {
        $files = glob($pattern);

        return $files === false ? [] : $files;
    }

    private function ensureDir(): void
    {
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0700, true) && !is_dir($this->dir)) {
            throw new AttachmentException('Could not store the attachment on the server');
        }
    }

    private function path(string $uploadId, string $ext): string
    {
        return $this->dir . '/' . $uploadId . '.' . $ext;
    }

    private function now(): int
    {
        return $this->clock !== null ? (int) ($this->clock)() : time();
    }

    /**
     * The account is stored as a hash so the storage directory holds no mail addresses.
     */
    private static function owner(string $account): string
    {
        return hash('sha256', strtolower($account));
    }

    private static function decodedLength(string $lastPiece, int $chars): int
    {
        $padding = str_ends_with($lastPiece, '==') ? 2 : (str_ends_with($lastPiece, '=') ? 1 : 0);

        return max(0, intdiv($chars, 4) * 3 - $padding);
    }
}
