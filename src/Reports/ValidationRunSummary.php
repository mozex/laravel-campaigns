<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Reports;

use Mozex\Campaigns\Models\ValidationRun;
use Mozex\Campaigns\Support\ShownText;

/**
 * A paid validation as the tools answer it (Schemas::validationRun()).
 */
class ValidationRunSummary
{
    /**
     * @return array{id: int, status: string, people: int, asked: int, cost: ?float, by: ?string, created_at: string, updated_at: string, error: ?string}
     */
    public static function of(ValidationRun $run): array
    {
        return [
            'id' => $run->id,
            'status' => $run->status()->value,
            'people' => $run->people,
            'asked' => $run->asked,
            'cost' => $run->cost === null ? null : (float) $run->cost,
            'by' => ShownText::of($run->by),
            'created_at' => $run->created_at->toIso8601String(),
            'updated_at' => $run->updated_at->toIso8601String(),
            'error' => ShownText::of($run->error),
        ];
    }
}
