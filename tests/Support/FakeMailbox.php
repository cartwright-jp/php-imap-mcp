<?php

declare(strict_types=1);

namespace Cartwright\ImapMcp\Tests\Support;

use Cartwright\ImapMcp\Mail\Deadline;
use Cartwright\ImapMcp\Mail\FolderInfo;
use Cartwright\ImapMcp\Mail\FolderUsage;
use Cartwright\ImapMcp\Mail\Mailbox;
use Cartwright\ImapMcp\Mail\MailException;
use Cartwright\ImapMcp\Mail\MessageDetail;
use Cartwright\ImapMcp\Mail\MessageSummary;
use Cartwright\ImapMcp\Mail\Quota;
use Cartwright\ImapMcp\Mail\SearchCriteria;
use Cartwright\ImapMcp\Mail\SearchResult;
use Cartwright\ImapMcp\Mail\UidSet;
use Closure;

/**
 * In-memory Mailbox for tool tests (Mail/ is swappable for a mock, SPEC.md 4).
 */
final class FakeMailbox implements Mailbox
{
    /** @var list<FolderInfo> */
    public array $folders = [];
    /** @var array<string, int> folder => UIDVALIDITY */
    public array $uidValidity = ['INBOX' => 100];
    /** @var array<string, array<int, MessageSummary>> */
    public array $summaries = [];
    /** @var array<string, array<int, MessageDetail>> */
    public array $details = [];
    public ?SearchCriteria $lastCriteria = null;
    /** @var list<int> */
    public array $lastSummaryUids = [];
    /** How many summaries to return at most, to simulate the deadline. */
    public ?int $summaryLimit = null;
    public ?MailException $failWith = null;
    public bool $closed = false;
    /** @var list<array{folder: string, uid: int, maxChars: int, markSeen: bool, uidValidity: ?int}> */
    public array $messageCalls = [];

    public function checkLogin(): void
    {
        $this->fail();
    }

    /** @var list<bool> whether each listFolders() call asked for the counts (one STATUS per folder on a server) */
    public array $listCalls = [];

    public function listFolders(bool $counts = true): array
    {
        $this->fail();
        $this->listCalls[] = $counts;

        return $counts ? $this->folders : array_map(
            static fn (FolderInfo $f): FolderInfo
                => new FolderInfo($f->name, $f->delimiter, $f->specialUse, $f->selectable),
            $this->folders,
        );
    }

    public function search(string $folder, SearchCriteria $criteria): SearchResult
    {
        $this->fail();
        $this->lastCriteria = $criteria;
        $summaries = $this->summaries[$folder] ?? [];
        if ($criteria->largerThan !== null) {
            $larger = $criteria->largerThan;
            $summaries = array_filter($summaries, static fn (MessageSummary $m): bool => $m->size > $larger);
        }
        $uids = array_keys($summaries);
        sort($uids);

        return new SearchResult($this->folderValidity($folder), $uids);
    }

    public function summaries(string $folder, array $uids, int $snippetChars, Deadline $deadline): array
    {
        $this->fail();
        $this->lastSummaryUids = $uids;
        $out = [];
        foreach ($uids as $uid) {
            if ($this->summaryLimit !== null && count($out) >= $this->summaryLimit) {
                break;
            }
            if (isset($this->summaries[$folder][$uid])) {
                $out[] = $this->summaries[$folder][$uid];
            }
        }

        return $out;
    }

    public function message(string $folder, int $uid, int $maxChars, bool $markSeen, ?int $uidValidity): ?MessageDetail
    {
        $this->fail();
        $this->messageCalls[] = compact('folder', 'uid', 'maxChars', 'markSeen', 'uidValidity');
        if ($uidValidity !== null && $uidValidity !== $this->folderValidity($folder)) {
            throw MailException::uidValidityChanged($folder);
        }

        return $this->details[$folder][$uid] ?? null;
    }

    /** @var list<array{folder: string, message: string, messageId: string}> */
    public array $appended = [];
    /** UID returned by appendDraft; null simulates a server that does not report it. */
    public ?int $nextUid = 42;

    public function appendDraft(string $folder, string $message, string $messageId): ?int
    {
        $this->fail();
        $this->folderValidity($folder);
        $this->appended[] = compact('folder', 'message', 'messageId');

        return $this->nextUid;
    }

    /** @var array<string, FolderUsage|MailException> folder => usage or the error to throw; missing = not found */
    public array $usage = [];
    public ?Quota $quota = null;
    /** @var list<string> */
    public array $usageCalls = [];
    /** @var (Closure(string): void)|null runs on each usage() call, e.g. to move a test clock forward */
    public ?Closure $onUsage = null;

    public function usage(string $folder, Deadline $deadline): FolderUsage
    {
        $this->fail();
        $this->usageCalls[] = $folder;
        if ($this->onUsage !== null) {
            ($this->onUsage)($folder);
        }
        $usage = $this->usage[$folder] ?? throw MailException::folderNotFound($folder);
        if ($usage instanceof MailException) {
            throw $usage;
        }

        return $usage;
    }

    public function quota(): ?Quota
    {
        $this->fail();

        return $this->quota;
    }

    /** @var list<array{folder: string, uidValidity: int, uids: list<int>, toFolder: string}> */
    public array $moves = [];

    public function move(string $folder, int $uidValidity, UidSet $uids, string $toFolder): int
    {
        $this->fail();
        if ($uidValidity !== $this->folderValidity($folder)) {
            throw MailException::uidValidityChanged($folder);
        }
        $this->folderValidity($toFolder);
        $this->moves[] = [
            'folder' => $folder,
            'uidValidity' => $uidValidity,
            'uids' => $uids->uids,
            'toFolder' => $toFolder,
        ];
        $moved = 0;
        foreach ($uids->uids as $uid) {
            if (isset($this->summaries[$folder][$uid])) {
                $this->summaries[$toFolder][$uid] = $this->summaries[$folder][$uid];
                unset($this->summaries[$folder][$uid]);
                $moved++;
            }
        }

        return $moved;
    }

    public function close(): void
    {
        $this->closed = true;
    }

    private function folderValidity(string $folder): int
    {
        if (!isset($this->uidValidity[$folder])) {
            throw MailException::folderNotFound($folder);
        }

        return $this->uidValidity[$folder];
    }

    private function fail(): void
    {
        if ($this->failWith !== null) {
            throw $this->failWith;
        }
    }
}
