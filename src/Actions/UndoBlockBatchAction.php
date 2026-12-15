<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Actions;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Mozex\Campaigns\Enums\BlockReason;
use Mozex\Campaigns\Jobs\BlockBatchJob;
use Mozex\Campaigns\Models\BlockBatch;
use Mozex\Campaigns\Models\Subscriber;
use Mozex\Campaigns\Support\ConsentContext;
use Mozex\Campaigns\Support\DatabaseErrors;

/**
 * Undoes a block by filter: everyone its batch still holds is unblocked, on
 * the queue a chunk at a time, as the block was made. Someone blocked since
 * for another reason (a bounce, a complaint, a block by hand) is no longer
 * the batch's and stays blocked. Marking the batch undone stops its block
 * if that is still running, under the same row lock, so nothing it blocks
 * is missed.
 *
 * A row left holding nothing once unblocked (no lists, details or record:
 * the person left, or moved to another address) is forgotten, as OptInAction
 * forgets one an opt-out alone kept. A row that was bare before the block
 * goes too, on purpose: nothing tells the two apart but a mark an erasure
 * doesn't leave, and nothing reads a bare row.
 */
class UndoBlockBatchAction
{
    public function __construct(protected UnblockAction $unblock, protected ForgetSubscriberAction $forget) {}

    /**
     * How many people the batch still holds.
     */
    public function holding(BlockBatch $batch): int
    {
        return static::held($batch)->count();
    }

    /**
     * Marks the batch undone and queues its undo, or queues again an undo
     * that hasn't ended (its job stopped, or was lost). Returns false when
     * its undo had ended already. As for the block, the records carry the
     * context's source and its first asker only.
     */
    public function execute(BlockBatch $batch, ConsentContext $context): bool
    {
        $undone = DB::connection($batch->getConnectionName())->transaction(function () use ($batch, $context): bool {
            $locked = BlockBatch::query()->lockForUpdate()->findOrFail($batch->id);

            if ($locked->undone_at !== null) {
                if ($locked->undo_finished_at !== null) {
                    return false;
                }

                $locked->update(['error' => null]);

                return true;
            }

            $locked->update(['undone_at' => now(), 'undone_by' => BlockByFilterAction::by($context), 'error' => null]);

            return true;
        });

        if ($undone) {
            BlockBatchJob::dispatch($batch->id, true, $context->source)->afterCommit();
        }

        $batch->refresh();

        return $undone;
    }

    /**
     * Unblocks a chunk at a time until nobody is left, or the time given
     * (microtime) has passed. Returns whether any is left.
     */
    public function run(BlockBatch $batch, ConsentContext $context, float $until): bool
    {
        do {
            $more = DatabaseErrors::scrubbed('undoing a block by filter', fn (): bool => DB::connection($batch->getConnectionName())->transaction(function () use ($batch, $context): bool {
                $locked = BlockBatch::query()->lockForUpdate()->find($batch->id);

                if ($locked === null || $locked->undone_at === null || $locked->undo_finished_at !== null) {
                    return false;
                }

                $ids = static::held($locked)->where('id', '>', $locked->undo_last_id)->orderBy('id')->limit(BlockByFilterAction::CHUNK)->pluck('id')->map(intval(...))->all();

                if ($ids === []) {
                    $locked->update(['undo_finished_at' => now(), 'error' => null]);

                    return false;
                }

                $unblocked = 0;
                $batchContext = $context->withMeta(['batch' => $locked->id]);

                foreach (Subscriber::query()->whereKey($ids)->orderBy('id')->get() as $subscriber) {
                    if (! $this->unblock->execute($subscriber, $batchContext, $locked)) {
                        continue;
                    }

                    $unblocked++;

                    // Kept for its block alone (the person left, or moved to
                    // another address), so nothing keeps the address now.
                    if (ForgetSubscriberAction::isKeptOnly($subscriber)) {
                        $this->forget->execute($subscriber);
                    }
                }

                $locked->update(['undo_last_id' => max($ids), 'unblocked' => $locked->unblocked + $unblocked, 'error' => null]);

                return true;
            }));
        } while ($more && microtime(true) < $until);

        return $more;
    }

    /**
     * @return Builder<Subscriber>
     */
    protected static function held(BlockBatch $batch): Builder
    {
        return Subscriber::query()
            ->where('blocked_batch_id', $batch->id)
            ->where('blocked_reason', BlockReason::Bulk)
            ->whereNotNull('blocked_at');
    }
}
