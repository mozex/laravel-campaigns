<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Actions;

use Mozex\Campaigns\Enums\BlockReason;
use Mozex\Campaigns\Enums\ConsentAction;
use Mozex\Campaigns\Events\SubscriberBlockedEvent;
use Mozex\Campaigns\Models\BlockBatch;
use Mozex\Campaigns\Models\ConsentRecord;
use Mozex\Campaigns\Models\Subscriber;
use Mozex\Campaigns\Support\AfterCommit;
use Mozex\Campaigns\Support\ConsentContext;
use Mozex\Campaigns\Support\Stubs;

/**
 * Stops all email to an address that can't or mustn't receive it: a hard
 * bounce, a spam report, repeated soft bounces. A block belongs to the
 * address, so it stays with it when the person moves to another one.
 * SubscriberBlockedEvent fires after the commit, once per block.
 *
 * A block by filter carries its batch, whose undo lifts it. Any other
 * reason given for an address a batch blocked takes its place, so the undo
 * never lifts a bounce or a complaint, and fires the event again with that
 * reason: an app that stops its own mail on a spam report must hear of one
 * from an address a batch already blocked.
 */
class BlockAction
{
    /**
     * Returns false when the address was already blocked; its first reason
     * stands, unless that was a block by filter, which the reason given
     * replaces.
     */
    public function execute(Subscriber $subscriber, BlockReason $reason, ConsentContext $context, ?BlockBatch $batch = null): bool
    {
        return $subscriber->getConnection()->transaction(function () use ($subscriber, $reason, $context, $batch): bool {
            $now = now();
            $values = ['blocked_at' => $now, 'blocked_reason' => $reason, ...$batch === null ? [] : ['blocked_batch_id' => $batch->id]];

            $changed = Subscriber::query()
                ->whereKey($subscriber->id)
                ->whereNull('blocked_at')
                ->update([...$values, 'updated_at' => $now]);

            if ($changed === 0) {
                if ($reason !== BlockReason::Bulk) {
                    $this->replaceBulk($subscriber, $reason, $context);
                }

                return false;
            }

            $subscriber->forceFill($values);
            $subscriber->syncOriginalAttributes(array_keys($values));

            ConsentRecord::record($subscriber, ConsentAction::Block, $context, meta: ['reason' => $reason->value, ...$batch === null ? [] : ['batch' => $batch->id]]);

            // Found on its own, so a listener may read its relations under
            // strict models whatever list the caller's model came from.
            AfterCommit::dispatch($subscriber->getConnection(), new SubscriberBlockedEvent(Subscriber::query()->findOrFail($subscriber->id), $reason, $context));

            return true;
        });
    }

    /**
     * Gives a block by filter the reason given instead, out of its batch,
     * telling of it as of a block of its own.
     */
    protected function replaceBulk(Subscriber $subscriber, BlockReason $reason, ConsentContext $context): void
    {
        // Before the 1.1 migration no block is a bulk one.
        if (! Stubs::ran('1.1', $subscriber->getConnection())) {
            return;
        }

        $replaced = Subscriber::query()
            ->whereKey($subscriber->id)
            ->whereNotNull('blocked_at')
            ->where('blocked_reason', BlockReason::Bulk)
            ->update(['blocked_reason' => $reason, 'blocked_batch_id' => null, 'updated_at' => now()]);

        if ($replaced === 0) {
            return;
        }

        $subscriber->forceFill(['blocked_reason' => $reason, 'blocked_batch_id' => null]);
        $subscriber->syncOriginalAttributes(['blocked_reason', 'blocked_batch_id']);

        ConsentRecord::record($subscriber, ConsentAction::Block, $context, meta: ['reason' => $reason->value, 'replaces' => BlockReason::Bulk->value]);

        AfterCommit::dispatch($subscriber->getConnection(), new SubscriberBlockedEvent(Subscriber::query()->findOrFail($subscriber->id), $reason, $context));
    }
}
