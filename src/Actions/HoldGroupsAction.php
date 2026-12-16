<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Actions;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Date;
use Mozex\Campaigns\Enums\CampaignStatus;
use Mozex\Campaigns\Enums\DeliveryFailure;
use Mozex\Campaigns\Enums\MessageStatus;
use Mozex\Campaigns\Events\CampaignGroupHeldEvent;
use Mozex\Campaigns\Models\Campaign;
use Mozex\Campaigns\Models\CampaignMessage;
use Mozex\Campaigns\Support\AfterCommit;
use Mozex\Campaigns\Support\Settings;
use Mozex\Campaigns\Support\Stubs;

/**
 * Holds the rest of a running campaign's risk group (campaign_messages.
 * risk_group: a mailbox provider with what is known of the addresses, or a
 * reason against them) once it bounces well above its estimate, so one bad
 * group doesn't take a good campaign into the stop-loss's pause, which
 * still pauses the whole campaign past its own limits.
 *
 * A group is judged against the estimate the campaign's start kept
 * (campaigns.risk_groups, written by the freeze), never the rates read now,
 * which take in the campaign's own bounces. After MIN_SENDS of its emails
 * and MIN_BOUNCES hard bounces, it is held when its share of hard bounces,
 * at the low end of its own range (Wilson's, at Z), is above both the top
 * of the estimate's range and ABOVE_RATE times the estimate itself: checked
 * at every bounce, a share merely above the top would hold a group
 * bouncing exactly as estimated in most campaigns. A group released since
 * is measured from its release, so it isn't held again for the numbers
 * that held it.
 *
 * Only emails through a driver that reads back count (reads_back), since
 * the others never learn of a bounce: a campaign sent through one that
 * reads nothing back holds nothing.
 *
 * Its pending messages become held under the campaign's row lock, with
 * the group's entry read again and left alone when another check or a
 * release changed it since the count. They are read first and changed by
 * id in ascending order, a chunk at a time, as the pump's claim takes
 * them: an update by group would lock every pending row of the campaign on
 * MySQL. Queued ones go out: a send job locks its message and then reads
 * the campaign under a shared lock, so changing them under the campaign's
 * lock could deadlock it, and the pump hands out about a minute's worth
 * while the workers keep up (up to PumpCampaignsAction::STALLED_AFTER's
 * when they don't). A campaign whose start kept no estimate for a group
 * (started before the 1.2 migration, or a group nobody could give a
 * chance) never holds it.
 * CampaignGroupHeldEvent follows the commit; the alert address is told.
 */
class HoldGroupsAction
{
    /** Sends of a group before it can be held. */
    public const MIN_SENDS = 50;

    /** Hard bounces of a group before it can be held. */
    public const MIN_BOUNCES = 3;

    /** The normal distribution's bound that leaves 0.1% below it. */
    public const Z = 3.09;

    /** Messages changed at a time. */
    protected const CHUNK = 1000;

    /** How far above its estimate a group's bounces must be, at least. */
    public const ABOVE_RATE = 1.5;

    /**
     * Holds the group when it bounces well above its estimate. Returns how
     * many messages it held.
     */
    public function execute(Campaign $campaign, string $group): int
    {
        // Before the 1.2 migration there is no estimate to read.
        if (! static::running($campaign)) {
            return 0;
        }

        $entry = $campaign->risk_groups[$group] ?? null;

        if (! static::holds($campaign) || ! is_array($entry) || ! isset($entry['rate'], $entry['top']) || static::isHeld($entry)) {
            return 0;
        }

        $why = static::why($campaign, $group, $entry);

        if ($why === null) {
            return 0;
        }

        $now = now();

        $held = $campaign->getConnection()->transaction(function () use ($campaign, $group, $entry, $why, $now): int {
            $locked = Campaign::query()->whereKey($campaign->id)->lockForUpdate()->first();

            // Another check held it, or someone released it, since the count.
            if ($locked === null || ! static::running($locked) || ($locked->risk_groups[$group] ?? null) != $entry) {
                return 0;
            }

            $ids = CampaignMessage::query()
                ->where('campaign_id', $locked->id)
                ->where('risk_group', $group)
                ->where('status', MessageStatus::Pending)
                ->orderBy('id')
                ->pluck('id')
                ->map(fn (mixed $id): int => (int) $id)
                ->all();

            $held = 0;

            foreach (array_chunk($ids, static::CHUNK) as $chunk) {
                $held += CampaignMessage::query()
                    ->whereIn('id', $chunk)
                    ->where('status', MessageStatus::Pending)
                    ->update(['status' => MessageStatus::Held, 'updated_at' => $now]);
            }

            if ($held > 0) {
                $groups = $locked->risk_groups ?? [];
                $groups[$group] = ['rate' => $entry['rate'], 'top' => $entry['top'], 'held_at' => $now->toIso8601String(), 'held' => $held, 'why' => $why];
                $locked->forceFill(['risk_groups' => $groups])->save();
            }

            return $held;
        });

        if ($held > 0) {
            AfterCommit::dispatch($campaign->getConnection(), new CampaignGroupHeldEvent(Campaign::query()->findOrFail($campaign->id), $group, $held, $why));
        }

        return $held;
    }

