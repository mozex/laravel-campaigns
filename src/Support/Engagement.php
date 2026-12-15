<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Support;

use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Mozex\Campaigns\Enums\EngagementTier;
use Mozex\Campaigns\Enums\MessageStatus;
use Mozex\Campaigns\Enums\SunsetReason;
use Mozex\Campaigns\Models\Campaign;
use Mozex\Campaigns\Models\CampaignMessage;
use Mozex\Campaigns\Models\Subscriber;

/**
 * The engagement tiers and the sunset, defined once for a subscriber in
 * hand and once for a query, side by side so the two can't drift.
 *
 * Nothing is stored: a tier or a sunset follows from the timestamps and the
 * campaign emails on record, so a human open, a click or app activity
 * (Campaigns::recordActivity()) moves someone up a tier, ends a sunset and
 * starts the count of ignored emails again the moment it is recorded. A
 * stored count would need a reset wherever an engagement date is written.
 *
 * The queries never combine the timestamps with GREATEST() or a NOT: MySQL's
 * GREATEST is NULL when any argument is, PostgreSQL's ignores NULLs, and NOT
 * over a NULL comparison drops the row. Each column is compared on its own.
 */
class Engagement
{
    /**
     * The columns that show the person read the app's email or used the app.
     * Apple Mail's automatic opens never reach last_opened_at.
     */
    public const SIGNALS = ['last_opened_at', 'last_clicked_at', 'last_active_at'];

    /**
     * How many days a person has to read an email before it counts as
     * ignored.
     */
    public const IGNORED_AFTER_DAYS = 7;

    public static function lastEngagedAt(Subscriber $subscriber): ?CarbonInterface
    {
        $dates = array_filter(array_map(fn (string $column): ?CarbonInterface => $subscriber->getAttribute($column), static::SIGNALS));

        return $dates === [] ? null : max($dates);
    }

    public static function tier(Subscriber $subscriber): EngagementTier
    {
        return static::tiers()($subscriber);
    }

    /**
     * The tier of each subscriber a long pass reads (a freeze), with the
     * cutoffs worked out once: working them out per subscriber cost more
     * than everything else in the tier.
     *
     * @return Closure(Subscriber): EngagementTier
     */
    public static function tiers(): Closure
    {
        $engaged = static::engagedCutoff();
        $active = static::activeCutoff();

        return fn (Subscriber $subscriber): EngagementTier => static::tierSince(static::lastEngagedAt($subscriber), $engaged, $active);
    }

    /**
     * tiers() for plain rows holding SIGNALS as the database wrote them,
     * which hydrating each would cost far more than the tier. A stored time
     * has no zone and is in the app's, as the cutoffs written alike are, so
     * the text compares as the times do.
     *
     * @return Closure(object): EngagementTier
     */
    public static function rowTiers(): Closure
    {
        $engaged = static::engagedCutoff()->format('Y-m-d H:i:s');
        $active = static::activeCutoff()->format('Y-m-d H:i:s');

        return function (object $row) use ($engaged, $active): EngagementTier {
            $dates = array_filter(array_map(fn (string $column): ?string => $row->{$column}, static::SIGNALS));

            return static::tierSince($dates === [] ? null : max($dates), $engaged, $active);
        };
    }

    /**
     * @template TTime of CarbonInterface|string
     *
     * @param  ?TTime  $last
     * @param  TTime  $engaged
     * @param  TTime  $active
     */
    protected static function tierSince(CarbonInterface|string|null $last, CarbonInterface|string $engaged, CarbonInterface|string $active): EngagementTier
    {
        return match (true) {
            $last !== null && $last >= $engaged => EngagementTier::Engaged,
            $last !== null && $last >= $active => EngagementTier::Active,
            default => EngagementTier::Silent,
        };
    }

    /**
     * Whether the address has been silent too long to be mailed: for the
     * sunset period, or through too many ignored emails, whichever came
     * first.
     *
     * Every date behind it is held against today's midnight in the app's
     * timezone, so who is sunset moves once a day by itself: to the second,
     * people would cross a limit one by one between the count a person
     * approves and the start, which is refused when the two differ.
     */
    public static function isSunset(Subscriber $subscriber): bool
    {
        return static::sunsetReason($subscriber) !== null;
    }

