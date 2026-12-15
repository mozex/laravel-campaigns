<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Reports;

use Mozex\Campaigns\Models\BlockBatch;
use Mozex\Campaigns\Support\ShownText;

/**
 * A block by filter as the tools answer it (Schemas::blockBatch()).
 */
class BlockBatchSummary
{
    /**
     * @return array{id: int, status: string, people: int, blocked: int, unblocked: int, by: ?string, created_at: string, finished_at: ?string, undone_at: ?string, undone_by: ?string, undo_finished_at: ?string, error: ?string}
     */
    public static function of(BlockBatch $batch): array
    {
        return [
            'id' => $batch->id,
            'status' => $batch->status()->value,
            'people' => $batch->people,
            'blocked' => $batch->blocked,
            'unblocked' => $batch->unblocked,
            'by' => ShownText::of($batch->by),
            'created_at' => $batch->created_at->toIso8601String(),
            'finished_at' => $batch->finished_at?->toIso8601String(),
            'undone_at' => $batch->undone_at?->toIso8601String(),
            'undone_by' => ShownText::of($batch->undone_by),
            'undo_finished_at' => $batch->undo_finished_at?->toIso8601String(),
            'error' => ShownText::of($batch->error),
        ];
    }
}
