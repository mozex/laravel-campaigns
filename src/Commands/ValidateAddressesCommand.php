<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Commands;

use Illuminate\Console\Command;
use Mozex\Campaigns\Actions\AskValidatorAction;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Models\Subscriber;
use Mozex\Campaigns\Sending\Drivers\DriverManager;
use Mozex\Campaigns\Support\Stubs;

/**
 * Asks the paid validation service about the people a person approved
 * (validate_addresses), printing how many, never whom. The schedule runs it
 * every minute while a service is set; with nothing approved it does
 * nothing, and it has no dry run, since the approval had one.
 */
class ValidateAddressesCommand extends Command
{
    /**
     * How long one turn asks, in seconds: the next minute's goes on.
     */
    public const SECONDS = 50;

    protected $signature = 'campaigns:validate-addresses';

    protected $description = 'Ask the validation service about the addresses a person approved';

    public function handle(AskValidatorAction $action, DriverManager $drivers): int
    {
        if (! Stubs::ran('1.2', (new Subscriber)->getConnection())) {
            $this->line(CampaignsException::validationNeedsMigration()->getMessage());

            return self::SUCCESS;
        }

        try {
            $validator = $drivers->validator();

            if ($validator === null) {
                $this->line(CampaignsException::validationOff()->getMessage());

                return self::SUCCESS;
            }

            $worked = $action->execute($validator, static::SECONDS);
        } catch (CampaignsException $exception) {
            report($exception);
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        if ($worked === null) {
            $this->line('Nothing to ask now.');

            return self::SUCCESS;
        }

        ['run' => $run, 'asked' => $asked] = $worked;
        $this->line("Run {$run->id}: asked about {$asked} people, {$run->asked} of {$run->people} so far ({$run->status()->value}).");

        if ($run->error !== null) {
            $this->error($run->error);

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
