<?php

declare(strict_types=1);

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Commands\WebhooksCommand;
use Mozex\Campaigns\Contracts\Drivers\SetsUpWebhooks;
use Mozex\Campaigns\Sending\Drivers\DriverManager;
use Mozex\Campaigns\Sending\Drivers\FakeDriver;
use Mozex\Campaigns\Sending\Drivers\MailgunDriver;
use Mozex\Campaigns\Support\WebhookAddress;

const MAILGUN_APP_WEBHOOK = 'https://app.example.com/campaigns/webhooks/mailgun';

const MAILGUN_WEBHOOKS_LISTED = 'https://api.eu.mailgun.net/v3/domains/mg.example.com/webhooks';

/**
 * A multipart body's fields in order, each as [name, value], read from
 * what went on the wire.
 *
 * @return list<array{0: string, 1: string}>
 */
function multipartFields(ClientRequest $request): array
{
    preg_match_all('/name="([^"]+)"\r\n(?:[^\r\n]+\r\n)*\r\n(.*?)\r\n--/s', $request->body(), $matches, PREG_SET_ORDER);

    return array_map(fn (array $match): array => [$match[1], $match[2]], $matches);
}

/**
 * Mailgun's answers: the domain's webhooks to a GET, $writes to a POST or
 * PUT (taken in order), each request kept in $requests.
 *
 * @param  array<mixed>  $webhooks
 * @param  list<PromiseInterface>  $writes
 * @param  list<ClientRequest>  $requests
 */
function mailgunWebhooks(array $webhooks, array $writes = [], ?array &$requests = null): void
{
    $requests = [];

    Http::fake(function (ClientRequest $request) use ($webhooks, &$writes, &$requests): PromiseInterface {
        $requests[] = $request;

        if ($request->method() === 'GET') {
            return Http::response($webhooks);
        }

        return array_shift($writes) ?? Http::response(['message' => 'Webhook has been created', 'webhook' => ['urls' => []]]);
    });
}

beforeEach(function (): void {
    Http::preventStrayRequests();
    config()->set('campaigns.mail.domain', 'example.com');
    config()->set('campaigns.drivers.mailgun.api_key', 'key-reader');
    config()->set('mail.mailers.campaigns', ['transport' => 'mailgun', 'scheme' => 'api', 'secret' => 'key-sending', 'domain' => 'mg.example.com', 'endpoint' => 'api.eu.mailgun.net']);
});

it('lists the domain the mailer sends through with the reading key, matching an address whatever its host\'s case or trailing slash', function (array $config, string $host): void {
    foreach ($config as $key => $value) {
        config()->set($key, $value);
    }

    mailgunWebhooks(['webhooks' => [
        'delivered' => ['urls' => ['https://APP.Example.com/campaigns/webhooks/mailgun/']],
        'permanent_fail' => ['urls' => ['https://other.example.org/hooks/mailgun']],
        'complained' => ['urls' => ['https://other.example.org/hooks/mailgun', 'https://app.example.com:443/campaigns/webhooks/mailgun']],
        'clicked' => ['urls' => [MAILGUN_APP_WEBHOOK]],
    ]], requests: $requests);

    expect(app(MailgunDriver::class)->webhooks(MAILGUN_APP_WEBHOOK))->toBe([
        'delivered' => true,
        'permanent_fail' => false,
        'temporary_fail' => false,
        'complained' => true,
        'unsubscribed' => false,
    ])
        ->and($requests)->toHaveCount(1)
        ->and($requests[0]->url())->toBe("https://{$host}/v3/domains/mg.example.com/webhooks")
        ->and($requests[0]->header('Authorization'))->toBe(['Basic '.base64_encode('api:key-reader')]);
})->with([
    'the EU region the mailer names' => [[], 'api.eu.mailgun.net'],
    'the US region, named in the driver\'s settings' => [['campaigns.drivers.mailgun.endpoint' => 'https://api.mailgun.net/'], 'api.mailgun.net'],
    'the US region, by default' => [['mail.mailers.campaigns' => ['transport' => 'mailgun', 'scheme' => 'api', 'secret' => 'key-sending', 'domain' => 'mg.example.com']], 'api.mailgun.net'],
]);

