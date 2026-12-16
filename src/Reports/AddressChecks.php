<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Reports;

use Illuminate\Database\Eloquent\Builder;
use Mozex\Campaigns\Actions\ReadDeliveriesAction;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Contracts\Drivers\ReadsDeliveries;
use Mozex\Campaigns\Enums\AddressRunStatus;
use Mozex\Campaigns\Enums\ValidationRunStatus;
use Mozex\Campaigns\Models\AddressRun;
use Mozex\Campaigns\Models\DeliveryRead;
use Mozex\Campaigns\Models\Domain;
use Mozex\Campaigns\Models\Subscriber;
use Mozex\Campaigns\Models\ValidationRun;
use Mozex\Campaigns\Sending\Drivers\DriverManager;
use Mozex\Campaigns\Support\Docs;
use Mozex\Campaigns\Support\ShownText;
use Mozex\Campaigns\Support\Stubs;
use Throwable;

/**
 * Where the address checks stand: the last run, what waits for the next,
 * and what keeps them from running.
 */
class AddressChecks
{
    /**
     * How much of a failed run's reason is shown.
     */
    public const ERROR_LENGTH = 200;

    /**
     * The latest run that wrote, whoever started it and whomever it was
     * about, or the latest asked for through check_addresses, which the
     * daily run may come after; null when there is none.
     *
     * @return ?array{status: value-of<AddressRunStatus>, since: string, scope: value-of<AddressRun::SCOPES>, newly_undeliverable: int, domains_left: int, canary_failed: bool, error: ?string}
     */
    public static function last(bool $requested = false): ?array
    {
        $run = AddressRun::query()->when($requested, fn (Builder $query): Builder => $query->whereNotNull('requested_at'))->orderByDesc('id')->first();

        return $run === null ? null : static::row($run);
    }

    /**
     * @return array{status: value-of<AddressRunStatus>, since: string, scope: value-of<AddressRun::SCOPES>, newly_undeliverable: int, domains_left: int, canary_failed: bool, error: ?string}
     */
    public static function row(AddressRun $run): array
    {
        return [
            'status' => $run->status()->value,
            'since' => (string) ($run->finished_at ?? $run->started_at ?? $run->requested_at)?->toIso8601String(),
            'scope' => $run->scope,
            'newly_undeliverable' => $run->newly_undeliverable,
            'domains_left' => $run->domains_left,
            'canary_failed' => $run->canary_failed,
            'error' => ShownText::of($run->error, static::ERROR_LENGTH),
        ];
    }

    /**
     * What the overview says of them, or null in an app that hasn't run the
     * 1.1 migration. No domain is known to be due before a first check has
     * made their rows.
     *
     * @return ?array{unchecked: int, domains_due: ?int, last_check: ?array<string, mixed>}
     */
    public static function overview(): ?array
    {
        if (! Stubs::ran('1.1')) {
            return null;
        }

        return [
            'unchecked' => Subscriber::query()->whereNull('address_checked_at')->count(),
            'domains_due' => Domain::query()->exists()
                ? Domain::query()->where(fn (Builder $query): Builder => $query->whereNull('check_after')->orWhere('check_after', '<=', now()))->count()
                : null,
            'last_check' => static::last(),
        ];
    }

    /**
     * The one thing that keeps the checks from saying who can't be reached,
     * or null when nothing does.
     */
    public static function note(): ?string
    {
        if (! Stubs::ran('1.1')) {
            return CampaignsException::addressChecksNotMigrated()->getMessage().' Until then nobody knows which subscribers\' addresses can be reached.'.Docs::see(Docs::ADDRESSES);
        }

        if (! AddressRun::startedByHand()) {
            return 'The daily address check waits for a first run by a person on the server: php artisan campaigns:check-addresses, a dry run, then again with --force once its numbers look right. It finds the addresses no mail can reach.'.Docs::see(Docs::ADDRESSES);
        }

        // Not the read of new addresses, which asks no resolver: the one row
        // about some people that nobody asked for.
        $last = AddressRun::query()
            ->whereNotNull('finished_at')
            ->where(fn (Builder $query): Builder => $query->where('by_hand', true)->orWhereNotNull('requested_at')->orWhere('scope', '!=', AddressRun::AUDIENCE))
            ->orderByDesc('id')
            ->first();

        return $last?->canary_failed === true
            ? 'The last address check stopped looking domains up: the server\'s resolver didn\'t find the mail servers of campaigns.addresses.canary, so it can\'t be trusted. php artisan campaigns:check --network shows what it answers.'.Docs::see(Docs::ADDRESSES)
            : null;
    }

