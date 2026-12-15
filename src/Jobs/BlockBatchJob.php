<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\DeadlockException;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Mozex\Campaigns\Actions\BlockByFilterAction;
use Mozex\Campaigns\Actions\UndoBlockBatchAction;
use Mozex\Campaigns\Models\BlockBatch;
use Mozex\Campaigns\Support\ConsentContext;
use Throwable;

/**
 * Blocks a batch's people by filter, or undoes it, for up to a minute, then
 * queues itself again from where it got to, so no run nears the queue's
 * retry_after however many people it holds. A job tried again starts from
 * the batch's own bookmark, and two jobs of one batch take turns under its
 * row lock.
 */
class BlockBatchJob implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    /**
     * How long one job works before it hands on, in seconds.
     */
    public const WORK_SECONDS = 60;

    /**
     * How long it waits, in seconds, after rows it needed were locked.
     */
    public const LOCKED_DELAY = 60;

    public int $tries = 3;

    public int $timeout = 300;

    /**
     * @param  string  $source  the consent records' source; who asked is read from the batch, so the payload a failed
     *                          job leaves holds no name or address
     */
    public function __construct(public int $batchId, public bool $undo, public string $source)
    {
        $this->onConnection(config('campaigns.queue.connection'));
        $this->onQueue(config('campaigns.queue.name'));
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [30, 120];
    }

    public function handle(BlockByFilterAction $block, UndoBlockBatchAction $undo): void
    {
        $batch = BlockBatch::query()->find($this->batchId);

        if ($batch === null) {
            return;
        }

        $until = microtime(true) + static::WORK_SECONDS;
        $by = $this->undo ? $batch->undone_by : $batch->by;
        $context = new ConsentContext($this->source, meta: $by === null ? [] : ['by' => $by]);

        try {
            $more = $this->undo ? $undo->run($batch, $context, $until) : $block->run($batch, $context, $until);
        } catch (DeadlockException) {
            // A freeze holds its recipients' rows until it commits, which
            // may take minutes: the chunk rolled back, so it waits its turn
            // as a job of its own rather than spending this one's tries.
            static::dispatch($this->batchId, $this->undo, $this->source)->delay(static::LOCKED_DELAY);

            return;
        }

        if ($more) {
            static::dispatch($this->batchId, $this->undo, $this->source);
        }
    }

    /**
     * Notes on the batch why it stopped. The same block, or its undo, asked
     * for again carries on from there.
     */
    public function failed(?Throwable $exception = null): void
    {
        $batch = BlockBatch::query()->find($this->batchId);

        if ($batch !== null && $exception !== null) {
            $batch->fail($exception);
        }
    }
}
