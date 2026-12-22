<?php

declare(strict_types=1);

use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Mozex\Campaigns\Actions\CreateApiTokenAction;
use Mozex\Campaigns\Enums\Rights;
use Mozex\Campaigns\Models\ApiToken;
use Mozex\Campaigns\Sending\Drivers\MailgunDriver;
use Mozex\Campaigns\Sending\Drivers\SesDriver;
use Mozex\Campaigns\Tests\Fixtures\OAuth\Staff;

/**
 * Runs while the app registers, before the package does: an app whose
 * environment isn't the test runner's.
 */
class RunsOutsideTests extends ServiceProvider
{
    public function register(): void
    {
        $this->app['env'] = 'local';
    }
}

describe('the campaigns mailer', function (): void {
    it('is written from the driver\'s settings when the app has none', function (): void {
        bootWithConfig([
            'campaigns.driver' => 'mailgun',
            'campaigns.drivers.mailgun.domain' => 'mg.example.com',
            'campaigns.drivers.mailgun.secret' => 'key-123',
            'campaigns.drivers.mailgun.endpoint' => 'https://api.eu.mailgun.net/',
        ]);

        expect(config('mail.mailers.campaigns'))->toBe([
            'transport' => 'mailgun',
            'scheme' => 'api',
            'domain' => 'mg.example.com',
            'secret' => 'key-123',
            'endpoint' => 'api.eu.mailgun.net',
            'client' => MailgunDriver::CLIENT_LIMITS,
        ]);
    });

    it('takes the sending domain and Mailgun\'s US host when unset, and an empty secret the driver refuses', function (): void {
        bootWithConfig(['campaigns.driver' => 'mailgun', 'campaigns.mail.domain' => 'news.example.com']);

        expect(config('mail.mailers.campaigns'))
            ->domain->toBe('news.example.com')
            ->secret->toBe('')
            ->endpoint->toBe('api.mailgun.net');
    });

    it('takes the campaigns From address\'s domain when no domain is set, never the app\'s own sender', function (): void {
        bootWithConfig([
            'campaigns.driver' => 'mailgun',
            'campaigns.mail.from.address' => 'hello@news.example.com',
            'mail.from.address' => 'receipts@example.com',
        ]);

        expect(config('mail.mailers.campaigns.domain'))->toBe('news.example.com');

        bootWithConfig(['campaigns.driver' => 'mailgun', 'mail.from.address' => 'receipts@example.com']);

        expect(config('mail.mailers.campaigns.domain'))->toBeNull();
    });

    it('is SES\'s ses-v2 transport with no retries', function (): void {
        bootWithConfig(['campaigns.driver' => 'ses']);

        expect(config('mail.mailers.campaigns'))->toBe([
            'transport' => 'ses-v2',
            'retries' => 0,
            'http' => SesDriver::HTTP_LIMITS,
        ]);
    });

    it('takes SES\'s own keys, region and configuration set where they are set', function (): void {
        bootWithConfig([
            'campaigns.driver' => 'ses',
            'campaigns.drivers.ses.key' => 'AKIA-CAMPAIGNS',
            'campaigns.drivers.ses.secret' => 'secret-key',
            'campaigns.drivers.ses.region' => 'eu-west-1',
            'campaigns.drivers.ses.configuration_set' => 'campaigns',
        ]);

        expect(config('mail.mailers.campaigns'))->toBe([
            'transport' => 'ses-v2',
            'retries' => 0,
            'key' => 'AKIA-CAMPAIGNS',
            'secret' => 'secret-key',
            'region' => 'eu-west-1',
            'options' => ['ConfigurationSetName' => 'campaigns'],
            'http' => SesDriver::HTTP_LIMITS,
        ]);
    });

    it('is left to the app for the SMTP and fake drivers and one an app registers', function (string $driver): void {
        bootWithConfig(['campaigns.driver' => $driver]);

        expect(config('mail.mailers.campaigns'))->toBeNull();
    })->with(['smtp', 'fake', 'postmark']);

    it('never touches a mailer the app defines, under the name it gives', function (): void {
        bootWithConfig([
            'campaigns.driver' => 'mailgun',
            'campaigns.mail.mailer' => 'newsletter',
            'mail.mailers.campaigns' => ['transport' => 'log'],
        ]);

        expect(config('mail.mailers.campaigns'))->toBe(['transport' => 'log'])
            ->and(config('mail.mailers.newsletter.transport'))->toBe('mailgun');

        bootWithConfig(['campaigns.driver' => 'mailgun', 'mail.mailers.campaigns' => ['transport' => 'array']]);

        expect(config('mail.mailers.campaigns'))->toBe(['transport' => 'array']);
    });
});

