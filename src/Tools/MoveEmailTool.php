<?php

declare(strict_types=1);

namespace Cartwright\ImapMcp\Tools;

use Cartwright\ImapMcp\Mail\Mailbox;
use Cartwright\ImapMcp\Mail\MailException;
use Cartwright\ImapMcp\Mail\UidSet;
use Cartwright\ImapMcp\Policy\MailPolicy;

/**
 * move_email (SPEC.md 6, v0.3): moves the given messages to another folder. Off by default. Only the listed UIDs
 * are touched, and only while the folder's UIDVALIDITY is the one the AI searched with.
 */
final class MoveEmailTool implements Tool
{
    public const MAX_UIDS = 500;
    private const ARGUMENTS = ['folder', 'uidvalidity', 'uids', 'to_folder'];

    public function __construct(
        private readonly Mailbox $mailbox,
        private readonly MailPolicy $policy,
        private readonly SpecialFolders $special,
    ) {
    }

    public function name(): string
    {
        return 'move_email';
    }

    public function definition(): array
    {
        return [
            'title' => 'Move emails to another folder',
            'description' => 'Moves the listed emails from one folder to another. Give the uids and the uidvalidity '
                . 'from search_emails for that folder; if the folder changed since, nothing is moved and you are '
                . 'asked to search again. At most ' . self::MAX_UIDS . ' emails per call.'
                . ($this->policy->denyMoveToTrash ? ' Moving to the trash folder is turned off on this server.' : ''),
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'folder' => [
                        'type' => 'string',
                        'maxLength' => 255,
                        'default' => 'INBOX',
                        'description' => 'Folder the emails are in',
                    ],
                    'uidvalidity' => [
                        'type' => 'integer',
                        'minimum' => 1,
                        'maximum' => UidSet::MAX_UID,
                        'description' => 'uidvalidity from search_emails for this folder',
                    ],
                    'uids' => [
                        'type' => 'array',
                        'items' => ['type' => 'integer', 'minimum' => 1, 'maximum' => UidSet::MAX_UID],
                        'minItems' => 1,
                        'maxItems' => self::MAX_UIDS,
                    ],
                    'to_folder' => [
                        'type' => 'string',
                        'maxLength' => 255,
                        'description' => 'Destination folder name from list_folders',
                    ],
                ],
                'required' => ['uidvalidity', 'uids', 'to_folder'],
                'additionalProperties' => false,
            ],
            'outputSchema' => [
                'type' => 'object',
                'properties' => [
                    'folder' => ['type' => 'string'],
                    'to_folder' => ['type' => 'string'],
                    'requested' => ['type' => 'integer'],
                    'moved' => ['type' => 'integer', 'description' => 'UIDs that still existed and were moved'],
                ],
                'required' => ['folder', 'to_folder', 'requested', 'moved'],
            ],
            'annotations' => [
                'readOnlyHint' => false,
                'destructiveHint' => false,
                'idempotentHint' => true,
                'openWorldHint' => true,
            ],
        ];
    }

    public function call(array $arguments): ToolResult
    {
        $args = new Arguments($arguments, self::ARGUMENTS);
        $folder = $args->folder();
        $uidValidity = $args->requiredInt('uidvalidity', 1, UidSet::MAX_UID);
        $uids = new UidSet($args->uidList('uids', self::MAX_UIDS));
        if (!isset($arguments['to_folder'])) {
            throw new InvalidToolArguments("Missing required argument 'to_folder'");
        }
        $toFolder = $args->folder('to_folder');

        foreach ([$folder, $toFolder] as $name) {
            if (!$this->policy->isFolderAllowed($name)) {
                return ToolResult::error(sprintf("Folder '%s' is not allowed by the server policy.", $name));
            }
        }
        if ($folder === $toFolder) {
            return ToolResult::error('The emails are already in that folder.');
        }
        try {
            if ($this->policy->denyMoveToTrash && $this->special->isTrash($toFolder)) {
                return ToolResult::error('Moving emails to the trash folder is turned off by the server policy.');
            }
            $moved = $this->mailbox->move($folder, $uidValidity, $uids, $toFolder);
        } catch (MailException $e) {
            return ToolResult::error($e->getMessage());
        }

        $structured = [
            'folder' => $folder,
            'to_folder' => $toFolder,
            'requested' => $uids->count(),
            'moved' => $moved,
        ];

        return ToolResult::success(MailOutput::text($structured), $structured)->withAudit(['moved' => $moved]);
    }

    public function auditArguments(array $arguments): array
    {
        $folder = static fn (mixed $v): ?string => is_string($v) ? mb_substr($v, 0, 100, 'UTF-8') : null;

        return [
            'folder' => $folder($arguments['folder'] ?? null),
            'to_folder' => $folder($arguments['to_folder'] ?? null),
            'uids' => is_array($arguments['uids'] ?? null) ? count($arguments['uids']) : null,
        ];
    }
}
