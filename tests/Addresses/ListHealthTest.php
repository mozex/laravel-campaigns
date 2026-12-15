<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Mozex\Campaigns\Addresses\Address;
use Mozex\Campaigns\Addresses\AddressFinding;
use Mozex\Campaigns\Addresses\AddressScope;
use Mozex\Campaigns\Addresses\ListHealth;
use Mozex\Campaigns\Addresses\Verdicts;
use Mozex\Campaigns\Contracts\AddressCheck;
use Mozex\Campaigns\Enums\AddressVerdict;
use Mozex\Campaigns\Enums\DomainState;
use Mozex\Campaigns\Enums\SubscriptionStatus;
use Mozex\Campaigns\Models\AddressRun;
use Mozex\Campaigns\Models\CampaignList;
use Mozex\Campaigns\Models\Domain;
use Mozex\Campaigns\Models\Subscriber;

/**
 * Finds something of its own against every address.
 */
class OurOwnCheck implements AddressCheck
{
    public function check(Address $address): AddressFinding
    {
        return AddressFinding::warn('our_own');
    }
}

/**
 * Calls every address at one company impossible.
 */
class FailsCompany implements AddressCheck
{
    public function check(Address $address): AddressFinding
    {
        return $address->domain === 'company.io' ? AddressFinding::fail('company') : AddressFinding::pass();
    }
}

/**
 * A list with every kind of trouble, its rows from before the 1.1
 * migration: neither domain nor inbox beside the address.
 */
function troubledList(): CampaignList
{
    $list = CampaignList::factory()->create(['key' => 'readers']);
    $emails = [
        // One inbox three ways, another alone, an impossible name.
        'jane.doe+shop@gmail.com', 'janedoe@googlemail.com', 'j.anedoe@gmail.com', 'samsmith@gmail.com', 'jd@gmail.com',
        'info@company.io', 'mia@company.io', 'x@[192.0.2.1]', 'joe@example.com',
        ...array_map(fn (int $n): string => "reader{$n}@gmal.com", range(1, 6)),
        ...array_map(fn (int $n): string => "reader{$n}@old-shop.io", range(1, 5)),
        'ann@smith-family.io', 'tom@smith-family.io',
    ];

    foreach ($emails as $email) {
        subscriberOn([$list], ['email' => $email]);
    }

    // Counted in targeted alone.
    subscriberOn([$list], ['email' => 'gone@gmal.com', 'opted_out_at' => now()]);
    subscriberOn([$list], ['email' => 'blocked@gmal.com', 'blocked_at' => now()]);
    subscriberOn([$list], ['email' => 'asleep@gmal.com', 'first_mailed_at' => now()->subMonths(13)]);
    // On no list, or off it.
    Subscriber::factory()->create(['email' => 'else@old-shop.io']);
    subscriberOn([$list], ['email' => 'left@old-shop.io'], SubscriptionStatus::Unsubscribed);
    Subscriber::query()->toBase()->update(['domain' => null, 'inbox' => null]);

    resolveDomains([
        'googlemail.com' => 'gmail-smtp-in.l.google.com',
        'company.io' => 'mx.company.io',
        'gmal.com' => [],
        'old-shop.io' => [],
        'smith-family.io' => [],
    ], [
        'mx.company.io' => '93.184.216.34',
        'gmal.com' => '93.184.216.35',
        'old-shop.io' => [],
        'smith-family.io' => [],
    ]);

    return $list;
}

it('counts a list\'s people by verdict and reason, and names only domains enough of them are on', function (string $driver): void {
    useDatabase($driver);
    $this->travelTo(now()->startOfSecond());
    $list = troubledList();
    $health = fn (): array => app(ListHealth::class)->of(AddressScope::list($list));

    // Before any check: what one would read, and whom no lookup can save.
    expect($health())->toBe([
        'targeted' => 25,
        'people' => 22,
        'by_verdict' => ['proven' => 0, 'likely' => 0, 'unknown' => 0, 'risky' => 0, 'undeliverable' => 0, 'unchecked' => 22],
        'by_reason' => [],
        // 5 Gmail addresses by name and 17 others, all unread.
        'expected_hard_bounces' => 1.5,
        'shared_inboxes' => null,
        'domains' => [],
        'domains_total' => 0,
        'small_domains' => ['domains' => 0, 'people' => 0],
        'due' => ['addresses' => 22, 'undeliverable' => 3, 'domains' => 7, 'unconfirmed' => 0],
    ]);

    Artisan::call('campaigns:check-addresses', ['--force' => true]);
    $checked = $health();

    expect($checked)->toBe([
        'targeted' => 25,
        'people' => 22,
        'by_verdict' => ['proven' => 0, 'likely' => 0, 'unknown' => 5, 'risky' => 14, 'undeliverable' => 3, 'unchecked' => 0],
        'by_reason' => [
            ['reason' => 'dead_once', 'people' => 7],
            ['reason' => 'no_records', 'people' => 7],
            ['reason' => 'a_only', 'people' => 6],
            ['reason' => 'typo', 'people' => 6],
            ['reason' => 'gmail_name', 'people' => 1],
            ['reason' => 'role', 'people' => 1],
            ['reason' => 'ip_domain', 'people' => 1],
            ['reason' => 'reserved', 'people' => 1],
        ],
        // 4 unknown at Gmail, mia@, info@ by its name and 6 on a domain with
        // no mail server; nobody on the domains that take no mail, and not
        // jd@ and x@, whom campaigns leave out.
        'expected_hard_bounces' => round((4 * 2.8 + 8 + 9 + 6 * 39) / 100, 1),
        'shared_inboxes' => ['inboxes' => 1, 'addresses' => 3],
        'domains' => [
            ['domain' => 'gmal.com', 'people' => 6, 'verdict' => 'risky', 'reasons' => ['a_only', 'typo'], 'typo_of' => 'gmail.com'],
            ['domain' => 'old-shop.io', 'people' => 5, 'verdict' => 'risky', 'reasons' => ['dead_once', 'no_records'], 'typo_of' => null],
        ],
        'domains_total' => 2,
        // A family's is counted, never named.
        'small_domains' => ['domains' => 2, 'people' => 3],
        'due' => ['addresses' => 0, 'undeliverable' => 0, 'domains' => 0, 'unconfirmed' => 0],
    ]);

    // Mailed after all, jd@ and x@ would bounce.
    config(['campaigns.addresses.leave_out_undeliverable' => false]);
    expect($health()['expected_hard_bounces'])->toBe(round((4 * 2.8 + 8 + 9 + 6 * 39 + 200) / 100, 1));

    // The same people, the database judging them.
    foreach (AddressVerdict::cases() as $verdict) {
        expect(Verdicts::where(AddressScope::list($list)->query()->notStopped(), $verdict)->count())->toBe($checked['by_verdict'][$verdict->value]);
    }

    // A day later the domains told dead once are due: the most a check can
    // make undeliverable, and what it then does.
    $this->travel(1)->day();
    expect($health()['due'])->toBe(['addresses' => 0, 'undeliverable' => 0, 'domains' => 2, 'unconfirmed' => 7]);

    Artisan::call('campaigns:check-addresses', ['--force' => true]);
    expect($health())
        ->by_verdict->toMatchArray(['risky' => 7, 'undeliverable' => 10])
        ->domains->toHaveCount(2)
        ->due->toMatchArray(['domains' => 0, 'unconfirmed' => 0]);
})->with('databases');

