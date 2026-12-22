<?php

declare(strict_types=1);

use Mozex\Campaigns\Support\Flare\CensorSensitiveData;
use Mozex\Campaigns\Support\SensitiveData;
use Spatie\FlareClient\AttributesProviders\SymfonyRequestAttributesProvider;
use Spatie\FlareClient\AttributesProviders\SymfonyResponseAttributesProvider;
use Spatie\FlareClient\Enums\FlareEntityType;
use Spatie\FlareClient\Flare;
use Spatie\FlareClient\FlareConfig;
use Spatie\FlareClient\ReportFactory;
use Spatie\FlareClient\Senders\NullSender;
use Spatie\FlareClient\Spans\Span;
use Spatie\FlareClient\Spans\SpanEvent;
use Spatie\FlareClient\Support\Container;
use Spatie\FlareClient\Support\Redactor;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

const FLARE_TOKEN = 'Fl4reT0kenFl4reT0ken';

const FLARE_ADDRESS = 'person@example.com';

beforeEach(function (): void {
    $this->argv = $_SERVER['argv'] ?? null;
});

afterEach(function (): void {
    $_SERVER['argv'] = $this->argv;
    Container::instance()->reset();
});

/**
 * Flare as an app's config builds it, sending nowhere, from a fresh
 * container: Flare keeps one container per process.
 */
function offlineFlare(FlareConfig $config): Flare
{
    Container::instance()->reset();

    return Flare::make($config->sendUsing(NullSender::class));
}

/**
 * What Flare records of an incoming request, through its own provider:
 * laravel-flare's middleware extends it and skips it on the console.
 *
 * @return array<string, mixed>
 */
function requestAttributes(Request $request): array
{
    return (new SymfonyRequestAttributesProvider(new Redactor, $request))->toArray();
}

/**
 * The request's or the answer's headers Flare recorded, by their name in
 * lower case: an attribute for each from flare-client-php 3.7, one for all
 * of them before.
 *
 * @param  array<array-key, mixed>  $attributes
 * @return array<string, mixed>
 */
function flareHeaders(array $attributes, string $side = 'request'): array
{
    $headers = $attributes["http.{$side}.headers"] ?? [];

    foreach ($attributes as $key => $value) {
        if (str_starts_with((string) $key, "http.{$side}.header.")) {
            $headers[substr((string) $key, strlen("http.{$side}.header."))] = $value;
        }
    }

    return array_map(fn (mixed $value): mixed => is_array($value) ? implode(', ', $value) : $value, array_change_key_case($headers));
}

it('censors the request, the route and the outgoing requests a report carries', function (): void {
    $flare = offlineFlare(FlareConfig::make('key')->collectExternalHttp(withTraces: false, withErrors: true));
    $flare->tracer->startTrace();
    $flare->externalHttp()?->recordSending('https://api.mailgun.net/v3/mg.example.com/bounces/person%40example.com', 'GET', 0, ['Authorization' => 'Basic a2V5']);
    $flare->externalHttp()?->recordReceived(404, 0, []);

    $report = $flare->reporter->createReport(new RuntimeException('Failed.'));
    $report->addAttributes(requestAttributes(Request::create('https://app.example.com/campaigns/u/'.FLARE_TOKEN.'?utm_source=mail', 'POST', ['List-Unsubscribe' => 'One-Click'])));
    // As laravel-flare 3.6.1's LaravelRouteAttributesProvider writes them.
    $report->addAttributes(['laravel.route.name' => 'campaigns.unsubscribe.submit', 'laravel.route.parameters' => ['token' => FLARE_TOKEN], 'http.route' => 'campaigns/u/{token}']);

    $handled = (new CensorSensitiveData)->handle($report, fn (ReportFactory $report): ReportFactory => $report);
    $payload = $handled->toArray();
    $request = $payload['attributes'];
    $lookup = $payload['events'][0]['attributes'];

    expect($handled)->toBe($report)
        ->and($request['url.full'])->toBe('https://app.example.com/campaigns/u/'.SensitiveData::CENSORED.'?utm_source=mail')
        ->and($request['url.path'])->toBe('/campaigns/u/'.SensitiveData::CENSORED)
        ->and($request['url.query'])->toBe('utm_source=mail')
        ->and($request['laravel.route.parameters'])->toBe(['token' => SensitiveData::CENSORED])
        ->and($request['http.route'])->toBe('campaigns/u/{token}')
        ->and($request['http.request.body.contents'])->toBe(['List-Unsubscribe' => 'One-Click', 'utm_source' => 'mail'])
        ->and($lookup['url.full'])->toBe('https://api.mailgun.net/v3/mg.example.com/bounces/'.SensitiveData::CENSORED)
        ->and($lookup['url.path'])->toBe('/v3/mg.example.com/bounces/'.SensitiveData::CENSORED)
        ->and(flareHeaders($lookup))->toBe(['authorization' => SensitiveData::CENSORED])
        // The stack trace's code snippets quote this file, so only what
        // Flare recorded is read.
        ->and(json_encode([$payload['attributes'], $payload['events']]))->not->toContain(FLARE_TOKEN)->not->toContain('person%40example.com');
});

