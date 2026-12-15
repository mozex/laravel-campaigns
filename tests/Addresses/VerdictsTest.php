<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Mozex\Campaigns\Addresses\Verdicts;
use Mozex\Campaigns\Enums\AddressState;
use Mozex\Campaigns\Enums\AddressVerdict;
use Mozex\Campaigns\Enums\DomainReason;
use Mozex\Campaigns\Enums\DomainState;
use Mozex\Campaigns\Enums\MailboxProvider;
use Mozex\Campaigns\Enums\Throwaway;
use Mozex\Campaigns\Models\Domain;
use Mozex\Campaigns\Models\Subscriber;

/**
 * A subscriber as the address check leaves one, without running it.
 *
 * @param  list<string>  $reasons
 */
function checkedSubscriber(string $email, ?AddressState $state = AddressState::Pass, array $reasons = []): Subscriber
{
    $subscriber = Subscriber::factory()->create(['email' => $email]);
    $subscriber->forceFill(['address_state' => $state, 'address_reasons' => $reasons, 'address_checked_at' => now()])->save();

    return $subscriber->refresh();
}

/**
 * Every kind of domain row a verdict reads, by name, with the verdict on an
 * address nothing else is against.
 *
 * @return array<string, array{0: array<string, mixed>, 1: string}>
 */
function domainKinds(): array
{
    return [
        'mail.io' => [['state' => DomainState::Mail], 'unknown'],
        'not-told.io' => [['state' => DomainState::Unknown, 'reason' => DomainReason::CouldNotTell], 'unknown'],
        'dead.io' => [['state' => DomainState::Dead, 'reason' => DomainReason::NullMx], 'undeliverable'],
        'reserved.test' => [['state' => DomainState::Reserved, 'reason' => DomainReason::Reserved], 'undeliverable'],
        'dead-once.io' => [['state' => DomainState::DeadOnce, 'reason' => DomainReason::NoRecords], 'risky'],
        'bare.io' => [['state' => DomainState::AddressOnly], 'risky'],
        'private.io' => [['state' => DomainState::Mail, 'private_mx' => true], 'risky'],
        'listed.io' => [['state' => DomainState::Unknown, 'throwaway' => Throwaway::Listed], 'risky'],
        'parked.io' => [['state' => DomainState::Mail, 'parked' => true], 'risky'],
        'dead-and-parked.io' => [['state' => DomainState::Dead, 'reason' => DomainReason::MxNowhere, 'parked' => true, 'typo_of' => 'gmail.com'], 'undeliverable'],
    ];
}

it('judges every kind of address on every kind of domain, the same in PHP and in the database', function (string $driver): void {
    useDatabase($driver);
    $expected = [];

    foreach (domainKinds() as $domain => [$columns]) {
        Domain::factory()->create(['domain' => $domain, ...$columns]);
    }

    foreach ([...array_map(fn (array $kind): string => $kind[1], domainKinds()), 'no-row.io' => 'unknown', '[192.0.2.1]' => 'unknown'] as $domain => $fine) {
        $expected["pass@{$domain}"] = $fine;
        $expected["warn@{$domain}"] = $fine === 'undeliverable' ? 'undeliverable' : 'risky';
        $expected["fail@{$domain}"] = 'undeliverable';
        $expected["unread@{$domain}"] = 'unchecked';
        checkedSubscriber("pass@{$domain}");
        checkedSubscriber("warn@{$domain}", AddressState::Warn);
        checkedSubscriber("fail@{$domain}", AddressState::Fail);
        Subscriber::factory()->create(['email' => "unread@{$domain}"]);
    }

    // A row some other code left without a state.
    $expected['blank@mail.io'] = 'unknown';
    $expected['blank@dead.io'] = 'undeliverable';
    checkedSubscriber('blank@mail.io', null);
    checkedSubscriber('blank@dead.io', null);

    $people = Subscriber::query()->get();
    $inPhp = $people->mapWithKeys(fn (Subscriber $subscriber): array => [$subscriber->email => Verdicts::of($people)[$subscriber->id]['verdict']->value])->all();
    $inSql = [];

    foreach (AddressVerdict::cases() as $verdict) {
        foreach (Verdicts::where(Subscriber::query(), $verdict)->pluck('email') as $email) {
            expect($inSql)->not->toHaveKey($email);
            $inSql[$email] = $verdict->value;
        }
    }

    ksort($expected);
    ksort($inPhp);
    ksort($inSql);

    expect($inPhp)->toBe($expected)->and($inSql)->toBe($expected);
})->with('databases');

