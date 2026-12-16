<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Mozex\Campaigns\Addresses\Address;
use Mozex\Campaigns\Addresses\Verdicts;
use Mozex\Campaigns\Enums\AddressState;
use Mozex\Campaigns\Enums\AddressValidation;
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
 * One a validation service answered about.
 *
 * @param  array<string, mixed>  $columns
 */
function validatedSubscriber(string $email, ?AddressState $state, AddressValidation $answer, array $columns = []): Subscriber
{
    $checksum = Address::parse($email)->checksum();
    $subscriber = checkedSubscriber($email, $state);
    $subscriber->forceFill(['address_checksum' => $checksum, 'validation' => $answer, 'validation_checksum' => $checksum, 'validated_at' => now(), ...$columns])->save();

    return $subscriber;
}

/**
 * Everyone's verdict by address, worked out from the rows in hand.
 *
 * @return array<string, string>
 */
function verdictsInPhp(): array
{
    $people = Subscriber::query()->get();
    $verdicts = Verdicts::of($people);

    return $people->mapWithKeys(fn (Subscriber $subscriber): array => [$subscriber->email => $verdicts[$subscriber->id]['verdict']->value])->sortKeys()->all();
}

/**
 * The same asked of the database, nobody found under two verdicts.
 *
 * @return array<string, string>
 */