it('censors a tool call\'s arguments and token by the server\'s path, keeping the app\'s own requests', function (): void {
    $call = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'find_subscriber', 'arguments' => ['email' => FLARE_ADDRESS]]]);
    $flare = offlineFlare(FlareConfig::make('key'));

    $report = $flare->reporter->createReport(new RuntimeException('Failed.'));
    $report->addAttributes(requestAttributes(Request::create('https://app.example.com/mcp/campaigns', 'POST', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer secret-token'], content: (string) $call)));
    (new CensorSensitiveData)->handle($report, fn (ReportFactory $report): ReportFactory => $report);

    $own = $flare->reporter->createReport(new RuntimeException('Failed.'));
    $own->addAttributes(requestAttributes(Request::create('https://app.example.com/api/login', 'POST', ['code' => '123456', 'params' => ['arguments' => 'kept']], server: ['HTTP_AUTHORIZATION' => 'Bearer app-token'])));
    $before = $own->attributes;
    (new CensorSensitiveData)->handle($own, fn (ReportFactory $report): ReportFactory => $report);

    expect($report->attributes['http.request.body.contents']['params'])->toBe(['name' => 'find_subscriber', 'arguments' => SensitiveData::CENSORED])
        ->and(flareHeaders($report->attributes)['authorization'])->toBe(SensitiveData::CENSORED)
        ->and(json_encode($report->toArray()['attributes']))->not->toContain(FLARE_ADDRESS)->not->toContain('secret-token')
        ->and($own->attributes)->toBe($before);
});

it('censors the address in the command line of a report Flare builds itself', function (array $argv, bool $console): void {
    $_SERVER['argv'] = $argv;
    $config = FlareConfig::make('key')->collectServerInfo();

    // Last, after the middleware that adds the command line, as
    // laravel-flare's defaultCollects() lists flare_middleware.
    $flare = offlineFlare(($console ? $config->collectCommands() : $config)->collectFlareMiddleware([CensorSensitiveData::class => []]));

    $payload = $flare->reporter->createReport(new RuntimeException('Failed.'))->toArray();

    expect(json_encode($payload['attributes']))->not->toContain(FLARE_ADDRESS)
        ->and(json_encode($payload['attributes']['process.command_args']))->toContain(SensitiveData::CENSORED)
        ->and($payload['attributes']['flare.entry_point.value'])->toContain('campaigns:import-provider-suppressions example.com');
})->with([
    'joined, with the console middleware' => [['artisan', 'campaigns:import-provider-suppressions', 'example.com', '--email='.FLARE_ADDRESS], true],
    'apart, with the console middleware' => [['artisan', 'campaigns:import-provider-suppressions', 'example.com', '--email', FLARE_ADDRESS], true],
    'joined, from the process alone' => [['artisan', 'campaigns:import-provider-suppressions', 'example.com', '--email='.FLARE_ADDRESS], false],
    'apart, from the process alone' => [['artisan', 'campaigns:import-provider-suppressions', 'example.com', '--email', FLARE_ADDRESS], false],
]);

it('keeps another command\'s line as Flare recorded it', function (): void {
    $_SERVER['argv'] = ['artisan', 'users:invite', '--email='.FLARE_ADDRESS];
    $flare = offlineFlare(FlareConfig::make('key')->collectServerInfo()->collectFlareMiddleware([CensorSensitiveData::class => []]));

    $report = $flare->reporter->createReport(new RuntimeException('Failed.'));

    expect($report->attributes)->not->toHaveKey('process.command_args')
        ->and($report->toArray()['attributes']['process.command_args'])->toBe(['artisan', 'users:invite', '--email='.FLARE_ADDRESS]);
});

it('keeps the command line out of traces\' process attributes with the documented setting', function (): void {
    $_SERVER['argv'] = ['artisan', 'campaigns:import-provider-suppressions', 'example.com', '--email='.FLARE_ADDRESS];
    $flare = offlineFlare(FlareConfig::make('key')->collectServerInfo(php: [FlareEntityType::Errors])->collectFlareMiddleware([CensorSensitiveData::class => []]));

    $report = $flare->reporter->createReport(new RuntimeException('Failed.'));

    expect($report->resource->export(FlareEntityType::Traces))->not->toHaveKey('process.command_args')
        ->and(json_encode($report->toArray()['attributes']))->not->toContain(FLARE_ADDRESS);
});

it('censors each sampled span as it ends: a request\'s name, address, body and answer, and an outgoing request', function (): void {
    $flare = offlineFlare(FlareConfig::make('key')->trace()->alwaysSampleTraces()->collectRequests()->collectExternalHttp());
    $flare->tracer->configureSpansUsing(CensorSensitiveData::span(...));
    $flare->tracer->startTrace();

    $pixel = Request::create('https://app.example.com/campaigns/o/'.FLARE_TOKEN);
    $opened = $flare->request()?->recordStart(new SymfonyRequestAttributesProvider(new Redactor, $pixel));
    $flare->request()?->recordEnd(new SymfonyRequestAttributesProvider(new Redactor, $pixel), new SymfonyResponseAttributesProvider(new Redactor, new Response('', 200)), attributes: ['laravel.route.name' => 'campaigns.open', 'laravel.route.parameters' => ['token' => FLARE_TOKEN]]);

    $approve = Request::create('https://app.example.com/mcp/campaigns/oauth/authorize', 'POST', ['approval' => 'sealed-approval', '_token' => 'csrf']);
    $approved = $flare->request()?->recordStart(new SymfonyRequestAttributesProvider(new Redactor, $approve));
    $flare->request()?->recordEnd(new SymfonyRequestAttributesProvider(new Redactor, $approve), new SymfonyResponseAttributesProvider(new Redactor, new Response('', 302, ['Location' => 'https://claude.ai/api/mcp/auth_callback?code=the-code&state=s'])));

    $lookup = $flare->externalHttp()?->recordSending('https://email.eu-west-1.amazonaws.com/v2/email/suppression/addresses/person%40example.com', 'GET', 0, ['Authorization' => 'AWS4-HMAC-SHA256 Credential=AKID', 'X-Amz-Security-Token' => 'session']);
    $flare->externalHttp()?->recordReceived(200, 10, []);

    expect($opened?->name)->toBe('Request - /campaigns/o/'.SensitiveData::CENSORED)
        ->and($opened?->attributes['url.path'])->toBe('/campaigns/o/'.SensitiveData::CENSORED)
        ->and($opened?->attributes['laravel.route.parameters'])->toBe(['token' => SensitiveData::CENSORED])
        ->and(json_encode($opened?->attributes))->not->toContain(FLARE_TOKEN)
        ->and($approved?->attributes['http.request.body.contents'])->toBe(['approval' => SensitiveData::CENSORED, '_token' => 'csrf'])
        ->and(flareHeaders($approved->attributes ?? [], 'response')['location'])->toBe(SensitiveData::CENSORED)
        ->and(json_encode($approved?->attributes))->not->toContain('the-code')
        ->and($lookup?->attributes['url.full'])->toBe('https://email.eu-west-1.amazonaws.com/v2/email/suppression/addresses/'.SensitiveData::CENSORED)
        ->and(flareHeaders($lookup->attributes ?? []))->toBe(['authorization' => SensitiveData::CENSORED, 'x-amz-security-token' => SensitiveData::CENSORED]);
});

it('censors a webhook\'s key as Flare records it, keeping the other headers', function (): void {
    $report = offlineFlare(FlareConfig::make('key'))->reporter->createReport(new RuntimeException('Failed.'));
    $report->addAttributes(requestAttributes(Request::create('https://app.example.com/campaigns/webhooks/ses', 'POST', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CAMPAIGNS_WEBHOOK_KEY' => 'the-webhook-key', 'HTTP_X_TRACE' => 'kept'], content: '{"detail":{}}')));
    (new CensorSensitiveData)->handle($report, fn (ReportFactory $report): ReportFactory => $report);

    expect(flareHeaders($report->attributes))
        ->toMatchArray(['x-campaigns-webhook-key' => SensitiveData::CENSORED, 'x-trace' => 'kept'])
        ->and(json_encode($report->attributes))->not->toContain('the-webhook-key');
});

it('censors headers in either form Flare writes them, a list of values staying a list', function (array $attributes, array $censored): void {
    $span = new Span('trace', 'span', null, 'Request', 1, 2, ['url.full' => 'https://app.example.com/mcp/campaigns/oauth/authorize', ...$attributes]);

    CensorSensitiveData::span($span);

    expect($span->attributes)->toBe(['url.full' => 'https://app.example.com/mcp/campaigns/oauth/authorize', ...$censored]);
})->with([
    'one attribute for all, before 3.7' => [
        ['http.response.headers' => ['location' => ['https://claude.ai/?code=the-code'], 'x-trace' => ['kept']]],
        ['http.response.headers' => ['location' => [SensitiveData::CENSORED], 'x-trace' => ['kept']]],
    ],
    'an attribute for each, from 3.7' => [
        ['http.response.header.location' => ['https://claude.ai/?code=the-code'], 'http.response.header.x-trace' => ['kept'], 'http.request.header.location' => ['kept']],
        ['http.response.header.location' => [SensitiveData::CENSORED], 'http.response.header.x-trace' => ['kept'], 'http.request.header.location' => ['kept']],
    ],
]);

it('censors whole whatever may carry a secret when censoring fails', function (): void {
    $broken = new class extends CensorSensitiveData
    {
        protected static function censor(array $attributes): array
        {
            throw new RuntimeException('Broken.');
        }
    };
    $span = new Span('trace', 'span', null, 'Request', 1, 2, [
        'url.path' => '/campaigns/u/'.FLARE_TOKEN,
        'http.request.headers' => ['authorization' => 'Bearer secret-token'],
        'http.request.header.authorization' => ['Bearer secret-token'],
        'http.response.header.location' => ['https://claude.ai/?code=the-code'],
        'http.request.method' => 'GET',
    ]);

    $broken::span($span);

    expect($span->attributes)->toBe([
        'url.path' => SensitiveData::CENSORED,
        'http.request.headers' => SensitiveData::CENSORED,
        'http.request.header.authorization' => [SensitiveData::CENSORED],
        'http.response.header.location' => [SensitiveData::CENSORED],
        'http.request.method' => 'GET',
    ]);
});

it('censors a span\'s events, and leaves attributes it can\'t read as they are', function (): void {
    $span = new Span('trace', 'span', null, 'Command - campaigns:import-provider-suppressions', 1, 2, [
        'process.command_args' => ['campaigns:import-provider-suppressions', 'example.com', '--email='.FLARE_ADDRESS],
        'flare.entry_point.type' => 'cli',
        'flare.entry_point.value' => 'artisan campaigns:import-provider-suppressions example.com --email '.FLARE_ADDRESS,
        'url.full' => ['not', 'a', 'string'],
        'http.request.headers' => 'not a list',
    ]);
    $span->addEvent(new SpanEvent('Visit', 1, ['url.full' => 'https://app.example.com/campaigns/v/'.FLARE_TOKEN]));

    CensorSensitiveData::span($span);

    expect($span->attributes['process.command_args'])->toBe(['campaigns:import-provider-suppressions', 'example.com', '--email='.SensitiveData::CENSORED])
        ->and($span->attributes['flare.entry_point.value'])->toBe('artisan campaigns:import-provider-suppressions example.com --email '.SensitiveData::CENSORED)
        ->and($span->attributes['url.full'])->toBe(['not', 'a', 'string'])
        ->and($span->attributes['http.request.headers'])->toBe('not a list')
        ->and($span->events[0]->attributes['url.full'])->toBe('https://app.example.com/campaigns/v/'.SensitiveData::CENSORED);
});

it('censors a command span whose arguments leave the command\'s name out, and a request\'s entry point', function (): void {
    // As SymfonyInputCommandAttributesProvider writes an input bound to the
    // command's own definition, the command named apart.
    $command = new Span('trace', 'command', null, 'Command - camp:import-prov', 1, 2, [
        'process.command' => 'camp:import-prov',
        'process.command_args' => ['example.com', '--email='.FLARE_ADDRESS],
    ]);
    $request = new Span('trace', 'request', null, 'Request - campaigns/c/{token}', 1, 2, [
        'flare.entry_point.type' => 'web',
        'flare.entry_point.value' => 'https://app.example.com/campaigns/c/'.FLARE_TOKEN.'?utm_source=mail',
    ]);

    CensorSensitiveData::span($command);
    CensorSensitiveData::span($request);

    expect($command->attributes['process.command_args'])->toBe(['example.com', '--email='.SensitiveData::CENSORED])
        ->and($request->attributes['flare.entry_point.value'])->toBe('https://app.example.com/campaigns/c/'.SensitiveData::CENSORED.'?utm_source=mail')
        ->and($request->name)->toBe('Request - campaigns/c/{token}');
});
