<?php

declare(strict_types=1);

namespace Cartwright\ImapMcp\Tools;

use Cartwright\ImapMcp\Auth\Account;
use Cartwright\ImapMcp\Mail\FolderInfo;
use Cartwright\ImapMcp\Mail\Mailbox;
use Cartwright\ImapMcp\Mail\MailException;

/**
 * Resolves folder names and recognises special-use folders for the write tools (SPEC.md 6, move_email).
 *
 * IMAP servers ignore the case of INBOX, also as a prefix ("inbox.Trash" is INBOX.Trash on Courier-IMAP), so a
 * name must be resolved before it is compared with anything. Uses LIST only, once per instance (one request).
 */
final class SpecialFolders
{
    /** @var list<FolderInfo>|null */
    private ?array $folders = null;

    public function __construct(
        private readonly Mailbox $mailbox,
        private readonly Account $account,
    ) {
    }

    /**
     * The folder the server lists under this name, or null when there is none that can be opened.
     *
     * @throws MailException
     */
    public function resolve(string $name): ?FolderInfo
    {
        $this->folders ??= $this->mailbox->listFolders(false);
        $folder = self::find($this->folders, $name);

        return $folder !== null && $folder->selectable ? $folder : null;
    }

    /**
     * The folder with exactly this name, or else the one whose name differs only in the case of a leading INBOX.
     *
     * @param list<FolderInfo> $folders
     */
    public static function find(array $folders, string $name): ?FolderInfo
    {
        foreach ($folders as $folder) {
            if ($folder->name === $name) {
                return $folder;
            }
        }
        foreach ($folders as $folder) {
            if (self::isNamed($folder, $name)) {
                return $folder;
            }
        }

        return null;
    }

    /**
     * Whether $folder is a trash folder: the one set in config.php (auth.oauth.folders.trash), or one the server
     * marks \Trash, or, on servers without SPECIAL-USE such as Courier-IMAP, one with a usual trash name
     * (ImapMailbox's fallback). The setting adds to the detected folders rather than replacing them, so a wrong
     * setting cannot open the real trash to move_email.
     */
    public function isTrash(FolderInfo $folder): bool
    {
        return $folder->specialUse === 'trash'
            || ($this->account->trashFolder !== null && self::isNamed($folder, $this->account->trashFolder));
    }

    /**
     * Whether $name means this folder, ignoring the case of a leading INBOX and of nothing else.
     */
    private static function isNamed(FolderInfo $folder, string $name): bool
    {
        return self::upperInbox($name, $folder->delimiter) === self::upperInbox($folder->name, $folder->delimiter);
    }

    private static function upperInbox(string $name, ?string $delimiter): string
    {
        $prefix = substr($name, 0, 5);
        $rest = substr($name, 5);
        $isInbox = strcasecmp($prefix, 'INBOX') === 0
            && ($rest === '' || ($delimiter !== null && $delimiter !== '' && str_starts_with($rest, $delimiter)));

        return $isInbox ? 'INBOX' . $rest : $name;
    }
}
