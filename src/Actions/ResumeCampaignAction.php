<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Actions;

use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Enums\CampaignStatus;
use Mozex\Campaigns\Events\CampaignStartedEvent;
use Mozex\Campaigns\Models\Campaign;
use Mozex\Campaigns\Models\CampaignPause;
use Mozex\Campaigns\Support\AfterCommit;

/**
 * Resumes a paused campaign where it stopped. One paused before its
 * scheduled time that is still ahead goes back to waiting for it; one whose
 * time has passed starts now. After a pause longer than a day, the pace
 * starts again from its first day, as a campaign starting cold should.
 *
 * The pause it ends is closed with who resumed it, in the same transaction:
 * a resume that can't record itself fails, and the campaign stays paused.
 * A pause with no record (one before the package kept them, or whose record
 * failed) gets one from the campaign's paused_at and pause_reason first,
 * whether the package made it unknown, so it reads as unknown rather than
 * as no pause.
 */
class ResumeCampaignAction
{
    /**
     * @param  ?string  $by  who resumed it (a token's or a person's name), kept with the pause it ends
     *
     * @throws CampaignsException while sending is switched off, or for a campaign that isn't paused
     */
    public function execute(Campaign $campaign, ?string $by = null): Campaign
    {
        if (! config('campaigns.enabled')) {
            throw CampaignsException::sendingDisabled();
        }

        $started = false;

        $campaign = $campaign->getConnection()->transaction(function () use ($campaign, $by, &$started): Campaign {
            $locked = Campaign::query()->whereKey($campaign->getKey())->lockForUpdate()->first()
                ?? throw CampaignsException::invalidValue('campaign', 'was deleted');

            if ($locked->status !== CampaignStatus::Paused) {
                throw CampaignsException::campaignCannot('resumed', $locked->status->value);
            }

            $this->closePause($locked, CampaignPause::name($by));

            if ($locked->started_at === null && $locked->scheduled_at?->isFuture()) {
                $locked->forceFill(['status' => CampaignStatus::Scheduled, 'pause_reason' => null])->save();

                return $locked;
            }

            $started = $locked->started_at === null;
            $restart = $started || $locked->paused_at === null || $locked->paused_at->lt(now()->subDay());

            $locked->forceFill([
                'status' => CampaignStatus::Sending,
                'pause_reason' => null,
                'started_at' => $locked->started_at ?? now(),
                'pace_started_at' => $restart ? now() : $locked->pace_started_at,
            ])->save();

            return $locked;
        });

        if ($started) {
            AfterCommit::dispatch($campaign->getConnection(), new CampaignStartedEvent($campaign));
        }

        return $campaign;
    }

    /**
     * Closes the campaign's open pauses, adding the record of its latest
     * one first when nothing holds it.
     */
    protected function closePause(Campaign $locked, ?string $by): void
    {
        if ($locked->paused_at !== null) {
            CampaignPause::query()->insertOrIgnore([
                'campaign_id' => $locked->id,
                'paused_at' => $locked->paused_at,
                'reason' => $locked->pause_reason,
                'automatic' => null,
                'paused_by' => null,
            ]);
        }

        CampaignPause::query()
            ->where('campaign_id', $locked->id)
            ->whereNull('resumed_at')
            ->update(['resumed_at' => now(), 'resumed_by' => $by]);
    }
}