    /**
     * Of the given pending messages about to be claimed, holds those of a
     * group the campaign holds: a held message goes back to pending only
     * through a release, but one already claimed when its group was held
     * returns to pending when its claim lapses or the provider took nothing
     * of it. Its groups are read from the database, never the model the
     * pump loaded before a hold that committed since. Returns the ones it
     * held, under the campaign's lock with its groups read again, so a
     * release just made isn't undone.
     *
     * @param  list<int>  $ids
     * @return list<int>
     */
    public function holdAgain(Campaign $campaign, array $ids): array
    {
        if ($ids === [] || ! Stubs::ran('1.2', $campaign->getConnection())) {
            return [];
        }

        $fresh = Campaign::query()->select(['id', 'risk_groups'])->find($campaign->id);

        if ($fresh === null || static::openGroups($fresh) === []) {
            return [];
        }

        return $campaign->getConnection()->transaction(function () use ($campaign, $ids): array {
            $locked = Campaign::query()->whereKey($campaign->id)->lockForUpdate()->first();
            $open = $locked === null ? [] : static::openGroups($locked);

            if ($open === []) {
                return [];
            }

            $found = CampaignMessage::query()
                ->whereIn('id', $ids)
                ->where('campaign_id', $campaign->id)
                ->where('status', MessageStatus::Pending)
                ->whereIn('risk_group', $open)
                ->orderBy('id')
                ->pluck('id')
                ->map(fn (mixed $id): int => (int) $id)
                ->all();

            if ($found !== []) {
                CampaignMessage::query()
                    ->whereIn('id', $found)
                    ->where('status', MessageStatus::Pending)
                    ->update(['status' => MessageStatus::Held, 'updated_at' => now()]);
            }

            return $found;
        });
    }

    /**
     * Whether the campaign holds groups: its own hold_groups, else the
     * stored default as it stands.
     */
    public static function holds(Campaign $campaign): bool
    {
        $own = $campaign->order_settings['hold_groups'] ?? null;

        return is_bool($own) ? $own : Settings::value('send_order.hold_groups') === true;
    }

    /**
     * The groups the campaign holds now.
     *
     * @return list<string>
     */
    public static function openGroups(Campaign $campaign): array
    {
        if (! Stubs::ran('1.2', $campaign->getConnection())) {
            return [];
        }

        $open = [];

        foreach ($campaign->risk_groups ?? [] as $group => $entry) {
            if (static::isHeld($entry)) {
                $open[] = (string) $group;
            }
        }

        return $open;
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    public static function isHeld(array $entry): bool
    {
        return isset($entry['held_at']) && ! isset($entry['released_at']);
    }

    /**
     * When the group was last released, from when it is measured again.
     *
     * @param  array<string, mixed>  $entry
     */
    public static function releasedAt(array $entry): ?CarbonInterface
    {
        return is_string($entry['released_at'] ?? null) ? Date::parse($entry['released_at'])->setTimezone(date_default_timezone_get()) : null;
    }

    /**
     * Why the group must be held, or null while it bounces within reach of
     * its estimate.
     *
     * @param  array<string, mixed>  $entry
     */
    protected static function why(Campaign $campaign, string $group, array $entry): ?string
    {
        $released = static::releasedAt($entry);

        $row = CampaignMessage::query()
            ->where('campaign_id', $campaign->id)
            ->where('risk_group', $group)
            ->whereNotNull('sent_at')
            ->where('reads_back', true)
            ->when($released, fn (Builder $query, CarbonInterface $from): Builder => $query->where('sent_at', '>', $from))
            ->toBase()
            ->selectRaw('count(*) as sends, sum(case when failure_reason = ? then 1 else 0 end) as hard_bounces', [DeliveryFailure::HardBounce->value])
            ->first();

        $sends = (int) ($row->sends ?? 0);
        $hard = (int) ($row->hard_bounces ?? 0);
        $rate = (int) $entry['rate'];
        $top = (int) $entry['top'];

        if ($sends < static::MIN_SENDS || $hard < static::MIN_BOUNCES || 10_000 * static::lowerBound($hard, $sends) <= max($top, static::ABOVE_RATE * $rate)) {
            return null;
        }

        return number_format($hard).' of its '.number_format($sends).' emails'.($released === null ? '' : ' since it was released')
            .' bounced hard ('.static::percent(10_000 * $hard / $sends).'), well above the '.static::percent($rate).' expected, whose range reached '.static::percent($top).'.';
    }

    /**
     * The low end of a share's range (Wilson's score interval), which stays
     * honest about a handful of emails.
     */
    protected static function lowerBound(int $count, int $of): float
    {
        $share = $count / $of;
        $square = static::Z ** 2;
        $middle = ($share + $square / (2 * $of)) / (1 + $square / $of);
        $side = static::Z / (1 + $square / $of) * sqrt($share * (1 - $share) / $of + $square / (4 * $of ** 2));

        return max(0.0, $middle - $side);
    }

    /**
     * Hundredths of a percent as a percentage.
     */
    protected static function percent(float|int $hundredths): string
    {
        return rtrim(rtrim(number_format($hundredths / 100, 2, '.', ''), '0'), '.').'%';
    }

    protected static function running(Campaign $campaign): bool
    {
        return in_array($campaign->status, [CampaignStatus::Sending, CampaignStatus::Paused], true) && Stubs::ran('1.2', $campaign->getConnection());
    }
}
