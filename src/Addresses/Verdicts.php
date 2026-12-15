<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Addresses;

use Illuminate\Database\Eloquent\Builder;
use Mozex\Campaigns\Enums\AddressState;
use Mozex\Campaigns\Enums\AddressVerdict;
use Mozex\Campaigns\Enums\DomainState;
use Mozex\Campaigns\Models\Domain;
use Mozex\Campaigns\Models\Subscriber;
use Mozex\Campaigns\Support\Stubs;

/**
 * The verdict on an address, defined once for rows in hand and once for a
 * query, side by side so the two can't drift. Nothing is stored: it follows
 * from the facts the address check keeps, so a changed rule judges everyone
 * again without a lookup.
 *
 * In hand it has two halves, put together by combined(): what the address's
 * own row says (ofAddress()) and what its domain's does (ofDomain()). Both
 * read plain rows as the database wrote them, and a pass over many people
 * asks for each domain's half once, since a model for each row costs more
 * than the verdict.
 *
 * An address no check has read is unchecked whatever its domain, and so is
 * every address in an app that hasn't run the 1.1 migration. A domain
 * nothing was told about counts against nobody.
 */
class Verdicts
{
    /**
     * The subscriber's columns ofAddress() reads.
     */
    public const ADDRESS_COLUMNS = ['address_state', 'address_checked_at'];

    /**
     * The domain's columns ofDomain() and reasons() read.
     */
    public const DOMAIN_COLUMNS = ['state', 'reason', 'private_mx', 'throwaway', 'parked', 'typo_of'];

    /**
     * The domain states nothing can be delivered to.
     */
    protected const DEAD = [DomainState::Dead->value, DomainState::Reserved->value];

    /**
     * The domain states that go with bounces.
     */
    protected const DOUBTFUL = [DomainState::AddressOnly->value, DomainState::DeadOnce->value];

    /**
     * What the address's own row says, on a domain nothing is known against.
     *
     * @param  object  $row  holding ADDRESS_COLUMNS
     */
    public static function ofAddress(object $row): AddressVerdict
    {
        return match (true) {
            ($row->address_checked_at ?? null) === null => AddressVerdict::Unchecked,
            $row->address_state === AddressState::Fail->value => AddressVerdict::Undeliverable,
            $row->address_state === AddressState::Warn->value => AddressVerdict::Risky,
            default => AddressVerdict::Unknown,
        };
    }

    /**
     * What the domain does to the addresses on it: undeliverable, risky, or
     * unknown when there is nothing against it.
     *
     * @param  ?object  $domain  holding DOMAIN_COLUMNS, or null for a domain with no row
     */
    public static function ofDomain(?object $domain): AddressVerdict
    {
        return match (true) {
            $domain === null => AddressVerdict::Unknown,
            in_array($domain->state, static::DEAD, true) => AddressVerdict::Undeliverable,
            in_array($domain->state, static::DOUBTFUL, true),
            (bool) $domain->private_mx,
            $domain->throwaway !== null,
            (bool) $domain->parked => AddressVerdict::Risky,
            default => AddressVerdict::Unknown,
        };
    }

    /**
     * The verdict on an address from its own half and its domain's. Mail
     * that arrived outweighs a doubtful domain, never a dead one.
     */
    public static function combined(AddressVerdict $address, AddressVerdict $domain): AddressVerdict
    {
        return match (true) {
            $address === AddressVerdict::Unchecked => AddressVerdict::Unchecked,
            $address === AddressVerdict::Undeliverable || $domain === AddressVerdict::Undeliverable => AddressVerdict::Undeliverable,
            $address === AddressVerdict::Proven => AddressVerdict::Proven,
            $domain === AddressVerdict::Risky => AddressVerdict::Risky,
            default => $address,
        };
    }

    /**
     * Why, as short keys: the address checks' own, then the domain's. Empty
     * when nothing is against the address.
     *
     * @param  list<string>  $address  the subscriber's address_reasons
     * @param  ?object  $domain  holding DOMAIN_COLUMNS
     * @return list<string>
     */
    public static function reasons(array $address, ?object $domain): array
    {
        if ($domain === null) {
            return $address;
        }

        $dead = in_array($domain->state, [DomainState::Dead->value, DomainState::DeadOnce->value], true);

        return array_values(array_unique(array_filter([
            ...$address,
            in_array($domain->state, [...static::DEAD, ...static::DOUBTFUL], true) ? $domain->state : null,
            $dead ? $domain->reason : null,
            $domain->private_mx ? 'private_mx' : null,
            $domain->throwaway !== null ? 'throwaway' : null,
            $domain->parked ? 'parked' : null,
            $domain->typo_of !== null ? 'typo' : null,
        ], is_string(...))));
    }

