<?php

declare(strict_types=1);

namespace Cartwright\ImapMcp\Mail;

use InvalidArgumentException;

/**
 * An explicit list of message UIDs, written as an IMAP sequence set (1:3,7). Never "*": the write tools act
 * only on the UIDs they are given.
 */
final class UidSet
{
    public const MAX_UID = 4_294_967_295;

    /** @var list<int> ascending, unique */
    public readonly array $uids;

    /**
     * @param list<int> $uids
     */
    public function __construct(array $uids)
    {
        if ($uids === []) {
            throw new InvalidArgumentException('A UID set must not be empty');
        }
        foreach ($uids as $uid) {
            if ($uid < 1 || $uid > self::MAX_UID) {
                throw new InvalidArgumentException('A UID must be from 1 to 4294967295');
            }
        }
        $uids = array_values(array_unique($uids));
        sort($uids);
        $this->uids = $uids;
    }

    public function count(): int
    {
        return count($this->uids);
    }

    /**
     * The IMAP sequence set, with consecutive UIDs joined into ranges.
     */
    public function toImap(): string
    {
        $parts = [];
        $start = $prev = $this->uids[0];
        foreach (array_slice($this->uids, 1) as $uid) {
            if ($uid === $prev + 1) {
                $prev = $uid;
                continue;
            }
            $parts[] = $start === $prev ? (string) $start : $start . ':' . $prev;
            $start = $prev = $uid;
        }
        $parts[] = $start === $prev ? (string) $start : $start . ':' . $prev;

        return implode(',', $parts);
    }
}
