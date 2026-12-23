<?php

declare(strict_types=1);

namespace Cartwright\ImapMcp\Tools;

use Cartwright\ImapMcp\Mail\Deadline;
use Cartwright\ImapMcp\Mail\FolderInfo;
use Cartwright\ImapMcp\Mail\Mailbox;
use Cartwright\ImapMcp\Mail\MailException;
use Cartwright\ImapMcp\Policy\MailPolicy;

/**
 * mailbox_usage (SPEC.md 6): how full the mailbox is (the server's quota, when it reports one) and how much space
 * each folder takes, so the AI can see where to clean up. Read-only; never reads message contents.
 *
 * Adding up message sizes can be slow on shared hosting, so it stays within the request's time budget: when the
 * budget runs low it stops measuring and returns what it has, with partial: true and the folders it did not measure.
 */
final class MailboxUsageTool implements Tool
{
    /** Stop measuring when less than this many seconds of the request budget remain. */
    public const MARGIN_SEC = 2.0;

    private const ARGUMENTS = ['folder'];

    public function __construct(
        private readonly Mailbox $mailbox,
        private readonly MailPolicy $policy,
        private readonly Deadline $deadline,
    ) {
    }

    public function name(): string
    {
        return 'mailbox_usage';
    }

    public function definition(): array
    {
        return [
            'title' => 'Mailbox storage usage',
            'description' => 'Shows how full the mailbox is (quota used and limit, when the mail server reports them) '
                . 'and the number of emails and total size in bytes of each folder, largest first, so you can see '
                . 'what takes space. Sizes are measured without reading any email. Large mailboxes may not be '
                . 'measured within the time limit: then partial is true, those folders have bytes null and are '
                . 'listed in not_measured, and you can call again with folder set to one of them.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'folder' => [
                        'type' => 'string',
                        'maxLength' => 255,
                        'description' => 'Measure only this folder (default: every folder)',
                    ],
                ],
                'additionalProperties' => false,
            ],
            'outputSchema' => [
                'type' => 'object',
                'properties' => [
                    'quota' => [
                        'type' => ['object', 'null'],
                        'description' => 'The whole account; null when the server reports no quota',
                        'properties' => [
                            'used_bytes' => ['type' => 'integer'],
                            'limit_bytes' => ['type' => 'integer'],
                            'used_percent' => ['type' => 'number'],
                        ],
                        'required' => ['used_bytes', 'limit_bytes', 'used_percent'],
                    ],
                    'folders' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'name' => ['type' => 'string'],
                                'special_use' => [
                                    'type' => ['string', 'null'],
                                    'enum' => [...FolderInfo::SPECIAL_USES, null],
                                ],
                                'messages' => ['type' => ['integer', 'null'], 'description' => 'null: not counted'],
                                'bytes' => ['type' => ['integer', 'null'], 'description' => 'null: not measured'],
                            ],
                            'required' => ['name', 'special_use', 'messages', 'bytes'],
                        ],
                    ],
                    'measured_bytes' => ['type' => 'integer', 'description' => 'Sum of the measured folders'],
                    'partial' => ['type' => 'boolean', 'description' => 'Some folders were not measured'],
                    'not_measured' => ['type' => 'array', 'items' => ['type' => 'string']],
                ],
                'required' => ['quota', 'folders', 'measured_bytes', 'partial', 'not_measured'],
            ],
            'annotations' => MailOutput::readOnlyAnnotations(),
        ];
    }

    public function call(array $arguments): ToolResult
    {
        $args = new Arguments($arguments, self::ARGUMENTS);
        $only = isset($arguments['folder']) ? $args->folder() : null;
        if ($only !== null && !$this->policy->isFolderAllowed($only)) {
            return ToolResult::error(sprintf("Folder '%s' is not allowed by the server policy.", $only));
        }

        try {
            $quota = $this->mailbox->quota();
            $folders = [];
            // Names only: the counts would take one more STATUS per folder, without watching the deadline.
            foreach ($this->mailbox->listFolders(false) as $info) {
                $wanted = $only === null || $only === $info->name;
                if ($wanted && $info->selectable && $this->policy->isFolderAllowed($info->name)) {
                    $folders[] = $info;
                }
            }
            if ($only !== null && $folders === []) {
                throw MailException::folderNotFound($only);
            }
            [$measured, $skipped] = $this->measure($folders, $only !== null);
        } catch (MailException $e) {
            return ToolResult::error($e->getMessage());
        }

        // Largest first; the folders that were not measured keep the server's order after them.
        usort($measured, static fn (array $a, array $b): int => $b['bytes'] <=> $a['bytes']);
        $structured = [
            'quota' => $quota === null ? null : [
                'used_bytes' => $quota->usedBytes,
                'limit_bytes' => $quota->limitBytes,
                'used_percent' => round($quota->usedBytes * 100 / $quota->limitBytes, 1),
            ],
            'folders' => [...$measured, ...$skipped],
            'measured_bytes' => array_sum(array_column($measured, 'bytes')),
            'partial' => $skipped !== [],
            'not_measured' => array_column($skipped, 'name'),
        ];

        return ToolResult::success(MailOutput::text($structured), $structured)
            ->withAudit(['folders' => count($structured['folders']), 'not_measured' => count($skipped)]);
    }

    public function auditArguments(array $arguments): array
    {
        return [
            'folder' => is_string($arguments['folder'] ?? null)
                ? mb_substr($arguments['folder'], 0, 100, 'UTF-8')
                : null,
        ];
    }

    /**
     * Measures the folders in order until the time budget runs low.
     *
     * @param list<FolderInfo> $folders
     *
     * @return array{
     *     list<array{name: string, special_use: ?string, messages: int, bytes: int}>,
     *     list<array{name: string, special_use: ?string, messages: ?int, bytes: null}>
     * } the measured folders and those that were not
     *
     * @throws MailException when the connection is lost, and for any error when $single
     */
    private function measure(array $folders, bool $single): array
    {
        $measured = [];
        $skipped = [];
        $outOfTime = false;
        foreach ($folders as $info) {
            $usage = null;
            $outOfTime = $outOfTime || $this->deadline->remaining() < self::MARGIN_SEC;
            if (!$outOfTime) {
                try {
                    $usage = $this->mailbox->usage($info->name, $this->deadline);
                } catch (MailException $e) {
                    // One folder failing (e.g. deleted meanwhile) does not lose the others; a lost connection does.
                    if ($single || $e->getCode() === MailException::UNAVAILABLE) {
                        throw $e;
                    }
                }
            }
            if ($usage !== null && $usage->bytes !== null) {
                $measured[] = [
                    'name' => $info->name,
                    'special_use' => $info->specialUse,
                    'messages' => $usage->messages,
                    'bytes' => $usage->bytes,
                ];
                continue;
            }
            if ($usage !== null) {
                $outOfTime = true; // the mailbox stopped part-way through this folder for the deadline
            }
            $skipped[] = [
                'name' => $info->name,
                'special_use' => $info->specialUse,
                'messages' => $usage?->messages, // known when the size was cut short part-way
                'bytes' => null,
            ];
        }

        return [$measured, $skipped];
    }
}
