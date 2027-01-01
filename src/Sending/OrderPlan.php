<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Sending;

use Closure;
use Generator;
use Mozex\Campaigns\Addresses\Risk;
use Mozex\Campaigns\Enums\AddressVerdict;
use Mozex\Campaigns\Enums\EngagementTier;
use Mozex\Campaigns\Enums\MailboxProvider;
use SplPriorityQueue;

/**
 * The verified send order (Enums\SendOrder::Verified), worked out from how
 * many people each stream holds, so the freeze and the forecast put the same
 * people in the same places: the freeze reads everyone once to count them,
 * then places each person it writes by their stream and their place in it,
 * and the forecast plays the chances it kept in the same order.
 *
 * A stream is the people who go out alike. Inside one they go spread by id
 * (places()), never in id order: people added together, an import's above
 * all, hold ids in a row, and a bad batch of them would bounce in one stretch
 * that nobody foresaw, since the forecast takes a stream's people to be
 * alike. The safe are those mail has reached lately (proven), then those a real person is known
 * to be behind (likely); inside each, the engagement tiers in order, and
 * inside a tier the mailbox providers whose servers take the mail spread in
 * proportion to their numbers, so no provider is used up early and none
 * bunches at the end. The rest (unknown, risky, unchecked, and the
 * undeliverable while they are kept) take their turns by provider in
 * proportion too, and inside each provider their chance levels and tiers
 * are spread in proportion as well, a person nobody can give a chance to (a
 * domain said once to take no mail) a level of their own, so where the safe
 * are too few to thin them out, no stretch holds one level bunched.
 * Spread in proportion means the rth of a stream of c at (2r + 1) / 2c,
 * each taken where it falls, the first in order on a tie.
 *
 * The first day's emails go to the safe alone, so a domain warms up on good
 * mail. After it, the safe left are spread evenly by their number and the
 * rest evenly by their expected bounces over every later email: each falls
 * at the middle of its own share of its spread, and the two are merged by
 * where they fall. An even spread gives the lowest worst stretch of emails
 * whatever the stop-loss's limits; a spread held to a budget would leave
 * whoever doesn't fit together at the end.
 *
 * Holding back takes the rest lowest chance first while their chances added
 * up stay within the expected bounces allowed; everyone after waits for a
 * later campaign, as does everyone nobody can give a chance to.
 */
class OrderPlan
{
    /**
     * A chance of 1, in the hundredths of a percent Risk counts in.
     */
    public const CERTAIN = 10_000;

    /**
     * The place of a chance nobody can give, after every chance.
     */
    protected const NO_CHANCE = self::CERTAIN + 1;

    /**
     * The step between two neighbours' places in a stream, as a share of
     * it: the golden ratio's, which keeps any run of steps spread evenly.
     */
    protected const STEP = 0.6180339887498949;

    /**
     * How far from that share the whole numbers tried for a step reach.
     */
    protected const STEP_REACH = 16;

    /**
     * The stream a person goes out in.
     *
     * @param  MailboxProvider  $turn  the provider whose servers take their mail
     */
    public static function stream(EngagementTier $tier, Risk $risk, MailboxProvider $turn): string
    {
        $tierAt = static::tierIndex($tier);

        return match ($risk->verdict) {
            AddressVerdict::Proven => "s0{$tierAt}{$turn->index()}",
            AddressVerdict::Likely => "s1{$tierAt}{$turn->index()}",
            default => sprintf('r%d%05d%d', $turn->index(), $risk->chance ?? static::NO_CHANCE, $tierAt),
        };
    }

