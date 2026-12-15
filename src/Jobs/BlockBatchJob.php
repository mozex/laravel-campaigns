<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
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
 * the batch's own bookmark.
 */
class BlockBatchJob implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    /**
     * How long one job works before it hands on, in seconds.
     */
    public const WORK_SECONDS = 60;

    public int $tries = 3;

    public int $timeout = 300;

    /**
     * @param  ConsentContext  $context  who asked, for the consent records; it holds no token
     */
    public function __construct(public int $batchId, public bool $undo, public ConsentContext $context)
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
        $more = $this->undo ? $undo->run($batch, $this->context, $until) : $block->run($batch, $this->context, $until);

        if ($more) {
            static::dispatch($this->batchId, $this->undo, $this->context);
        }
    }

    /**
     * Notes on the batch why it stopped. Its undo, asked for again, carries
     * on from there; the same block asked for again is a new batch of the
     * people this one left.
     */
    public function failed(?Throwable $exception = null): void
    {
        $batch = BlockBatch::query()->find($this->batchId);

        if ($batch !== null && $exception !== null) {
            $batch->fail($exception);
        }
    }
}
