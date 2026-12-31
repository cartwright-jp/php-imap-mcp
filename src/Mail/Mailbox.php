<?php

declare(strict_types=1);

namespace Cartwright\ImapMcp\Mail;

/**
 * One mail account for the length of one request (SPEC.md 4: connect, work, disconnect).
 *
 * Folder names are UTF-8 here; implementations convert to the server's encoding. Implementations must not
 * download attachment contents.
 *
 * @throws MailException from every method
 */
interface Mailbox
{
    /**
     * Connects and logs in, to confirm the credentials (OAuth login and refresh).
     */
    public function checkLogin(): void;

    /**
     * @param bool $counts false leaves out the message counts, which take one STATUS per folder: use it when only
     *                     the names and the special use matter
     *
     * @return list<FolderInfo>
     */
    public function listFolders(bool $counts = true): array;

    /**
     * Matching UIDs in ascending order, with the folder's UIDVALIDITY.
     */
    public function search(string $folder, SearchCriteria $criteria): SearchResult;

    /**
     * Headers, flags and a body snippet for each UID, in the given order. Stops early (returning fewer)
     * when the deadline is near; returns at least one when any exists.
     *
     * @param list<int> $uids
     *
     * @return list<MessageSummary>
     */
    public function summaries(string $folder, array $uids, int $snippetChars, Deadline $deadline): array;

    /**
     * The message, with the readable body cut at $maxChars, or null when the UID does not exist.
     *
     * @param int|null $uidValidity when given and the folder's current value differs, throws UidValidityChanged
     */
    public function message(string $folder, int $uid, int $maxChars, bool $markSeen, ?int $uidValidity): ?MessageDetail;

    /**
     * Saves a message to the folder with the \Draft and \Seen flags (IMAP APPEND). Never sends anything.
     *
     * @param string $messageId used to find the UID when the server does not report it (no UIDPLUS)
     *
     * @return int|null the new UID, or null when the server does not tell
     */
    public function appendDraft(string $folder, string $message, string $messageId): ?int;

    /**
     * Message count and total size of one folder (SPEC.md 6, mailbox_usage). Leaves the size out (null) rather
     * than run past the deadline.
     */
    public function usage(string $folder, Deadline $deadline): FolderUsage;

    /**
     * The account's storage quota, or null when the server does not report one (no QUOTA extension, no limit).
     */
    public function quota(): ?Quota;

    /**
     * Moves exactly these messages to another folder (IMAP MOVE, or COPY and a UID EXPUNGE of only these UIDs).
     * Refuses rather than expunge other messages that happen to be marked \Deleted.
     *
     * @return int how many of the UIDs existed and were moved
     *
     * @throws MailException also when $uidValidity is no longer the folder's (UIDs from an old search)
     */
    public function move(string $folder, int $uidValidity, UidSet $uids, string $toFolder): int;

    /**
     * Disconnects. Safe to call more than once and when never connected.
     */
    public function close(): void;
}