it('judges proof, failures and real people the same in PHP and in the database', function (string $driver): void {
    useDatabase($driver);
    $this->travelTo(Carbon::parse('2026-12-15 12:00:00'));
    // Microsoft's mailboxes kept longer here, so three lifetimes are asked
    // apart: Gmail's 24 months, Microsoft's 30, and 12 for the others.
    config()->set('campaigns.addresses.proof_months.microsoft', 30);

    Domain::factory()->create(['domain' => 'gmail.com', 'provider' => MailboxProvider::Gmail, 'state' => DomainState::Mail]);
    Domain::factory()->create(['domain' => 'outlook.com', 'provider' => MailboxProvider::Microsoft, 'state' => DomainState::Mail]);
    Domain::factory()->create(['domain' => 'mail.io', 'state' => DomainState::Mail]);
    Domain::factory()->create(['domain' => 'bare.io', 'state' => DomainState::AddressOnly]);
    Domain::factory()->dead(DomainReason::NullMx)->create(['domain' => 'dead.io']);

    $recent = '2026-11-01 08:00:00';
    $months18 = '2025-06-01 08:00:00';
    $months23 = '2025-01-01 08:00:00';
    $people = [
        // email => [state, proven_at, failed_at, real_person_at, expected]
        'kept@gmail.com' => [AddressState::Pass, $months18, null, null, 'proven'],
        'kept@outlook.com' => [AddressState::Pass, $months23, null, null, 'proven'],
        'gone@gmail.com' => [AddressState::Pass, '2024-12-01 08:00:00', null, null, 'unknown'],
        'gone@mail.io' => [AddressState::Pass, $months18, null, null, 'unknown'],
        'fresh@mail.io' => [AddressState::Pass, $recent, null, null, 'proven'],
        'fresh@no-row.io' => [AddressState::Pass, $recent, null, null, 'proven'],
        'gone@no-row.io' => [AddressState::Pass, $months18, null, null, 'unknown'],
        'since@mail.io' => [AddressState::Pass, $recent, '2026-12-01 08:00:00', null, 'risky'],
        'same@mail.io' => [AddressState::Pass, $recent, $recent, null, 'risky'],
        'before@mail.io' => [AddressState::Pass, $recent, '2026-10-01 08:00:00', null, 'proven'],
        'bounced@mail.io' => [AddressState::Pass, null, $recent, null, 'risky'],
        'spelled@gmail.com' => [AddressState::Fail, $months18, null, null, 'proven'],
        'spelled@mail.io' => [AddressState::Fail, $months18, null, null, 'risky'],
        'spelled-now@mail.io' => [AddressState::Fail, $recent, null, null, 'proven'],
        'spelled-failed@mail.io' => [AddressState::Fail, $recent, '2026-12-01 08:00:00', null, 'risky'],
        'warned@mail.io' => [AddressState::Warn, $recent, null, null, 'proven'],
        'real@mail.io' => [AddressState::Pass, null, null, $recent, 'likely'],
        'real-gone@mail.io' => [AddressState::Pass, $months18, null, $recent, 'likely'],
        'real@bare.io' => [AddressState::Pass, null, null, $recent, 'risky'],
        'real-warned@mail.io' => [AddressState::Warn, null, null, $recent, 'risky'],
        'real-bounced@mail.io' => [AddressState::Pass, null, $recent, $recent, 'risky'],
        'proven@bare.io' => [AddressState::Pass, $recent, null, null, 'proven'],
        'proven@dead.io' => [AddressState::Pass, $recent, null, null, 'undeliverable'],
        'blank@mail.io' => [null, $recent, null, null, 'proven'],
    ];

    foreach ($people as $email => [$state, $proven, $failed, $real]) {
        checkedSubscriber($email, $state)->forceFill(['proven_at' => $proven, 'failed_at' => $failed, 'real_person_at' => $real])->save();
    }

    Subscriber::factory()->create(['email' => 'unread@mail.io'])->forceFill(['proven_at' => $recent])->save();
    $expected = [...array_map(fn (array $person): string => $person[4], $people), 'unread@mail.io' => 'unchecked'];

    $everyone = Subscriber::query()->get();
    $inPhp = $everyone->mapWithKeys(fn (Subscriber $subscriber): array => [$subscriber->email => Verdicts::of($everyone)[$subscriber->id]['verdict']->value])->all();
    $inSql = [];

    foreach (AddressVerdict::cases() as $verdict) {
        foreach (Verdicts::where(Subscriber::query(), $verdict)->pluck('email') as $email) {
            expect($inSql)->not->toHaveKey($email);
            $inSql[$email] = $verdict->value;
        }
    }

    ksort($expected);
    ksort($inPhp);
    ksort($inSql);

    expect($inPhp)->toBe($expected)->and($inSql)->toBe($expected)
        ->and(Verdicts::of([$everyone->firstWhere('email', 'since@mail.io')])[$everyone->firstWhere('email', 'since@mail.io')?->id]['reasons'])->toBe(['failed']);
})->with('databases');

