<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Actions;

use Illuminate\Database\Eloquent\Builder;
use Mozex\Campaigns\Enums\BlockReason;
use Mozex\Campaigns\Enums\ConsentAction;
use Mozex\Campaigns\Models\BlockBatch;
use Mozex\Campaigns\Models\ConsentRecord;
use Mozex\Campaigns\Models\Subscriber;
use Mozex\Campaigns\Support\ConsentContext;
use Mozex\Campaigns\Support\Stubs;

/**
 * Lets an address receive email again and starts its soft-bounce count
 * over. An opt-out, the person's own choice, stays.
 *
 * Given a block by filter's batch, it unblocks only while that batch's
 * block still stands, and leaves the soft-bounce count as it was: an undo
 * puts back what was there before the block.
 */
class UnblockAction
{
    /**
     * Returns false when the address wasn't blocked, or not by the batch
     * given.
     */
    public function execute(Subscriber $subscriber, ConsentContext $context, ?BlockBatch $batch = null): bool
    {
        return $subscriber->getConnection()->transaction(function () use ($subscriber, $context, $batch): bool {
            $reason = Subscriber::query()->whereKey($subscriber->id)->lockForUpdate()->value('blocked_reason');
            $values = [
                'blocked_at' => null,
                'blocked_reason' => null,
                ...$batch === null ? ['soft_bounces' => 0] : [],
                // The column comes with the 1.1 migration.
                ...Stubs::ran('1.1', $subscriber->getConnection()) ? ['blocked_batch_id' => null] : [],
            ];

            $changed = Subscriber::query()
                ->whereKey($subscriber->id)
                ->whereNotNull('blocked_at')
                ->when($batch !== null, fn (Builder $query): Builder => $query->where('blocked_batch_id', $batch?->id)->where('blocked_reason', BlockReason::Bulk))
                ->update([...$values, 'updated_at' => now()]);

            if ($changed === 0) {
                return false;
            }

            $subscriber->forceFill($values);
            $subscriber->syncOriginalAttributes(array_keys($values));

            ConsentRecord::record($subscriber, ConsentAction::Unblock, $context, meta: ['reason' => $reason, ...$batch === null ? [] : ['batch' => $batch->id]]);

            return true;
        });
    }
}
