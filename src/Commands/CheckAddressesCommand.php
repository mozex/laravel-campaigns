<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\DeadlockException;
use Mozex\Campaigns\Actions\CheckAddressesAction;
use Mozex\Campaigns\Addresses\AddressScope;
use Mozex\Campaigns\Addresses\CheckResult;
use Mozex\Campaigns\Addresses\Verdicts;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\DatabaseFailedException;
use Mozex\Campaigns\Enums\AddressState;
use Mozex\Campaigns\Enums\AddressVerdict;
use Mozex\Campaigns\Enums\DomainState;
use Mozex\Campaigns\Models\AddressRun;
use Mozex\Campaigns\Models\CampaignList;
use Mozex\Campaigns\Models\Subscriber;
use Mozex\Campaigns\Support\DatabaseErrors;
use Mozex\Campaigns\Support\Stubs;
use Throwable;

/**
 * Checks subscribers' addresses and their domains (CheckAddressesAction),
 * printing how many, never whom or which domain. A dry run, the default,
 * looks everything up and writes nothing.
 *
 * The schedule runs it daily with --force and --scheduled, which does
 * nothing until a person has run it for everyone: what it writes will leave
 * people out of campaigns, so someone reads a dry run first. It also runs
 * it every few minutes with --requested, which reads the addresses that
 * came in since, once that first run was made, and starts a check a person
 * approved through the MCP server; the daily run starts one too, so an app
 * that schedules only that still gets to it.
 */
class CheckAddressesCommand extends Command
{
    protected $signature = 'campaigns:check-addresses
        {--list= : Check only the subscribers on the list with this key}
        {--id= : Check only the subscriber with this id}
        {--scheduled : Run as the daily schedule does: do nothing until someone has run it for everyone with --force}
        {--requested : Read the addresses no check has read yet, looking nothing up, and run the check asked for through the MCP server, when one waits; it writes what it finds}
        {--force : Write what is found; without it nothing is written}';

    protected $description = 'Check which subscribers\' addresses can exist and whose domains take mail';

