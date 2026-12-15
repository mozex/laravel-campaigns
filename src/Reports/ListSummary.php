<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Reports;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Mozex\Campaigns\Addresses\GmailInboxes;
use Mozex\Campaigns\Enums\EngagementTier;
use Mozex\Campaigns\Enums\SubscriptionStatus;
use Mozex\Campaigns\Models\CampaignList;
use Mozex\Campaigns\Models\Subscriber;
use Mozex\Campaigns\Models\Subscription;
use Mozex\Campaigns\Support\Engagement;
use Mozex\Campaigns\Support\ShownText;

/**
 * Lists with their counts, as the overview and the list tools show them:
 * subscriptions by status, how many people a campaign to the list alone
 * would mail (Subscriber::scopeMailable(), each Gmail inbox once), as its
 * preview counts them, and subscribed people by engagement tier.
 * A few grouped queries, whatever the number of lists. The lists tool adds
 * how each fills and when it was last used (ListActivity).
 */
class ListSummary
{
    /**
     * The longest description a list takes, and the most a row shows of one
     * saved longer before that limit, saying it is cut.
     */
    public const DESCRIPTION_LENGTH = 300;

    /**
     * What follows a description cut to DESCRIPTION_LENGTH.
     */
    public const CUT = ' (cut: update_list with a shorter description shows it whole)';

    /**
     * @param  iterable<CampaignList>  $lists
     * @param  bool  $details  Add each list's description (description()), its default basis, and when it was made and archived.
     * @param  ?int  $nameLength  Cut each name to this many characters.
     * @param  bool  $activity  Add how each list fills and when it was last used (ListActivity).
     * @return list<array<string, mixed>>
     */
    public static function rows(iterable $lists, bool $details = false, ?int $nameLength = null, bool $activity = false): array
    {
        $lists = collect($lists)->values();

        if ($lists->isEmpty()) {
            return [];
        }

        $ids = $lists->map(fn (CampaignList $list): int => $list->id)->all();

        $statuses = Subscription::query()
            ->whereIn('list_id', $ids)
            ->groupBy('list_id', 'status')
            ->selectRaw('list_id, status, count(*) as total')
            ->toBase()
            ->get();

        $mailable = static::mailableCounts($ids);

        $tiers = [];

        foreach (EngagementTier::cases() as $tier) {
            $tiers[$tier->value] = static::subscribedCounts($ids, fn (Builder $query): Builder => Engagement::whereTier($query, $tier));
        }

        $activities = $activity ? ListActivity::of($lists) : [];

        return $lists->map(function (CampaignList $list) use ($statuses, $mailable, $tiers, $details, $nameLength, $activities): array {
            $counts = [];

            foreach (SubscriptionStatus::cases() as $status) {
                $counts[$status->value] = (int) ($statuses->first(fn (object $row): bool => (int) $row->list_id === $list->id && $row->status === $status->value)->total ?? 0);
            }

            return [
                'key' => $list->key,
                'name' => ShownText::of($list->name, $nameLength),
                ...$details ? ['description' => static::description($list)] : [],
                'kind' => $list->kind->value,
                'is_default' => $list->is_default,
                'double_opt_in' => $list->double_opt_in,
                ...$details ? ['default_basis' => $list->default_basis->value] : [],
                ...$counts,
                'mailable' => (int) ($mailable[$list->id] ?? 0),
                'tiers' => array_map(fn (Collection $tierCounts): int => (int) ($tierCounts[$list->id] ?? 0), $tiers),
                ...$details ? [
                    'created_at' => $list->created_at?->toIso8601String(),
                    'archived_at' => $list->archived_at?->toIso8601String(),
                ] : [],
                ...$activities[$list->id] ?? [],
            ];
        })->all();
    }

    /**
     * A list's description as a row shows it: whole, or one saved longer
     * than a list takes now cut, saying so.
     */
    public static function description(CampaignList $list): ?string
    {
        $description = $list->description;

        if ($description === null || mb_strlen($description) <= static::DESCRIPTION_LENGTH) {
            return ShownText::of($description);
        }

        return ShownText::of($description, static::DESCRIPTION_LENGTH).static::CUT;
    }

    /**
     * How many people a campaign to each list alone would mail, by list id:
     * the subscribed who may be mailed, those sharing one Gmail inbox
     * counted once.
     *
     * @param  list<int>  $ids
     * @return Collection<int, int>
     */
    protected static function mailableCounts(array $ids): Collection
    {
        if (! GmailInboxes::known()) {
            return static::subscribedCounts($ids, fn (Builder $query): Builder => $query->mailable());
        }

        // From the subscribers, since the inbox is theirs; one subscription
        // a list, so each is one row a list.
        $query = Subscriber::query()->mailable();
        $inbox = $query->getQuery()->getGrammar()->wrap($query->qualifyColumn('inbox'));

        /** @var Collection<int, int> */
        return $query
            ->join('campaign_list_subscriptions', 'campaign_list_subscriptions.subscriber_id', '=', 'campaign_subscribers.id')
            ->whereIn('campaign_list_subscriptions.list_id', $ids)
            ->where('campaign_list_subscriptions.status', SubscriptionStatus::Subscribed)
            ->groupBy('campaign_list_subscriptions.list_id')
            ->select('campaign_list_subscriptions.list_id')
            ->toBase()
            ->selectRaw("count(*) - count({$inbox}) + count(distinct {$inbox}) as total")
            ->pluck('total', 'list_id');
    }

    /**
     * The subscribed people on each list whose subscriber the constraint
     * keeps, by list id.
     *
     * @param  list<int>  $ids
     * @param  callable(Builder<Subscriber>): Builder<Subscriber>  $constraint
     * @return Collection<int, int>
     */
    protected static function subscribedCounts(array $ids, callable $constraint): Collection
    {
        /** @var Collection<int, int> */
        return Subscription::query()
            ->whereIn('list_id', $ids)
            ->where('status', SubscriptionStatus::Subscribed)
            ->whereHas('subscriber', $constraint)
            ->groupBy('list_id')
            ->selectRaw('list_id, count(*) as total')
            ->toBase()
            ->pluck('total', 'list_id');
    }
}
