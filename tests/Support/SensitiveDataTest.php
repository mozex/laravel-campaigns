<?php

declare(strict_types=1);

use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Http\Controllers\AgentFileController;
use Mozex\Campaigns\Support\SensitiveData;

const SENSITIVE_TOKEN = 'Tk1Tk2Tk3Tk4Tk5Tk6Tk7';

const CENSORED_VALUE = SensitiveData::CENSORED;

beforeEach(fn () => forgetRegisteredDrivers());

afterEach(fn () => forgetRegisteredDrivers());

function forgetRegisteredDrivers(): void
{
    (new ReflectionProperty(SensitiveData::class, 'drivers'))->setValue(null, []);
    (new ReflectionProperty(SensitiveData::class, 'built'))->setValue(null, null);
}

/**
 * The package's routes under its pages and the MCP server's path that
 * aren't covered and aren't known to carry nothing, so a new route that
 * carries a token, a signature or a secret can't slip past.
 *
 * @return list<string>
 */
function uncoveredRoutes(string $server): array
{
    // Carry nothing secret: the sign-in's discovery documents and a chat
    // app's registration (its name and redirect addresses).
    $exempt = ['campaigns.oauth.resource', 'campaigns.oauth.server', 'campaigns.oauth.register'];
    $covered = SensitiveData::routes();
    $problems = [];
    /** @var list<RoutingRoute> $routes */
    $routes = app('router')->getRoutes()->getRoutes();

    // laravel/mcp answers GET and DELETE on the server's path with a 405
    // under no name; the path's rule covers them.
    $coveredPaths = array_map(fn (RoutingRoute $route): string => $route->uri(), array_filter($routes, fn (RoutingRoute $route): bool => in_array($route->getName(), $covered, true)));

    foreach ($routes as $route) {
        $uri = $route->uri();

        if (! str_starts_with($uri, 'campaigns/') && ! str_contains($uri, $server)) {
            continue;
        }

        $name = $route->getName();

        if ($name === null && in_array($uri, $coveredPaths, true)) {
            continue;
        }

        if ($name === null || (! in_array($name, $covered, true) && ! in_array($name, $exempt, true))) {
            $problems[] = ($name ?? '(no name)').' '.$uri;

            continue;
        }

        if (in_array($name, $exempt, true)) {
            continue;
        }

        $url = 'https://app.example.com/'.preg_replace_callback('/\{(\w+)\??\}/', fn (array $match): string => match ($match[1]) {
            'token' => SENSITIVE_TOKEN,
            'key' => str_repeat('K', 22),
            'revision', 'upload' => '0198c1d2-7e4f-7a51-9c3d-5e6f7a8b9c0d',
            'file' => AgentFileController::FILES[0],
            'driver' => 'mailgun',
            default => 'value',
        }, $uri).'?expires=1&signature=SIGNATUREVALUE';

        $rules = array_filter(SensitiveData::requests(), fn (array $rule): bool => in_array($name, $rule['routes'], true));
        $matched = array_filter($rules, fn (array $rule): bool => $rule['path'] !== null && preg_match($rule['path'], (string) parse_url($url, PHP_URL_PATH)) === 1);
        $censored = SensitiveData::url($url);

        if ($matched === []) {
            $problems[] = "{$name}: no rule's path matches {$uri}";
        }

        if (str_contains($censored, SENSITIVE_TOKEN)) {
            $problems[] = "{$name}: the token stays in {$censored}";
        }

        // The signed links, whose controllers check the signature.
        if (preg_match('#^campaigns/preview/|/(uploads|downloads)/#', $uri) === 1 && str_contains($censored, 'SIGNATUREVALUE')) {
            $problems[] = "{$name}: the signature stays in {$censored}";
        }
    }

    return $problems;
}

it('covers every route of the pages, the webhooks and the MCP server that carries a secret', function (): void {
    bootSignIn(['campaigns.mcp.path' => 'tools/mail.v2']);

    expect(SensitiveData::routes())->toContain('campaigns.oauth.decide', 'campaigns.mcp.upload', 'campaigns.click')
        ->and(uncoveredRoutes('tools/mail.v2'))->toBe([]);
});