    /**
     * Calls the callback with each email's stream, in the order they go,
     * and returns how many of each stream go; the rest of a stream wait.
     *
     * @param  array<string, int>  $counts  people by stream, as stream() names them
     * @param  int  $firstDay  the emails the first day sends, which go to the safe alone
     * @param  ?int  $holdBack  the chances, added up, the rest may carry; null for everyone
     * @param  Closure(string): void  $emit
     * @return array<string, int> by stream
     */
    public static function plan(array $counts, int $firstDay, ?int $holdBack, Closure $emit): array
    {
        $counts = array_filter($counts, fn (int $count): bool => $count > 0);
        ksort($counts, SORT_STRING);
        $safe = array_filter($counts, fn (string $stream): bool => $stream[0] === 's', ARRAY_FILTER_USE_KEY);
        $kept = [...$safe, ...static::held(array_diff_key($counts, $safe), $holdBack)];
        $rest = array_filter(array_diff_key($kept, $safe));

        $safeTotal = array_sum($safe);
        $first = min(max(0, $firstDay), $safeTotal);
        $safeOrder = static::safe($safe);

        for ($i = 0; $i < $first; $i++) {
            $emit((string) $safeOrder->current());
            $safeOrder->next();
        }

        static::merge($safeOrder, $safeTotal - $first, static::rest($rest), $rest, $emit);

        return $kept;
    }

    /**
     * The place each person of a stream takes in it, from their rank by id:
     * one each, and any run of ids spread evenly over the whole stream. The
     * freeze and the forecast both go by it, so they agree on who goes
     * where. Only ranks below the count have a place.
     *
     * @return Closure(int): int
     */
    public static function places(int $count): Closure
    {
        $step = static::step($count);

        return static fn (int $rank): int => $rank * $step % $count;
    }

    /**
     * A stream's people, listed by id, in the order they go.
     *
     * @template TPerson
     *
     * @param  list<TPerson>  $people
     * @return list<TPerson>
     */
    public static function placed(array $people): array
    {
        $place = static::places(count($people));
        $placed = $people;

        foreach ($people as $rank => $person) {
            $placed[$place($rank)] = $person;
        }

        return array_values($placed);
    }

    /**
     * The step for a stream of this many: a whole number near STEP of it
     * that shares no factor with it, so every place is taken once, and of
     * those the one whose largest quotient in Euclid's algorithm is the
     * smallest. A large quotient means that the step is almost a simple
     * fraction of the stream, where a run of ids would still land in
     * blocks, as the nearest number alone does for some counts.
     */
    protected static function step(int $count): int
    {
        $middle = (int) round($count * static::STEP);
        $best = 1;
        $least = PHP_INT_MAX;

        for ($away = 0; $away <= static::STEP_REACH; $away++) {
            foreach ([$middle + $away, $middle - $away] as $step) {
                $largest = $step > 0 && $step < $count ? static::largestQuotient($count, $step) : null;

                if ($largest !== null && $largest < $least) {
                    [$best, $least] = [$step, $largest];
                }
            }
        }

        return $best;
    }

    /**
     * The largest quotient Euclid's algorithm meets on two numbers, or null
     * when they share a factor. The last counts one less, since a fraction's
     * last quotient can always be written as one less and a 1.
     */
    protected static function largestQuotient(int $count, int $step): ?int
    {
        $largest = 0;

        while ($step > 0) {
            $left = $count % $step;
            $largest = max($largest, intdiv($count, $step) - ($left === 0 ? 1 : 0));
            [$count, $step] = [$step, $left];
        }

        return $count === 1 ? $largest : null;
    }

    /**
     * How many of each stream of the rest go, lowest chance first while
     * their chances added up stay within what may be held.
     *
     * @param  array<string, int>  $rest
     * @return array<string, int>
     */
    protected static function held(array $rest, ?int $holdBack): array
    {
        if ($holdBack === null) {
            return $rest;
        }

        // Lowest chance first; a tie by tier, then by provider.
        $order = array_keys($rest);
        usort($order, fn (string $a, string $b): int => [substr($a, 2, 5), $a[7], $a[1]] <=> [substr($b, 2, 5), $b[7], $b[1]]);
        $left = $holdBack;
        $kept = [];

        foreach ($order as $stream) {
            $chance = static::chance($stream);

            if ($chance === null) {
                $kept[$stream] = 0;

                continue;
            }

            $taken = $chance === 0 ? $rest[$stream] : min($rest[$stream], intdiv($left, $chance));
            $kept[$stream] = $taken;
            $left -= $taken * $chance;
        }

        return $kept;
    }

