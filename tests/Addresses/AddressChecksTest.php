<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Exceptions;
use Mozex\Campaigns\Addresses\Address;
use Mozex\Campaigns\Addresses\AddressFinding;
use Mozex\Campaigns\Addresses\AddressRules;
use Mozex\Campaigns\Addresses\Checks\Gibberish;
use Mozex\Campaigns\Addresses\Checks\GmailName;
use Mozex\Campaigns\Addresses\Checks\ProviderName;
use Mozex\Campaigns\Addresses\Checks\RoleName;
use Mozex\Campaigns\Addresses\Checks\Syntax;
use Mozex\Campaigns\Addresses\Checks\TestName;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Contracts\AddressCheck;
use Mozex\Campaigns\Enums\AddressState;

/**
 * A check of an app's own: nobody from a competitor, and one that breaks.
 */
class AppAddressCheck implements AddressCheck
{
    public function check(Address $address): AddressFinding
    {
        return match ($address->domain) {
            'rival.net' => AddressFinding::fail('competitor'),
            'unsure.net' => AddressFinding::unknown(),
            'broken.net' => throw new RuntimeException("Can't read {$address->email}"),
            default => AddressFinding::pass(),
        };
    }
}

/**
 * @param  class-string<AddressCheck>  $check
 * @return array{0: ?string, 1: ?string}
 */
function found(string $check, string $email): array
{
    $finding = (new $check)->check(Address::parse($email));

    return [$finding->state?->value, $finding->reason];
}

it('takes an address apart, keeping a domain DNS can hold and the inbox Gmail\'s spellings share', function (string $email, ?string $domain, ?string $inbox): void {
    $address = Address::parse($email);

    expect($address->storedDomain())->toBe($domain)
        ->and($address->inbox())->toBe($inbox);
})->with([
    'a plain address' => ['Mia@Company.io', 'company.io', null],
    'dots and a tag at Gmail' => [' J.Ane.Doe+shop@Gmail.com ', 'gmail.com', 'janedoe@gmail.com'],
    'Googlemail is Gmail' => ['janedoe@googlemail.com', 'googlemail.com', 'janedoe@gmail.com'],
    'dots elsewhere are another person' => ['j.ane@outlook.com', 'outlook.com', null],
    'a business domain Google hosts' => ['j.ane+x@company.io', 'company.io', null],
    'only a tag' => ['+news@gmail.com', 'gmail.com', null],
    'an @ in quotes' => ['"a@b"@company.io', 'company.io', null],
    'no @ at all' => ['not an address', null, null],
    'nothing after the @' => ['mia@', null, null],
    'an IP address in brackets' => ['mia@[192.0.2.1]', null, null],
    'an IP address' => ['mia@192.0.2.1', null, null],
    'a domain outside ASCII' => ['mia@bücher.de', null, null],
    'a domain of one label' => ['mia@intranet', null, null],
    'a domain too long for DNS' => ['m@'.str_repeat(str_repeat('a', 60).'.', 5).'com', null, null],
]);

it('fails an address nobody\'s mailbox has', function (string $email, ?string $state, ?string $reason): void {
    expect(found(Syntax::class, $email))->toBe([$state, $reason]);
})->with([
    ['mia@company.io', 'pass', null],
    ['josé@company.io', 'pass', null],
    ['mia@[192.0.2.1]', 'fail', 'ip_domain'],
    ['mia@[ipv6:2001:db8::1]', 'fail', 'ip_domain'],
    ['mia@192.0.2.1', 'fail', 'ip_domain'],
    ['mia.company.io', 'fail', 'malformed'],
    ['mia..x@company.io', 'fail', 'malformed'],
    ['mia@', 'fail', 'malformed'],
]);

it('holds a Gmail name to Google\'s rule, and no other domain\'s', function (string $email, string $state, ?string $reason): void {
    expect(found(GmailName::class, $email))->toBe([$state, $reason]);
})->with([
    'seven letters' => ['janedoe@gmail.com', 'pass', null],
    'thirty letters' => [str_repeat('a', 30).'@gmail.com', 'pass', null],
    'thirty letters and dots' => [implode('.', str_split(str_repeat('ab', 15), 3)).'@gmail.com', 'pass', null],
    'six' => ['janedo@gmail.com', 'warn', 'short_name'],
    'six, its dots not counted' => ['jane.do@googlemail.com', 'warn', 'short_name'],
    'five' => ['janed@gmail.com', 'fail', 'gmail_name'],
    'five with dots and a long tag' => ['j.a.n.e.d+newsletter@gmail.com', 'fail', 'gmail_name'],
    'a tag after a dot, which Gmail ignores' => ['jane.doe.+news@gmail.com', 'pass', null],
    'thirty-one' => [str_repeat('a', 31).'@gmail.com', 'fail', 'gmail_name'],
    'an underscore' => ['jane_doe@gmail.com', 'fail', 'gmail_name'],
    'a dash' => ['jane-doe@gmail.com', 'fail', 'gmail_name'],
    'letters outside English' => ['joséphine@gmail.com', 'fail', 'gmail_name'],
    'the same name elsewhere' => ['jd_1@company.io', 'pass', null],
]);

it('warns of a name Yahoo and AOL wouldn\'t give out', function (string $email, string $state, ?string $reason): void {
    expect(found(ProviderName::class, $email))->toBe([$state, $reason]);
})->with([
    ['jane.doe_92@yahoo.com', 'pass', null],
    ['j@aol.com', 'pass', null],
    ['92jane@yahoo.com', 'warn', 'provider_name'],
    ['jane.@yahoo.fr', 'warn', 'provider_name'],
    ['jane_@ymail.com', 'warn', 'provider_name'],
    ['jane.d.oe@aol.com', 'warn', 'provider_name'],
    ['jane._doe@yahoo.com', 'warn', 'provider_name'],
    'a disposable address of a real one' => ['jane-shopping2@yahoo.com', 'pass', null],
    'Yahoo Japan is another company' => ['92jane@yahoo.co.jp', 'pass', null],
    'another provider' => ['92jane@outlook.com', 'pass', null],
]);

