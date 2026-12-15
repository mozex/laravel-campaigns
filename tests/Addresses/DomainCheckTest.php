<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Mozex\Campaigns\Addresses\Dns\DnsAnswer;
use Mozex\Campaigns\Addresses\Dns\StaticResolver;
use Mozex\Campaigns\Addresses\DomainCheck;
use Mozex\Campaigns\Addresses\DomainFinding;
use Mozex\Campaigns\Enums\DomainReason;
use Mozex\Campaigns\Enums\DomainState;
use Mozex\Campaigns\Models\Domain;

/**
 * What one domain reads as, as "state reason", "+private" for a server on a
 * private address.
 */
function domainReads(string $domain, StaticResolver $resolver): string
{
    $finding = (new DomainCheck($resolver))->look([$domain], fn (): bool => false)[$domain];

    return trim($finding->state->value.' '.$finding->reason?->value).($finding->privateMx ? ' +private' : '');
}

/**
 * An answer half of which couldn't be told, which the fixed resolver has no
 * way to give.
 */
class HalfToldResolver extends StaticResolver
{
    public function addresses(array $hosts): array
    {
        return array_map(
            fn (DnsAnswer $answer): DnsAnswer => $answer->records === null || $answer->records === [] ? $answer : DnsAnswer::records($answer->records, partial: true),
            parent::addresses($hosts),
        );
    }
}

/**
 * A row's state after another look, its time frozen at the test's now.
 */
function settled(Domain $domain, DomainState $state, ?DomainReason $reason = null): Domain
{
    DomainCheck::settle($domain, new DomainFinding($state, $reason, hosts: $state === DomainState::Unknown ? null : []), now());

    return $domain;
}

it('reads what DNS says of a domain\'s mail, only a certain "no" counting against it', function (array $mx, array $addresses, string $reads): void {
    expect(domainReads('company.io', new StaticResolver($mx, $addresses)))->toBe($reads);
})->with([
    'a mail server' => [['company.io' => 'mx.company.io'], ['mx.company.io' => '93.184.216.34'], 'mail'],
    'a mail server on IPv6 alone' => [['company.io' => 'mx.company.io'], ['mx.company.io' => '2606:2800:220:1::1'], 'mail'],
    'a second server when the first is gone' => [['company.io' => ['old.company.io', 'mx.company.io']], ['old.company.io' => [], 'mx.company.io' => '93.184.216.34'], 'mail'],
    'a server named by its IP address' => [['company.io' => '93.184.216.34'], [], 'mail'],
    'a domain that says it takes no mail' => [['company.io' => ['']], [], 'dead null_mx'],
    'servers with no address' => [['company.io' => ['a.company.io', 'b.company.io']], ['a.company.io' => [], 'b.company.io' => []], 'dead mx_nowhere'],
    'a server on the sender\'s own machine' => [['company.io' => 'localhost'], ['localhost' => ['127.0.0.1', '::1']], 'dead mx_loopback'],
    'a server at no address' => [['company.io' => 'mx.company.io'], ['mx.company.io' => '0.0.0.0'], 'dead mx_loopback'],
    'a server on a private address' => [['company.io' => 'mx.company.io'], ['mx.company.io' => '10.0.0.5'], 'mail +private'],
    'one private, one nowhere' => [['company.io' => ['a.company.io', 'b.company.io']], ['a.company.io' => '10.0.0.5', 'b.company.io' => []], 'mail +private'],
    'one nowhere, one it couldn\'t tell' => [['company.io' => ['a.company.io', 'b.company.io']], ['a.company.io' => [], 'b.company.io' => null], 'unknown servfail'],
    'one private, one it couldn\'t tell' => [['company.io' => ['a.company.io', 'b.company.io']], ['a.company.io' => '10.0.0.5', 'b.company.io' => null], 'unknown servfail'],
    'no server, an address' => [['company.io' => []], ['company.io' => '93.184.216.34'], 'a_only'],
    'no server and no address' => [['company.io' => []], ['company.io' => []], 'dead no_records'],
    'no server, the address it couldn\'t tell' => [['company.io' => []], ['company.io' => null], 'unknown servfail'],
    'a lookup that couldn\'t tell' => [['company.io' => null], [], 'unknown servfail'],
]);

