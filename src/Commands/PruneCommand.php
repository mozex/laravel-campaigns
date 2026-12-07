<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Commands;

use Illuminate\Console\Command;
use Mozex\Campaigns\Actions\PruneEventsAction;
use Mozex\Campaigns\Actions\PruneSignInAction;
use Mozex\Campaigns\Actions\PruneUploadsAction;

class PruneCommand extends Command
{
    protected $signature = 'campaigns:prune';

    protected $description = 'Delete old provider events (freezing finished campaigns\' reports first), spent webhook tokens, expired uploads and the sign-in\'s old records';

    public function handle(PruneEventsAction $events, PruneUploadsAction $uploads, PruneSignInAction $signIn): int
    {
        $pruned = $events->execute();
        $deletedUploads = $uploads->execute();
        $deletedSignIn = $signIn->execute();

        $this->info(sprintf(
            'Froze %d campaign reports, deleted %d provider events, %d webhook tokens, %d expired uploads and %d old sign-in records.',
            $pruned['frozen'],
            $pruned['events'],
            $pruned['tokens'],
            $deletedUploads,
            $deletedSignIn,
        ));

        return self::SUCCESS;
    }
}
