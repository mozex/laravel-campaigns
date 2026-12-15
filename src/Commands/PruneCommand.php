<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Commands;

use Illuminate\Console\Command;
use Mozex\Campaigns\Actions\PruneAddressRunsAction;
use Mozex\Campaigns\Actions\PruneDomainsAction;
use Mozex\Campaigns\Actions\PruneEventsAction;
use Mozex\Campaigns\Actions\PruneKeptConsentsAction;
use Mozex\Campaigns\Actions\PruneSignInAction;
use Mozex\Campaigns\Actions\PruneUploadsAction;
use Mozex\Campaigns\Support\DatabaseErrors;

class PruneCommand extends Command
{
    protected $signature = 'campaigns:prune';

    protected $description = 'Delete old provider events (freezing finished campaigns\' reports first), spent webhook tokens, expired uploads, the sign-in\'s old records, sign-up consents kept for records that are gone and domains no subscriber is on';

    public function handle(PruneEventsAction $events, PruneUploadsAction $uploads, PruneSignInAction $signIn, PruneKeptConsentsAction $kept, PruneDomainsAction $domains, PruneAddressRunsAction $addressRuns): int
    {
        $pruned = $events->execute();
        $deletedUploads = $uploads->execute();
        $deletedSignIn = $signIn->execute();
        $deletedKept = $kept->execute();
        // Its queries name domains, and a family's names its person.
        $deletedDomains = DatabaseErrors::scrubbed('pruning the domains', fn (): int => $domains->execute());

        $addressRuns->execute();

        $this->info(sprintf(
            'Froze %d campaign reports, deleted %d provider events, %d webhook tokens, %d expired uploads, %d old sign-in records, %d sign-up consents kept for records that are gone and %d domains no subscriber is on.',
            $pruned['frozen'],
            $pruned['events'],
            $pruned['tokens'],
            $deletedUploads,
            $deletedSignIn,
            $deletedKept,
            $deletedDomains,
        ));

        return self::SUCCESS;
    }
}