    /**
     * Why the address is sunset, or null while it isn't: time, as
     * isSunsetByTime() says, then a silent person's ignored emails reaching
     * campaigns.engagement.sunset_emails. Engaged and active people are
     * never counted out.
     *
     * @param  ?int  $ignored  the person's ignoredEmails(), when already read; else read here when it decides
     */
    public static function sunsetReason(Subscriber $subscriber, ?int $ignored = null): ?SunsetReason
    {
        if (static::isSunsetByTime($subscriber)) {
            return SunsetReason::Time;
        }

        $limit = static::sunsetEmails();
        $last = static::lastEngagedAt($subscriber);

        if ($limit === null || ($last !== null && $last->gte(static::silentCutoff()))) {
            return null;
        }

        $ignored ??= static::ignoredEmails([$subscriber])[$subscriber->id] ?? 0;

        return $ignored >= $limit ? SunsetReason::IgnoredEmails : null;
    }

    /**
     * How many campaign emails each subscriber has ignored since their last
     * engagement (since the first, for someone who never engaged), by id,
     * whether or not the setting counts them out. Read with the constraint
     * the queries use, so the two can't disagree.
     *
     * @param  iterable<Subscriber>  $subscribers
     * @return array<int, int>
     */
    public static function ignoredEmails(iterable $subscribers): array
    {
        $ids = Arr::map(is_array($subscribers) ? $subscribers : iterator_to_array($subscribers, false), fn (Subscriber $subscriber): int => $subscriber->id);

        if ($ids === []) {
            return [];
        }

        return Subscriber::query()
            ->whereKey($ids)
            ->select('id')
            ->withCount(['messages as ignored_emails' => static::whereIgnored(...)])
            ->toBase()
            ->pluck('ignored_emails', 'id')
            ->map(fn (mixed $count): int => (int) $count)
            ->all();
    }

    /**
     * Whether the address has stayed silent for the sunset period since the
     * later of its last engagement and its first campaign email. An address
     * with no first email on record (this app's own, or another service's an
     * import gave) is never sunset this way, so a list brought in from
     * elsewhere without that date still gets the whole period.
     */
    protected static function isSunsetByTime(Subscriber $subscriber): bool
    {
        $cutoff = static::sunsetCutoff();

        if ($cutoff === null || $subscriber->first_mailed_at === null || $subscriber->first_mailed_at->gte($cutoff)) {
            return false;
        }

        $last = static::lastEngagedAt($subscriber);

        return $last === null || $last->lt($cutoff);
    }

    /**
     * @template TBuilder of Builder<Subscriber>
     *
     * @param  TBuilder  $query
     * @return TBuilder
     */
    public static function whereTier(Builder $query, EngagementTier $tier): Builder
    {
        return match ($tier) {
            EngagementTier::Engaged => static::whereEngagedSince($query, static::engagedCutoff()),
            EngagementTier::Active => static::whereSilentSince(static::whereEngagedSince($query, static::activeCutoff()), static::engagedCutoff()),
            EngagementTier::Silent => static::whereSilentSince($query, static::activeCutoff()),
        };
    }

    /**
     * Keeps the subscribers that are sunset, or, given false, the ones that
     * aren't.
     *
     * @template TBuilder of Builder<Subscriber>
     *
     * @param  TBuilder  $query
     * @return TBuilder
     */
    public static function whereSunset(Builder $query, bool $sunset = true): Builder
    {
        if ($sunset) {
            return $query->where(fn (Builder $query): Builder => static::whereSunsetByTime($query)
                ->orWhere(fn (Builder $query): Builder => static::whereSunsetByEmails($query)));
        }

        $limit = static::sunsetEmails();
        static::whereNotSunsetByTime($query);

        // Not silent, or too few ignored: each side is true or false, never
        // NULL, so nobody falls out of both answers.
        return $limit === null ? $query : $query->where(fn (Builder $query): Builder => static::whereEngagedSince($query, static::silentCutoff())
            ->orWhereHas('messages', static::whereIgnored(...), '<', $limit));
    }

