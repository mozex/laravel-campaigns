<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Contracts\Lists;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * For a list source that knows when each record's person was last active in
 * the app (a last sign-in, a last order), so campaigns:sync-list records it
 * as activity: an account active before the package was installed is then
 * never treated as silent. Load what it reads in the source's query()
 * (withMax() on the related table), since the sync walks every record.
 */
interface KnowsLastActivity
{
    /**
     * When the person behind the record was last active, or null.
     */
    public function lastActiveAt(Model $record): ?CarbonInterface;
}