it('names a new route under the pages that nobody classified', function (): void {
    bootSignIn();

    Route::get('campaigns/x/{token}', fn (): string => 'new')->name('campaigns.x');
    Route::get('campaigns/y/{token}', fn (): string => 'unnamed');
    app('router')->getRoutes()->refreshNameLookups();

    expect(uncoveredRoutes('mcp/campaigns'))->toBe(['campaigns.x campaigns/x/{token}', '(no name) campaigns/y/{token}']);
});

it('censors the link token of every page and tracking link, in a path, an address or a span name', function (string $url, string $expected): void {
    expect(SensitiveData::url($url))->toBe($expected)
        ->and(SensitiveData::url($expected))->toBe($expected);
})->with([
    'unsubscribe page' => ['/campaigns/u/'.SENSITIVE_TOKEN, '/campaigns/u/'.CENSORED_VALUE],
    'resubscribe' => ['https://app.example.com/campaigns/u/'.SENSITIVE_TOKEN.'/subscribe', 'https://app.example.com/campaigns/u/'.CENSORED_VALUE.'/subscribe'],
    'confirmation' => ['campaigns/c/'.SENSITIVE_TOKEN, 'campaigns/c/'.CENSORED_VALUE],
    'web version' => ['https://App.Example.com:8443/campaigns/v/'.SENSITIVE_TOKEN.'?locale=de', 'https://App.Example.com:8443/campaigns/v/'.CENSORED_VALUE.'?locale=de'],
    'open pixel' => ['/campaigns/o/'.SENSITIVE_TOKEN, '/campaigns/o/'.CENSORED_VALUE],
    'tracked link, key and token' => ['/campaigns/l/'.str_repeat('K', 22).'/'.SENSITIVE_TOKEN, '/campaigns/l/'.CENSORED_VALUE],
    'a token the route refuses' => ['/campaigns/u/short-one', '/campaigns/u/'.CENSORED_VALUE],
    'a span name' => ['Request - /campaigns/o/'.SENSITIVE_TOKEN, 'Request - /campaigns/o/'.CENSORED_VALUE],
    'an app under a folder' => ['https://example.com/shop/campaigns/u/'.SENSITIVE_TOKEN, 'https://example.com/shop/campaigns/u/'.CENSORED_VALUE],
    'a percent-encoded path' => ['/campaigns/%75/'.SENSITIVE_TOKEN, '/campaigns/u/'.CENSORED_VALUE],
    'an encoded slash' => ['/campaigns%2Fu%2F'.SENSITIVE_TOKEN, '/campaigns/u/'.CENSORED_VALUE],
]);

it('leaves the app\'s own paths and the package\'s other pages alone', function (string $url): void {
    expect(SensitiveData::url($url))->toBe($url);
})->with([
    '/mycampaigns/u/'.SENSITIVE_TOKEN,
    '/campaigns/users/42',
    'https://app.example.com/api/orders?signature=abc&address=a@b.c',
    '/campaigns/webhooks/mailgun',
    '',
    '?',
    '#',
    '//',
    'Command - campaigns:pump',
]);

it('censors a signed link\'s signature and keeps its other parameters', function (): void {
    $preview = 'https://app.example.com/campaigns/preview/0198c1d2-7e4f-7a51-9c3d-5e6f7a8b9c0d?email=1&expires=1767225600&locale=de&signature=abc123';

    expect(SensitiveData::url($preview))->toBe('https://app.example.com/campaigns/preview/0198c1d2-7e4f-7a51-9c3d-5e6f7a8b9c0d?email=1&expires=1767225600&locale=de&signature='.CENSORED_VALUE)
        ->and(SensitiveData::url('/mcp/campaigns/uploads/0198c1d2-7e4f-7a51-9c3d-5e6f7a8b9c0d?expires=1&Signature=abc#top'))->toBe('/mcp/campaigns/uploads/0198c1d2-7e4f-7a51-9c3d-5e6f7a8b9c0d?expires=1&Signature='.CENSORED_VALUE.'#top')
        ->and(SensitiveData::url('/mcp/campaigns/downloads/0198c1d2-7e4f-7a51-9c3d-5e6f7a8b9c0d/email.zip?signature=abc'))->toBe('/mcp/campaigns/downloads/0198c1d2-7e4f-7a51-9c3d-5e6f7a8b9c0d/email.zip?signature='.CENSORED_VALUE)
        // A query kept apart from its address, as some trackers keep it.
        ->and(SensitiveData::query('https://app.example.com/campaigns/preview/0198c1d2-7e4f-7a51-9c3d-5e6f7a8b9c0d', 'expires=1&signature%5B0%5D=abc'))->toBe('expires=1&signature%5B0%5D='.CENSORED_VALUE)
        ->and(SensitiveData::query('//api.mailgun.net/v3/mg.example.com/bounces', 'page=next&address=person%40example.com'))->toBe('page=next&address='.CENSORED_VALUE)
        ->and(SensitiveData::query('/api/orders', 'signature=abc'))->toBe('signature=abc');
});

