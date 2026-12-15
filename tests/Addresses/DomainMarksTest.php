<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Mozex\Campaigns\Addresses\DomainLists;
use Mozex\Campaigns\Addresses\DomainMarks;
use Mozex\Campaigns\Addresses\ThrowawayList;
use Mozex\Campaigns\Addresses\Typos;
use Mozex\Campaigns\Enums\DomainState;
use Mozex\Campaigns\Enums\MailboxProvider;
use Mozex\Campaigns\Enums\Throwaway;
use Mozex\Campaigns\Fetching\Fetcher;
use Mozex\Campaigns\Models\Domain;

/**
 * Puts a list of throwaway domains of the test's own in the shipped one's
 * place.
 *
 * @param  list<string>  $domains
 */
function throwawayDomains(array $domains): void
{
    Cache::forever(ThrowawayList::CACHE_KEY, ['date' => '2999-01-01', 'text' => implode("\n", $domains)]);
}

/**
 * Each domain's row marked together, as a run marks them, by name.
 *
 * @param  array<string, list<string>>  $domains  each domain's mail servers
 * @return array<string, Domain>
 */
function marked(array $domains, DomainState $state = DomainState::Mail): array
{
    $marks = app(DomainMarks::class);
    $rows = [];

    foreach ($domains as $name => $hosts) {
        $rows[$name] = Domain::unchecked($name)->fill(['state' => $state, 'mx_hosts' => $hosts]);
        $marks->learn($rows[$name]);
    }

    array_map($marks->mark(...), $rows);

    return $rows;
}

it('names a listed domain and anything below it', function (): void {
    throwawayDomains(['throw.io', 'bin.throw2.io']);

    $rows = marked(['throw.io' => [], 'mia.throw.io' => [], 'throw2.io' => [], 'notthrow.io' => []]);

    expect(array_map(fn (Domain $domain): ?Throwaway => $domain->throwaway, $rows))->toBe([
        'throw.io' => Throwaway::Listed,
        'mia.throw.io' => Throwaway::Listed,
        'throw2.io' => null,
        'notthrow.io' => null,
    ]);
});

it('finds a throwaway domain no list names by a mail server two listed ones use, never through one that strangers share', function (): void {
    throwawayDomains(['throw1.io', 'throw2.io', 'throw3.io', 'throw4.io', 'throw5.io', 'throw6.io', 'lone.io']);

    $rows = marked([
        'fresh.io' => ['mx.bin.io'],
        'throw1.io' => ['mx.bin.io'],
        'throw2.io' => ['mx.bin.io', 'mx2.bin.io'],
        // Two on Google's servers, and a company there.
        'throw3.io' => ['aspmx.l.google.com'],
        'throw4.io' => ['aspmx.l.google.com'],
        'company.io' => ['aspmx.l.google.com'],
        // Two parked at one place, and another parked there.
        'throw5.io' => ['park-mx.above.com'],
        'throw6.io' => ['park-mx.above.com'],
        'parked.io' => ['park-mx.above.com'],
        // One listed domain alone on its server.
        'lone.io' => ['mx.lone.io'],
        'neighbour.io' => ['mx.lone.io'],
        'half.io' => ['mx2.bin.io'],
    ]);

    expect($rows['fresh.io']->throwaway)->toBe(Throwaway::MailServer)
        ->and($rows['company.io'])->throwaway->toBeNull()->mail_provider->toBe(MailboxProvider::Gmail)
        ->and($rows['parked.io'])->throwaway->toBeNull()->parked->toBeTrue()
        ->and($rows['neighbour.io']->throwaway)->toBeNull()
        ->and($rows['half.io']->throwaway)->toBeNull();
});

it('lets the app\'s own lists win, and learns nothing from a domain it allows', function (): void {
    throwawayDomains(['regional.io', 'throw1.io']);
    config()->set('campaigns.addresses.allow_domains', [' Regional.io ', 'both.io']);
    config()->set('campaigns.addresses.deny_domains', ['rival.io', 'both.io']);

    $rows = marked([
        'regional.io' => ['mx.regional.io'],
        'mail.regional.io' => ['mx.regional.io'],
        'throw1.io' => ['mx.regional.io'],
        'company.io' => ['mx.regional.io'],
        'rival.io' => [],
        'eu.rival.io' => [],
        'both.io' => [],
    ]);

    expect(array_map(fn (Domain $domain): ?Throwaway => $domain->throwaway, $rows))->toBe([
        'regional.io' => null,
        'mail.regional.io' => null,
        'throw1.io' => Throwaway::Listed,
        'company.io' => null,
        'rival.io' => Throwaway::Denied,
        'eu.rival.io' => Throwaway::Denied,
        'both.io' => null,
    ]);
});

