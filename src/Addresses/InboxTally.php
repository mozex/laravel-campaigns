<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Addresses;

/**
 * Counts, for each list a run of the address check can tell whole, the
 * people campaigns leave out for their Gmail inbox (GmailInboxes) once the
 * run has read their addresses: those another spelling stops, opted out or
 * blocked, and the repeats of an inbox mailed once.
 *
 * Each inbox is kept as one number, its hash, so hundreds of thousands stay
 * small in memory and none is readable there.
 */
class InboxTally
{
    /**
     * How many rows of each inbox a campaign to the list would reach, by
     * list, by inbox.
     *
     * @var array<int, array<int, int>>
     */
    protected array $people = [];

    /** @var array<int, true> */
    protected array $stopped = [];

    /**
     * @param  array<int, string>  $lists  their keys by id
     */
    public function __construct(protected array $lists) {}

    /**
     * Whether there is any list to count for.
     */
    public function counts(): bool
    {
        return $this->lists !== [];
    }

    /**
     * A row of the inbox is opted out or blocked.
     */
    public function stop(string $inbox): void
    {
        $this->stopped[static::key($inbox)] = true;
    }

    /**
     * A row of the inbox that campaigns would mail but for its inbox.
     *
     * @param  list<int>  $listIds  the lists counted that the person is on
     */
    public function add(string $inbox, array $listIds): void
    {
        $key = static::key($inbox);

        foreach ($listIds as $list) {
            $this->people[$list][$key] = ($this->people[$list][$key] ?? 0) + 1;
        }
    }

    public function settle(CheckResult $result): void
    {
        foreach ($this->people as $list => $inboxes) {
            $stopped = $repeated = 0;

            foreach ($inboxes as $key => $people) {
                if (isset($this->stopped[$key])) {
                    $stopped += $people;
                } else {
                    $repeated += $people - 1;
                }
            }

            $result->lists[$this->lists[$list]]['inbox_stopped'] = $stopped;
            $result->lists[$this->lists[$list]]['inbox_repeated'] = $repeated;
        }
    }

    protected static function key(string $inbox): int
    {
        return unpack('q', hash('xxh3', $inbox, true))[1] ?? 0;
    }
}