it('censors body fields by the request\'s path, never by their name elsewhere', function (): void {
    $call = ['jsonrpc' => '2.0', 'id' => 7, 'method' => 'tools/call', 'params' => ['name' => 'find_subscriber', 'arguments' => ['email' => 'person@example.com']]];
    $sign = ['code' => 'the-code', 'code_verifier' => 'the-verifier', 'grant_type' => 'authorization_code', 'client_id' => 'claude'];

    expect(SensitiveData::body('https://app.example.com/mcp/campaigns', $call))
        ->toBe(['jsonrpc' => '2.0', 'id' => 7, 'method' => 'tools/call', 'params' => ['name' => 'find_subscriber', 'arguments' => CENSORED_VALUE]])
        ->and(SensitiveData::body('/mcp/campaigns/', json_encode($call)))->toBe(json_encode(['jsonrpc' => '2.0', 'id' => 7, 'method' => 'tools/call', 'params' => ['name' => 'find_subscriber', 'arguments' => CENSORED_VALUE]]))
        ->and(SensitiveData::body('/mcp/campaigns/oauth/token', $sign))->toBe(['code' => CENSORED_VALUE, 'code_verifier' => CENSORED_VALUE, 'grant_type' => 'authorization_code', 'client_id' => 'claude'])
        ->and(SensitiveData::body('/mcp/campaigns/oauth/token', ['access_token' => 'a', 'refresh_token' => 'r', 'expires_in' => 3600], response: true))->toBe(['access_token' => CENSORED_VALUE, 'refresh_token' => CENSORED_VALUE, 'expires_in' => 3600])
        ->and(SensitiveData::body('/mcp/campaigns/oauth/revoke', ['token' => 'r', 'token_type_hint' => 'refresh_token']))->toBe(['token' => CENSORED_VALUE, 'token_type_hint' => 'refresh_token'])
        ->and(SensitiveData::body('/mcp/campaigns/oauth/authorize', ['approval' => 'sealed', '_token' => 'csrf']))->toBe(['approval' => CENSORED_VALUE, '_token' => 'csrf'])
        // The app's own forms and MCP servers keep their fields.
        ->and(SensitiveData::body('/login', $sign))->toBe($sign)
        ->and(SensitiveData::body('/mcp/other', $call))->toBe($call)
        ->and(SensitiveData::body('/mcp/campaigns/oauth/register', $sign))->toBe($sign)
        // An upload goes whole, and form-encoded secrets that can't be read as fields go whole too.
        ->and(SensitiveData::body('/mcp/campaigns/uploads/0198c1d2-7e4f-7a51-9c3d-5e6f7a8b9c0d', 'email,name'))->toBe(CENSORED_VALUE)
        ->and(SensitiveData::body('/mcp/campaigns/oauth/token', 'code=the-code&code_verifier=v'))->toBe(CENSORED_VALUE)
        ->and(SensitiveData::body('/mcp/campaigns/oauth/token', []))->toBe([])
        // A batch of calls, which the server refuses but a client may send.
        ->and(SensitiveData::body('/mcp/campaigns', [$call, $call, 'x']))->toBe([...array_fill(0, 2, ['jsonrpc' => '2.0', 'id' => 7, 'method' => 'tools/call', 'params' => ['name' => 'find_subscriber', 'arguments' => CENSORED_VALUE]]), 'x'])
        // A merged query's signature, as Flare merges it into the body.
        ->and(SensitiveData::body('/campaigns/preview/0198c1d2-7e4f-7a51-9c3d-5e6f7a8b9c0d', ['signature' => 'abc', 'email' => '1']))->toBe(['signature' => CENSORED_VALUE, 'email' => '1']);
});

