<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Addresses;

use Closure;
use Mozex\Campaigns\Enums\AddressVerdict;
use Mozex\Campaigns\Enums\DomainState;
use Mozex\Campaigns\Enums\MailboxProvider;
use Mozex\Campaigns\Models\Domain;
use Mozex\Campaigns\Models\Subscriber;
use Mozex\Campaigns\Support\Stubs;

/**
 * What an email to each of many people risks, for a pass over plain rows:
 * the preview, the forecast, the freeze and one person's answer read it
 * here, so the numbers a person approves are the ones the freeze keeps.
 *
 * load() reads the domains of a chunk's rows not met before, in one query;
 * of() then asks the database nothing. The domains' facts and the risks are
 * shared between everyone they are alike for, so what is held grows with
 * the domains' names alone.
 *
 * It takes a row's facts as they stand, as the verdict's query does
 * (Verdicts::where()); only a list's health also holds each against the
 * address itself, and calls one a query changed unchecked.
 */
class Risks
{
    /**
     * The states of a domain that takes no mail, or said once it doesn't.
     */
    protected const NO_MAIL = [DomainState::Dead->value, DomainState::DeadOnce->value, DomainState::Reserved->value];

    /**
     * Domains asked for at a time.
     */
    protected const DOMAIN_CHUNK = 500;

    /**
     * The facts' key of each domain met, by its name.
     *
     * @var array<array-key, string>
     */
    protected array $domains = [];

    /**
     * Domains' rows, one for all those that say the same.
     *
     * @var array<string, object>
     */
    protected array $facts = [];

    /** @var array<string, Risk> */
    protected array $risks = [];

    protected int $due = 0;

    protected bool $migrated;

    /** @var Closure(object, ?string): AddressVerdict */
    protected Closure $verdict;

    public function __construct(protected BounceRates $rates)
    {
        $this->migrated = Stubs::ran('1.1', (new Subscriber)->getConnection());
        $this->verdict = Verdicts::ofRows();
    }

    /**
     * The subscriber's columns a row must hold beside its email; none in an
     * app that hasn't run the 1.1 migration, where everyone is unchecked.
     *
     * @return list<string>
     */
    public function columns(): array
    {
        return $this->migrated ? ['domain', 'address_reasons', ...Verdicts::addressColumns()] : [];
    }

    /**
     * Reads the domains of these rows that no row before them was on.
     *
     * @param  iterable<object>  $rows
     */
    public function load(iterable $rows): void
    {
        if (! $this->migrated) {
            return;
        }

        $new = [];

        foreach ($rows as $row) {
            $domain = static::domainOf($row);

            if ($domain !== null && ! isset($this->domains[$domain])) {
                $new[$domain] = true;
            }
        }

        $now = now()->format('Y-m-d H:i:s');

        foreach (array_chunk(array_map(strval(...), array_keys($new)), static::DOMAIN_CHUNK) as $names) {
            $found = Domain::query()->toBase()->select(['domain', 'check_after', 'mail_provider', ...Verdicts::DOMAIN_COLUMNS])->whereIn('domain', $names)->get()->keyBy('domain');

            foreach ($names as $name) {
                $domain = $found[$name] ?? null;
                $this->due += (int) ($domain === null || $domain->check_after === null || (string) $domain->check_after <= $now);
                $this->domains[$name] = $domain === null ? '' : $this->keep($domain);
            }
        }
    }

    /**
     * How many of the domains met are due a lookup.
     */
    public function domainsDue(): int
    {
        return $this->due;
    }

    /**
     * @param  object  $row  holding email and columns(), its chunk loaded
     */
    public function of(object $row): Risk
    {
        $provider = MailboxProvider::fromEmail((string) $row->email);

        if (! $this->migrated) {
            return $this->risks[$provider->value] ??= $this->rates->risk($provider, AddressVerdict::Unchecked);
        }

        $key = $this->domains[static::domainOf($row) ?? ''] ?? '';
        $reasons = $row->address_reasons ?? null;
        $domain = $this->facts[$key] ?? null;
        $address = ($this->verdict)($row, $domain->provider ?? null);
        // What is against the address itself, as far as its risk reads it: a
        // likely one's spelling counts once its domain makes it risky.
        $own = in_array($address, [AddressVerdict::Risky, AddressVerdict::Likely], true) ? $reasons.(Verdicts::failedSinceProof($row) ? '|failed' : '').(Verdicts::saidAgainst($row) ? '|validation' : '') : '';

        return $this->risks["{$provider->value}|{$address->value}|{$key}|{$own}"] ??= $this->rates->risk(
            $provider,
            Verdicts::combined($address, Verdicts::ofDomain($domain)),
            Verdicts::reasons(static::decoded($reasons), $domain, $row),
            static::noMail($domain),
        );
    }

    /**
     * The provider whose servers take the row's mail, which the verified
     * order's turns go by: the one its domain's mail servers name (a
     * business domain Google hosts is Gmail's), else the one the address's
     * name says, as the risk has it.
     *
     * @param  object  $row  as of() takes it
     */
    public function turn(object $row, Risk $risk): MailboxProvider
    {
        $mail = $this->facts[$this->domains[static::domainOf($row) ?? ''] ?? '']->mail_provider ?? null;

        return (is_string($mail) ? MailboxProvider::tryFrom($mail) : null) ?? $risk->provider;
    }

    /**
     * The domain beside the address, or for a row from before the 1.1
     * migration, which holds none until a check reads it, the address's own.
     * One a check did read stands as it holds it, as for a query: the
     * verdict decides who is mailed.
     */
    protected static function domainOf(object $row): ?string
    {
        return $row->domain ?? (($row->address_checked_at ?? null) === null ? Address::parse((string) $row->email)->storedDomain() : null);
    }

    /**
     * The domain's state when it says the domain takes no mail, or said so
     * once.
     *
     * @param  ?object  $domain  holding Verdicts::DOMAIN_COLUMNS
     */
    public static function noMail(?object $domain): ?string
    {
        return $domain !== null && in_array($domain->state, static::NO_MAIL, true) ? (string) $domain->state : null;
    }

    /**
     * Keeps the row once for all the domains that say the same, and returns
     * its key.
     */
    protected function keep(object $domain): string
    {
        $key = implode('|', [
            $domain->state, $domain->reason, (int) (bool) $domain->private_mx, $domain->throwaway,
            (int) (bool) $domain->parked, (int) ($domain->typo_of !== null), $domain->provider, $domain->mail_provider,
        ]);

        $this->facts[$key] ??= $domain;

        return $key;
    }

    /**
     * A row's reasons out of the JSON the database keeps them in.
     *
     * @return list<string>
     */
    public static function decoded(mixed $reasons): array
    {
        $decoded = is_string($reasons) ? json_decode($reasons, true) : $reasons;

        return is_array($decoded) ? array_values(array_filter($decoded, is_string(...))) : [];
    }
}