it('puts the two halves of a verdict together', function (string $address, string $domain, string $verdict): void {
    expect(Verdicts::combined(AddressVerdict::from($address), AddressVerdict::from($domain)))->toBe(AddressVerdict::from($verdict));
})->with([
    'never read, whatever its domain' => ['unchecked', 'undeliverable', 'unchecked'],
    'mail that arrived outweighs a doubtful domain' => ['proven', 'risky', 'proven'],
    'and never a dead one' => ['proven', 'undeliverable', 'undeliverable'],
    'a real person on a doubtful domain' => ['likely', 'risky', 'risky'],
    'a real person on a fine one' => ['likely', 'unknown', 'likely'],
    'an impossible address on a fine domain' => ['undeliverable', 'unknown', 'undeliverable'],
]);

it('says why, with what a misspelled domain was meant to be', function (): void {
    Domain::factory()->dead(DomainReason::NoSuchDomain)->create(['domain' => 'gmial.com', 'typo_of' => 'gmail.com']);
    Domain::factory()->create(['domain' => 'fresh.io', 'state' => DomainState::DeadOnce, 'reason' => DomainReason::NoRecords, 'private_mx' => true, 'throwaway' => Throwaway::Denied, 'parked' => true]);
    Domain::factory()->create(['domain' => 'slow.io', 'state' => DomainState::Unknown, 'reason' => DomainReason::CouldNotTell]);

    $subscribers = [
        'typo' => checkedSubscriber('info@gmial.com', AddressState::Warn, ['role']),
        'doubtful' => checkedSubscriber('sam@fresh.io'),
        'untold' => checkedSubscriber('sam@slow.io'),
        'unread' => Subscriber::factory()->create(['email' => 'lee@gmial.com'])->refresh(),
    ];
    $verdicts = Verdicts::of($subscribers);

    expect($verdicts[$subscribers['typo']->id])->toBe([
        'verdict' => AddressVerdict::Undeliverable,
        'reasons' => ['role', 'dead', 'nxdomain', 'typo'],
        'checked_at' => $subscribers['typo']->address_checked_at?->toIso8601String(),
        'typo_of' => 'gmail.com',
    ])
        ->and($verdicts[$subscribers['doubtful']->id]['reasons'])->toBe(['dead_once', 'no_records', 'private_mx', 'throwaway', 'parked'])
        // A lookup that couldn't tell counts against nobody.
        ->and($verdicts[$subscribers['untold']->id]['reasons'])->toBe([])
        ->and($verdicts[$subscribers['unread']->id])->toBe(['verdict' => AddressVerdict::Unchecked, 'reasons' => [], 'checked_at' => null, 'typo_of' => null]);
});

it('reads everyone as unchecked in an app that hasn\'t run the 1.1 migration', function (): void {
    withoutAddressStub();

    $subscriber = Subscriber::factory()->create(['email' => 'jd@gmail.com'])->refresh();
    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });

    expect(Verdicts::of([$subscriber])[$subscriber->id]['verdict'])->toBe(AddressVerdict::Unchecked)
        ->and($queries)->toBeLessThanOrEqual(1)
        ->and(Verdicts::where(Subscriber::query(), AddressVerdict::Unchecked)->count())->toBe(1)
        ->and(Verdicts::where(Subscriber::query(), AddressVerdict::Undeliverable)->count())->toBe(0);
});
