<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Mozex\Campaigns\Addresses\Address;
use Mozex\Campaigns\Addresses\AddressFinding;
use Mozex\Campaigns\Addresses\Dns\HttpsResolver;
use Mozex\Campaigns\Addresses\Dns\Resolver;
use Mozex\Campaigns\Contracts\AddressCheck;
use Mozex\Campaigns\DatabaseFailedException;
use Mozex\Campaigns\Enums\DomainState;
use Mozex\Campaigns\Enums\Throwaway;
use Mozex\Campaigns\Models\Domain;
use Mozex\Campaigns\Models\Subscriber;
use Mozex\Campaigns\Rules\Deliverable;

/**
 * What a form shows for the address, or null when it passes.
 */
function refusalOf(mixed $email): ?string
{
    return Validator::make(['email' => $email], ['email' => [new Deliverable]])->errors()->first('email') ?: null;
}

/**
 * The HTTPS resolver chosen, each lookup answered by this.
 */
function publicResolversAnswer(Closure $answer): void
{
    app()->bind(Resolver::class, HttpsResolver::class);
    Http::preventStrayRequests();
    Http::fake($answer);
}

it('refuses an address no mailbox can have, and lets a real one through', function (): void {
    expect(refusalOf('ali@gmail.com'))->toStartWith('This isn\'t a Gmail address')
        ->and(refusalOf('someone@[127.0.0.1]'))->toStartWith('No mailbox can have this email address')
        ->and(refusalOf('two..dots@company.io'))->toStartWith('No mailbox can have this email address')
        ->and(refusalOf(['someone@company.io']))->toStartWith('No mailbox can have this email address')
        ->and(refusalOf('Someone.Else+news@Gmail.com '))->toBeNull()
        ->and(refusalOf('someone@company.io'))->toBeNull()
        // Warnings are often wrong, so none refuses anyone.
        ->and(refusalOf('asdfgh@company.io'))->toBeNull()
        ->and(refusalOf('info@company.io'))->toBeNull();
});

it('refuses what the app\'s own check fails, and goes on without one that breaks', function (): void {
    Exceptions::fake();
    $check = new class implements AddressCheck
    {
        public function check(Address $address): AddressFinding
        {
            return $address->local === 'nobody' ? AddressFinding::fail('our_rule') : throw new RuntimeException('broken');
        }
    };
    app()->bind('our-check', fn () => $check);
    config()->set('campaigns.addresses.checks.ours', $check::class);

    expect(refusalOf('nobody@company.io'))->toStartWith('No mailbox can have this email address')
        ->and(refusalOf('someone@company.io'))->toBeNull();

    // A list that names something that isn't a check never stops a sign-up,
    // and the domain is still read.
    config()->set('campaigns.addresses.checks.ours', stdClass::class);

    expect(refusalOf('someone@company.io'))->toBeNull()
        ->and(refusalOf('someone@shop.test'))->not->toBeNull();
});

it('refuses reserved and throwaway domains by name, the app\'s own lists first', function (): void {
    expect(refusalOf('someone@example.com'))->toBe('Email can\'t reach this address. Use one you can read.')
        ->and(refusalOf('someone@mailinator.com'))->toStartWith('Temporary email addresses aren\'t accepted')
        ->and(refusalOf('someone@inbox.mailinator.com'))->toStartWith('Temporary email addresses aren\'t accepted')
        // On the list too, but whoever types it meant the provider.
        ->and(refusalOf('jane@gmial.com'))->toBe('Email can\'t reach this address. Did you mean jane@gmail.com?');

    config()->set('campaigns.addresses.allow_domains', ['mailinator.com']);
    config()->set('campaigns.addresses.deny_domains', ['rival.io']);

    expect(refusalOf('someone@mailinator.com'))->toBeNull()
        ->and(refusalOf('someone@rival.io'))->toStartWith('Temporary email addresses aren\'t accepted');

    // Learned from its mail servers, which is right often enough for a
    // warning alone.
    Domain::factory()->create(['domain' => 'quiet.io', 'throwaway' => Throwaway::MailServer]);

    expect(refusalOf('someone@quiet.io'))->toBeNull();
});

it('corrects a typo of a domain the address check found dead, while its answer holds', function (array $domain, ?string $refusal): void {
    Domain::factory()->create(['domain' => 'gmaill.com', ...$domain]);

    expect(refusalOf('Jane.Doe@gmaill.com'))->toBe($refusal);
})->with([
    'dead' => [['state' => DomainState::Dead, 'typo_of' => 'gmail.com'], 'Email can\'t reach this address. Did you mean jane.doe@gmail.com?'],
    'dead, its mark yet to come' => [['state' => DomainState::Dead], 'Email can\'t reach this address. Did you mean jane.doe@gmail.com?'],
    'dead once, which one wrong answer can say' => [['state' => DomainState::DeadOnce, 'typo_of' => 'gmail.com'], null],
    'taking mail' => [['state' => DomainState::Mail], null],
    'an address only' => [['state' => DomainState::AddressOnly, 'typo_of' => 'gmail.com'], null],
    'parked' => [['state' => DomainState::Mail, 'parked' => true, 'typo_of' => 'gmail.com'], null],
    'dead, long ago' => [['state' => DomainState::Dead, 'typo_of' => 'gmail.com', 'check_after' => now()->subMinute()], null],
    'nobody could tell' => [['state' => DomainState::Unknown], null],
]);

