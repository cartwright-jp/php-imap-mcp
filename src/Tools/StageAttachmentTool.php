<?php

declare(strict_types=1);

namespace Cartwright\ImapMcp\Tools;

use Cartwright\ImapMcp\Auth\Account;
use Cartwright\ImapMcp\Mail\AttachmentException;
use Cartwright\ImapMcp\Mail\StagedAttachments;
use DateTimeImmutable;
use DateTimeZone;

/**
 * stage_attachment (SPEC.md 6): uploads a file, in base64 pieces if needed, for save_draft's attachment_ids.
 *
 * Nothing touches the mailbox here; the file waits in runtime.storage_dir until a draft uses it or it expires.
 */
final class StageAttachmentTool implements Tool
{
    /** Base64 characters per call; the MCP request itself is limited to 1 MiB. */
    public const CONTENT_MAX_CHARS = 700_000;
    private const FILENAME_MAX = 255;
    private const ARGUMENTS = ['filename', 'content_type', 'content', 'upload_id'];

    public function __construct(
        private readonly StagedAttachments $store,
        private readonly Account $account,
        private readonly DateTimeZone $timezone,
    ) {
    }

    public function name(): string
    {
        return 'stage_attachment';
    }

    public function definition(): array
    {
        return [
            'title' => 'Stage an attachment',
            'description' => 'Uploads a file for save_draft to attach (pass the returned upload_id in save_draft\'s '
                . 'attachment_ids). Send the file as base64. A large file can be sent in pieces: send the first '
                . 'piece without upload_id, then each next piece with the upload_id the first call returned and the '
                . 'same filename and content_type; every piece but the last must be a multiple of 4 base64 '
                . sprintf(
                    'characters. Nothing is sent or saved in the mailbox. An unused upload is deleted after %d '
                    . 'minutes, and a used one once its draft is saved. At most %d MB per file.',
                    intdiv(StagedAttachments::TTL_SEC, 60),
                    intdiv(StagedAttachments::MAX_BYTES, 1024 * 1024),
                ),
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'filename' => [
                        'type' => 'string',
                        'maxLength' => self::FILENAME_MAX,
                        'description' => 'File name shown in the email, e.g. "Invoice 2191.pdf"',
                    ],
                    'content_type' => [
                        'type' => 'string',
                        'maxLength' => 100,
                        'default' => 'application/octet-stream',
                        'description' => 'MIME type, e.g. "application/pdf"',
                    ],
                    'content' => [
                        'type' => 'string',
                        'maxLength' => self::CONTENT_MAX_CHARS,
                        'description' => 'The file, or this piece of it, as base64',
                    ],
                    'upload_id' => [
                        'type' => 'string',
                        'maxLength' => 32,
                        'description' => 'To add a piece to an upload: the upload_id its first piece returned',
                    ],
                ],
                'required' => ['filename', 'content'],
                'additionalProperties' => false,
            ],
            'outputSchema' => [
                'type' => 'object',
                'properties' => [
                    'upload_id' => ['type' => 'string'],
                    'filename' => ['type' => 'string'],
                    'content_type' => ['type' => 'string'],
                    'bytes' => ['type' => 'integer'],
                    'expires_at' => ['type' => 'string'],
                ],
                'required' => ['upload_id', 'filename', 'content_type', 'bytes', 'expires_at'],
            ],
            'annotations' => [
                'readOnlyHint' => false,
                'destructiveHint' => false,
                'idempotentHint' => false,
                'openWorldHint' => false,
            ],
        ];
    }

    public function call(array $arguments): ToolResult
    {
        $args = new Arguments($arguments, self::ARGUMENTS);
        $filename = trim((string) $args->string('filename', self::FILENAME_MAX));
        if ($filename === '' || preg_match('#[/\\\\"]#', $filename) === 1) {
            throw new InvalidToolArguments("'filename' must be a file name without / \\ or \"");
        }
        $contentType = strtolower((string) $args->string('content_type', 100, 'application/octet-stream'));
        if (preg_match('#^[a-z0-9][a-z0-9!\#$&^_.+-]*/[a-z0-9][a-z0-9!\#$&^_.+-]*$#', $contentType) !== 1) {
            throw new InvalidToolArguments("'content_type' must be a MIME type such as application/pdf");
        }
        $content = $args->text('content', self::CONTENT_MAX_CHARS);
        if ($content === null) {
            throw new InvalidToolArguments("Missing required argument 'content'");
        }
        $uploadId = $args->string('upload_id', 32);

        try {
            $upload = $this->store->stage($this->account->email, $uploadId, $filename, $contentType, $content);
        } catch (AttachmentException $e) {
            return ToolResult::error($e->getMessage());
        }
        $structured = [
            'upload_id' => $upload->uploadId,
            'filename' => $upload->filename,
            'content_type' => $upload->contentType,
            'bytes' => $upload->bytes,
            'expires_at' => (new DateTimeImmutable('@' . $upload->expiresAt))
                ->setTimezone($this->timezone)
                ->format(DATE_ATOM),
        ];

        return ToolResult::success(MailOutput::text($structured), $structured)
            ->withAudit(['upload_id' => $upload->uploadId, 'bytes' => $upload->bytes]);
    }

    /**
     * The file name, type and piece size are recorded; the content is not (SPEC.md 7).
     */
    public function auditArguments(array $arguments): array
    {
        return [
            'filename' => is_string($arguments['filename'] ?? null)
                ? mb_substr($arguments['filename'], 0, self::FILENAME_MAX, 'UTF-8')
                : null,
            'content_type' => is_string($arguments['content_type'] ?? null)
                ? mb_substr($arguments['content_type'], 0, 100, 'UTF-8')
                : null,
            'content_chars' => is_string($arguments['content'] ?? null) ? strlen($arguments['content']) : null,
            'upload_id' => is_string($arguments['upload_id'] ?? null) ? substr($arguments['upload_id'], 0, 32) : null,
        ];
    }
}
