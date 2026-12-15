<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Addresses;

use Carbon\CarbonInterface;
use Closure;
use Mozex\Campaigns\Addresses\Dns\DnsAnswer;
use Mozex\Campaigns\Addresses\Dns\Resolver;
use Mozex\Campaigns\Enums\DomainReason;
use Mozex\Campaigns\Enums\DomainState;
use Mozex\Campaigns\Fetching\PublicAddress;
use Mozex\Campaigns\Models\Domain;
use Mozex\Campaigns\Support\Engagement;

/**
 * Whether domains take mail, read from DNS as a sending server reads it
 * (RFC 5321, RFC 7505): a domain's mail servers (MX) when it names any, and
 * only those; its own address when it names none.
 *
 * A wrong answer here leaves real people out of every campaign, so only
 * what DNS said for certain counts against a domain, and twice: a lookup
 * that failed never does, look() is used only while canaryAnswers(), and
 * settle() takes a second definite answer at least 20 hours after the
 * first before a domain is dead.
 *
 * One instance serves one run, keeping each mail server's answer: most
 * domains share a few.
 */
class DomainCheck
{
    /**
     * How many domains are looked up behind one canary.
     */
    public const BATCH = 200;

    /**
     * A day, in hours, as the freshness counts them: short of 24, so what
     * was checked yesterday is due by today's run.
     */
    public const DAY_HOURS = 20;

    /**
     * The couldn't-tells in a row that make a domain unknown again, when a
     * lookup had told something before.
     */
    public const UNKNOWN_AFTER = 4;

    /**
     * Days during which mail that reached an address on a domain keeps the
     * domain from being found dead: DNS said no twice, but mail went in.
     */
    public const PROVEN_DAYS = 30;

    /**
     * The mail servers looked at and kept, the most preferred first.
     */
    protected const MAX_HOSTS = 10;

    /**
     * Names nobody can register: RFC 2606, RFC 6761 and IANA's list of
     * special-use names. Each covers everything below it.
     */
    protected const RESERVED = [
        'test', 'example', 'invalid', 'localhost', 'local', 'onion', 'alt', 'home.arpa',
        'example.com', 'example.net', 'example.org',
    ];

    /**
     * Each mail server's addresses, once looked up.
     *
     * @var array<string, DnsAnswer>
     */
    protected array $hosts = [];

    public function __construct(protected Resolver $resolver) {}

    /**
     * Whether the resolver works right now: a domain that always has mail
     * servers answers with them. One that can't is answering nothing, or
     * answering wrong, and no domain is judged on its word.
     */
    public function canaryAnswers(): bool
    {
        $canary = config('campaigns.addresses.canary');
        $canary = is_string($canary) && $canary !== '' ? strtolower($canary) : 'gmail.com';
        $hosts = ($this->resolver->mx([$canary])[$canary] ?? null)?->records;

        return $hosts !== null && $hosts !== [] && $hosts !== [''];
    }

    /**
     * Whether nobody can register the domain, so no lookup is needed to
     * know it takes no mail.
     */
    public static function isReserved(string $domain): bool
    {
        return DomainLists::covers(static::RESERVED, $domain);
    }

    /**
     * What DNS says about each domain now. One the time ran out on is left
     * out of the answer.
     *
     * @param  list<string>  $domains
     * @param  Closure(): bool  $outOfTime  asked between lookups
     * @return array<string, DomainFinding>
     */
    public function look(array $domains, Closure $outOfTime): array
    {
        $findings = $open = [];

        foreach ($domains as $domain) {
            if (static::isReserved($domain)) {
                $findings[$domain] = new DomainFinding(DomainState::Reserved, DomainReason::Reserved);
            } else {
                $open[] = $domain;
            }
        }

        foreach (array_chunk($open, max(1, $this->resolver->atOnce())) as $chunk) {
            if ($outOfTime()) {
                break;
            }

            $findings += $this->lookAtOnce($chunk, $outOfTime);
        }

        return $findings;
    }