function verdictsInSql(): array
{
    $found = [];

    foreach (AddressVerdict::cases() as $verdict) {
        foreach (Verdicts::where(Subscriber::query(), $verdict)->pluck('email') as $email) {
            expect($found)->not->toHaveKey($email);
            $found[$email] = $verdict->value;
        }
    }

    ksort($found);

    return $found;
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

it('weighs a validation\'s answer below what the app\'s own mail showed', function (string $driver): void {
    useDatabase($driver);
    $this->travelTo(Carbon::parse('2026-12-15 12:00:00'));
    Domain::factory()->create(['domain' => 'mail.io', 'state' => DomainState::Mail]);
    Domain::factory()->create(['domain' => 'bare.io', 'state' => DomainState::AddressOnly]);
    Domain::factory()->dead(DomainReason::NullMx)->create(['domain' => 'dead.io']);

    $answered = '2026-06-01 08:00:00';
    $later = '2026-07-01 08:00:00';
    $earlier = '2026-05-01 08:00:00';
    $expired = '2025-01-01 08:00:00';
    $people = [
        // email => [state, answer, the other columns, expected]
        'found@mail.io' => [AddressState::Pass, AddressValidation::Deliverable, [], 'likely'],
        'missing@mail.io' => [AddressState::Pass, AddressValidation::Undeliverable, [], 'risky'],
        'trap@mail.io' => [AddressState::Pass, AddressValidation::DoNotSend, [], 'risky'],
        'takes-all@mail.io' => [AddressState::Pass, AddressValidation::CatchAll, [], 'unknown'],
        'untold@mail.io' => [AddressState::Pass, AddressValidation::Unknown, [], 'unknown'],
        'found-warned@mail.io' => [AddressState::Warn, AddressValidation::Deliverable, [], 'likely'],
        'untold-warned@mail.io' => [AddressState::Warn, AddressValidation::CatchAll, [], 'risky'],
        'found-impossible@mail.io' => [AddressState::Fail, AddressValidation::Deliverable, [], 'undeliverable'],
        'found-once-proven@mail.io' => [AddressState::Fail, AddressValidation::Deliverable, ['proven_at' => $expired], 'likely'],
        'real-missing@mail.io' => [AddressState::Pass, AddressValidation::Undeliverable, ['real_person_at' => $earlier], 'risky'],
        'proven-missing@mail.io' => [AddressState::Pass, AddressValidation::Undeliverable, ['proven_at' => $later], 'proven'],
        'bounced-found@mail.io' => [AddressState::Pass, AddressValidation::Deliverable, ['failed_at' => $earlier], 'risky'],
        'found@bare.io' => [AddressState::Pass, AddressValidation::Deliverable, [], 'risky'],
        'found@dead.io' => [AddressState::Pass, AddressValidation::Deliverable, [], 'undeliverable'],
        // Said of the address the row held before.
        'moved-missing@mail.io' => [AddressState::Pass, AddressValidation::Undeliverable, ['validation_checksum' => 7], 'unknown'],
        'moved-found@mail.io' => [AddressState::Warn, AddressValidation::Deliverable, ['validation_checksum' => 7], 'risky'],
    ];

    foreach ($people as $email => [$state, $answer, $columns]) {
        validatedSubscriber($email, $state, $answer, ['validated_at' => $answered, ...$columns]);
    }

    // Mail reached it after the answer, so the answer is settled, and stays
    // so once that proof is too old to count.
    validatedSubscriber('outlived@mail.io', AddressState::Pass, AddressValidation::Undeliverable, ['validated_at' => '2024-06-01 08:00:00', 'proven_at' => $expired]);

    expect(verdictsInPhp())->toBe(verdictsInSql())
        ->and(verdictsInPhp())->toEqual([...array_map(fn (array $person): string => $person[3], $people), 'outlived@mail.io' => 'unknown']);

    $why = fn (string $email): array => array_values(Verdicts::of(Subscriber::query()->where('email', $email)->get()))[0]['reasons'];

    expect($why('missing@mail.io'))->toBe(['validation'])
        ->and($why('found@mail.io'))->toBe([])
        ->and($why('moved-missing@mail.io'))->toBe([])
        ->and($why('outlived@mail.io'))->toBe([]);
})->with('databases');

it('agrees in PHP and in the database on every mix of facts, and asks about exactly those an answer can move', function (string $driver): void {
    useDatabase($driver);
    $this->travelTo(Carbon::parse('2026-12-15 12:00:00'));
    $domains = [
        'mail.io' => ['state' => DomainState::Mail],
        'untold.io' => ['state' => DomainState::Unknown],
        'bare.io' => ['state' => DomainState::AddressOnly],
        'private.io' => ['state' => DomainState::Mail, 'private_mx' => true],
        'listed.io' => ['state' => DomainState::Mail, 'throwaway' => Throwaway::Listed],
        'parked.io' => ['state' => DomainState::Mail, 'parked' => true],
        'dead.io' => ['state' => DomainState::Dead],
        'unread.io' => ['state' => DomainState::Unknown, 'checked_at' => null, 'check_after' => null],
    ];

    foreach ($domains as $domain => $columns) {
        Domain::factory()->create(['domain' => $domain, ...$columns]);
    }

    $rows = [];
    $number = 0;

    foreach ([...array_keys($domains), 'no-row.io'] as $domain) {
        // The whole mix on one fine domain, and the states on the others.
        $full = $domain === 'mail.io';

        foreach (['pass', 'warn', 'fail', null] as $state) {
            foreach ($full ? [null, '2025-01-01 08:00:00', '2026-05-01 08:00:00', '2026-07-01 08:00:00'] : [null, '2026-07-01 08:00:00'] as $proven) {
                foreach ($full ? [null, '2026-04-01 08:00:00', '2026-08-01 08:00:00'] : [null] as $failed) {
                    foreach ([null, '2026-03-01 08:00:00'] as $real) {
                        foreach ([null, ...array_column(AddressValidation::cases(), 'value')] as $answer) {
                            foreach ($answer === null ? [null] : ($full ? [true, false] : [true]) as $aboutIt) {
                                $email = 'person'.(++$number).'@'.$domain;
                                $checksum = Address::parse($email)->checksum();
                                $rows[] = [
                                    'email' => $email, 'domain' => $domain, 'inbox' => null, 'locale' => 'en',
                                    'address_state' => $state, 'address_reasons' => '[]', 'address_checked_at' => '2026-12-01 00:00:00', 'address_checksum' => $checksum,
                                    'proven_at' => $proven, 'failed_at' => $failed, 'real_person_at' => $real,
                                    'validation' => $answer, 'validation_checksum' => $answer === null ? null : ($aboutIt === true ? $checksum : $checksum ^ 1),
                                    'validated_at' => $answer === null ? null : '2026-06-01 08:00:00',
                                    'created_at' => now(), 'updated_at' => now(),
                                ];
                            }
                        }
                    }
                }
            }
        }
    }

    foreach (array_chunk($rows, 300) as $chunk) {
        Subscriber::query()->insert($chunk);
    }

    $inPhp = verdictsInPhp();

    expect(count($rows))->toBeGreaterThan(1500)->and(verdictsInSql())->toBe($inPhp);

    // Who a question about could move, worked out by asking both ways.
    $movable = [];

    foreach (Subscriber::query()->toBase()->get() as $row) {
        $domain = Verdicts::domains([$row->domain])[$row->domain] ?? null;
        $with = fn (?string $answer): string => Verdicts::combined(
            Verdicts::ofAddress((object) [...(array) $row, ...$answer === null ? [] : ['validation' => $answer, 'validation_checksum' => $row->address_checksum, 'validated_at' => '2026-12-15 12:00:00']], $domain->provider ?? null),
            Verdicts::ofDomain($domain),
        )->value;

        if (in_array($with(null), ['unknown', 'risky'], true)
            && ($with('deliverable') !== $with(null) || $with('undeliverable') !== $with(null))
            && $row->validation_checksum !== $row->address_checksum
            && ! in_array($row->domain, ['unread.io', 'no-row.io'], true)) {
            $movable[] = $row->email;
        }
    }

    sort($movable);

    expect($movable)->not->toBeEmpty()
        ->and(Verdicts::whereAskable(Subscriber::query())->pluck('email')->sort()->values()->all())->toBe($movable);
})->with('databases');

it('judges as 1.1 did, and asks about nobody, before the 1.2 migration', function (): void {
    withoutOrderStub();
    Domain::factory()->create(['domain' => 'mail.io', 'state' => DomainState::Mail]);
    checkedSubscriber('warned@mail.io', AddressState::Warn);
    checkedSubscriber('fine@mail.io');

    expect(verdictsInPhp())->toBe(['fine@mail.io' => 'unknown', 'warned@mail.io' => 'risky'])
        ->and(verdictsInSql())->toBe(verdictsInPhp())
        ->and(Verdicts::whereAskable(Subscriber::query())->count())->toBe(0);
});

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
