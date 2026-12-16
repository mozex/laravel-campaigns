<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Reports;

use Mozex\Campaigns\Actions\HoldGroupsAction;
use Mozex\Campaigns\Enums\CampaignStatus;
use Mozex\Campaigns\Enums\DeliveryFailure;
use Mozex\Campaigns\Enums\MessageStatus;
use Mozex\Campaigns\Enums\SendOrder;
use Mozex\Campaigns\Models\Campaign;
use Mozex\Campaigns\Models\CampaignMessage;
use Mozex\Campaigns\Sending\Allowance;
use Mozex\Campaigns\Sending\Pace;
use Mozex\Campaigns\Sending\StopLoss;
use Mozex\Campaigns\Support\ShownText;

/**
 * Where a campaign's sending stands, as an agent polls it after a start and
 * while it watches: its status and times, why a start or a pause happened,
 * each pause it made and who resumed it (PauseHistory),
 * its messages by status, the risk groups it holds and why, its failures by kind, the queue (a stall
 * included), and the pace and limits in effect with what the pace allows
 * now. Its settings as given are get_campaign's.
 */
class CampaignProgress
{
    /**
     * @return array<string, mixed>
     */
    public static function of(Campaign $campaign): array
    {
        $queue = CampaignReport::queue($campaign);
        $stalled = $queue['stalled'] > 0;

        return [
            'uuid' => $campaign->uuid,
            'key' => $campaign->key,
            'name' => ShownText::of($campaign->name),
            'status' => $campaign->status->value,
            'recipient_count' => $campaign->recipient_count,
            'waiting_count' => $campaign->waiting_count,
            'send_order' => static::order($campaign),
            'start_error' => ShownText::of($campaign->start_error, CampaignSummary::REASON_LENGTH),
            'scheduled_at' => $campaign->scheduled_at?->toIso8601String(),
            'started_at' => $campaign->started_at?->toIso8601String(),
            'paused_at' => $campaign->paused_at?->toIso8601String(),
            'pause_reason' => ShownText::of($campaign->pause_reason, CampaignSummary::REASON_LENGTH),
            'pauses' => PauseHistory::of($campaign),
            'completed_at' => $campaign->completed_at?->toIso8601String(),
            'canceled_at' => $campaign->canceled_at?->toIso8601String(),
            'messages' => static::messages($campaign),
            'held_groups' => static::heldGroups($campaign),
            'sends' => CampaignMessage::query()->where('campaign_id', $campaign->id)->whereNotNull('sent_at')->count(),
            'failures' => (object) static::failures($campaign),
            'queue' => $queue,
            'stalled' => $stalled,
            'pace' => static::pace($campaign, $stalled),
            'limits' => (object) StopLoss::thresholds($campaign),
        ];
    }

    /**
     * The order its emails go in, in one line.
     */
    protected static function order(Campaign $campaign): string
    {
        if (($campaign->send_order ?? SendOrder::Engagement) === SendOrder::Engagement) {
            return 'Engagement: the engaged first, then the active, then the silent, the mailbox providers taking turns within each.';
        }

        $waiting = (int) $campaign->waiting_count;

        return 'Verified: the people mail has reached lately first, then those known to be real, its first day to them alone; everyone else spread evenly through the rest by their expected hard bounces'
            .($waiting > 0 ? ', and '.number_format($waiting).' held back for a later campaign (hold_back).' : '.');
    }

    /**
     * The groups it holds now, each with how many of its emails are held
     * and why (HoldGroupsAction).
     *
     * @return list<array{group: string, held: int, held_at: string, why: string}>
     */
    public static function heldGroups(Campaign $campaign): array
    {
        $open = HoldGroupsAction::openGroups($campaign);

        if ($open === []) {
            return [];
        }

        $counts = CampaignMessage::query()
            ->where('campaign_id', $campaign->id)
            ->where('status', MessageStatus::Held)
            ->whereIn('risk_group', $open)
            ->toBase()
            ->selectRaw('risk_group, count(*) as total')
            ->groupBy('risk_group')
            ->pluck('total', 'risk_group');

        $groups = [];

        foreach ($open as $group) {
            $entry = $campaign->risk_groups[$group] ?? [];

            $groups[] = [
                'group' => ShownText::of($group, 100) ?? '',
                'held' => (int) ($counts[$group] ?? 0),
                'held_at' => (string) ($entry['held_at'] ?? ''),
                'why' => ShownText::of(is_string($entry['why'] ?? null) ? $entry['why'] : '', 300) ?? '',
            ];
        }

        return $groups;
    }

    /**
     * Its messages by status, every status named.
     *
     * @return array<string, int>
     */
    protected static function messages(Campaign $campaign): array
    {
        $counts = array_fill_keys(array_column(MessageStatus::cases(), 'value'), 0);

        $rows = CampaignMessage::query()
            ->where('campaign_id', $campaign->id)
            ->toBase()
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->get();

        foreach ($rows as $row) {
            $counts[(string) $row->status] = (int) $row->total;
        }

        return $counts;
    }

    /**
     * Its failed messages by kind: a DeliveryFailure value, or not_accepted
     * for one the provider's logs never showed (the reconciler's verdict).
     *
     * @return array<string, int>
     */
    protected static function failures(Campaign $campaign): array
    {
        $rows = CampaignMessage::query()
            ->where('campaign_id', $campaign->id)
            ->where('status', MessageStatus::Failed)
            ->toBase()
            ->selectRaw('failure_reason, count(*) as total')
            ->groupBy('failure_reason')
            ->get();

        $failures = [];

        foreach ($rows as $row) {
            $kind = is_string($row->failure_reason) ? $row->failure_reason : DeliveryFailure::Other->value;
            $failures[$kind] = ($failures[$kind] ?? 0) + (int) $row->total;
        }

        ksort($failures);

        return $failures;
    }

    /**
     * The pace in effect (the campaign's own values over the config's), the
     * day of it the campaign is on, that day's volume, whether now is inside
     * its sending hours, and how many emails it may hand out this minute,
     * while it sends: none while sending is switched off or its queue is
     * stalled, since the pump then hands out nothing. A completed or
     * cancelled campaign keeps only its settings, so it never reads as one
     * still pacing.
     *
     * @return array<string, mixed>
     */
    protected static function pace(Campaign $campaign, bool $stalled): array
    {
        $pace = Pace::resolve($campaign);

        if (in_array($campaign->status, [CampaignStatus::Completed, CampaignStatus::Canceled], true)) {
            return [...$pace, 'rate_halved_until' => null, 'day' => null, 'day_volume' => null, 'in_sending_hours' => null, 'allowance_now' => null];
        }

        $started = $campaign->pace_started_at ?? $campaign->started_at;
        $day = $started === null ? null : intdiv(max(0, now()->getTimestamp() - $started->getTimestamp()), Allowance::DAY) + 1;

        return [
            ...$pace,
            'rate_halved_until' => $campaign->rate_halved_until?->isFuture() ? $campaign->rate_halved_until->toIso8601String() : null,
            'day' => $day,
            'day_volume' => $day === null ? null : Pace::dayVolume($pace, $day),
            'in_sending_hours' => Pace::isSendingTime($pace, now()),
            'allowance_now' => match (true) {
                $campaign->status !== CampaignStatus::Sending => null,
                ! config('campaigns.enabled') || $stalled => 0,
                default => Allowance::for($campaign, now()),
            },
        ];
    }
}
