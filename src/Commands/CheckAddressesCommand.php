<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\DeadlockException;
use Mozex\Campaigns\Actions\CheckAddressesAction;
use Mozex\Campaigns\Addresses\CheckResult;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\DatabaseFailedException;
use Mozex\Campaigns\Enums\AddressState;
use Mozex\Campaigns\Enums\DomainState;
use Mozex\Campaigns\Models\AddressRun;
use Mozex\Campaigns\Models\CampaignList;
use Mozex\Campaigns\Models\Subscriber;
use Mozex\Campaigns\Support\DatabaseErrors;
use Mozex\Campaigns\Support\Stubs;

/**
 * Checks subscribers' addresses and their domains (CheckAddressesAction),
 * printing how many, never whom or which domain. A dry run, the default,
 * looks everything up and writes nothing.
 *
 * The schedule runs it daily with --force and --scheduled, which does
 * nothing until a person has run it for everyone: what it writes will leave
 * people out of campaigns, so someone reads a dry run first.
 */
class CheckAddressesCommand extends Command
{
    protected $signature = 'campaigns:check-addresses
        {--list= : Check only the subscribers on the list with this key}
        {--id= : Check only the subscriber with this id}
        {--scheduled : Run as the daily schedule does: do nothing until someone has run it for everyone with --force}
        {--force : Write what is found; without it nothing is written}';

    protected $description = 'Check which subscribers\' addresses can exist and whose domains take mail';

    public function handle(): int
    {
        $scheduled = (bool) $this->option('scheduled');
        $dryRun = ! $this->option('force');

        if (! Stubs::ran('1.1')) {
            $text = 'The address checks need the 1.1 migration. Run php artisan campaigns:install, then php artisan migrate.';
            $scheduled ? $this->line($text) : $this->error($text);

            return $scheduled ? self::SUCCESS : self::FAILURE;
        }

        if ($scheduled && ! AddressRun::startedByHand()) {
            $this->line('Nothing checked: run php artisan campaigns:check-addresses yourself first, then again with --force once its numbers look right. The schedule keeps it up from then on.');

            return self::SUCCESS;
        }

        $key = $this->text('list');
        $id = $this->text('id');

        if ($key !== null && $id !== null) {
            $this->error('Give --list or --id, not both.');

            return self::FAILURE;
        }

        $list = $key === null ? null : CampaignList::query()->where('key', $key)->first();

        if ($key !== null && $list === null) {
            $this->error(CampaignsException::unknownLists([$key])->getMessage());

            return self::FAILURE;
        }

        // Digits a bigint holds, or PostgreSQL refuses the query.
        if ($id !== null && (preg_match('/\A\d{1,18}\z/', $id) !== 1 || ! Subscriber::query()->whereKey((int) $id)->exists())) {
            $this->error("No subscriber has the id {$id}.");

            return self::FAILURE;
        }

        try {
            // Built here rather than handed to handle(), so a resolver the
            // config can't name is refused in words like any other setting.
            $result = DatabaseErrors::scrubbed('the address check', fn (): CheckResult => app(CheckAddressesAction::class)->execute(
                write: ! $dryRun,
                list: $list,
                subscriberId: $id === null ? null : (int) $id,
                byHand: ! $scheduled,
                progress: fn (int $done, int $due) => $this->line("Looked up {$done} of {$due} domains."),
            ));
        } catch (CampaignsException|DeadlockException $exception) {
            // A setting it can't use is the operator's to read; a database
            // error goes to the error tracker too, and everything that stops
            // a scheduled run does, since its output is lost.
            if ($scheduled || ! $exception instanceof CampaignsException || $exception instanceof DatabaseFailedException) {
                report($exception);
            }

            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->show($result, $dryRun);

        // Nothing was judged on a resolver that can't be trusted, which a
        // monitor should hear about.
        return $result->canaryFailed ? self::FAILURE : self::SUCCESS;
    }

    protected function show(CheckResult $result, bool $dryRun): void
    {
        if ($dryRun) {
            $this->warn('Dry run: nothing was written. Run it again with --force to keep what it found.');
        }

        $this->table(['Addresses', 'Count'], [
            ['Subscribers', $result->people],
            ['Read now (new, changed, or read by other rules before)', $result->read],
            ['  Nothing against them', $result->states[AddressState::Pass->value]],
            ['  A warning sign', $result->states[AddressState::Warn->value]],
            ['  No mailbox can have them', $result->states[AddressState::Fail->value]],
            ...array_map(fn (string $reason, int $count): array => ["    {$reason}", $count], array_keys($result->reasons), $result->reasons),
        ]);

        $this->table(['Domains', 'Domains', 'Subscribers'], [
            ['All of theirs', $result->domains, array_sum(array_column($result->domainStates, 'people'))],
            ...array_map(fn (DomainState $state): array => ['  '.static::label($state), ...array_values($result->domainStates[$state->value])], DomainState::cases()),
            ['  With mail servers on private addresses', ...array_values($result->marks['private_mx'])],
            ['  Throwaway', ...array_values($result->marks['throwaway'])],
            ['  Parked', ...array_values($result->marks['parked'])],
            ['  Probably misspelled', ...array_values($result->marks['typo_of'])],
        ]);

        $this->line("Looked up {$result->lookedUp} domains now".($result->left > 0 ? ", and left {$result->left} that are due." : '.'));

        if ($result->canaryFailed) {
            $canary = config('campaigns.addresses.canary');
            $this->error('The resolver gave no mail servers for '.(is_string($canary) ? $canary : 'the canary').' (campaigns.addresses.canary), so its answers can\'t be trusted and no domain was judged on them. Run php artisan campaigns:check --network to see what it answers.');
        } elseif ($result->left > 0) {
            $this->warn('The time for lookups (campaigns.addresses.minutes) ran out. Run it again, or leave the rest to the daily run.');
        }
    }

    protected static function label(DomainState $state): string
    {
        return match ($state) {
            DomainState::Mail => 'Take mail',
            DomainState::AddressOnly => 'Name no mail server, only an address',
            DomainState::Dead => 'Take no mail, told twice',
            DomainState::DeadOnce => 'Take no mail, told once (a second check confirms it)',
            DomainState::Reserved => 'Reserved names nobody has',
            DomainState::Unknown => 'Not looked up, or no lookup could tell',
        };
    }

    /**
     * An option's value, null when it is missing or blank.
     */
    protected function text(string $option): ?string
    {
        $value = $this->option($option);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