    public function handle(): int
    {
        $scheduled = (bool) $this->option('scheduled');
        $requested = (bool) $this->option('requested');
        $dryRun = ! $this->option('force');

        if (! Stubs::ran('1.1')) {
            $text = CampaignsException::addressChecksNotMigrated()->getMessage();
            $scheduled || $requested ? $this->line($text) : $this->error($text);

            return $scheduled || $requested ? self::SUCCESS : self::FAILURE;
        }

        $key = $this->text('list');
        $id = $this->text('id');

        if (($key !== null && $id !== null) || (($scheduled || $requested) && ($key !== null || $id !== null))) {
            $this->error($scheduled || $requested ? '--scheduled and --requested take no --list or --id.' : 'Give --list or --id, not both.');

            return self::FAILURE;
        }

        if ($requested) {
            return max($this->readNew(), $this->checkRequested() ?? $this->nothingWaits());
        }

        if ($scheduled) {
            // Whatever became of it, the daily check still runs. Its run
            // writes, so only with --force.
            $asked = $dryRun ? self::SUCCESS : $this->checkRequested() ?? self::SUCCESS;

            if (! AddressRun::startedByHand()) {
                $this->line('Nothing checked: run php artisan campaigns:check-addresses yourself first, then again with --force once its numbers look right. The schedule keeps it up from then on.');

                return $asked;
            }

            return max($asked, $this->check(write: ! $dryRun, scope: AddressScope::everyone(), byHand: false, unseen: true));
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

        return $this->check(
            write: ! $dryRun,
            scope: match (true) {
                $list !== null => AddressScope::list($list),
                $id !== null => AddressScope::subscriber((int) $id),
                default => AddressScope::everyone(),
            },
            byHand: true,
            unseen: false,
        );
    }

    /**
     * Runs the check that was asked for, or returns null when none waits.
     * An app's own audience or check may throw anything, which is reported
     * and ends this check alone.
     */
    protected function checkRequested(): ?int
    {
        $run = AddressRun::claim();

        if ($run === null) {
            return null;
        }

        try {
            return $this->check(write: true, scope: $run->about(), byHand: true, unseen: true, run: $run);
        } catch (Throwable $exception) {
            report($exception);
            rescue(fn () => $run->fail($exception), report: false);
            $this->error('The check that was asked for stopped with an error: '.class_basename($exception).'.');

            return self::FAILURE;
        }
    }

    /**
     * Reads the addresses that came in since the last check, once someone
     * has run it for everyone. What stops it is reported and leaves a check
     * that was asked for to run.
     */
    protected function readNew(): int
    {
        if (! AddressRun::startedByHand()) {
            return self::SUCCESS;
        }

        try {
            $read = DatabaseErrors::scrubbed('reading new addresses', fn (): int => app(CheckAddressesAction::class)->unread());
        } catch (CampaignsException|DeadlockException $exception) {
            report($exception);
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        if ($read > 0) {
            $this->line("Read {$read} new addresses.");
        }

        return self::SUCCESS;
    }

    protected function nothingWaits(): int
    {
        $this->line('No check is waiting.');

        return self::SUCCESS;
    }

    /**
     * @param  bool  $unseen  whether nobody reads what it prints
     */
    protected function check(bool $write, AddressScope $scope, bool $byHand, bool $unseen, ?AddressRun $run = null): int
    {
        try {
            // Built here rather than handed to handle(), so a resolver the
            // config can't name is refused in words like any other setting.
            $result = DatabaseErrors::scrubbed('the address check', fn (): CheckResult => app(CheckAddressesAction::class)->execute(
                write: $write,
                scope: $scope,
                byHand: $byHand,
                run: $run,
                progress: fn (int $done, int $due) => $this->line("Looked up {$done} of {$due} domains."),
            ));
        } catch (CampaignsException|DeadlockException $exception) {
            // The action ends its run itself, once it could be built.
            rescue(fn () => $run?->fail($exception), report: false);

            // A setting it can't use is the operator's to read; a database
            // error goes to the error tracker too, and everything that stops
            // a scheduled run does, since its output is lost.
            if ($unseen || ! $exception instanceof CampaignsException || $exception instanceof DatabaseFailedException) {
                report($exception);
            }

            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->show($result, ! $write);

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

        $this->table(['People not opted out, blocked or sunset', 'Before', 'After'], array_map(
            fn (AddressVerdict $verdict): array => [static::verdictLabel($verdict), $result->verdicts['before'][$verdict->value], $result->verdicts['after'][$verdict->value]],
            AddressVerdict::cases(),
        ));

        if ($result->lists !== []) {
            $this->table(['List', 'People', 'Undeliverable before', 'After', 'At most, after a second check', 'Gmail inbox opted out or blocked', 'Repeats of a Gmail inbox'], array_map(
                fn (string $key, array $list): array => [$key, $list['people'], $list['undeliverable_before'], $list['undeliverable_after'], $list['undeliverable_after'] + $list['unconfirmed'], $list['inbox_stopped'], $list['inbox_repeated']],
                array_map(strval(...), array_keys($result->lists)),
                $result->lists,
            ));
            $this->line('Campaigns '.(Verdicts::leavesOut() ? 'leave the undeliverable out' : 'mail the undeliverable like the rest (addresses.leave_out_undeliverable is off)').'. They also leave out the people in the last two columns: another spelling of their Gmail address opted out or was blocked, or another one gets the campaign already.');
        }

        $this->line("Undeliverable by this run, on any list: {$result->newlyUndeliverable}. On domains that said once they take no mail, which a check 20 hours later confirms or clears: {$result->unconfirmed}.");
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

    protected static function verdictLabel(AddressVerdict $verdict): string
    {
        return match ($verdict) {
            AddressVerdict::Proven => 'Proven: mail reached them not long ago',
            AddressVerdict::Likely => 'Likely: a real person, though no mail proves the address',
            AddressVerdict::Unknown => 'Unknown: nothing for or against them',
            AddressVerdict::Risky => 'Risky: a sign that goes with bounces',
            AddressVerdict::Undeliverable => 'Undeliverable: no mail can reach them',
            AddressVerdict::Unchecked => 'Unchecked',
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
