<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Commands;

use Illuminate\Console\Command;
use Mozex\Campaigns\Actions\RefreshThrowawayDomainsAction;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Support\Stubs;

/**
 * Fetches the list of throwaway domains the address checks read. Scheduled
 * weekly with --force and with no first run by hand: a throwaway domain
 * only ever counts as a warning.
 */
class RefreshThrowawayDomainsCommand extends Command
{
    protected $signature = 'campaigns:refresh-throwaway-domains
        {--force : Use the fetched list; without it nothing is kept}';

    protected $description = 'Fetch the current list of domains that hand out throwaway addresses';

    public function handle(RefreshThrowawayDomainsAction $refresh): int
    {
        // Nothing reads the list until there is somewhere to write what it
        // says.
        if (! Stubs::ran('1.1')) {
            $this->line('Not fetched: the address checks need the 1.1 migration. Run php artisan campaigns:install, then php artisan migrate.');

            return self::SUCCESS;
        }

        $write = (bool) $this->option('force');

        try {
            $result = $refresh->execute($write);
        } catch (CampaignsException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        if (! $write) {
            $this->warn('Dry run: the list in use stays. Run it again with --force to use the fetched one.');
        }

        $this->info("The list in use held {$result['before']} domains, the fetched one holds {$result['after']}.");

        return self::SUCCESS;
    }
}