it('never names a domain the app\'s own people are on, and lets a dead domain near nothing through', function (): void {
    Domain::factory()->dead()->create(['domain' => 'acmecorp.io', 'typo_of' => 'acmecorps.io']);
    Domain::factory()->dead()->create(['domain' => 'closed-company.io']);

    expect(refusalOf('jane@acmecorp.io'))->toBeNull()
        ->and(refusalOf('jane@closed-company.io'))->toBeNull();
});

it('lets an address a check fails through once mail has reached it', function (): void {
    $subscriber = Subscriber::factory()->create(['email' => 'ali@gmail.com']);

    expect(refusalOf('ali@gmail.com'))->not->toBeNull();

    $subscriber->forceFill(['proven_at' => now()->subYears(5), 'proven_by' => 'delivered'])->save();

    expect(refusalOf('Ali@Gmail.com'))->toBeNull()
        ->and(refusalOf('bob@gmail.com'))->not->toBeNull();
});

it('asks the databases nothing about text they can\'t compare', function (string $driver): void {
    useDatabase($driver);
    Exceptions::fake();

    expect(refusalOf("jos\xE9@gmail.com"))->toStartWith('No mailbox can have')
        ->and(refusalOf("a\0b@gmail.com"))->toStartWith('No mailbox can have')
        ->and(refusalOf(str_repeat('a', 5000).'@gmail.com'))->toStartWith('No mailbox can have')
        ->and(refusalOf("jane@gm\xFFil.com"))->toStartWith('No mailbox can have');

    Exceptions::assertNothingReported();
})->with('databases');

it('looks a near miss up live only for an app that chose the HTTPS resolver', function (): void {
    // The default resolver, which has no time limit, would be PHP's own.
    Http::preventStrayRequests();
    expect(refusalOf('jane@gmaill.com'))->toBeNull();

    $asked = [];
    publicResolversAnswer(function (Request $request) use (&$asked) {
        $asked[] = $request->data()['name'];

        return Http::response(['Status' => 3]);
    });

    expect(refusalOf('jane@gmaill.com'))->toBe('Email can\'t reach this address. Did you mean jane@gmail.com?')
        // Near nothing, so no resolver learns it.
        ->and(refusalOf('jane@closed-company.io'))->toBeNull()
        ->and(array_unique($asked))->toBe(['gmaill.com'])
        ->and(Domain::query()->count())->toBe(0);
});

it('lets the address through when DNS can\'t answer within a second', function (): void {
    $asked = 0;
    publicResolversAnswer(function (Request $request, array $options) use (&$asked) {
        $asked++;
        // Pinned, since curl finds a host through the server's own DNS
        // whatever its limits say.
        expect($options['timeout'])->toBeLessThanOrEqual(1.0)->and($options['connect_timeout'])->toBeLessThanOrEqual(1.0)
            ->and($options['curl'][CURLOPT_RESOLVE])->toBe(['cloudflare-dns.com:443:1.1.1.1,1.0.0.1']);
        usleep((int) ($options['timeout'] * 1_000_000));

        return Http::failedConnection()($request, $options);
    });
    $from = microtime(true);

    expect(refusalOf('jane@gmaill.com'))->toBeNull()
        ->and(microtime(true) - $from)->toBeLessThan(1.5)
        // The second resolver has no time left to be asked in.
        ->and($asked)->toBe(1);
});

it('reads no more than an address\'s worth of text, whatever checks the app dropped', function (): void {
    config()->set('campaigns.addresses.checks', []);
    $from = microtime(true);

    expect(refusalOf('jane@'.str_repeat('a.', 16000).'io'))->toStartWith('No mailbox can have')
        ->and(microtime(true) - $from)->toBeLessThan(0.5);
});

it('lets the address through when the tables can\'t be read, and never names the domain', function (): void {
    Exceptions::fake();
    Domain::query()->getConnection()->getSchemaBuilder()->drop('campaign_domains');

    expect(refusalOf('jane@gmaill.com'))->toBeNull();

    Exceptions::assertReported(fn (DatabaseFailedException $exception): bool => ! str_contains($exception->getMessage(), 'gmaill'));
});

it('works before the 1.1 migration, and writes nothing', function (): void {
    withoutAddressStub();

    expect(refusalOf('ali@gmail.com'))->not->toBeNull()
        ->and(refusalOf('someone@company.io'))->toBeNull()
        ->and(Subscriber::query()->count())->toBe(0);
});

it('speaks the app\'s language where the app translated it, English otherwise', function (): void {
    app('translator')->addLines(['validation.deliverable.reserved' => 'Unerreichbar.'], 'de', 'campaigns');
    app()->setLocale('de');
    app()->setFallbackLocale('de');

    expect(refusalOf('someone@example.com'))->toBe('Unerreichbar.')
        ->and(refusalOf('someone@mailinator.com'))->toStartWith('Temporary email addresses aren\'t accepted');
});