it('tells the most people a check can make undeliverable, and no fewer than it does', function (string $driver, Closure $change): void {
    useDatabase($driver);

    foreach (['ann@company.io', 'tom@company.io', 'mia@example.com'] as $email) {
        Subscriber::factory()->create(['email' => $email]);
    }

    $dns = fn () => resolveDomains(['company.io' => 'mx.company.io'], ['mx.company.io' => '93.184.216.34']);
    $dns();
    Artisan::call('campaigns:check-addresses', ['--force' => true]);
    $change();
    $dns();
    $due = app(ListHealth::class)->of(AddressScope::everyone())['due'];
    Artisan::call('campaigns:check-addresses', ['--force' => true]);
    $run = AddressRun::query()->orderByDesc('id')->firstOrFail();

    expect($run->newly_undeliverable)->toBeGreaterThan(0)
        ->and($due['undeliverable'] + $due['unconfirmed'])->toBe($run->newly_undeliverable)
        ->and($due['addresses'])->toBe($run->addresses)
        ->and($due['domains'])->toBe($run->domains);
})->with('databases')->with([
    'the rules changed' => [function (): void {
        config()->set('campaigns.addresses.checks.ours', FailsCompany::class);
    }],
    'an address changed by a query' => [function (): void {
        Subscriber::query()->where('email', 'ann@company.io')->toBase()->update(['email' => 'a..n@company.io']);
    }],
    'addresses moved by a query to a dead domain and a reserved one' => [function (): void {
        Domain::factory()->dead()->create(['domain' => 'gone.io', 'check_after' => now()->addDays(3)]);
        Subscriber::query()->where('email', 'ann@company.io')->toBase()->update(['email' => 'ann@gone.io']);
        Subscriber::query()->where('email', 'tom@company.io')->toBase()->update(['email' => 'tom@example.org']);
    }],
    'a reserved name its run couldn\'t settle' => [function (): void {
        Domain::query()->where('domain', 'example.com')->update(['state' => DomainState::Unknown, 'reason' => null, 'check_after' => null]);
    }],
]);

it('counts everyone, or only an audience\'s people', function (): void {
    $list = troubledList();
    $health = app(ListHealth::class);

    expect($health->of(AddressScope::everyone()))->targeted->toBe(27)->people->toBe(24)
        ->and($health->of(AddressScope::audience([], ['filters' => ['blocked' => true]])))->targeted->toBe(1)->people->toBe(0)
        ->and($health->of(AddressScope::audience([$list->id], ['filters' => ['opted_out' => true]])))->targeted->toBe(1);
});

it('names the domains and reasons with the most people, and says how many domains there are', function (): void {
    config()->set('campaigns.addresses.checks.ours', OurOwnCheck::class);

    foreach (range(1, ListHealth::DOMAINS + 2) as $n) {
        Domain::factory()->dead()->create(['domain' => "shop{$n}.io"]);

        foreach (range(1, ListHealth::LEAST_PEOPLE + ($n === 7 ? 1 : 0)) as $reader) {
            Subscriber::factory()->create(['email' => "reader{$reader}@shop{$n}.io"]);
        }
    }

    resolveDomains();
    Artisan::call('campaigns:check-addresses', ['--force' => true]);
    $health = app(ListHealth::class)->of(AddressScope::everyone());

    expect($health['domains'])->toHaveCount(ListHealth::DOMAINS)
        ->and($health['domains'][0])->toMatchArray(['domain' => 'shop7.io', 'people' => 6, 'verdict' => 'undeliverable'])
        ->and($health['domains_total'])->toBe(ListHealth::DOMAINS + 2)
        ->and($health['by_reason'][0])->toBe(['reason' => 'our_own', 'people' => 111]);
});
