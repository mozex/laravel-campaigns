<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Addresses;

use Closure;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Mozex\Campaigns\Enums\AddressState;
use Mozex\Campaigns\Enums\AddressVerdict;
use Mozex\Campaigns\Enums\DomainState;
use Mozex\Campaigns\Enums\MailboxProvider;
use Mozex\Campaigns\Models\Domain;
use Mozex\Campaigns\Models\Subscriber;
use Mozex\Campaigns\Support\Engagement;
use Mozex\Campaigns\Support\Settings;
use Mozex\Campaigns\Support\Stubs;
use Mozex\Campaigns\Support\Subqueries;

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
 *
 * Mail that reached the address proves it for as long as its provider
 * keeps a mailbox nobody signs in to (campaigns.addresses.proof_months, by
 * the provider its domain's row names, none counting as others), unless a
 * failure about the mailbox came since. Any proof, however old, outweighs
 * a rule about how addresses are spelled, since the address took mail; a
 * domain that takes none outweighs every proof.
 */
class Verdicts
{
    /**
     * The subscriber's columns ofAddress() reads.
     */
    public const ADDRESS_COLUMNS = ['address_state', 'address_checked_at', 'proven_at', 'failed_at', 'real_person_at'];

    /**
     * The domain's columns ofDomain() and reasons() read, and the provider
     * ofAddress() is given.
     */
    public const DOMAIN_COLUMNS = ['state', 'reason', 'private_mx', 'throwaway', 'parked', 'typo_of', 'provider'];

    /**
     * Months of proof when the config gives none.
     */
    protected const PROOF_MONTHS = 12;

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
     * @param  object  $row  holding ADDRESS_COLUMNS, as the database gives them or as about to be written
     * @param  ?string  $provider  the provider its domain's row names (campaign_domains.provider); null for none
     */
    public static function ofAddress(object $row, ?string $provider = null): AddressVerdict
    {
        return static::ofRows()($row, $provider);
    }

    /**
     * ofAddress() for a pass over many rows, with each provider's proof
     * cutoff worked out once: working it out per row cost more than the
     * rest of the verdict.
     *
     * @return Closure(object, ?string): AddressVerdict
     */
    public static function ofRows(): Closure
    {
        $since = [];

        return function (object $row, ?string $provider) use (&$since): AddressVerdict {
            $state = $row->address_state ?? null;
            $state = $state instanceof AddressState ? $state->value : $state;
            $proven = static::date($row->proven_at ?? null);

            return match (true) {
                ($row->address_checked_at ?? null) === null => AddressVerdict::Unchecked,
                $state === AddressState::Fail->value && $proven === null => AddressVerdict::Undeliverable,
                $proven !== null && ! static::failedSinceProof($row) && $proven >= ($since[$provider ?? ''] ??= static::provenSince($provider)) => AddressVerdict::Proven,
                $state === AddressState::Warn->value, $state === AddressState::Fail->value, static::failedSinceProof($row) => AddressVerdict::Risky,
                ($row->real_person_at ?? null) !== null => AddressVerdict::Likely,
                default => AddressVerdict::Unknown,
            };
        };
    }

    /**
     * Whether a failure about the mailbox came since the last proof, or with
     * none: failedSince() for a row in hand.
     *
     * @param  object  $row  holding ADDRESS_COLUMNS
     */
    public static function failedSinceProof(object $row): bool
    {
        $failed = static::date($row->failed_at ?? null);

        if ($failed === null) {
            return false;
        }

        $proven = static::date($row->proven_at ?? null);

        return $proven === null || $failed >= $proven;
    }

    /**
     * Since when mail must have reached an address on the provider's
     * domains to prove it now, as the database writes a date.
     */
    public static function provenSince(?string $provider): string
    {
        return Engagement::today()->subMonthsNoOverflow(static::proofMonths()[$provider ?? MailboxProvider::Other->value] ?? static::PROOF_MONTHS)->format('Y-m-d H:i:s');
    }

    /**
     * How many months proof lasts, by provider, every provider named.
     *
     * @return array<string, int>
     */
    public static function proofMonths(): array
    {
        $configured = (array) config('campaigns.addresses.proof_months');
        $others = is_numeric($configured[MailboxProvider::Other->value] ?? null) ? max(0, (int) $configured[MailboxProvider::Other->value]) : static::PROOF_MONTHS;
        $months = [];

        foreach (MailboxProvider::cases() as $provider) {
            $value = $configured[$provider->value] ?? null;
            $months[$provider->value] = is_numeric($value) ? max(0, (int) $value) : $others;
        }

        return $months;
    }

    /**
     * A date as the database writes one, so dates compare as text: a row's
     * own, or a date about to be written.
     */
    protected static function date(mixed $value): ?string
    {
        return match (true) {
            $value instanceof DateTimeInterface => $value->format('Y-m-d H:i:s'),
            is_string($value) && $value !== '' => substr($value, 0, 19),
            default => null,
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
     * Why, as short keys: the address checks' own, a failure about the
     * mailbox since the last proof, then the domain's. Empty when nothing is
     * against the address.
     *
     * @param  list<string>  $address  the subscriber's address_reasons
     * @param  ?object  $domain  holding DOMAIN_COLUMNS
     * @param  ?object  $row  holding ADDRESS_COLUMNS
     * @return list<string>
     */
    public static function reasons(array $address, ?object $domain, ?object $row = null): array
    {
        if ($row !== null && static::failedSinceProof($row)) {
            $address = [...$address, 'failed'];
        }

        if ($domain === null) {
            return array_values(array_unique($address));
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
            $row = (object) $subscriber->getAttributes();
            $verdict = static::combined(static::ofAddress($row, $domain->provider ?? null), static::ofDomain($domain));
            $checked = $verdict !== AddressVerdict::Unchecked;

            $verdicts[$subscriber->id] = [
                'verdict' => $verdict,
                'reasons' => $checked ? static::reasons($subscriber->address_reasons ?? [], $domain, $row) : [],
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
        return static::whereAny($query, [$verdict]);
    }

    /**
     * Keeps the subscribers with any of these verdicts. The verdicts follow
     * one another down a tree (unchecked, then undeliverable, then proven,
     * then risky, then the rest), so what several share is asked once: a
     * query with each one's where() put side by side asks the domain's row
     * over and over, and on MySQL took longer than a request.
     *
     * @template TBuilder of Builder<Subscriber>
     *
     * @param  TBuilder  $query
     * @param  list<AddressVerdict>  $verdicts
     * @return TBuilder
     */
    public static function whereAny(Builder $query, array $verdicts): Builder
    {
        $has = fn (AddressVerdict ...$any): bool => array_intersect(array_column($any, 'value'), array_column($verdicts, 'value')) !== [];

        if (! Stubs::ran('1.1', $query->getModel()->getConnection())) {
            return $has(AddressVerdict::Unchecked) ? $query : $query->whereRaw('1 = 0');
        }

        $checked = $query->qualifyColumn('address_checked_at');

        /** @var list<Closure(Builder<Subscriber>): Builder<Subscriber>> $branches */
        $branches = [];

        if ($has(AddressVerdict::Unchecked)) {
            $branches[] = fn (Builder $query): Builder => $query->whereNull($checked);
        }

        if ($has(AddressVerdict::Undeliverable)) {
            $branches[] = fn (Builder $query): Builder => $query->whereNotNull($checked)
                ->where(fn (Builder $query): Builder => static::failsByItself($query)->orWhereExists(static::onDomain(static::DEAD)));
        }

        if ($has(AddressVerdict::Proven, AddressVerdict::Risky, AddressVerdict::Likely, AddressVerdict::Unknown)) {
            $branches[] = fn (Builder $query): Builder => static::deliverable($query->whereNotNull($checked), $has);
        }

        if ($branches === []) {
            return $query->whereRaw('1 = 0');
        }

        // One alone stays at the top, as each verdict's own query has it.
        if (count($branches) === 1) {
            return $branches[0]($query);
        }

        return $query->where(function (Builder $query) use ($branches): void {
            foreach ($branches as $branch) {
                $query->orWhere($branch);
            }
        });
    }

    /**
     * A checked address no mail is known not to reach, with the verdicts
     * asked among proven, risky, likely and unknown.
     *
     * @param  Builder<Subscriber>  $query
     * @param  Closure(AddressVerdict...): bool  $has
     * @return Builder<Subscriber>
     */
    protected static function deliverable(Builder $query, Closure $has): Builder
    {
        Subqueries::none($query, static::onDomain(static::DEAD))->where(fn (Builder $query): Builder => static::notFailingByItself($query));

        $proven = $has(AddressVerdict::Proven);
        $rest = $has(AddressVerdict::Risky, AddressVerdict::Likely, AddressVerdict::Unknown);

        if (! $rest) {
            return static::proven($query);
        }

        $unproven = fn (Builder $query): Builder => static::unproven($query->where(fn (Builder $query): Builder => static::notProven($query)), $has);

        return $proven
            ? $query->where(fn (Builder $query): Builder => $query->where(fn (Builder $query): Builder => static::proven($query))->orWhere($unproven))
            : $unproven($query);
    }

    /**
     * An address mail hasn't proven, with the verdicts asked among risky,
     * likely and unknown.
     *
     * @param  Builder<Subscriber>  $query
     * @param  Closure(AddressVerdict...): bool  $has
     * @return Builder<Subscriber>
     */
    protected static function unproven(Builder $query, Closure $has): Builder
    {
        $state = $query->qualifyColumn('address_state');
        $risky = $has(AddressVerdict::Risky);
        $likely = $has(AddressVerdict::Likely);
        $unknown = $has(AddressVerdict::Unknown);

        $against = fn (Builder $query): Builder => $query
            ->whereIn($state, [AddressState::Warn, AddressState::Fail])
            ->orWhere(fn (Builder $query): Builder => static::failedSince($query))
            ->orWhereExists(static::onDomain(static::DOUBTFUL, marked: true));

        // Nothing against it: its state passed, or no check said anything.
        // A state is compared with its absence said apart, since NULL is
        // neither equal nor unequal to anything.
        $clear = function (Builder $query) use ($state, $likely, $unknown): Builder {
            $query->where(fn (Builder $query): Builder => $query->whereNull($state)->orWhere($state, AddressState::Pass))
                ->where(fn (Builder $query): Builder => static::notFailedSince($query));
            Subqueries::none($query, static::onDomain([...static::DEAD, ...static::DOUBTFUL], marked: true));

            return match (true) {
                $likely && $unknown => $query,
                $likely => $query->whereNotNull($query->qualifyColumn('real_person_at')),
                default => $query->whereNull($query->qualifyColumn('real_person_at')),
            };
        };

        return match (true) {
            ! $likely && ! $unknown => $query->where($against),
            ! $risky => $clear($query),
            default => $query->where(fn (Builder $query): Builder => $query->where($against)->orWhere($clear)),
        };
    }

    /**
     * Whether campaigns leave out the undeliverable: the app's setting is
     * on (addresses.leave_out_undeliverable), and its 1.1 migration has run,
     * before which nobody has a verdict.
     */
    public static function leavesOut(): bool
    {
        return Settings::value('addresses.leave_out_undeliverable') === true && Stubs::ran('1.1', (new Subscriber)->getConnection());
    }

    /**
     * Whether no mail can reach the subscriber's address.
     */
    public static function isUndeliverable(Subscriber $subscriber): bool
    {
        if (! Stubs::ran('1.1', $subscriber->getConnection())) {
            return false;
        }

        $domain = $subscriber->domain === null ? null : static::domains([$subscriber->domain])[$subscriber->domain] ?? null;

        return static::combined(
            static::ofAddress((object) $subscriber->getAttributes(), $domain->provider ?? null),
            static::ofDomain($domain),
        ) === AddressVerdict::Undeliverable;
    }

    /**
     * Keeps everyone where() doesn't find undeliverable.
     *
     * @template TBuilder of Builder<Subscriber>
     *
     * @param  TBuilder  $query
     * @return TBuilder
     */
    public static function whereNotUndeliverable(Builder $query): Builder
    {
        if (! Stubs::ran('1.1', $query->getModel()->getConnection())) {
            return $query;
        }

        $checked = $query->qualifyColumn('address_checked_at');

        return Subqueries::none(
            $query->where(fn (Builder $query): Builder => static::notFailingByItself($query)->orWhereNull($checked)),
            static::onDomain(static::DEAD)->whereNotNull($checked),
        );
    }

    /**
     * An address its own text rules out, with no mail that reached it.
     *
     * @param  Builder<Subscriber>  $query
     * @return Builder<Subscriber>
     */
    protected static function failsByItself(Builder $query): Builder
    {
        return $query->where(fn (Builder $query): Builder => $query
            ->where($query->qualifyColumn('address_state'), AddressState::Fail)
            ->whereNull($query->qualifyColumn('proven_at')));
    }

    /**
     * @param  Builder<Subscriber>  $query
     * @return Builder<Subscriber>
     */
    protected static function notFailingByItself(Builder $query): Builder
    {
        $state = $query->qualifyColumn('address_state');

        return $query->whereNull($state)
            ->orWhere($state, '!=', AddressState::Fail)
            ->orWhereNotNull($query->qualifyColumn('proven_at'));
    }

    /**
     * A failure about the mailbox since the last proof, or with none.
     *
     * @param  Builder<Subscriber>  $query
     * @return Builder<Subscriber>
     */
    protected static function failedSince(Builder $query): Builder
    {
        $failed = $query->qualifyColumn('failed_at');
        $proven = $query->qualifyColumn('proven_at');

        return $query->whereNotNull($failed)
            ->where(fn (Builder $query): Builder => $query->whereNull($proven)->orWhereColumn($failed, '>=', $proven));
    }

    /**
     * @param  Builder<Subscriber>  $query
     * @return Builder<Subscriber>
     */
    protected static function notFailedSince(Builder $query): Builder
    {
        $failed = $query->qualifyColumn('failed_at');
        $proven = $query->qualifyColumn('proven_at');

        return $query->whereNull($failed)
            ->orWhere(fn (Builder $query): Builder => $query->whereNotNull($proven)->whereColumn($failed, '<', $proven));
    }

    /**
     * Mail reached the address within its provider's proof lifetime, with
     * no failure about the mailbox since. The providers that keep proof
     * equally long are asked together, through the domain's row; others,
     * and an address whose domain has no row, take the others' lifetime.
     *
     * @param  Builder<Subscriber>  $query
     * @return Builder<Subscriber>
     */
    protected static function proven(Builder $query): Builder
    {
        $proven = $query->qualifyColumn('proven_at');

        return $query->whereNotNull($proven)
            ->where(fn (Builder $query): Builder => static::notFailedSince($query))
            ->where(function (Builder $query) use ($proven): void {
                foreach (static::lifetimes() as ['since' => $since, 'providers' => $providers, 'others' => $others]) {
                    $query->orWhere(fn (Builder $query): Builder => $query
                        ->where($proven, '>=', $since)
                        ->when(
                            $others,
                            fn (Builder $query): Builder => Subqueries::none($query, static::ofProviders(static::namedApart($providers))),
                            fn (Builder $query): Builder => $query->whereExists(static::ofProviders($providers)),
                        ));
                }
            });
    }

    /**
     * Anything but proven(), said without a NOT over a column that may be
     * NULL.
     *
     * @param  Builder<Subscriber>  $query
     * @return Builder<Subscriber>
     */
    protected static function notProven(Builder $query): Builder
    {
        $proven = $query->qualifyColumn('proven_at');

        return $query->whereNull($proven)
            ->orWhere(fn (Builder $query): Builder => static::failedSince($query))
            ->orWhere(function (Builder $query) use ($proven): void {
                foreach (static::lifetimes() as ['since' => $since, 'providers' => $providers, 'others' => $others]) {
                    $query->where(fn (Builder $query): Builder => $query
                        ->where($proven, '<', $since)
                        ->when(
                            $others,
                            fn (Builder $query): Builder => $query->orWhereExists(static::ofProviders(static::namedApart($providers))),
                            fn (Builder $query): Builder => $query->orWhereNotExists(static::ofProviders($providers)),
                        ));
                }
            });
    }

    /**
     * The providers grouped by how long proof lasts on them, with since
     * when that is and whether the group holds the others (no provider
     * named, or no domain row).
     *
     * @return list<array{since: string, providers: list<string>, others: bool}>
     */
    protected static function lifetimes(): array
    {
        $groups = [];

        foreach (static::proofMonths() as $provider => $months) {
            $groups[$months]['providers'][] = $provider;
            $groups[$months]['others'] = ($groups[$months]['others'] ?? false) || $provider === MailboxProvider::Other->value;
        }

        return array_map(fn (int $months, array $group): array => [
            'since' => Engagement::today()->subMonthsNoOverflow($months)->format('Y-m-d H:i:s'),
            'providers' => $group['providers'],
            'others' => $group['others'],
        ], array_keys($groups), array_values($groups));
    }

    /**
     * The providers a domain's row names that aren't among these.
     *
     * @param  list<string>  $providers
     * @return list<string>
     */
    protected static function namedApart(array $providers): array
    {
        return array_values(array_diff(array_column(MailboxProvider::cases(), 'value'), [...$providers, MailboxProvider::Other->value]));
    }

    /**
     * The row of the subscriber's domain when it names one of these
     * providers.
     *
     * @param  list<string>  $providers
     * @return Builder<Domain>
     */
    protected static function ofProviders(array $providers): Builder
    {
        return Domain::query()
            ->selectRaw('1')
            ->whereColumn('campaign_domains.domain', 'campaign_subscribers.domain')
            ->whereIn('campaign_domains.provider', $providers === [] ? [''] : $providers);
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
