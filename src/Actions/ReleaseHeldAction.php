<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Actions;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Enums\CampaignStatus;
use Mozex\Campaigns\Enums\MessageStatus;
use Mozex\Campaigns\Models\Campaign;
use Mozex\Campaigns\Models\CampaignMessage;

/**
 * Puts a held group's messages back to pending (HoldGroupsAction), spread
 * evenly through the emails the campaign still has to send: the ith of h
 * takes the position of the pending email at rank (2i + 1)p / 2h of the p
 * pending ones, sharing it, so only the group's rows are written. With
 * nothing pending they keep their own. The group is then measured from the
 * release, and held again only by bounces after it.
 *
 * Refused for a campaign neither sending nor paused, and for a group with
 * nothing held. It runs under the campaign's row lock, which the pump's
 * completion takes too, so a campaign never completes with messages a
 * release just put back.
 */
class ReleaseHeldAction
{
    /** Messages read or written at a time. */
    protected const CHUNK = 1000;

    /**
     * Returns how many messages went back to pending.
     *
     * @param  ?string  $by  who released it (a token's or a person's name)
     *
     * @throws CampaignsException for a campaign that can't be released or a group with nothing held
     */
    public function execute(Campaign $campaign, string $group, ?string $by = null): int
    {
        return $campaign->getConnection()->transaction(function () use ($campaign, $group, $by): int {
            $locked = Campaign::query()->whereKey($campaign->getKey())->lockForUpdate()->first()
                ?? throw CampaignsException::invalidValue('campaign', 'was deleted');

            if (! in_array($locked->status, [CampaignStatus::Sending, CampaignStatus::Paused], true)) {
                throw CampaignsException::campaignCannot('released from a hold', $locked->status->value);
            }

            $held = CampaignMessage::query()
                ->where('campaign_id', $locked->id)
                ->where('risk_group', $group)
                ->where('status', MessageStatus::Held)
                ->orderBy('position')
                ->orderBy('id')
                ->pluck('id')
                ->map(fn (mixed $id): int => (int) $id)
                ->all();

            if ($held === []) {
                throw CampaignsException::nothingHeld($group);
            }

            $positions = $this->anchors($locked, count($held));
            $now = now();

            foreach (array_chunk($held, static::CHUNK, true) as $chunk) {
                $values = ['status' => MessageStatus::Pending, 'updated_at' => $now];

                // Whole numbers the database gave, written into the query:
                // an update's bindings take no raw expression's own.
                if ($positions !== []) {
                    $cases = '';

                    foreach ($chunk as $index => $id) {
                        $cases .= ' when '.$id.' then '.$positions[$index];
                    }

                    $values['position'] = DB::raw("case id{$cases} end");
                }

                CampaignMessage::query()->whereIn('id', $chunk)->where('status', MessageStatus::Held)->update($values);
            }

            $groups = $locked->risk_groups ?? [];
            $groups[$group] = [...$groups[$group] ?? [], 'released_at' => $now->toIso8601String(), 'released_by' => $by, 'released' => count($held)];
            $locked->forceFill(['risk_groups' => $groups])->save();

            return count($held);
        });
    }

    /**
     * The positions the held messages take, by their order: of the pending
     * messages in send order, the one at rank (2i + 1)p / 2h for the ith,
     * read a chunk at a time after the last one read. None when nothing is
     * pending.
     *
     * @return list<int>
     */
    protected function anchors(Campaign $campaign, int $held): array
    {
        $pending = CampaignMessage::query()->where('campaign_id', $campaign->id)->where('status', MessageStatus::Pending);
        $count = (clone $pending)->count();

        if ($count === 0) {
            return [];
        }

        $wanted = [];

        for ($i = 0; $i < $held; $i++) {
            $wanted[] = intdiv((2 * $i + 1) * $count, 2 * $held);
        }

        $anchors = [];
        $rank = 0;
        $next = 0;
        $after = null;

        while ($next < $held) {
            $rows = (clone $pending)
                ->when($after, fn (Builder $query, array $last): Builder => $query->where(fn (Builder $query): Builder => $query
                    ->where('position', '>', $last[0])
                    ->orWhere(fn (Builder $query): Builder => $query->where('position', $last[0])->where('id', '>', $last[1]))))
                ->orderBy('position')
                ->orderBy('id')
                ->limit(static::CHUNK)
                ->toBase()
                ->get(['id', 'position']);

            if ($rows->isEmpty()) {
                break;
            }

            foreach ($rows as $row) {
                while ($next < $held && $wanted[$next] === $rank) {
                    $anchors[] = (int) $row->position;
                    $next++;
                }

                $rank++;
            }

            $last = $rows->last();
            $after = [(int) $last->position, (int) $last->id];
        }

        // Pending messages claimed meanwhile leave the last at the end.
        while (count($anchors) < $held) {
            $anchors[] = $anchors === [] ? 0 : $anchors[array_key_last($anchors)];
        }

        return $anchors;
    }
}
