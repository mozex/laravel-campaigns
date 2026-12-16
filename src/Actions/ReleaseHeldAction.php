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
use Mozex\Campaigns\Support\Stubs;

/**
 * Puts a held group's messages back to pending (HoldGroupsAction), spread
 * evenly through the emails the campaign still has to send: the ith of h
 * takes the position of the pending email at rank (2i + 1)p / 2h of the p
 * pending ones, sharing it, so only the group's rows are written. With
 * nothing pending they keep their own. The group is then measured from the
 * release, and held again only by bounces after it.
 *
 * Refused for a campaign neither sending nor paused, and for a group it
 * doesn't hold, read from its entry by the exact name; a hold whose people
 * all left ends with none released. It runs under the campaign's row lock, which the pump's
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

            // The entry, matched exactly: the column's collation may match
            // another spelling of the group, whose release the pump would
            // then undo.
            $entry = Stubs::ran('1.2', $locked->getConnection()) ? $locked->risk_groups[$group] ?? null : null;

            if (! is_array($entry) || ! HoldGroupsAction::isHeld($entry)) {
                throw CampaignsException::nothingHeld($group);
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

            // Everyone it held may have left since: the hold still ends.
            $positions = $held === [] ? [] : $this->anchors($locked, count($held));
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
            $groups[$group] = [...$entry, 'released_at' => $now->toIso8601String(), 'released_by' => $by, 'released' => count($held)];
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
                // The bound on position alone lets PostgreSQL start each
                // chunk in the index where the last ended; the OR beside it
                // would have it read from the first pending row each time.
                ->when($after, fn (Builder $query, array $last): Builder => $query->where('position', '>=', $last[0])->where(fn (Builder $query): Builder => $query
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
