<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Commands;

use Illuminate\Console\Command;
use Mozex\Campaigns\Contracts\CampaignDriver;
use Mozex\Campaigns\Sending\Drivers\DriverManager;
use Mozex\Campaigns\Support\NetworkProbes;
use Mozex\Campaigns\Support\RouteProbes;
use Mozex\Campaigns\Support\SetupCheck;
use Mozex\Campaigns\Support\SetupChecks;

/**
 * The setup a campaign needs, read on the server it runs on: the driver and
 * its mailer, the queue, the cache store, the scheduler, the migrations,
 * and the package's routes through the app's own kernel. It exits 1 only
 * when a piece a campaign needs fails; an extra left unset or a risk the
 * app may accept warns. With --network it also fetches the routes through
 * campaigns.url from outside, reads the service's webhooks and tries the
 * resolver the address checks use, which only ever warn. It runs in no
 * deploy by itself.
 */
class CheckCommand extends Command
{
    protected $signature = 'campaigns:check
        {--network : Also fetch the package\'s routes through campaigns.url from outside, read the sending service\'s webhooks and try the resolver the address checks use}';

    protected $description = 'Check the package\'s setup: the driver and its mailer, the queue, the cache store, the scheduler, the migrations and the routes';

    public function handle(DriverManager $drivers, NetworkProbes $network): int
    {
        $name = $drivers->getDefaultDriver();
        $driver = SetupChecks::build($drivers);
        $lines = $driver instanceof CampaignDriver ? SetupChecks::driver($driver, $name) : [$driver];
        $driver = $driver instanceof CampaignDriver ? $driver : null;

        $lines = [...$lines, ...SetupChecks::queue()];
        [$cache, $lastRun] = SetupChecks::cache();
        $lines[] = $cache;
        $lines[] = SetupChecks::scheduler($cache, $lastRun);
        $lines[] = $migrations = SetupChecks::migrations();

        // The pages read the package's tables, which fail every request
        // until they exist.
        $lines = [...$lines, ...($migrations->failed()
            ? [SetupCheck::skip('pages', 'not checked until the migrations have run.')]
            : RouteProbes::pages())];
        $lines[] = SetupChecks::pageLook();
        $lines = [...$lines, ...RouteProbes::server()];

        if ($this->option('network')) {
            $lines = [...$lines, ...$network->run($driver, $name), $network->webhooks($driver, $name), $network->resolver()];
        }

        foreach ($lines as $line) {
            $this->line($line->line());
        }

        $counts = array_count_values(array_map(fn (SetupCheck $line): string => $line->status, $lines));
        $failed = $counts[SetupCheck::FAIL] ?? 0;
        $warnings = $counts[SetupCheck::WARN] ?? 0;

        $this->newLine();
        $this->line(sprintf(
            '%d failed, %d %s, %d ok, %d skipped. %s',
            $failed,
            $warnings,
            $warnings === 1 ? 'warning' : 'warnings',
            $counts[SetupCheck::OK] ?? 0,
            $counts[SetupCheck::SKIP] ?? 0,
            $failed > 0 ? 'Fix what failed before sending a campaign.' : 'Nothing a campaign needs is missing.',
        ));

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
