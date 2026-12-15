<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Addresses;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Mozex\Campaigns\Models\Subscriber;
use Mozex\Campaigns\Support\DatabaseErrors;
use Mozex\Campaigns\Support\Stubs;
use Mozex\Campaigns\Support\Subqueries;

/**
 * The one mailbox several rows reach: Gmail ignores the dots in a name and
 * anything after a "+", so j.doe+news@gmail.com and jdoe@gmail.com are one
 * person (Address::inbox(), kept beside each address). Two rules follow,
 * here in PHP and SQL side by side.
 *
 * An inbox with a row opted out or blocked is stopped: no row of it is
 * mailed, since an email to another spelling would read as ignoring the
 * person's unsubscribe. A campaign mails the others once, through the first
 * row by id among those it would reach, which every pass meets first.
 *
 * Rows are taken as they stand. One from before the 1.1 migration holds no
 * inbox until a check reads it, so nothing is known to share with it.
 */
class GmailInboxes
{
    /**
     * Inboxes asked for at a time.
     */
    protected const CHUNK = 500;

    /**
     * What a database error names. The queries about a few people are asked
     * by pages, jobs and an app's own code, and bind those people's
     * addresses, so they never throw them on.
     */
    protected const READING = 'reading who shares a Gmail inbox';

    /**
     * Whether the rows hold inboxes: an app that hasn't run the 1.1
     * migration has none, and mails everyone as it did.
     */
    public static function known(): bool
    {
        return Stubs::ran('1.1', (new Subscriber)->getConnection());
    }

    /**
     * Keeps the subscribers whose inbox no row stops, their own row's
     * opt-out or block counting too.
     *
     * @template TBuilder of Builder<Subscriber>
     *
     * @param  TBuilder  $query
     * @return TBuilder
     */
    public static function whereNotStopped(Builder $query): Builder
    {
        // The rows sharing it go by a name of their own, since the query
        // around reads the same table. A row with no inbox equals none, so
        // it is never stopped.
        return static::known()
            ? Subqueries::none($query, $query->getQuery()->newQuery()
                ->from('campaign_subscribers', 'sharing')
                ->whereColumn('sharing.inbox', $query->qualifyColumn('inbox'))
                ->where(fn (QueryBuilder $sharing): QueryBuilder => $sharing
                    ->whereNotNull('sharing.opted_out_at')
                    ->orWhereNotNull('sharing.blocked_at')))
            : $query;
    }

    /**
     * Which of these subscribers another row of their inbox stops, opted
     * out or blocked, by id; their own row's opt-out or block is told by
     * itself. One query for as many as a page holds.
     *
     * @param  iterable<Subscriber>  $subscribers
     * @return array<int, true>
     */
    public static function stoppedByAnother(iterable $subscribers): array
    {
        if (! static::known()) {
            return [];
        }

        $inboxes = $stopped = [];

        foreach ($subscribers as $subscriber) {
            if ($subscriber->inbox !== null) {
                $inboxes[$subscriber->inbox][] = $subscriber->id;
            }
        }

        foreach (array_chunk(array_keys($inboxes), static::CHUNK) as $chunk) {
            foreach (DatabaseErrors::scrubbed(static::READING, fn () => static::suppressed($chunk)->get(['id', 'inbox'])) as $row) {
                foreach ($inboxes[$row->inbox] ?? [] as $id) {
                    if ($id !== (int) $row->id) {
                        $stopped[$id] = true;
                    }
                }
            }
        }

        return $stopped;
    }

    /**
     * What stops mail to the person, whichever row of their inbox holds it:
     * a block, an opt-out, or both.
     *
     * @return array{blocked: bool, opted_out: bool}
     */
    public static function suppression(Subscriber $subscriber): array
    {
        $blocked = $subscriber->blocked_at !== null;
        $optedOut = $subscriber->opted_out_at !== null;

        if (static::known() && $subscriber->inbox !== null) {
            foreach (DatabaseErrors::scrubbed(static::READING, fn () => static::suppressed([$subscriber->inbox])->get(['opted_out_at', 'blocked_at'])) as $row) {
                $blocked = $blocked || $row->blocked_at !== null;
                $optedOut = $optedOut || $row->opted_out_at !== null;
            }
        }

        return ['blocked' => $blocked, 'opted_out' => $optedOut];
    }

    /**
     * Says of each row of a pass in id order, given its inbox, whether a
     * campaign mails it: the first of its inbox there, and never one of a
     * stopped inbox. Only an inbox more than one row holds is remembered,
     * so a pass over a large list keeps few.
     *
     * @return Closure(?string): bool
     */
    public static function firstOf(): Closure
    {
        $shared = static::known() ? static::shared() : [];
        $met = [];

        foreach (array_chunk(array_keys($shared), static::CHUNK) as $chunk) {
            foreach (static::suppressed($chunk)->distinct()->pluck('inbox') as $inbox) {
                $met[(string) $inbox] = true;
            }
        }

        return function (?string $inbox) use ($shared, &$met): bool {
            if ($inbox === null || ! isset($shared[$inbox])) {
                return true;
            }

            if (isset($met[$inbox])) {
                return false;
            }

            return $met[$inbox] = true;
        };
    }

    /**
     * The inboxes more than one row holds, as keys, read from the index.
     *
     * @return array<string, true>
     */
    protected static function shared(): array
    {
        $shared = [];

        foreach (Subscriber::query()->toBase()->whereNotNull('inbox')->groupBy('inbox')->havingRaw('count(*) > 1')->select('inbox')->cursor() as $row) {
            $shared[(string) $row->inbox] = true;
        }

        return $shared;
    }

    /**
     * The rows of these inboxes that are opted out or blocked.
     *
     * @param  list<string>  $inboxes
     */
    protected static function suppressed(array $inboxes): QueryBuilder
    {
        return Subscriber::query()->toBase()
            ->whereIn('inbox', $inboxes)
            ->where(fn (QueryBuilder $query): QueryBuilder => $query->whereNotNull('opted_out_at')->orWhereNotNull('blocked_at'));
    }
}
