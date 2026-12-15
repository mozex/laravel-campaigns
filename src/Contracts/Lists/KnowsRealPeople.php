<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Contracts\Lists;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * For a list source whose app can tell a real person stands behind a
 * record: they ordered, confirmed a phone number or came back another day.
 * campaigns:sync-list records it on the address, and the address checks
 * read an unproven address with a real person behind it as likely to take
 * mail. Load what it reads in the source's query(), since the sync walks
 * every record.
 */
interface KnowsRealPeople
{
    /**
     * When the app last saw a real person behind the record (the latest
     * order, say), or null.
     */
    public function realPersonAt(Model $record): ?CarbonInterface;
}