describe('the test runner\'s defaults', function (): void {
    it('send nothing and read no service under unit tests, the mailer still production\'s', function (): void {
        bootWithConfig([
            'campaigns.driver' => 'mailgun',
            'campaigns.drivers.mailgun.webhook_signing_key' => 'signing',
            'campaigns.drivers.mailgun.api_key' => 'reading',
            'campaigns.drivers.mailgun.domain' => 'mg.example.com',
            'campaigns.drivers.ses.webhook_secret' => 'secret',
            'campaigns.postmaster.credentials' => 'credentials',
        ]);

        expect(config('campaigns.driver'))->toBe('fake')
            ->and(config('campaigns.drivers.mailgun.webhook_signing_key'))->toBeNull()
            ->and(config('campaigns.drivers.mailgun.api_key'))->toBeNull()
            ->and(config('campaigns.drivers.ses.webhook_secret'))->toBeNull()
            ->and(config('campaigns.postmaster.credentials'))->toBeNull()
            ->and(config('mail.mailers.campaigns.transport'))->toBe('mailgun')
            ->and(config('mail.mailers.campaigns.domain'))->toBe('mg.example.com');
    });

    it('stay off when switched off, and outside unit tests', function (string $case): void {
        $config = ['campaigns.drivers.mailgun.api_key' => 'reading', 'campaigns.postmaster.credentials' => 'credentials'];

        $case === 'switched off'
            ? bootWithConfig([...$config, 'campaigns.testing_defaults' => false])
            : bootWithConfig($config, [RunsOutsideTests::class]);

        expect(config('campaigns.drivers.mailgun.api_key'))->toBe('reading')
            ->and(config('campaigns.postmaster.credentials'))->toBe('credentials');
    })->with(['switched off', 'outside unit tests']);
});

describe('maintenance mode', function (): void {
    it('answers the package\'s pages and webhooks during maintenance, and the MCP server as the app does', function (): void {
        $this->app->maintenanceMode()->activate([]);

        $page = $this->get('/campaigns/u/'.str_repeat('a', 40));
        $webhook = $this->post('/campaigns/webhooks/fake');
        $server = $this->postJson('/mcp/campaigns', []);

        $this->app->maintenanceMode()->deactivate();

        expect($page->status())->not->toBe(503)
            ->and($webhook->status())->not->toBe(503)
            ->and($server->status())->toBe(503);
    });
});

describe('the MCP server\'s throttle', function (): void {
    it('is the shipped middleware, 120 calls a minute per principal\'s class and id', function (): void {
        $token = ApiToken::factory()->create(['id' => 7]);
        $person = new Staff;
        $person->id = 7;
        $limiter = RateLimiter::limiter('campaigns.mcp');
        $request = fn (mixed $user) => tap(request()->duplicate(), fn ($request) => $request->setUserResolver(fn (): mixed => $user));

        $forToken = $limiter($request($token));
        $forPerson = $limiter($request($person));

        expect(config('campaigns.mcp.middleware'))->toBe(['throttle:campaigns.mcp'])
            ->and(Route::getRoutes()->getByName('campaigns.mcp')?->gatherMiddleware())->toContain('throttle:campaigns.mcp')
            ->and($forToken->maxAttempts)->toBe(120)
            ->and($forToken->key)->toBe('campaigns.mcp:'.ApiToken::class.':7')
            ->and($forPerson->key)->toBe('campaigns.mcp:'.Staff::class.':7');
    });

    it('refuses the call past the limit, as Laravel\'s throttle does', function (): void {
        [, $raw] = app(CreateApiTokenAction::class)->execute('laptop', Rights::Full);
        $key = 'campaigns.mcp:'.ApiToken::class.':'.ApiToken::query()->where('name', 'laptop')->sole()->id;

        foreach (range(1, 120) as $ignored) {
            RateLimiter::increment(md5('campaigns.mcp'.$key));
        }

        bearerCall($raw)->assertStatus(429);
    });
});
