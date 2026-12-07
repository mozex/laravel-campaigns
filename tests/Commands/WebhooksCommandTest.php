<?php

declare(strict_types=1);

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Console\OutputStyle;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Mozex\Campaigns\Sending\Drivers\MailgunDriver;
use Mozex\Campaigns\Support\Docs;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Question\Question;

const FAKE_APP_WEBHOOK = 'https://app.example.com/campaigns/webhooks/fake';

/**
 * The prompt the command asks for a driver's key at.
 */
function keyPrompt(string $words): string
{
    return "The key, used for this run only and never stored: {$words}";
}

beforeEach(function (): void {
    Http::preventStrayRequests();
    config()->set('campaigns.url', 'https://App.Example.com/');
});

it('lists each event the service needs as posting to the app\'s address or missing', function (): void {
    fakeDriver()->postsTo('delivered', 'https://APP.example.com/campaigns/webhooks/fake/')
        ->postsTo('complained', 'https://elsewhere.example.org/hooks', FAKE_APP_WEBHOOK)
        ->postsTo('failed', 'https://app.example.com/campaigns/webhooks/mailgun');

    $this->artisan('campaigns:webhooks')
        ->expectsOutputToContain("The app's webhook address: ".FAKE_APP_WEBHOOK)
        ->expectsTable(['Event', 'Posts to the address'], [
            ['delivered', 'yes'],
            ['failed', 'missing'],
            ['complained', 'yes'],
            ['unsubscribed', 'missing'],
        ])
        ->expectsOutputToContain('failed, unsubscribed don\'t post to the app yet: run campaigns:webhooks --create')
        ->assertSuccessful();

    fakeDriver()->postsTo('failed', FAKE_APP_WEBHOOK)->postsTo('unsubscribed', FAKE_APP_WEBHOOK);

    $this->artisan('campaigns:webhooks')
        ->expectsOutputToContain('Every event the package needs posts to the app.')
        ->assertSuccessful();
});

it('adds the address to the events missing it with a key asked for at the prompt, and adds nothing the second time', function (): void {
    fakeDriver()->postsTo('delivered', FAKE_APP_WEBHOOK)->postsTo('failed', 'https://elsewhere.example.org/hooks');

    $this->artisan('campaigns:webhooks', ['--create' => true])
        ->expectsQuestion(keyPrompt('any key, which the fake driver never checks'), 'key-admin')
        ->expectsOutputToContain('Added the address to failed, complained, unsubscribed.')
        ->doesntExpectOutputToContain('key-admin')
        ->assertSuccessful();

    expect(fakeDriver()->webhooks(FAKE_APP_WEBHOOK))->toBe(['delivered' => true, 'failed' => true, 'complained' => true, 'unsubscribed' => true]);

    $this->artisan('campaigns:webhooks', ['--create' => true])
        ->expectsQuestion(keyPrompt('any key, which the fake driver never checks'), 'key-admin')
        ->expectsOutputToContain('Every event the package needs already posts to the app, so nothing was added.')
        ->assertSuccessful();
});

it('asks for the key hidden, never shown when it can\'t be hidden', function (): void {
    $output = Mockery::mock(OutputStyle::class.'[askQuestion]', [new ArrayInput([]), new BufferedOutput]);
    $output->shouldReceive('askQuestion')->once()
        ->withArgs(fn (Question $question): bool => $question->isHidden() && ! $question->isHiddenFallback())
        ->andReturn('key-admin');

    expect(app(Kernel::class)->call('campaigns:webhooks', ['--create' => true], $output))->toBe(0)
        ->and(fakeDriver()->webhooks(FAKE_APP_WEBHOOK))->not->toContain(false);
});

it('refuses to add without a terminal to ask at, or without a key, changing nothing', function (array $options, ?string $answer, string $says): void {
    $command = $this->artisan('campaigns:webhooks', ['--create' => true, ...$options]);

    if ($answer !== null) {
        $command->expectsQuestion(keyPrompt('any key, which the fake driver never checks'), $answer);
    }

    $command->expectsOutputToContain($says)->assertFailed();

    expect(fakeDriver()->webhooks(FAKE_APP_WEBHOOK))->not->toContain(true);
})->with([
    'a run that can\'t ask' => [['--no-interaction' => true], null, 'this run has no terminal to ask at: run it in an interactive shell. It takes no key from an option or the environment'],
    'a blank key' => [[], "  \n", 'No key was given, so nothing was changed.'],
]);