it('refuses to list without the reading key, naming it, unless a key is given', function (): void {
    config()->set('campaigns.drivers.mailgun.api_key', ' ');
    mailgunWebhooks(['webhooks' => []], requests: $requests);
    $driver = app(MailgunDriver::class);

    expect(fn (): array => $driver->webhooks(MAILGUN_APP_WEBHOOK))->toThrow(CampaignsException::class, 'campaigns.drivers.mailgun.api_key, CAMPAIGNS_MAILGUN_API_KEY')
        ->and($requests)->toBe([])
        ->and($driver->webhooks(MAILGUN_APP_WEBHOOK, 'key-admin'))->toBe(array_fill_keys(MailgunDriver::WEBHOOKS, false))
        ->and($requests[0]->header('Authorization'))->toBe(['Basic '.base64_encode('api:key-admin')]);
});

it('adds the address with the key given alone: a webhook Mailgun leaves unlisted is created, and one it lists gets its addresses back as Mailgun gave them, none included', function (): void {
    config()->set('campaigns.drivers.mailgun.api_key', null);
    mailgunWebhooks(['webhooks' => [
        'delivered' => ['urls' => ['https://APP.example.com/campaigns/webhooks/mailgun/']],
        'permanent_fail' => ['urls' => ['https://Other.example.org/hooks/mailgun/', 'https://third.example.net/x?a=1']],
        'temporary_fail' => ['urls' => []],
    ]], requests: $requests);

    $added = app(MailgunDriver::class)->createWebhooks(MAILGUN_APP_WEBHOOK, " key-admin\n");

    expect($added)->toBe(['permanent_fail', 'temporary_fail', 'complained', 'unsubscribed'])
        ->and(array_map(fn (ClientRequest $request): string => $request->method().' '.$request->url(), $requests))->toBe([
            'GET '.MAILGUN_WEBHOOKS_LISTED,
            'PUT '.MAILGUN_WEBHOOKS_LISTED.'/permanent_fail',
            'PUT '.MAILGUN_WEBHOOKS_LISTED.'/temporary_fail',
            'POST '.MAILGUN_WEBHOOKS_LISTED,
            'POST '.MAILGUN_WEBHOOKS_LISTED,
        ])
        ->and(multipartFields($requests[1]))->toBe([
            ['url', 'https://Other.example.org/hooks/mailgun/'],
            ['url', 'https://third.example.net/x?a=1'],
            ['url', MAILGUN_APP_WEBHOOK],
        ])
        ->and($requests[1]->header('Content-Type')[0] ?? '')->toStartWith('multipart/form-data; boundary=')
        ->and($requests[2]->header('Content-Type')[0] ?? '')->toStartWith('multipart/form-data; boundary=')
        ->and(multipartFields($requests[2]))->toBe([['url', MAILGUN_APP_WEBHOOK]])
        ->and($requests[3]->header('Content-Type')[0] ?? '')->toStartWith('multipart/form-data; boundary=')
        ->and(multipartFields($requests[3]))->toBe([['id', 'complained'], ['url', MAILGUN_APP_WEBHOOK]])
        ->and(multipartFields($requests[4]))->toBe([['id', 'unsubscribed'], ['url', MAILGUN_APP_WEBHOOK]]);

    foreach ($requests as $request) {
        expect($request->header('Authorization'))->toBe(['Basic '.base64_encode('api:key-admin')]);
    }
});

it('adds nothing when every webhook already posts to the app', function (): void {
    mailgunWebhooks(['webhooks' => array_fill_keys(MailgunDriver::WEBHOOKS, ['urls' => ['https://a.example.org/1', 'https://b.example.org/2', MAILGUN_APP_WEBHOOK]])], requests: $requests);

    expect(app(MailgunDriver::class)->createWebhooks(MAILGUN_APP_WEBHOOK, 'key-admin'))->toBe([])
        ->and($requests)->toHaveCount(1);
});