it('can\'t tell about a server half of whose addresses couldn\'t be told', function (): void {
    expect(domainReads('company.io', new HalfToldResolver(['company.io' => 'mx.company.io'], ['mx.company.io' => '127.0.0.1'])))->toBe('unknown servfail')
        ->and(domainReads('company.io', new HalfToldResolver(['company.io' => 'mx.company.io'], ['mx.company.io' => ['127.0.0.1', '93.184.216.34']])))->toBe('mail');
});

it('can\'t tell about a domain with more servers than it looks at, none of those reachable', function (): void {
    $hosts = array_map(fn (int $n): string => "mx{$n}.company.io", range(1, 11));

    expect(domainReads('company.io', new StaticResolver(['company.io' => $hosts], array_fill_keys($hosts, []))))->toBe('unknown servfail')
        ->and(domainReads('company.io', new StaticResolver(['company.io' => array_slice($hosts, 0, 10)], array_fill_keys($hosts, []))))->toBe('dead mx_nowhere');
});

it('never looks up a name nobody can register, nor one below it', function (string $domain): void {
    $resolver = new StaticResolver;

    expect(domainReads($domain, $resolver))->toBe('reserved reserved')
        ->and($resolver->asked)->toBe([]);
})->with(['example.com', 'mail.example.org', 'shop.test', 'thing.invalid', 'printer.local', 'nas.home.arpa', 'hidden.onion']);

it('looks a real domain up whose name only holds a reserved one', function (): void {
    $resolver = new StaticResolver;

    expect(domainReads('myexample.com', $resolver))->toBe('unknown servfail')
        ->and(domainReads('test.io', $resolver))->toBe('unknown servfail');
});

it('asks each mail server once a run, and no more of them than it needs', function (): void {
    $resolver = new StaticResolver(
        ['one.io' => ['mx.shared.io', 'mx2.shared.io'], 'two.io' => ['mx.shared.io', 'mx2.shared.io']],
        ['mx.shared.io' => '93.184.216.34'],
    );
    $check = new DomainCheck($resolver);

    $check->look(['one.io'], fn (): bool => false);
    $check->look(['two.io'], fn (): bool => false);

    expect($resolver->asked)->toBe(['mx one.io', 'addresses mx.shared.io', 'mx two.io']);
});

it('leaves out a domain the time ran out on, asked halfway or not at all', function (): void {
    $resolver = new StaticResolver(['one.io' => 'mx.one.io', 'bare.io' => []], ['mx.one.io' => '93.184.216.34', 'bare.io' => []]);
    $asked = 0;

    expect((new DomainCheck($resolver))->look(['one.io', 'bare.io', 'shop.test'], function () use (&$asked): bool {
        return $asked++ > 0;
    }))->toHaveKeys(['shop.test'])->toHaveCount(1)
        ->and((new DomainCheck($resolver))->look(['one.io'], fn (): bool => true))->toBe([]);
});

it('trusts a resolver only while it finds the canary\'s mail servers', function (string|array|null $records, bool $trusted): void {
    config()->set('campaigns.addresses.canary', 'Canary.io');

    expect((new DomainCheck(new StaticResolver(['canary.io' => $records])))->canaryAnswers())->toBe($trusted);
})->with([
    'servers' => ['mx.canary.io', true],
    'none' => [[], false],
    'couldn\'t tell' => [null, false],
    'takes no mail' => [[''], false],
]);

it('calls a domain dead only on a second answer, at least 20 hours after the first', function (): void {
    Carbon::setTestNow('2026-01-10 02:00:00');
    $domain = Domain::unchecked('company.io');

    expect(settled($domain, DomainState::Dead, DomainReason::NoRecords))
        ->state->toBe(DomainState::DeadOnce)
        ->reason->toBe(DomainReason::NoRecords)
        ->and($domain->dead_at?->toDateTimeString())->toBe('2026-01-10 02:00:00')
        ->and($domain->check_after?->toDateTimeString())->toBe('2026-01-10 22:00:00');

    // Again too soon: still the first day's answer, its date unmoved.
    Carbon::setTestNow('2026-01-10 21:59:59');

    expect(settled($domain, DomainState::Dead, DomainReason::NoRecords)->state)->toBe(DomainState::DeadOnce)
        ->and($domain->dead_at?->toDateTimeString())->toBe('2026-01-10 02:00:00');

    Carbon::setTestNow('2026-01-10 22:00:00');

    expect(settled($domain, DomainState::Dead, DomainReason::NullMx))
        ->state->toBe(DomainState::Dead)
        ->reason->toBe(DomainReason::NullMx)
        ->and($domain->dead_at?->toDateTimeString())->toBe('2026-01-10 02:00:00')
        ->and($domain->check_after?->toDateTimeString())->toBe('2026-01-16 18:00:00');

    expect(settled($domain, DomainState::Dead, DomainReason::NullMx)->state)->toBe(DomainState::Dead);
});

