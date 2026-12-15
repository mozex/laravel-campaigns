<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Contracts\Lists;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * For a list source whose app knows its record's address takes mail: the
 * person confirmed it, used a password reset sent to it, signed in through
 * Google or Apple with it, or replied from it. campaigns:sync-list records
 * it as proof on the address, which the address checks read: a proven
 * address is never left out for its spelling. Load what it reads in the
 * source's query(), since the sync walks every record.
 */
interface KnowsAddressEvidence
{
    /**
     * When the app last had that proof for the address fields() gives for
     * the record, or null: proof of an address it held before, or of a new
     * one waiting for its confirmation while fields() keeps the old, proves
     * nothing about it.
     */
    public function addressProvenAt(Model $record): ?CarbonInterface;
}
