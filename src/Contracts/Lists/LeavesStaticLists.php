<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Contracts\Lists;

use Illuminate\Database\Eloquent\Model;

/**
 * For a list source whose records should also leave the static lists they
 * joined (a newsletter form, an import) when a save makes them ineligible,
 * such as a ban. Leaving a static list is a consent record with no way back
 * but a new sign-up, and not every ineligible record is unwelcome (an
 * account whose address bounced), so the source decides per record.
 */
interface LeavesStaticLists
{
    /**
     * Whether the record, which a save just made ineligible, leaves every
     * static list too.
     */
    public function leavesStaticLists(Model $record): bool;
}