it('censors the built-in drivers\' webhook fields whether or not they are configured', function (): void {
    expect(config('campaigns.driver'))->toBe('fake');

    $mailgun = mailgunWebhook(mailgunEvent('delivered'));
    $ses = sesEvent('bounce');

    expect(SensitiveData::body('https://app.example.com/campaigns/webhooks/mailgun', $mailgun))->toBe(['signature' => CENSORED_VALUE, 'event-data' => CENSORED_VALUE])
        ->and(SensitiveData::body('/campaigns/webhooks/ses', $ses))->toBe([...$ses, 'detail' => CENSORED_VALUE])
        ->and(SensitiveData::headers('/campaigns/webhooks/ses', ['x-campaigns-webhook-key' => ['the-secret'], 'content-type' => ['application/json']]))
        ->toBe(['x-campaigns-webhook-key' => [CENSORED_VALUE], 'content-type' => ['application/json']])
        // A driver nobody described loses its whole body.
        ->and(SensitiveData::body('/campaigns/webhooks/postmark', ['Recipient' => 'person@example.com']))->toBe(CENSORED_VALUE)
        ->and(SensitiveData::body('/campaigns/webhooks/fake', ['recipient' => 'person@example.com']))->toBe(CENSORED_VALUE)
        ->and(SensitiveData::headers('/campaigns/webhooks/postmark', ['Authorization' => 'Basic x', 'X-Campaigns-Webhook-Key' => 'k']))->toBe(['Authorization' => CENSORED_VALUE, 'X-Campaigns-Webhook-Key' => CENSORED_VALUE]);
});

it('censors headers by the request\'s path, in any case and either spelling', function (): void {
    expect(SensitiveData::headers('https://app.example.com/mcp/campaigns', ['AUTHORIZATION' => 'Bearer t', 'Accept' => 'application/json']))->toBe(['AUTHORIZATION' => CENSORED_VALUE, 'Accept' => 'application/json'])
        ->and(SensitiveData::headers('/mcp/campaigns/oauth/authorize', ['location' => 'https://claude.ai/callback?code=c&state=s'], response: true))->toBe(['location' => CENSORED_VALUE])
        ->and(SensitiveData::headers('/mcp/campaigns/oauth/authorize', ['location' => 'https://claude.ai/callback?code=c']))->toBe(['location' => 'https://claude.ai/callback?code=c'])
        ->and(SensitiveData::headers('/dashboard', ['Authorization' => 'Bearer t'], response: true))->toBe(['Authorization' => 'Bearer t'])
        ->and(SensitiveData::headers('/campaigns/webhooks/ses', ['X_CAMPAIGNS_WEBHOOK_KEY' => 'k']))->toBe(['X_CAMPAIGNS_WEBHOOK_KEY' => CENSORED_VALUE]);
});

it('follows the MCP server\'s path, a regex character included', function (): void {
    config()->set('campaigns.mcp.path', '/agents/mail.v2/');

    expect(SensitiveData::body('/agents/mail.v2', ['params' => ['arguments' => ['email' => 'a@b.c']]]))->toBe(['params' => ['arguments' => CENSORED_VALUE]])
        ->and(SensitiveData::body('/agents/mailxv2', ['params' => ['arguments' => 'kept']]))->toBe(['params' => ['arguments' => 'kept']])
        ->and(SensitiveData::url('/agents/mail.v2/uploads/0198c1d2-7e4f-7a51-9c3d-5e6f7a8b9c0d?signature=s'))->toEndWith('signature='.CENSORED_VALUE)
        ->and(SensitiveData::url('/mcp/campaigns/uploads/0198c1d2-7e4f-7a51-9c3d-5e6f7a8b9c0d?signature=s'))->toEndWith('signature=s');
});