    /**
     * Each subscriber's verdict by id, with its reasons, when a check last
     * read the address and what its domain was probably meant to be. Their
     * domains are read in one query.
     *
     * @param  iterable<Subscriber>  $subscribers
     * @return array<int, array{verdict: AddressVerdict, reasons: list<string>, checked_at: ?string, typo_of: ?string}>
     */
    public static function of(iterable $subscribers): array
    {
        $subscribers = collect($subscribers);
        $migrated = Stubs::ran('1.1');
        $domains = $migrated ? static::domains(array_values($subscribers->pluck('domain')->filter()->unique()->all())) : [];
        $verdicts = [];

        foreach ($subscribers as $subscriber) {
            $domain = $migrated ? $domains[$subscriber->domain] ?? null : null;
            $verdict = static::combined(static::ofAddress((object) $subscriber->getAttributes()), static::ofDomain($domain));
            $checked = $verdict !== AddressVerdict::Unchecked;

            $verdicts[$subscriber->id] = [
                'verdict' => $verdict,
                'reasons' => $checked ? static::reasons($subscriber->address_reasons ?? [], $domain) : [],
                'checked_at' => $checked ? $subscriber->address_checked_at?->toIso8601String() : null,
                'typo_of' => $checked ? $domain?->typo_of : null,
            ];
        }

        return $verdicts;
    }

    /**
     * The domains' rows as ofDomain() and reasons() read them, by name.
     *
     * @param  list<string>  $names  as many as one query may bind
     * @return array<string, object>
     */
    public static function domains(array $names): array
    {
        return $names === [] ? [] : Domain::query()->toBase()->select(['domain', ...static::DOMAIN_COLUMNS])->whereIn('domain', $names)->get()->keyBy('domain')->all();
    }

    /**
     * Keeps the subscribers with this verdict.
     *
     * @template TBuilder of Builder<Subscriber>
     *
     * @param  TBuilder  $query
     * @return TBuilder
     */
    public static function where(Builder $query, AddressVerdict $verdict): Builder
    {
        $state = $query->qualifyColumn('address_state');
        $checked = $query->qualifyColumn('address_checked_at');
        $nobody = fn (): Builder => $query->whereRaw('1 = 0');

        if (! Stubs::ran('1.1', $query->getModel()->getConnection())) {
            return $verdict === AddressVerdict::Unchecked ? $query : $nobody();
        }

        // A state is compared with its absence said apart: NULL is neither
        // equal nor unequal to anything.
        return match ($verdict) {
            AddressVerdict::Unchecked => $query->whereNull($checked),
            AddressVerdict::Undeliverable => $query
                ->whereNotNull($checked)
                ->where(fn (Builder $query): Builder => $query
                    ->where($state, AddressState::Fail)
                    ->orWhereExists(static::onDomain(static::DEAD))),
            AddressVerdict::Risky => $query
                ->whereNotNull($checked)
                ->where(fn (Builder $query): Builder => $query->whereNull($state)->orWhere($state, '!=', AddressState::Fail))
                ->whereNotExists(static::onDomain(static::DEAD))
                ->where(fn (Builder $query): Builder => $query
                    ->where($state, AddressState::Warn)
                    ->orWhereExists(static::onDomain(static::DOUBTFUL, marked: true))),
            AddressVerdict::Unknown => $query
                ->whereNotNull($checked)
                ->where(fn (Builder $query): Builder => $query->whereNull($state)->orWhere($state, AddressState::Pass))
                ->whereNotExists(static::onDomain([...static::DEAD, ...static::DOUBTFUL], marked: true)),
            // Nothing proves an address yet.
            AddressVerdict::Proven, AddressVerdict::Likely => $nobody(),
        };
    }

    /**
     * The row of the subscriber's domain, when it is in one of the states
     * or, with $marked, carries a mark that goes with bounces.
     *
     * @param  list<string>  $states
     * @return Builder<Domain>
     */
    protected static function onDomain(array $states, bool $marked = false): Builder
    {
        return Domain::query()
            ->selectRaw('1')
            ->whereColumn('campaign_domains.domain', 'campaign_subscribers.domain')
            ->where(fn (Builder $query): Builder => $query
                ->whereIn('campaign_domains.state', $states)
                ->when($marked, fn (Builder $query): Builder => $query
                    ->orWhere('campaign_domains.private_mx', true)
                    ->orWhereNotNull('campaign_domains.throwaway')
                    ->orWhere('campaign_domains.parked', true)));
    }
}
