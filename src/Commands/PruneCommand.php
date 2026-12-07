<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Commands;

use Illuminate\Console\Command;
use Mozex\Campaigns\Actions\PruneEventsAction;
use Mozex\Campaigns\Actions\PruneKeptConsentsAction;
use Mozex\Campaigns\Actions\PruneSignInAction;
use Mozex\Campaigns\Actions\PruneUploadsAction;

class PruneCommand extends Command
{
    protected $signature = 'campaigns:prune';

    protected $description = 'Delete old provider events (freezing finished campaigns\' reports first), spent webhook tokens, expired uploads, the sign-in\'s old records and sign-up consents kept for records that are gone';

    public function handle(PruneEventsAction $events, PruneUploadsAction $uploads, PruneSignInAction $signIn, PruneKeptConsentsAction $kept): int
    {
        $pruned = $events->execute();
        $deletedUploads = $uploads->execute();
        $deletedSignIn = $signIn->execute();
        $deletedKept = $kept->execute();

        $this->info(sprintf(
            'Froze %d campaign reports, deleted %d provider events, %d webhook tokens, %d expired uploads, %d old sign-in records and %d sign-up consents kept for records that are gone.',
            $pruned['frozen'],
            $pruned['events'],
            $pruned['tokens'],
            $deletedUploads,
            $deletedSignIn,
            $deletedKept,
        ));

        return self::SUCCESS;
    }
}
