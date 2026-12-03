<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Reports;

use Illuminate\Database\Query\Builder;
use Mozex\Campaigns\Models\Campaign;
use Mozex\Campaigns\Models\CampaignPause;
use Mozex\Campaigns\Support\ShownText;

/**
 * A campaign's pauses as its status and report show them: how many, how
 * many the package made itself (a limit passed, the provider refusing),
 * whether any went unrecorded, and for the status the latest few in full.
 *
 * unrecorded is true when a pause's record says nothing of who made it (a
 * resume added it, finding none) or the campaign's latest pause has no
 * record at all (its write failed, or it came before the package kept
 * pauses), so an unknown pause never reads as no pause. A pause resumed
 * before the package kept them and followed by a recorded one leaves no
 * trace.
 */
class PauseHistory
{
    /** The pauses the status shows in full, the latest first. */
    public const LATEST = 10;

    /** How much of a name of who paused or resumed is shown. */
    public const NAME_LENGTH = 100;

    /**
     * @return array{total: int, automatic: int, unrecorded: bool}
     */
    public static function counts(Campaign $campaign): array
    {
        $pauses = CampaignPause::query()->where('campaign_id', $campaign->id);

        $missing = $campaign->paused_at !== null && Campaign::query()
            ->whereKey($campaign->id)
            ->whereNotNull('paused_at')
            ->whereNotExists(fn (Builder $query): Builder => $query
                ->from('campaign_pauses')
                ->whereColumn('campaign_pauses.campaign_id', 'campaigns.id')
                ->whereColumn('campaign_pauses.paused_at', 'campaigns.paused_at'))
            ->exists();

        return [
            'total' => (clone $pauses)->count(),
            'automatic' => (clone $pauses)->where('automatic', true)->count(),
            'unrecorded' => $missing || (clone $pauses)->whereNull('automatic')->exists(),
        ];
    }

    /**
     * The counts with the latest LATEST pauses, each as an answer shows it.
     *
     * @return array{total: int, automatic: int, unrecorded: bool, latest: list<array<string, mixed>>}
     */
    public static function of(Campaign $campaign): array
    {
        $latest = CampaignPause::query()
            ->where('campaign_id', $campaign->id)
            ->orderByDesc('paused_at')
            ->orderByDesc('id')
            ->limit(static::LATEST)
            ->get()
            ->map(fn (CampaignPause $pause): array => [
                'paused_at' => $pause->paused_at->toIso8601String(),
                'reason' => ShownText::of($pause->reason, CampaignSummary::REASON_LENGTH),
                'automatic' => $pause->automatic,
                'paused_by' => ShownText::of($pause->paused_by, static::NAME_LENGTH),
                'resumed_at' => $pause->resumed_at?->toIso8601String(),
                'resumed_by' => ShownText::of($pause->resumed_by, static::NAME_LENGTH),
            ])
            ->values()
            ->all();

        return [...static::counts($campaign), 'latest' => $latest];
    }
}