it('refuses to add an address the service couldn\'t post to, before asking for a key', function (string $base): void {
    config()->set('campaigns.url', $base);

    $this->artisan('campaigns:webhooks', ['--create' => true])
        ->expectsOutputToContain('isn\'t a public https address, so the service couldn\'t post to it: set campaigns.url (CAMPAIGNS_URL)')
        ->assertFailed();

    expect(fakeDriver()->webhooks(FAKE_APP_WEBHOOK))->not->toContain(true);
})->with(['http://app.example.com', 'https://localhost', 'https://127.0.0.1']);

it('refuses a driver that can\'t set up its webhooks, naming it and its page', function (): void {
    config()->set('campaigns.driver', 'smtp');

    $this->artisan('campaigns:webhooks', ['--create' => true])
        ->expectsOutputToContain('The campaigns driver "smtp" can\'t list or add its service\'s webhooks, so add them in the service\'s own dashboard.'.Docs::see('getting-started/smtp.md'))
        ->assertFailed();
});

it('prints the driver\'s refusal when its service can\'t be read', function (): void {
    fakeDriver()->failReads();

    $this->artisan('campaigns:webhooks')
        ->expectsOutputToContain('Reads are failed by the fake driver\'s failReads().')
        ->assertFailed();
});

describe('on Mailgun', function (): void {
    beforeEach(function (): void {
        config()->set('campaigns.driver', 'mailgun');
        config()->set('campaigns.mail.domain', 'news.example.com');
        config()->set('campaigns.drivers.mailgun.api_key', null);
        config()->set('mail.mailers.campaigns', ['transport' => 'mailgun', 'scheme' => 'api', 'secret' => 'key-sending', 'domain' => 'news.example.com', 'endpoint' => 'api.eu.mailgun.net']);
    });

    it('lists with the reading key, naming it when it isn\'t set', function (): void {
        $this->artisan('campaigns:webhooks')
            ->expectsOutputToContain('Listing Mailgun\'s webhooks needs an account API key (campaigns.drivers.mailgun.api_key, CAMPAIGNS_MAILGUN_API_KEY)')
            ->assertFailed();

        Http::assertNothingSent();
    });

    it('adds with the typed key alone, saying the webhooks won\'t verify until their signing key is set', function (?string $signingKey, bool $warns): void {
        config()->set('campaigns.drivers.mailgun.webhook_signing_key', $signingKey);
        Http::fake(fn (ClientRequest $request): PromiseInterface => Http::response($request->method() === 'GET' ? ['webhooks' => ['delivered' => ['urls' => ['https://app.example.com/campaigns/webhooks/mailgun']]]] : []));

        $command = $this->artisan('campaigns:webhooks', ['--create' => true])
            ->expectsQuestion(keyPrompt(app(MailgunDriver::class)->webhookKey()), 'key-admin')
            ->expectsOutputToContain('Added the address to permanent_fail, temporary_fail, complained, unsubscribed.')
            ->doesntExpectOutputToContain('key-admin');

        $warning = 'The webhooks won\'t verify until campaigns.drivers.mailgun.webhook_signing_key (MAILGUN_WEBHOOK_SIGNING_KEY)';
        $warns ? $command->expectsOutputToContain($warning) : $command->doesntExpectOutputToContain($warning);
        $command->assertSuccessful()->run();

        Http::assertSentCount(5);
        Http::assertSent(fn (ClientRequest $request): bool => $request->header('Authorization') === ['Basic '.base64_encode('api:key-admin')]);
        Http::assertNotSent(fn (ClientRequest $request): bool => $request->header('Authorization') !== ['Basic '.base64_encode('api:key-admin')]);
    })->with([
        'its signing key unset' => [null, true],
        'its signing key set' => ['signing-key', false],
    ]);

    it('names the role a refused key needs, never the key', function (): void {
        Http::fake(['*' => Http::response(['message' => 'Forbidden'], 403)]);

        $this->artisan('campaigns:webhooks', ['--create' => true])
            ->expectsQuestion(keyPrompt(app(MailgunDriver::class)->webhookKey()), 'key-support')
            ->expectsOutputToContain('The key must be an account API key with the Admin or Developer role')
            ->doesntExpectOutputToContain('key-support')
            ->assertFailed();
    });
});