    /**
     * What a paid validation would add while none is set, what it still
     * lacks, or why the last one stopped; null otherwise, and until the
     * first check has run, which costs nothing and comes before it.
     */
    public static function validationNote(): ?string
    {
        if (! Stubs::ran('1.2') || ! AddressRun::startedByHand()) {
            return null;
        }

        try {
            $validator = app(DriverManager::class)->validator();
            $missing = $validator?->missingSetup();
        } catch (CampaignsException $exception) {
            return $exception->getMessage();
        } catch (Throwable $exception) {
            // An app's own class: its message may hold its key.
            return CampaignsException::validatorFailed($exception)->getMessage();
        }

        if ($validator === null) {
            return 'No paid validation of addresses is set (campaigns.addresses.validation.driver). With one, validate_addresses asks a service about the unknown and risky addresses, at a price a person approves each time.'.Docs::see(Docs::EXTRAS);
        }

        if ($missing !== null) {
            return CampaignsException::validationNotSetUp($missing)->getMessage().Docs::see(Docs::EXTRAS);
        }

        $last = ValidationRun::query()->orderByDesc('id')->first();

        return $last?->status() === ValidationRunStatus::Stopped
            ? CampaignsException::validationStopped((string) ShownText::of($last->error, static::ERROR_LENGTH))->getMessage()
            : null;
    }

    /**
     * What the deliveries read would add, or why it doesn't run, once the
     * 1.1 migration ran: evidence domains unset while the active driver can
     * read the app's other mail, set while it can't, or set while a domain
     * waits for its first run by hand. Null otherwise, a driver that could
     * never read it included, since then nothing can be added.
     */
    public static function evidenceNote(): ?string
    {
        if (! Stubs::ran('1.1')) {
            return null;
        }

        $drivers = app(DriverManager::class);
        $name = $drivers->getDefaultDriver();

        // A driver that can't be built has the overview's note already.
        try {
            $driver = $drivers->active();
        } catch (CampaignsException) {
            return null;
        }

        try {
            $domains = ReadDeliveriesAction::domains();
        } catch (CampaignsException $exception) {
            return $exception->getMessage();
        }

        // Every configured driver that reads them, as the command reads
        // them: the active one may send while another still reads.
        $readers = app(ReadDeliveriesAction::class)->readers();
        $missing = DriverManager::missingSetup($driver, ReadsDeliveries::class);

        if ($domains === []) {
            return $readers !== [] || $missing !== null
                ? 'Only campaign mail proves addresses: campaigns.addresses.evidence_domains (CAMPAIGNS_EVIDENCE_DOMAINS) names none of the domains the app\'s other mail goes out through. With them, campaigns:read-deliveries proves every address a sign-in link or receipt reached, so fewer people read as unknown.'.Docs::see(Docs::EXTRAS)
                : null;
        }

        if ($readers !== []) {
            // A domain waits while a driver that reads it has no bookmark.
            $started = DeliveryRead::query()->whereIn('driver', array_keys($readers))->whereIn('domain', $domains)->toBase()->get(['domain'])->countBy('domain');
            $waiting = count(array_filter($domains, fn (string $domain): bool => ($started[$domain] ?? 0) < count($readers)));

            return $waiting > 0
                ? 'The daily deliveries read waits for a first run by a person on the server for '.$waiting.' of the evidence domains: php artisan campaigns:read-deliveries, a dry run, then again with --force once its numbers look right. It proves the addresses the app\'s other mail reached.'.Docs::see(Docs::ADDRESSES)
                : null;
        }

        return CampaignsException::driverLacks($name, ($missing === null
            ? 'can\'t read the app\'s other mail from its service\'s logs'
            : 'doesn\'t read the app\'s other mail until '.$missing).', so campaigns.addresses.evidence_domains proves no address')->getMessage()
            .Docs::see($drivers->page($name) ?? Docs::EXTRAS);
    }
}