it('warns of a name typed at random, and not of names that only look it', function (string $email, string $state): void {
    expect(found(Gibberish::class, $email))->toBe([$state, $state === 'warn' ? 'gibberish' : null]);
})->with([
    ['qwerty12@company.io', 'warn'],
    ['asdfgh@company.io', 'warn'],
    ['xlkjhx@company.io', 'warn'],
    ['bcd.fgh@company.io', 'warn'],
    ['xkcdplmqa@company.io', 'warn'],
    ['www.jane@company.io', 'warn'],
    ['liberty@company.io', 'pass'],
    ['ewert@company.io', 'pass'],
    ['trewin@company.io', 'pass'],
    ['lynchb@company.io', 'pass'],
    ['bcdfg@company.io', 'pass'],
    ['schwartz@company.io', 'pass'],
    ['вадим@company.io', 'pass'],
    ['jane+qwerty@company.io', 'pass'],
]);

it('warns of an address for a job, and of a name people try forms with', function (string $check, string $email, string $state, ?string $reason): void {
    expect(found($check, $email))->toBe([$state, $reason]);
})->with([
    [RoleName::class, 'info@company.io', 'warn', 'role'],
    [RoleName::class, 'no-reply@company.io', 'warn', 'role'],
    [RoleName::class, 'sales+eu@company.io', 'warn', 'role'],
    [RoleName::class, 'informatics@company.io', 'pass', null],
    [RoleName::class, 'mediana@company.io', 'pass', null],
    [TestName::class, 'test@company.io', 'warn', 'test_name'],
    [TestName::class, 'test.user01@company.io', 'warn', 'test_name'],
    [TestName::class, 'asdf@company.io', 'warn', 'test_name'],
    [TestName::class, 'testa@company.io', 'pass', null],
    [TestName::class, 'samplemia@company.io', 'pass', null],
]);

it('reads an address with every check, the worst answer winning and each reason kept', function (): void {
    $rules = app(AddressRules::class);

    expect($rules->read(Address::parse('jane.doe@company.io')))->toBe(['state' => AddressState::Pass, 'reasons' => [], 'failed_by' => null])
        ->and($rules->read(Address::parse('test01@gmail.com')))->toBe(['state' => AddressState::Warn, 'reasons' => ['short_name', 'test_name'], 'failed_by' => null])
        ->and($rules->read(Address::parse('test@gmail.com')))->toBe(['state' => AddressState::Fail, 'reasons' => ['gmail_name', 'test_name'], 'failed_by' => 'gmail_name']);
});

it('runs an app\'s own check beside the package\'s, drops one set to null, and tells the change by its fingerprint', function (): void {
    Exceptions::fake();
    $shipped = app(AddressRules::class)->fingerprint();

    config()->set('campaigns.addresses.checks.ours', AppAddressCheck::class);
    $added = app(AddressRules::class);
    $added->fingerprint();

    config()->set('campaigns.addresses.checks.role', null);
    $dropped = app(AddressRules::class);

    expect($added->read(Address::parse('info@rival.net')))->toBe(['state' => AddressState::Fail, 'reasons' => ['role', 'competitor'], 'failed_by' => 'competitor'])
        ->and($added->read(Address::parse('mia@unsure.net')))->toBe(['state' => AddressState::Pass, 'reasons' => [], 'failed_by' => null])
        ->and($dropped->read(Address::parse('info@company.io')))->toBe(['state' => AddressState::Pass, 'reasons' => [], 'failed_by' => null])
        ->and(app(AddressRules::class)->fingerprint())->toBe($dropped->fingerprint())
        ->and([$shipped, $added->fingerprint(), $dropped->fingerprint()])->each->toBeInt()->toBeGreaterThanOrEqual(0)->toBeLessThanOrEqual(2147483647)
        ->and(array_unique([$shipped, $added->fingerprint(), $dropped->fingerprint()]))->toHaveCount(3);
});

it('reports a check that throws once, without the address, and counts it against nobody', function (): void {
    Exceptions::fake();
    config()->set('campaigns.addresses.checks.ours', AppAddressCheck::class);
    $rules = app(AddressRules::class);

    expect($rules->read(Address::parse('info@broken.net')))->toBe(['state' => AddressState::Warn, 'reasons' => ['role'], 'failed_by' => null])
        ->and($rules->read(Address::parse('mia@broken.net')))->toBe(['state' => AddressState::Pass, 'reasons' => [], 'failed_by' => null]);

    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(fn (CampaignsException $exception): bool => str_contains($exception->getMessage(), AppAddressCheck::class)
        && str_contains($exception->getMessage(), RuntimeException::class)
        && ! str_contains($exception->getMessage(), '@')
        && $exception->getPrevious() === null);
});

it('refuses a check that isn\'t one, and a reason that could hold an address', function (): void {
    config()->set('campaigns.addresses.checks.ours', stdClass::class);

    expect(fn () => app(AddressRules::class)->fingerprint())->toThrow(CampaignsException::class, '"ours" in campaigns.addresses.checks must be a class implementing')
        ->and(fn () => AddressFinding::warn('mia@company.io'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => AddressFinding::fail(str_repeat('a', 33)))->toThrow(InvalidArgumentException::class);
});