    /**
     * Keeps the subscribers sunset for this reason: each in one reason's
     * only, as sunsetReason() says.
     *
     * @template TBuilder of Builder<Subscriber>
     *
     * @param  TBuilder  $query
     * @return TBuilder
     */
    public static function whereSunsetFor(Builder $query, SunsetReason $reason): Builder
    {
        return match ($reason) {
            SunsetReason::Time => static::whereSunsetByTime($query),
            SunsetReason::IgnoredEmails => static::whereSunsetByEmails(static::whereNotSunsetByTime($query)),
        };
    }

    /**
     * The sunset_emails setting (Settings: stored, else the config's), or
     * null when ignored emails stop nobody: unset, or anything but a whole
     * number above 0.
     */
    public static function sunsetEmails(): ?int
    {
        $emails = Settings::value('engagement.sunset_emails');

        return is_int($emails) && $emails > 0 ? $emails : null;
    }

    /**
     * The sunset_months setting, or null when time sunsets nobody.
     */
    public static function sunsetMonths(): ?int
    {
        $months = Settings::value('engagement.sunset_months');

        return $months === null ? null : (int) $months;
    }

    /**
     * The windows and limits as they stand, for an agent to read a tier or a
     * sunset by.
     *
     * @return array{engaged_days: int, active_days: int, sunset_months: ?int, sunset_emails: ?int}
     */
    public static function settings(): array
    {
        return [
            'engaged_days' => (int) config('campaigns.engagement.engaged_days', 90),
            'active_days' => (int) config('campaigns.engagement.active_days', 365),
            'sunset_months' => static::sunsetMonths(),
            'sunset_emails' => static::sunsetEmails(),
        ];
    }

    /**
     * What the overview says while ignored emails stop nobody, or null once
     * they do.
     */
    public static function note(): ?string
    {
        if (static::sunsetEmails() !== null) {
            return null;
        }

        // A stored null is a choice; only the config's can be unreadable.
        return (Settings::current()->source('engagement.sunset_emails') === 'stored' || config('campaigns.engagement.sunset_emails') === null
            ? 'Nobody is dropped for the emails they ignore (engagement.sunset_emails isn\'t set): with it, 3 say, a silent person who ignored that many campaign emails is no longer mailed, well before sunset_months. update_settings sets it.'
            : 'campaigns.engagement.sunset_emails isn\'t a whole number above 0, so nobody is dropped for the emails they ignore.').Docs::see(Docs::ENGAGEMENT);
    }

    /**
     * Keeps the campaign emails the subscriber of the query around it
     * ignored: each could have shown a sign of reading and showed none. It
     * arrived (delivered, or sent through a driver that heard of no delivery
     * as it was set up then), its pixel went out with it, nothing left its
     * reading unknown, the pixel loaded for someone the campaign reached (a
     * CDN's challenge would keep every open out), the person has had
     * IGNORED_AFTER_DAYS days, and nothing they did came after it.
     *
     * @param  Builder<CampaignMessage>  $messages
     */
    protected static function whereIgnored(Builder $messages): void
    {
        $column = fn (string $name): string => $messages->getQuery()->getGrammar()->wrap($name);
        $arrived = "coalesce({$column('campaign_messages.delivered_at')}, {$column('campaign_messages.sent_at')})";

        $messages
            ->where('campaign_messages.opens_tracked', true)
            ->whereNull('campaign_messages.reading_unknown_at')
            ->whereNull('campaign_messages.opened_at')
            ->whereNull('campaign_messages.clicked_at')
            // Read apart: as a subquery inside the count, PostgreSQL runs it
            // again for every person, twice the whole query's time.
            ->whereIntegerInRaw('campaign_messages.campaign_id', Campaign::query()->whereNotNull('pixel_seen_at')->pluck('id')->all())
            ->where(fn (Builder $query): Builder => $query
                ->where('campaign_messages.status', MessageStatus::Delivered)
                ->orWhere(fn (Builder $query): Builder => $query
                    ->where('campaign_messages.status', MessageStatus::Sent)
                    ->where('campaign_messages.reads_back', false)))
            ->whereRaw("{$arrived} < ?", [static::today()->subDays(static::IGNORED_AFTER_DAYS)]);

        foreach (static::SIGNALS as $signal) {
            $signal = $column("campaign_subscribers.{$signal}");
            $messages->whereRaw("({$signal} is null or {$arrived} > {$signal})");
        }
    }