it('censors the lookups and keys of the requests the app makes', function (string $url, string $expected): void {
    expect(SensitiveData::url($url))->toBe($expected);
})->with([
    'a suppression lookup' => ['https://api.mailgun.net/v3/mg.example.com/bounces/person%40example.com', 'https://api.mailgun.net/v3/mg.example.com/bounces/'.CENSORED_VALUE],
    'in the EU' => ['https://api.eu.mailgun.net/v3/mg.example.com/unsubscribes/person@example.com', 'https://api.eu.mailgun.net/v3/mg.example.com/unsubscribes/'.CENSORED_VALUE],
    'a list\'s next page' => ['https://api.mailgun.net/v3/mg.example.com/complaints?page=next&address=person%40example.com&limit=1000', 'https://api.mailgun.net/v3/mg.example.com/complaints?page=next&address='.CENSORED_VALUE.'&limit=1000'],
    'the logs' => ['https://api.mailgun.net/v1/analytics/logs', 'https://api.mailgun.net/v1/analytics/logs'],
    'SES\'s lookup' => ['https://email.eu-west-1.amazonaws.com/v2/email/suppression/addresses/person%40example.com', 'https://email.eu-west-1.amazonaws.com/v2/email/suppression/addresses/'.CENSORED_VALUE],
    'SES\'s list' => ['https://email.eu-west-1.amazonaws.com/v2/email/suppression/addresses?NextToken=t', 'https://email.eu-west-1.amazonaws.com/v2/email/suppression/addresses?NextToken=t'],
    'another API\'s look-alike path' => ['https://api.example.com/v3/mg.example.com/bounces/person%40example.com', 'https://api.example.com/v3/mg.example.com/bounces/person%40example.com'],
]);

it('censors the recipient one address\'s log read filters by, and every recipient Mailgun\'s logs answer with', function (): void {
    $request = ['start' => 'Mon, 08 Jul 2024 00:00:00 -0000', 'events' => ['delivered', 'failed'], 'filter' => ['AND' => [['attribute' => 'recipient', 'comparator' => '=', 'values' => [['label' => 'person@example.com', 'value' => 'person@example.com']]]]]];
    $answer = mailgunLogs([mailgunLogItem('delivered', ['recipient' => 'person@example.com'])], 'next');

    $censored = SensitiveData::body('https://api.eu.mailgun.net/v1/analytics/logs', $request);
    $answered = SensitiveData::body('https://api.mailgun.net/v1/analytics/logs', $answer, response: true);

    expect($censored)->toBe([...$request, 'filter' => CENSORED_VALUE])
        ->and($answered['items'])->toBe(CENSORED_VALUE)
        ->and($answered['pagination'])->toBe($answer['pagination'])
        ->and(json_encode($answered))->not->toContain('person@example.com');
});

it('censors a validation\'s address in what it asks and what comes back', function (string $host): void {
    $url = "https://{$host}/v4/address/validate";

    expect(SensitiveData::body("{$url}?provider_lookup=true", ['address' => 'person@example.com']))->toBe(CENSORED_VALUE)
        ->and(SensitiveData::body("{$url}?provider_lookup=true", 'address=person%40example.com'))->toBe(CENSORED_VALUE)
        ->and(SensitiveData::body($url, '{"address":"person@example.com","did_you_mean":"other@example.com"}', response: true))->toBe(CENSORED_VALUE)
        ->and(SensitiveData::url("{$url}?address=person%40example.com&provider_lookup=true"))->toBe("{$url}?address=".CENSORED_VALUE.'&provider_lookup=true');
})->with(['api.mailgun.net', 'api.eu.mailgun.net']);

it('censors the outgoing requests\' headers and bodies by their host', function (): void {
    expect(SensitiveData::headers('https://api.mailgun.net/v3/domains/mg.example.com', ['Authorization' => 'Basic a2V5', 'Accept' => 'application/json']))->toBe(['Authorization' => CENSORED_VALUE, 'Accept' => 'application/json'])
        ->and(SensitiveData::headers('https://email.us-east-1.amazonaws.com/v2/email/account', ['Authorization' => 'AWS4-HMAC-SHA256 x', 'X-Amz-Security-Token' => 't']))->toBe(['Authorization' => CENSORED_VALUE, 'X-Amz-Security-Token' => CENSORED_VALUE])
        ->and(SensitiveData::headers('https://gmailpostmastertools.googleapis.com/v2/domains/example.com/domainStats:query', ['Authorization' => 'Bearer t']))->toBe(['Authorization' => CENSORED_VALUE])
        ->and(SensitiveData::body('https://oauth2.googleapis.com/token', ['grant_type' => 'jwt-bearer', 'assertion' => 'signed']))->toBe(['grant_type' => 'jwt-bearer', 'assertion' => CENSORED_VALUE])
        ->and(SensitiveData::body('https://oauth2.googleapis.com/token', ['access_token' => 't', 'expires_in' => 3599], response: true))->toBe(['access_token' => CENSORED_VALUE, 'expires_in' => 3599])
        ->and(SensitiveData::headers('https://api.example.com/v1', ['Authorization' => 'Bearer t']))->toBe(['Authorization' => 'Bearer t']);
});

