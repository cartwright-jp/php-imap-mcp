<?php

declare(strict_types=1);

namespace Cartwright\ImapMcp\Tools;

use Cartwright\ImapMcp\Auth\Account;
use Cartwright\ImapMcp\Mail\Mailbox;
use Cartwright\ImapMcp\Mail\MailException;

/**
 * Recognises special-use folders for the write tools (SPEC.md 6, move_email).
 */
final class SpecialFolders
{
    public function __construct(
        private readonly Mailbox $mailbox,
        private readonly Account $account,
    ) {
    }

    /**
     * Whether $folder is a trash folder: the one set in config.php (auth.oauth.folders.trash), or one the server
     * marks \Trash, or, on servers without SPECIAL-USE such as Courier-IMAP, one with a usual trash name
     * (ImapMailbox's fallback). The setting adds to the detected folders rather than replacing them, so a wrong
     * setting cannot open the real trash to move_email.
     *
     * @throws MailException
     */
    public function isTrash(string $folder): bool
    {
        if ($this->account->trashFolder !== null && $folder === $this->account->trashFolder) {
            return true;
        }
        foreach ($this->mailbox->listFolders() as $info) {
            if ($info->name === $folder && $info->specialUse === 'trash') {
                return true;
            }
        }

        return false;
    }
}
