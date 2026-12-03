<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Actions;

use Illuminate\Support\Carbon;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Enums\CampaignStatus;
use Mozex\Campaigns\Events\CampaignPausedEvent;
use Mozex\Campaigns\Models\Campaign;
use Mozex\Campaigns\Models\CampaignPause;
use Mozex\Campaigns\Support\AfterCommit;
use Mozex\Campaigns\Support\DatabaseErrors;
use Mozex\Campaigns\Support\TextValue;

/**
 * Pauses a sending or scheduled campaign: nothing more is handed to the
 * queue, and a message already queued goes back to waiting. Pausing a
 * paused campaign changes nothing, so stopping never fails for having been
 * done already. Works while sending is switched off, since stopping must
 * never wait.
 *
 * Each pause is kept (CampaignPause), written once the pause has committed
 * and never in its way: a record that fails (the table not migrated yet, a
 * deadlock) is reported, and the campaign stays paused, since a pause the
 * stop-loss makes inside its own transaction must never be undone by its
 * record. A resume adds the record of a pause it finds none of.
 */
class PauseCampaignAction
{
    /**
     * @param  ?string  $reason  why, kept on the campaign (pause_reason) and with the pause
     * @param  bool  $automatic  whether the package paused it itself (a limit passed, the provider refusing), as the event tells listeners
     * @param  ?string  $by  who paused it (a token's or a person's name), kept with the pause
     *
     * @throws CampaignsException for a campaign that is neither sending nor scheduled
     */
    public function execute(Campaign $campaign, ?string $reason = null, bool $automatic = false, ?string $by = null): Campaign
    {
        $reason = TextValue::optional('reason', $reason, 5000);
        // One time for the campaign and its record, so the two match.
        $now = now();

        $paused = Campaign::query()
            ->whereKey($campaign->getKey())
            ->whereIn('status', [CampaignStatus::Sending, CampaignStatus::Scheduled])
            ->update([
                'status' => CampaignStatus::Paused,
                'paused_at' => $now,
                'pause_reason' => $reason,
                'updated_at' => $now,
            ]) === 1;

        $campaign->refresh();

        if ($paused) {
            $this->remember($campaign, $now, $reason, $automatic, CampaignPause::name($by));

            // A listener's failure is reported, never thrown: the pause has
            // happened, and the caller must hear that it did.
            AfterCommit::dispatch($campaign->getConnection(), new CampaignPausedEvent($campaign, $reason, $automatic));
        } elseif ($campaign->status !== CampaignStatus::Paused) {
            throw CampaignsException::campaignCannot('paused', $campaign->status->value);
        }

        return $campaign;
    }

    /**
     * Keeps the pause once it has committed (at once outside a transaction),
     * reported rather than thrown. A row already at that second (a resume
     * between the commit and this write added it, or an earlier pause and
     * its resume took the same second) is marked unknown rather than kept as
     * it was, so this pause never reads as none.
     */
    protected function remember(Campaign $campaign, Carbon $at, ?string $reason, bool $automatic, ?string $by): void
    {
        $campaign->getConnection()->afterCommit(fn () => rescue(fn () => DatabaseErrors::scrubbed('the record of a pause', function () use ($campaign, $at, $reason, $automatic, $by): void {
            $kept = CampaignPause::query()->insertOrIgnore([
                'campaign_id' => $campaign->id,
                'paused_at' => $at,
                'reason' => $reason,
                'automatic' => $automatic,
                'paused_by' => $by,
            ]);

            if ($kept === 0) {
                CampaignPause::query()->where('campaign_id', $campaign->id)->where('paused_at', $at)->update(['automatic' => null]);
            }
        })));
    }
}