it('refuses, changing nothing, when a webhook missing the address already posts to as many as Mailgun takes', function (): void {
    $full = ['urls' => ['https://a.example.org/1', 'https://b.example.org/2', 'https://c.example.org/3']];
    mailgunWebhooks(['webhooks' => ['temporary_fail' => $full, 'unsubscribed' => $full]], requests: $requests);

    expect(fn (): array => app(MailgunDriver::class)->createWebhooks(MAILGUN_APP_WEBHOOK, 'key-admin'))
        ->toThrow(CampaignsException::class, 'Mailgun posts temporary_fail, unsubscribed on mg.example.com to 3 addresses already, the most it takes, so nothing was changed')
        ->and($requests)->toHaveCount(1)
        ->and($requests[0]->method())->toBe('GET');
});

it('writes nothing over a list it can\'t read, since a write replaces the webhook\'s whole list', function (array $answer): void {
    mailgunWebhooks($answer, requests: $requests);

    expect(fn (): array => app(MailgunDriver::class)->createWebhooks(MAILGUN_APP_WEBHOOK, 'key-admin'))->toThrow(CampaignsException::class, 'couldn\'t be read')
        ->and($requests)->toHaveCount(1);
})->with([
    'no webhooks map' => [['items' => []]],
    'a list for a map' => [['webhooks' => [['urls' => []]]]],
    'a webhook without its addresses' => [['webhooks' => ['delivered' => ['url' => MAILGUN_APP_WEBHOOK]]]],
    'addresses that aren\'t a list' => [['webhooks' => ['complained' => ['urls' => MAILGUN_APP_WEBHOOK]]]],
    'an address that isn\'t text' => [['webhooks' => ['unsubscribed' => ['urls' => [42]]]]],
]);

it('names the key a refusal needs, never the key itself, Mailgun\'s words or what failed underneath', function (Closure $call, Closure $answer, string $says): void {
    Exceptions::fake();
    Http::fake(['*' => $answer]);
    $exception = null;

    try {
        $call(app(MailgunDriver::class));
    } catch (CampaignsException $exception) {
    }

    expect($exception?->getMessage())->toContain($says)
        ->not->toContain('key-admin')
        ->not->toContain('key-reader')
        ->not->toContain('Forbidden for person@example.org')
        ->and($exception?->getPrevious())->toBeNull();

    Exceptions::assertNothingReported();
})->with([
    'a typed key Mailgun refuses' => [
        fn (MailgunDriver $driver): array => $driver->createWebhooks(MAILGUN_APP_WEBHOOK, 'key-admin'),
        fn (): PromiseInterface => Http::response(['message' => 'Forbidden for person@example.org'], 403),
        'Mailgun answered 403 when the domain\'s webhooks were read. The key must be an account API key with the Admin or Developer role',
    ],
    'the reading key Mailgun refuses' => [
        fn (MailgunDriver $driver): array => $driver->webhooks(MAILGUN_APP_WEBHOOK),
        fn (): PromiseInterface => Http::response(['message' => 'Forbidden for person@example.org'], 401),
        'Mailgun answered 401 when the domain\'s webhooks were read. campaigns.drivers.mailgun.api_key (CAMPAIGNS_MAILGUN_API_KEY) must be an account API key',
    ],
    'a domain the region doesn\'t hold' => [
        fn (MailgunDriver $driver): array => $driver->webhooks(MAILGUN_APP_WEBHOOK),
        fn (): PromiseInterface => Http::response(['message' => 'Forbidden for person@example.org'], 404),
        'Check that the domain mg.example.com exists in the region campaigns.drivers.mailgun.endpoint names.',
    ],
    'a lost connection' => [
        fn (MailgunDriver $driver): array => $driver->webhooks(MAILGUN_APP_WEBHOOK, 'key-admin'),
        fn (): never => throw new ConnectionException('cURL error 7 for https://api:key-admin@api.eu.mailgun.net/'),
        'Mailgun couldn\'t be reached (ConnectionException).',
    ],
    'an answer that isn\'t JSON' => [
        fn (MailgunDriver $driver): array => $driver->webhooks(MAILGUN_APP_WEBHOOK, 'key-admin'),
        fn (): PromiseInterface => Http::response('<html>Forbidden for person@example.org</html>'),
        'Mailgun\'s answer couldn\'t be read.',
    ],
    'a blank key' => [
        fn (MailgunDriver $driver): array => $driver->createWebhooks(MAILGUN_APP_WEBHOOK, " \t"),
        fn (): never => throw new RuntimeException('A request went out.'),
        'No Mailgun API key was given',
    ],
]);