it('starts over once a domain answers again, so one later wrong answer never reads as the second', function (DomainState $alive): void {
    Carbon::setTestNow('2026-01-10 02:00:00');
    $domain = settled(Domain::unchecked('company.io'), DomainState::Dead, DomainReason::NoRecords);
    Carbon::setTestNow('2026-01-11 02:00:00');
    settled($domain, $alive);

    expect($domain->state)->toBe($alive)->and($domain->dead_at)->toBeNull();

    Carbon::setTestNow('2026-02-11 02:00:00');

    expect(settled($domain, DomainState::Dead, DomainReason::NoRecords)->state)->toBe(DomainState::DeadOnce)
        ->and($domain->dead_at?->toDateTimeString())->toBe('2026-02-11 02:00:00');
})->with([DomainState::Mail, DomainState::AddressOnly]);

it('reads a date left behind by another state as no first answer', function (): void {
    $domain = Domain::unchecked('company.io')->fill(['state' => DomainState::Unknown, 'dead_at' => now()->subMonth()]);

    expect(settled($domain, DomainState::Dead, DomainReason::NoRecords)->state)->toBe(DomainState::DeadOnce)
        ->and($domain->dead_at?->isToday())->toBeTrue();
});

it('keeps what an earlier lookup told through three that can\'t tell, waiting longer each time', function (DomainState $known): void {
    Carbon::setTestNow('2026-01-10 00:00:00');
    $domain = Domain::unchecked('company.io')->fill([
        'state' => $known,
        'reason' => DomainReason::NoRecords,
        'mx_hosts' => ['mx.company.io'],
        'dead_at' => $known === DomainState::Mail ? null : now()->subDays(3),
    ]);
    $deadAt = $domain->dead_at;
    $waits = [];

    foreach ([1, 2, 3] as $time) {
        settled($domain, DomainState::Unknown, DomainReason::CouldNotTell);
        $waits[] = (int) now()->diffInHours($domain->check_after);

        expect($domain->state)->toBe($known)
            ->and($domain->reason)->toBe(DomainReason::NoRecords)
            ->and($domain->mx_hosts)->toBe(['mx.company.io'])
            ->and($domain->dead_at)->toEqual($deadAt)
            ->and($domain->unknown_count)->toBe($time);
    }

    settled($domain, DomainState::Unknown, DomainReason::CouldNotTell);
    $waits[] = (int) now()->diffInHours($domain->check_after);

    expect($domain->state)->toBe(DomainState::Unknown)
        ->and($domain->reason)->toBe(DomainReason::CouldNotTell)
        ->and($domain->dead_at)->toBeNull()
        ->and($waits)->toBe([20, 40, 80, 140]);

    // However often it can't tell, the wait stays at the longest.
    settled($domain, DomainState::Unknown, DomainReason::CouldNotTell);

    expect((int) now()->diffInHours($domain->check_after))->toBe(140)
        ->and(settled($domain, DomainState::Mail)->unknown_count)->toBe(0);
})->with([DomainState::Mail, DomainState::Dead, DomainState::DeadOnce]);

it('holds each answer as long as the config says, at least a day', function (DomainState $state, int $hours): void {
    Carbon::setTestNow('2026-01-10 00:00:00');
    config()->set('campaigns.addresses.fresh_days.reserved', 0);
    $domain = settled(Domain::unchecked('company.io'), $state);

    expect((int) now()->diffInHours($domain->check_after))->toBe($hours);
})->with([
    [DomainState::Mail, 600],
    [DomainState::AddressOnly, 140],
    [DomainState::Reserved, 20],
]);
