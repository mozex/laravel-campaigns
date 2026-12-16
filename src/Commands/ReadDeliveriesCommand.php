<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\DeadlockException;
use Mozex\Campaigns\Actions\ReadDeliveriesAction;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Contracts\Drivers\ReadsDeliveries;
use Mozex\Campaigns\Models\Subscriber;
use Mozex\Campaigns\Sending\DeliveriesRead;
use Mozex\Campaigns\Sending\Drivers\DriverManager;
use Mozex\Campaigns\Support\DatabaseErrors;
use Mozex\Campaigns\Support\Stubs;

/**
 * Reads the app's other mail from the sending service's logs and proves the
 * addresses it reached (ReadDeliveriesAction), printing how many, never
 * whom. A dry run, the default, reads everything and writes nothing.
 *
 * The schedule runs it daily with --force and --scheduled, which reads only
 * the domains a person has read once by hand: the first read reaches as far
 * back as the logs do, and someone judges its dry run first. A scheduled
 * run with nothing to read, or no driver that reads it, is quiet.
 */
class ReadDeliveriesCommand extends Command
{
    protected $signature = 'campaigns:read-deliveries
        {domain? : Read only this one of campaigns.addresses.evidence_domains}
        {--id= : Read and write only the subscriber with this id; no bookmark is made or moved}
        {--scheduled : Run as the daily schedule does: read only the domains someone has read with --force}
        {--force : Write what is found; without it nothing is written}';

    protected $description = 'Prove subscribers\' addresses by the app\'s other mail the sending service delivered';

    public function handle(ReadDeliveriesAction $action, DriverManager $drivers): int
    {
        $scheduled = (bool) $this->option('scheduled');
        $dryRun = ! $this->option('force');
        $id = $this->option('id');
        $domain = $this->argument('domain');

        if ($scheduled && ($id !== null || $domain !== null)) {
            $this->error('--scheduled takes no domain or --id.');

            return self::FAILURE;
        }

        if (! Stubs::ran('1.1')) {
            return $this->refuse(CampaignsException::addressChecksNotMigrated()->getMessage(), $scheduled);
        }

        try {
            $domains = ReadDeliveriesAction::domains();
        } catch (CampaignsException $exception) {
            return $this->refuse($exception->getMessage(), $scheduled, report: $scheduled);
        }

        if ($domains === []) {
            return $this->refuse('campaigns.addresses.evidence_domains (CAMPAIGNS_EVIDENCE_DOMAINS) names none of the domains the app\'s other mail is sent through, so there is nothing to read.', $scheduled);
        }

        if (is_string($domain)) {
            $domain = strtolower(trim($domain));

            if (! in_array($domain, $domains, true)) {
                $this->error('That domain isn\'t in campaigns.addresses.evidence_domains: '.implode(', ', $domains).'.');

                return self::FAILURE;
            }

            $domains = [$domain];
        }

        $only = null;

        if ($id !== null) {
            $only = is_numeric($id) ? Subscriber::query()->find((int) $id) : null;

            if ($only === null) {
                $this->error("No subscriber has the id {$id}.");

                return self::FAILURE;
            }
        }

        $readers = $action->readers();

        if ($readers === []) {
            return $this->refuse($this->noReader($drivers), $scheduled);
        }

        try {
            $results = DatabaseErrors::scrubbed('the deliveries read', fn (): array => $action->execute($domains, $readers, $scheduled, $dryRun, $only));
        } catch (CampaignsException|DeadlockException $exception) {
            report($exception);
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        if ($dryRun) {
            $this->warn('Dry run: nothing was written. Run it again with --force to write it.');
        }

        $failed = false;

        foreach ($results as $read) {
            $failed = $this->print($read) || $failed;
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * One driver's read of one domain; whether it failed.
     */
    protected function print(DeliveriesRead $read): bool
    {
        $this->newLine();
        $this->line("<info>{$read->domain}</info> through {$read->driver}");

        if ($read->skipped !== null) {
            $this->line("Not read: {$read->skipped}.");

            return false;
        }

        if ($read->unreadSince !== null && $read->from !== null) {
            $this->warn("Its last read ended {$read->unreadSince->utc()->toDateTimeString()} UTC, further back than the logs reach, so its mail before {$read->from->utc()->toDateTimeString()} UTC wasn't read.");
        }

        $this->table(['Read', 'Count'], [
            ['From', $read->from?->utc()->toDateTimeString() ?? '-'],
            ['Up to', ($read->reached ?? $read->reachedBatch)?->utc()->toDateTimeString() ?? '-'],
            ['Deliveries', $read->delivered],
            ['Bounces that count against an address', $read->bounced],
            ['Other events', $read->other],
            ['Left out: test mode, or campaign and test emails', $read->ignored],
            ['Forwards to a web address', $read->forwards],
            ['Addresses', count($read->addresses)],
            ['Addresses that can\'t be read', $read->unreadable],
            ['Subscribers among them', count($read->matched)],
            ['Proven for the first time', count($read->newlyProven)],
            ['Proof moved later', count($read->proofMoved)],
            ['Bounces recorded', count($read->bounces)],
            ['Domains found dead that mail reached', $read->domainsReopened],
        ]);

        if ($read->stoppedEarly) {
            $this->warn('It stopped after '.ReadDeliveriesAction::RUN_SECONDS.' seconds; the next run carries on from there.');
        }

        if ($read->error === null) {
            return false;
        }

        // To the error tracker too, whoever ran it: a refused key keeps
        // failing every day until someone sees it.
        if ($read->exception !== null) {
            report($read->exception);
        }

        $this->error($read->error);

        return true;
    }

    /**
     * Why no driver reads the app's other mail: the active one's class lacks
     * it, or its settings leave it off.
     */
    protected function noReader(DriverManager $drivers): string
    {
        $name = $drivers->getDefaultDriver();

        try {
            $missing = DriverManager::missingSetup($drivers->active(), ReadsDeliveries::class);
        } catch (CampaignsException $exception) {
            return $exception->getMessage();
        }

        return CampaignsException::driverLacks($name, $missing === null
            ? 'can\'t read the app\'s other mail from its service\'s logs'
            : 'doesn\'t read the app\'s other mail until '.$missing)->getMessage();
    }

    /**
     * A refusal: a scheduled run prints it and succeeds, since an optional
     * extra left unset fails nothing.
     */
    protected function refuse(string $text, bool $scheduled, bool $report = false): int
    {
        if ($scheduled) {
            if ($report) {
                report(new CampaignsException($text));
            }

            $this->line($text);

            return self::SUCCESS;
        }

        $this->error($text);

        return self::FAILURE;
    }
}