    /**
     * @param  list<string>  $domains  as many as the resolver looks up side by side
     * @param  Closure(): bool  $outOfTime
     * @return array<string, DomainFinding>
     */
    protected function lookAtOnce(array $domains, Closure $outOfTime): array
    {
        $findings = $servers = $bare = [];

        foreach ($this->resolver->mx($domains) as $domain => $answer) {
            $domain = (string) $domain;

            if ($answer->records === null) {
                $findings[$domain] = static::unknown();
            } elseif ($answer->records === ['']) {
                $findings[$domain] = new DomainFinding(DomainState::Dead, DomainReason::NullMx, hosts: []);
            } elseif ($answer->records !== []) {
                $servers[$domain] = $answer->records;
            } elseif ($answer->missing) {
                $findings[$domain] = new DomainFinding(DomainState::Dead, DomainReason::NoSuchDomain, hosts: []);
            } else {
                $bare[] = $domain;
            }
        }

        if ($bare !== [] && ! $outOfTime()) {
            foreach ($this->resolver->addresses($bare) as $domain => $answer) {
                $findings[(string) $domain] = match (true) {
                    $answer->isUnknown() => static::unknown(),
                    $answer->isNone() => new DomainFinding(DomainState::Dead, $answer->missing ? DomainReason::NoSuchDomain : DomainReason::NoRecords, hosts: []),
                    default => new DomainFinding(DomainState::AddressOnly, hosts: []),
                };
            }
        }

        return $findings + $this->throughServers($servers, $outOfTime);
    }

    /**
     * The domains that name mail servers, each server looked up in the
     * order mail tries them until one has a public address: the next ones
     * change nothing then.
     *
     * @param  array<string, list<string>>  $servers  each domain's
     * @param  Closure(): bool  $outOfTime
     * @return array<string, DomainFinding>
     */
    protected function throughServers(array $servers, Closure $outOfTime): array
    {
        $findings = [];

        for ($turn = 0; $turn < static::MAX_HOSTS && $servers !== []; $turn++) {
            $next = [];

            foreach ($servers as $hosts) {
                if (isset($hosts[$turn]) && ! isset($this->hosts[$hosts[$turn]])) {
                    $next[$hosts[$turn]] = true;
                }
            }

            foreach (array_chunk(array_map(strval(...), array_keys($next)), max(1, $this->resolver->atOnce())) as $chunk) {
                if ($outOfTime()) {
                    return $findings;
                }

                $this->resolve($chunk);
            }

            foreach ($servers as $domain => $hosts) {
                $domain = (string) $domain;
                $kept = array_slice($hosts, 0, static::MAX_HOSTS);

                if (isset($hosts[$turn]) && static::hasPublic($this->hosts[$hosts[$turn]])) {
                    $findings[$domain] = new DomainFinding(DomainState::Mail, hosts: $kept);
                } elseif (! isset($hosts[$turn + 1]) || $turn + 1 === static::MAX_HOSTS) {
                    $findings[$domain] = $this->withoutPublic($hosts, $kept);
                } else {
                    continue;
                }

                unset($servers[$domain]);
            }
        }

        return $findings;
    }

    /**
     * A domain none of whose mail servers has a public address. Servers
     * nobody asked about, or that couldn't all be told, may have one.
     *
     * @param  list<string>  $hosts
     * @param  list<string>  $kept  those looked up
     */
    protected function withoutPublic(array $hosts, array $kept): DomainFinding
    {
        $answers = array_map(fn (string $host): DnsAnswer => $this->hosts[$host], $kept);
        $unsure = array_filter($answers, fn (DnsAnswer $answer): bool => $answer->isUnknown() || $answer->partial);

        if ($unsure !== [] || count($hosts) > count($kept)) {
            return static::unknown($kept);
        }

        $addresses = array_merge(...array_map(fn (DnsAnswer $answer): array => $answer->records ?? [], $answers));

        return match (true) {
            $addresses === [] => new DomainFinding(DomainState::Dead, DomainReason::MxNowhere, hosts: $kept),
            array_filter($addresses, fn (string $address): bool => ! static::isOwnMachine($address)) === [] => new DomainFinding(DomainState::Dead, DomainReason::MxLoopback, hosts: $kept),
            // A private network's own view of a real domain, so only a sign.
            default => new DomainFinding(DomainState::Mail, privateMx: true, hosts: $kept),
        };
    }