it('censors the domains the address checks look up over HTTPS, wherever the config sends them', function (): void {
    expect(SensitiveData::url('https://cloudflare-dns.com/dns-query?name=smith-family.io&type=15'))->toBe('https://cloudflare-dns.com/dns-query?name='.CENSORED_VALUE.'&type=15')
        ->and(SensitiveData::url('https://dns.google/resolve?name=smith-family.io&type=1'))->toBe('https://dns.google/resolve?name='.CENSORED_VALUE.'&type=1')
        ->and(SensitiveData::body('https://dns.google/resolve?name=smith-family.io', ['Status' => 0, 'Question' => [['name' => 'smith-family.io.']]], response: true))->toBe(CENSORED_VALUE)
        ->and(SensitiveData::url('https://api.example.com/people?name=smith'))->toBe('https://api.example.com/people?name=smith');

    // A resolver of the app's own, beside values nothing can be asked at.
    config()->set('campaigns.addresses.https_resolvers', ['https://dns.example.net/json', null, 'http://', 7]);

    expect(SensitiveData::url('https://dns.example.net/json?name=smith-family.io'))->toBe('https://dns.example.net/json?name='.CENSORED_VALUE);

    config()->set('campaigns.addresses.https_resolvers', 'nothing');

    expect(SensitiveData::url('https://dns.example.net/json?name=smith-family.io'))->toBe('https://dns.example.net/json?name=smith-family.io');
});

it('adds an app\'s own driver, replacing its earlier registration and keeping a built-in driver\'s own', function (): void {
    SensitiveData::driver('postmark', ['webhook' => ['body' => ['Recipient', 'Metadata.person']], 'outgoing' => [['host' => '#^api\.postmarkapp\.com$#i', 'path' => '#^/bounces/(?<secret>[^/]+)#', 'query' => ['emailFilter'], 'headers' => ['X-Postmark-Server-Token']]]]);
    SensitiveData::driver('postmark', ['webhook' => ['body' => ['Recipient', 'Metadata.person']], 'outgoing' => [['host' => '#^api\.postmarkapp\.com$#i', 'query' => ['emailFilter'], 'headers' => ['X-Postmark-Server-Token']]]]);
    SensitiveData::driver('mailgun', ['outgoing' => [['host' => '#^api\.mailgun\.net$#', 'headers' => ['X-Extra']]]]);

    expect(SensitiveData::body('/campaigns/webhooks/postmark', ['Recipient' => 'a@b.c', 'Metadata' => ['person' => 'a@b.c', 'campaign' => '7'], 'Tag' => 'x']))
        ->toBe(['Recipient' => CENSORED_VALUE, 'Metadata' => ['person' => CENSORED_VALUE, 'campaign' => '7'], 'Tag' => 'x'])
        ->and(SensitiveData::url('https://api.postmarkapp.com/bounces?emailFilter=a%40b.c&count=50'))->toBe('https://api.postmarkapp.com/bounces?emailFilter='.CENSORED_VALUE.'&count=50')
        ->and(SensitiveData::url('https://api.postmarkapp.com/bounces/123'))->toBe('https://api.postmarkapp.com/bounces/123')
        ->and(SensitiveData::headers('https://api.postmarkapp.com/email', ['X-Postmark-Server-Token' => 's']))->toBe(['X-Postmark-Server-Token' => CENSORED_VALUE])
        ->and(SensitiveData::headers('https://api.mailgun.net/v3/x', ['Authorization' => 'a', 'X-Extra' => 'b']))->toBe(['Authorization' => CENSORED_VALUE, 'X-Extra' => CENSORED_VALUE])
        ->and(SensitiveData::body('/campaigns/webhooks/mailgun', ['event-data' => 'x', 'other' => 'kept']))->toBe(['event-data' => CENSORED_VALUE, 'other' => 'kept']);
});