it('reads who runs a domain\'s mail from its first server', function (string $host, ?MailboxProvider $provider): void {
    expect(marked(['company.io' => [$host, 'aspmx.l.google.com']])['company.io']->mail_provider)->toBe($provider);
})->with([
    ['aspmx2.googlemail.com', MailboxProvider::Gmail],
    ['smtp.google.com', MailboxProvider::Gmail],
    ['company-io.mail.protection.outlook.com', MailboxProvider::Microsoft],
    ['company-io.o-v1.mx.microsoft', MailboxProvider::Microsoft],
    ['mx-eu.mail.am0.yahoodns.net', MailboxProvider::Yahoo],
    ['europe.mta.mail.yahoo.com', MailboxProvider::Yahoo],
    ['mx01.mail.icloud.com', MailboxProvider::Apple],
    ['mx.notgoogle.com', null],
    ['mx.company.io', null],
]);

it('suggests what a domain was meant to be only when it doesn\'t work', function (): void {
    throwawayDomains(['gmaill.com']);

    expect(marked(['gmial.com' => []], DomainState::Dead)['gmial.com']->typo_of)->toBe('gmail.com')
        ->and(marked(['gmial.com' => []], DomainState::AddressOnly)['gmial.com']->typo_of)->toBe('gmail.com')
        ->and(marked(['hotmai.com' => ['mail.h-email.net']])['hotmai.com'])->parked->toBeTrue()->typo_of->toBe('hotmail.com')
        ->and(marked(['gmaill.com' => []])['gmaill.com']->typo_of)->toBe('gmail.com')
        ->and(marked(['gmial.com' => ['mx.gmial.com']])['gmial.com']->typo_of)->toBeNull()
        ->and(marked(['company.io' => []], DomainState::Dead)['company.io']->typo_of)->toBeNull()
        ->and(marked(['mail.com' => []], DomainState::Dead)['mail.com']->typo_of)->toBeNull();
});

it('tells one edit from two', function (string $one, string $other, bool $near): void {
    expect(Typos::oneEditApart($one, $other))->toBe($near)
        ->and(Typos::oneEditApart($other, $one))->toBe($near);
})->with([
    'a letter missing' => ['gmal.com', 'gmail.com', true],
    'a letter too many' => ['gmaiil.com', 'gmail.com', true],
    'a letter wrong' => ['gmaik.com', 'gmail.com', true],
    'two swapped' => ['gmial.com', 'gmail.com', true],
    'the last letter missing' => ['gmail.co', 'gmail.com', true],
    'the first letter missing' => ['mail.com', 'gmail.com', true],
    'the last two swapped' => ['gmail.cmo', 'gmail.com', true],
    'the same' => ['gmail.com', 'gmail.com', false],
    'two wrong' => ['gnaik.com', 'gmail.com', false],
    'two missing' => ['gmi.com', 'gmail.com', false],
    'a swap and more' => ['gmial.co', 'gmail.com', false],
]);

it('ships lists that agree with each other', function (): void {
    $lists = new DomainLists;
    $throwaway = (new ThrowawayList)->current();
    $all = [...$lists->bigProviders(), ...$lists->sharedHosts(), ...$lists->parkedHosts(), ...array_keys($throwaway['domains'])];

    expect($throwaway['date'])->toMatch('/^\d{4}-\d{2}-\d{2}$/')
        ->and(count($throwaway['domains']))->toBeGreaterThan(10_000)
        ->and($lists->bigProviders()[0])->toBe('gmail.com')
        ->and(array_filter($all, fn (string|int $name): bool => preg_match(Fetcher::HOST_NAME, (string) $name) !== 1))->toBe([])
        ->and(array_filter($lists->parkedHosts(), $lists->isShared(...)))->toBe([])
        ->and(array_filter([...$lists->bigProviders(), ...$lists->sharedHosts()], (new ThrowawayList)->names(...)))->toBe([])
        ->and($lists->isShared('alt1.aspmx.l.google.com'))->toBeTrue()
        ->and($lists->isShared('mx.notgoogle.com'))->toBeFalse();
});

it('uses the newer of the shipped list and the fetched one, and the shipped one when the cache can\'t give it', function (): void {
    $shipped = (new ThrowawayList)->current();

    Cache::forever(ThrowawayList::CACHE_KEY, ['date' => '2020-01-01', 'text' => 'old.io']);
    expect((new ThrowawayList)->current())->toBe($shipped);

    Cache::forever(ThrowawayList::CACHE_KEY, ['date' => '2999-01-01', 'text' => "new.io\nnewer.io"]);
    expect((new ThrowawayList)->current())->toBe(['date' => '2999-01-01', 'domains' => ['new.io' => true, 'newer.io' => true]]);

    foreach (['not a list', ['date' => '2999-01-01'], ['date' => '2999-01-01', 'text' => '']] as $broken) {
        Cache::forever(ThrowawayList::CACHE_KEY, $broken);
        expect((new ThrowawayList)->current())->toBe($shipped);
    }

    config()->set('campaigns.cache_store', 'no-such-store');
    expect((new ThrowawayList)->current())->toBe($shipped);
});