    /**
     * The safe streams' order: proven, then likely, the tiers in order
     * within each, the providers spread within each tier.
     *
     * @param  array<string, int>  $safe  sorted by stream
     * @return Generator<int, string>
     */
    protected static function safe(array $safe): Generator
    {
        $groups = [];

        foreach ($safe as $stream => $count) {
            $groups[substr($stream, 0, 3)][$stream] = $count;
        }

        foreach ($groups as $streams) {
            yield from static::spread($streams);
        }
    }

    /**
     * The rest's order: the providers spread, and each provider's streams
     * spread too, the lower chance first on a tie, then the tier.
     *
     * @param  array<string, int>  $rest  sorted by stream, without the empty
     * @return Generator<int, string>
     */
    protected static function rest(array $rest): Generator
    {
        $turns = [];

        foreach ($rest as $stream => $count) {
            $turns[$stream[1]][$stream] = $count;
        }

        $within = array_map(fn (array $streams): Generator => static::spread($streams), $turns);

        foreach (static::spread(array_map(array_sum(...), $turns)) as $turn) {
            yield (string) $within[$turn]->current();

            $within[$turn]->next();
        }
    }

    /**
     * Each key as often as its count says, spread in proportion: the rth of
     * a key with c at (2r + 1) / 2c, taken where it falls, the first key in
     * order on a tie. A division gives equal fractions the same float, and
     * two fractions of any counts a freeze can hold differ by far more than
     * a float blurs, so the order is exact.
     *
     * @template TKey of array-key
     *
     * @param  array<TKey, int>  $counts
     * @return Generator<int, TKey>
     */
    protected static function spread(array $counts): Generator
    {
        $keys = array_keys($counts);
        $queue = new SplPriorityQueue;
        $queue->setExtractFlags(SplPriorityQueue::EXTR_DATA);

        foreach ($keys as $at => $key) {
            if ($counts[$key] > 0) {
                $queue->insert([$at, 0], [-1 / (2 * $counts[$key]), -$at]);
            }
        }

        while (! $queue->isEmpty()) {
            /** @var array{0: int, 1: int} $next */
            $next = $queue->extract();
            [$at, $rank] = $next;
            $count = $counts[$keys[$at]];

            yield $keys[$at];

            if (++$rank < $count) {
                $queue->insert([$at, $rank], [-(2 * $rank + 1) / (2 * $count), -$at]);
            }
        }
    }

    /**
     * The safe left and the rest, each spread evenly, merged by where each
     * email falls in its own spread: the ith of the safe at (2i + 1) / 2a,
     * an email of the rest at the middle of its weight among theirs, the
     * safe first on a tie. Compared as whole numbers, whose products stay
     * far inside 64 bits for any audience a freeze can hold.
     *
     * @param  Generator<int, string>  $safe
     * @param  Generator<int, string>  $rest
     * @param  array<string, int>  $kept  the rest's people by stream
     * @param  Closure(string): void  $emit
     */
    protected static function merge(Generator $safe, int $safeLeft, Generator $rest, array $kept, Closure $emit): void
    {
        $weights = [];
        $total = 0;

        foreach ($kept as $stream => $count) {
            $weights[$stream] = max(1, static::chance($stream) ?? static::CERTAIN);
            $total += $count * $weights[$stream];
        }

        $restLeft = array_sum($kept);
        $placed = 0;
        $i = 0;

        while ($safeLeft > 0 || $restLeft > 0) {
            $weight = $restLeft > 0 ? $weights[(string) $rest->current()] : 0;

            if ($restLeft === 0 || ($safeLeft > 0 && (2 * $i + 1) * $total <= (2 * $placed + $weight) * ($i + $safeLeft))) {
                $emit((string) $safe->current());
                $safe->next();
                $safeLeft--;
                $i++;

                continue;
            }

            $emit((string) $rest->current());
            $rest->next();
            $placed += $weight;
            $restLeft--;
        }
    }

    /**
     * The chance a stream of the rest carries, or null for none.
     */
    public static function chance(string $stream): ?int
    {
        if ($stream[0] !== 'r') {
            return null;
        }

        $chance = (int) substr($stream, 2, 5);

        return $chance === static::NO_CHANCE ? null : $chance;
    }

    protected static function tierIndex(EngagementTier $tier): int
    {
        return (int) array_search($tier, EngagementTier::cases(), true);
    }
}