it('refuses an app\'s driver it can\'t use', function (string $name, array $data): void {
    expect(fn () => SensitiveData::driver($name, $data))->toThrow(CampaignsException::class);
})->with([
    'a name no driver can have' => ['Post Mark', []],
    'the reserved name' => ['campaigns', []],
    'no host' => ['postmark', ['outgoing' => [['path' => '#^/x#']]]],
    'a host that isn\'t a regex' => ['postmark', ['outgoing' => [['host' => 'api.postmarkapp.com']]]],
    'a path that isn\'t a regex' => ['postmark', ['outgoing' => [['host' => '#x#', 'path' => '#(#']]]],
]);

it('censors a page\'s token among a matched route\'s parameters', function (): void {
    expect(SensitiveData::parameters('campaigns.unsubscribe', ['token' => SENSITIVE_TOKEN]))->toBe(['token' => CENSORED_VALUE])
        ->and(SensitiveData::parameters('campaigns.click', ['key' => 'k', 'token' => SENSITIVE_TOKEN]))->toBe(['key' => CENSORED_VALUE, 'token' => CENSORED_VALUE])
        ->and(SensitiveData::parameters('campaigns.preview', ['revision' => 'r']))->toBe(['revision' => 'r'])
        ->and(SensitiveData::parameters('password.reset', ['token' => 't']))->toBe(['token' => 't'])
        ->and(SensitiveData::parameters(null, ['token' => 't']))->toBe(['token' => 't']);
});

it('censors the address the provider-suppressions command takes, however it is written', function (array|string $line, array|string $expected): void {
    expect(SensitiveData::commandLine($line))->toBe($expected);
})->with([
    'its option joined' => [['artisan', 'campaigns:import-provider-suppressions', 'example.com', '--email=person@example.com', '--force'], ['artisan', 'campaigns:import-provider-suppressions', 'example.com', '--email='.CENSORED_VALUE, '--force']],
    'its option apart' => [['artisan', 'campaigns:import-provider-suppressions', '--email', 'person@example.com', 'example.com'], ['artisan', 'campaigns:import-provider-suppressions', '--email', CENSORED_VALUE, 'example.com']],
    'an abbreviated command' => [['artisan', 'camp:import-prov', 'example.com', '--EMAIL=person@example.com'], ['artisan', 'camp:import-prov', 'example.com', '--EMAIL='.CENSORED_VALUE]],
    'one string' => ['artisan campaigns:import-provider-suppressions example.com --email="person@example.com" --force', 'artisan campaigns:import-provider-suppressions example.com --email='.CENSORED_VALUE.' --force'],
    'one string, apart' => ['artisan campaigns:import-provider-suppressions --email person@example.com example.com', 'artisan campaigns:import-provider-suppressions --email '.CENSORED_VALUE.' example.com'],
    'as the console writes an input back' => ["'campaigns:import-provider-suppressions' example.com --email='person@example.com'", "'campaigns:import-provider-suppressions' example.com --email=".CENSORED_VALUE],
    'another command' => [['artisan', 'users:invite', '--email=person@example.com'], ['artisan', 'users:invite', '--email=person@example.com']],
    'another command, as a string' => ['artisan users:invite --email=person@example.com', 'artisan users:invite --email=person@example.com'],
]);

it('censors a command\'s arguments when the tracker names the command apart', function (): void {
    expect(SensitiveData::commandLine(['example.com', '--email=person@example.com'], 'campaigns:import-provider-suppressions'))->toBe(['example.com', '--email='.CENSORED_VALUE])
        ->and(SensitiveData::commandLine(['--email=person@example.com'], 'users:invite'))->toBe(['--email=person@example.com']);
});

it('describes the package\'s commands, the requests it answers and the ones it makes', function (): void {
    expect(SensitiveData::commands())->toBe(['campaigns:import-provider-suppressions' => ['email']])
        ->and(array_filter(SensitiveData::outgoing(), fn (array $rule): bool => $rule['host'] === null))->toBe([])
        ->and(array_filter(SensitiveData::requests(), fn (array $rule): bool => $rule['host'] !== null || $rule['routes'] === []))->toBe([]);
});
