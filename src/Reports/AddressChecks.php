<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Reports;

use Illuminate\Database\Eloquent\Builder;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Enums\AddressRunStatus;
use Mozex\Campaigns\Models\AddressRun;
use Mozex\Campaigns\Models\Domain;
use Mozex\Campaigns\Models\Subscriber;
use Mozex\Campaigns\Support\Docs;
use Mozex\Campaigns\Support\ShownText;
use Mozex\Campaigns\Support\Stubs;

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

        $last = AddressRun::query()->whereNotNull('finished_at')->orderByDesc('id')->first();

        return $last?->canary_failed === true
            ? 'The last address check stopped looking domains up: the server\'s resolver didn\'t find the mail servers of campaigns.addresses.canary, so it can\'t be trusted. php artisan campaigns:check --network shows what it answers.'.Docs::see(Docs::ADDRESSES)
            : null;
    }
}