    /**
     * @param  list<string>  $hosts
     */
    protected function resolve(array $hosts): void
    {
        $names = [];

        foreach ($hosts as $host) {
            // Not allowed, and some senders deliver to it all the same.
            if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
                $this->hosts[$host] = DnsAnswer::records([$host]);
            } else {
                $names[] = $host;
            }
        }

        foreach ($names === [] ? [] : $this->resolver->addresses($names) as $host => $answer) {
            $this->hosts[(string) $host] = $answer;
        }
    }

    /**
     * @param  ?list<string>  $hosts
     */
    protected static function unknown(?array $hosts = null): DomainFinding
    {
        return new DomainFinding(DomainState::Unknown, DomainReason::CouldNotTell, hosts: $hosts);
    }

    protected static function hasPublic(DnsAnswer $answer): bool
    {
        return array_filter($answer->records ?? [], PublicAddress::isPublic(...)) !== [];
    }

    /**
     * Loopback and unspecified addresses, which lead a sending server back
     * to itself.
     */
    protected static function isOwnMachine(string $address): bool
    {
        $packed = inet_pton($address);

        return str_starts_with($address, '127.') || in_array($packed, [inet_pton('0.0.0.0'), inet_pton('::'), inet_pton('::1')], true);
    }

    /**
     * Writes a finding into the domain's row (unsaved), held against what
     * the row says:
     *
     * - couldn't tell leaves what an earlier lookup told, so one night of
     *   failing DNS changes nobody's standing, until UNKNOWN_AFTER in a row;
     * - a first definite "takes no mail" is dead_once, and only another one
     *   at least DAY_HOURS after it makes the domain dead, unless mail
     *   reached an address on it within PROVEN_DAYS ($proven), which keeps
     *   it dead_once;
     * - anything else is taken as it is.
     */
    public static function settle(Domain $domain, DomainFinding $finding, CarbonInterface $now, bool $proven = false): void
    {
        if ($finding->state === DomainState::Unknown) {
            $domain->unknown_count = min($domain->unknown_count + 1, 1000);

            if (! $domain->state->isDefinite() || $domain->unknown_count >= static::UNKNOWN_AFTER) {
                $domain->fill(['state' => DomainState::Unknown, 'reason' => $finding->reason, 'dead_at' => null, 'private_mx' => false]);
            }
        } else {
            $dead = $finding->state === DomainState::Dead;
            // Since when the row has said so, its date read only beside a
            // state that means it: one left behind would make a single new
            // answer look like the second.
            $since = in_array($domain->state, [DomainState::Dead, DomainState::DeadOnce], true) ? $domain->dead_at : null;
            $confirmed = ! $proven && ($domain->state === DomainState::Dead
                || ($since !== null && $since->lessThanOrEqualTo($now->copy()->subHours(static::DAY_HOURS))));

            $domain->fill([
                'state' => $dead && ! $confirmed ? DomainState::DeadOnce : $finding->state,
                'reason' => $finding->reason,
                'private_mx' => $finding->privateMx,
                'mx_hosts' => $finding->hosts,
                'unknown_count' => 0,
                'dead_at' => $dead ? $since ?? $now : null,
            ]);
        }

        $domain->fill([
            'checked_at' => $now,
            'check_after' => $now->copy()->addHours(static::freshDays($domain) * static::DAY_HOURS),
        ]);
    }

    /**
     * Since when mail that reached an address on a domain keeps it from
     * being found dead, counted from the app's day.
     */
    public static function provenSince(): CarbonInterface
    {
        return Engagement::today()->subDays(static::PROVEN_DAYS);
    }

    /**
     * How many days the row's answer holds: by its state, or after a lookup
     * that couldn't tell, longer each time.
     */
    protected static function freshDays(Domain $domain): int
    {
        $days = (array) config('campaigns.addresses.fresh_days');
        $value = $days[$domain->state->value] ?? null;

        if ($domain->unknown_count > 0) {
            $steps = array_values((array) ($days[DomainState::Unknown->value] ?? []));
            $value = $steps === [] ? null : $steps[min($domain->unknown_count, count($steps)) - 1];
        }

        return is_numeric($value) ? max(1, (int) $value) : 1;
    }
}