it('names the webhooks it added before a write failed, so a run again adds only the rest', function (): void {
    mailgunWebhooks(['webhooks' => []], [Http::response([]), Http::response(['message' => 'Bad request'], 400)], $requests);

    expect(fn (): array => app(MailgunDriver::class)->createWebhooks(MAILGUN_APP_WEBHOOK, 'key-admin'))
        ->toThrow(CampaignsException::class, 'Mailgun answered 400 when a webhook was added. delivered had the address added before it; running it again adds the rest.')
        ->and($requests)->toHaveCount(3);
});

it('sets up webhooks with no setting of its own, outside the abilities the overview names', function (): void {
    config()->set('campaigns.driver', 'mailgun');
    config()->set('campaigns.drivers.mailgun.api_key', null);
    config()->set('campaigns.drivers.mailgun.webhook_signing_key', null);
    $driver = app(DriverManager::class)->active();

    expect(DriverManager::ability($driver, SetsUpWebhooks::class))->toBe($driver)
        ->and(DriverManager::abilities($driver))->toBe([])
        ->and(DriverManager::ABILITIES)->not->toContain(SetsUpWebhooks::class);
});

it('marks every parameter that carries the key as sensitive', function (string $class, string $method): void {
    $parameters = array_filter((new ReflectionMethod($class, $method))->getParameters(), fn (ReflectionParameter $parameter): bool => $parameter->getName() === 'key');

    expect($parameters)->toHaveCount(1)
        ->and(array_values($parameters)[0]->getAttributes(SensitiveParameter::class))->toHaveCount(1);
})->with([
    [MailgunDriver::class, 'webhooks'],
    [MailgunDriver::class, 'createWebhooks'],
    [MailgunDriver::class, 'givenKey'],
    [MailgunDriver::class, 'domainWebhooks'],
    [MailgunDriver::class, 'webhooksRequest'],
    [FakeDriver::class, 'webhooks'],
    [FakeDriver::class, 'createWebhooks'],
    [WebhooksCommand::class, 'add'],
]);

it('matches addresses with the scheme and host in any case, a default port or none, and a trailing slash or none', function (string $stored, bool $same): void {
    expect(WebhookAddress::same($stored, MAILGUN_APP_WEBHOOK))->toBe($same);
})->with([
    ['HTTPS://App.Example.COM/campaigns/webhooks/mailgun', true],
    ['https://app.example.com/campaigns/webhooks/mailgun/', true],
    ['https://app.example.com:443/campaigns/webhooks/mailgun', true],
    [' https://app.example.com/campaigns/webhooks/mailgun ', true],
    ['https://app.example.com/campaigns/webhooks/Mailgun', false],
    ['http://app.example.com/campaigns/webhooks/mailgun', false],
    ['https://app.example.com:8443/campaigns/webhooks/mailgun', false],
    ['https://app.example.com/campaigns/webhooks/mailgun?x=1', false],
    ['https://www.app.example.com/campaigns/webhooks/mailgun', false],
]);