    /**
     * @template TBuilder of Builder<Subscriber>
     *
     * @param  TBuilder  $query
     * @return TBuilder
     */
    protected static function whereSunsetByTime(Builder $query): Builder
    {
        $cutoff = static::sunsetCutoff();

        return $cutoff === null
            ? $query->whereRaw('1 = 0')
            : $query->where(fn (Builder $query): Builder => static::whereSilentSince($query->where('first_mailed_at', '<', $cutoff), $cutoff));
    }

    /**
     * @template TBuilder of Builder<Subscriber>
     *
     * @param  TBuilder  $query
     * @return TBuilder
     */
    protected static function whereNotSunsetByTime(Builder $query): Builder
    {
        $cutoff = static::sunsetCutoff();

        return $cutoff === null ? $query : $query->where(function (Builder $query) use ($cutoff): void {
            $query->whereNull('first_mailed_at')->orWhere('first_mailed_at', '>=', $cutoff);

            foreach (static::SIGNALS as $column) {
                $query->orWhere($column, '>=', $cutoff);
            }
        });
    }

    /**
     * Keeps the silent who ignored enough emails, sunset by time or not.
     *
     * @template TBuilder of Builder<Subscriber>
     *
     * @param  TBuilder  $query
     * @return TBuilder
     */
    protected static function whereSunsetByEmails(Builder $query): Builder
    {
        $limit = static::sunsetEmails();

        return $limit === null
            ? $query->whereRaw('1 = 0')
            : static::whereSilentSince($query, static::silentCutoff())->whereHas('messages', static::whereIgnored(...), '>=', $limit);
    }

    /**
     * @template TBuilder of Builder<Subscriber>
     *
     * @param  TBuilder  $query
     * @return TBuilder
     */
    protected static function whereEngagedSince(Builder $query, CarbonInterface $cutoff): Builder
    {
        return $query->where(function (Builder $query) use ($cutoff): void {
            foreach (static::SIGNALS as $column) {
                $query->orWhere($column, '>=', $cutoff);
            }
        });
    }

    /**
     * @template TBuilder of Builder<Subscriber>
     *
     * @param  TBuilder  $query
     * @return TBuilder
     */
    protected static function whereSilentSince(Builder $query, CarbonInterface $cutoff): Builder
    {
        foreach (static::SIGNALS as $column) {
            $query->where(fn (Builder $query): Builder => $query->whereNull($column)->orWhere($column, '<', $cutoff));
        }

        return $query;
    }

    /**
     * Stored timestamps have whole seconds, so the tiers' cutoffs drop their
     * fraction too, or the database and PHP would disagree at the boundary.
     */
    protected static function engagedCutoff(): CarbonInterface
    {
        return now()->startOfSecond()->subDays((int) config('campaigns.engagement.engaged_days', 90));
    }

    protected static function activeCutoff(): CarbonInterface
    {
        return now()->startOfSecond()->subDays((int) config('campaigns.engagement.active_days', 365));
    }

    /**
     * Since when someone must have been silent for their ignored emails to
     * count them out: the silent tier's cutoff as the day began, so never
     * someone still active.
     */
    protected static function silentCutoff(): CarbonInterface
    {
        return static::today()->subDays((int) config('campaigns.engagement.active_days', 365));
    }

    protected static function sunsetCutoff(): ?CarbonInterface
    {
        $months = static::sunsetMonths();

        return $months === null ? null : static::today()->subMonthsNoOverflow($months);
    }

    /**
     * The start of the app's day, which every date a rule holds people
     * against is counted back from: to the second, people would cross a
     * line between a count and the act it approved.
     */
    public static function today(): CarbonInterface
    {
        return now()->startOfDay();
    }
}
