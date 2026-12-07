<?php

declare(strict_types=1);

use Illuminate\Routing\RouteCollection;
use Illuminate\Testing\TestResponse;
use Mozex\Campaigns\CampaignsServiceProvider;
use Mozex\Campaigns\Mcp\CampaignsServer;
use Mozex\Campaigns\OAuth\SignIn;
use Mozex\Campaigns\Reports\Overview;
use Mozex\Campaigns\Support\Links;
use Mozex\Campaigns\Tests\Fixtures\OAuth\CallsOAuthRoutes;
use Mozex\Campaigns\Tests\Fixtures\OAuth\MovesLinksBaseInBoot;
use Mozex\Campaigns\Tests\Fixtures\OAuth\RegistersLogin;
use Mozex\Campaigns\Tests\Fixtures\OAuth\RegistersLoginOnceBooted;
use Mozex\Campaigns\Tests\Fixtures\OAuth\RegistersLoginOnDomain;
use Mozex\Campaigns\Tests\Fixtures\OAuth\RegistersLoginOnPanelHost;
use Symfony\Component\HttpFoundation\Response;

const RESOURCE_DOCUMENT = '/.well-known/oauth-protected-resource/mcp/campaigns';

const SERVER_DOCUMENT = '/.well-known/oauth-authorization-server/mcp/campaigns/oauth';

/**
 * A call to the campaigns server, as a client makes it before it has signed in.
 *
 * @return TestResponse<Response>
 */
function callServer(?string $token = null): TestResponse
{
    app('auth')->forgetGuards();

    $headers = ['Accept' => 'application/json, text/event-stream'];

    if ($token !== null) {
        $headers['Authorization'] = "Bearer {$token}";
    }

    return test()->postJson('/mcp/campaigns', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize'], $headers);
}

/**
 * The two documents and the 401 exactly as the package gives them for
 * https://app.example.com.
 */
function assertPackageSignIn(): void
{
    test()->getJson(RESOURCE_DOCUMENT)
        ->assertOk()
        ->assertHeader('Access-Control-Allow-Origin', '*')
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertExactJson([
            'resource' => 'https://app.example.com/mcp/campaigns',
            'authorization_servers' => ['https://app.example.com/mcp/campaigns/oauth'],
            'scopes_supported' => ['campaigns'],
            'bearer_methods_supported' => ['header'],
        ]);

    test()->getJson(SERVER_DOCUMENT)
        ->assertOk()
        ->assertHeader('Access-Control-Allow-Origin', '*')
        ->assertExactJson([
            'issuer' => 'https://app.example.com/mcp/campaigns/oauth',
            'authorization_endpoint' => 'https://app.example.com/mcp/campaigns/oauth/authorize',
            'token_endpoint' => 'https://app.example.com/mcp/campaigns/oauth/token',
            'registration_endpoint' => 'https://app.example.com/mcp/campaigns/oauth/register',
            'revocation_endpoint' => 'https://app.example.com/mcp/campaigns/oauth/revoke',
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'revocation_endpoint_auth_methods_supported' => ['none'],
            'scopes_supported' => ['campaigns', 'offline_access'],
            'client_id_metadata_document_supported' => true,
            'authorization_response_iss_parameter_supported' => true,
        ]);

    callServer()
        ->assertUnauthorized()
        ->assertHeader('WWW-Authenticate', 'Bearer resource_metadata="https://app.example.com/.well-known/oauth-protected-resource/mcp/campaigns", scope="campaigns"');

    // A token it doesn't know: the same, saying the token is the trouble.
    callServer('not-a-token')
        ->assertUnauthorized()
        ->assertHeader('WWW-Authenticate', 'Bearer resource_metadata="https://app.example.com/.well-known/oauth-protected-resource/mcp/campaigns", scope="campaigns", error="invalid_token"');
}

/**
 * The server's 401 as it is without the package's sign-in: laravel/mcp's,
 * naming no document.
 */
function assertNoSignIn(): void
{
    expect(app('router')->has(SignIn::RESOURCE_ROUTE))->toBeFalse();

    test()->getJson(RESOURCE_DOCUMENT)->assertNotFound();
    test()->getJson(SERVER_DOCUMENT)->assertNotFound();
    test()->postJson('/mcp/campaigns/oauth/register', ['redirect_uris' => ['https://claude.ai/api/mcp/auth_callback']])->assertNotFound();

    callServer()
        ->assertUnauthorized()
        ->assertHeader('WWW-Authenticate', 'Bearer realm="mcp", error="invalid_token"');
}

it('names its documents in the 401, which give the resource, its issuer and every endpoint', function (): void {
    bootSignIn();

    assertPackageSignIn();

    // What a person enters in a chat app is exactly the documents' resource,
    // which Claude compares with it.
    expect(Links::mcpServer())->toBe(SignIn::resource())
        ->and(SignIn::resourceDocument())->toBe('https://app.example.com'.RESOURCE_DOCUMENT)
        ->and(SignIn::serverDocument())->toBe('https://app.example.com'.SERVER_DOCUMENT);
});

it('answers before the catch-alls of an app that serves laravel/mcp\'s OAuth routes, cached and uncached', function (): void {
    // The app's routes/ai.php loads in laravel/mcp's boot, before the
    // package's provider boots.
    bootSignIn(before: [CallsOAuthRoutes::class]);

    expect(app('router')->has('mcp.oauth.protected-resource.nested'))->toBeTrue();

    assertPackageSignIn();

    // The app's own documents at its root are left alone.
    $this->getJson('/.well-known/oauth-protected-resource')->assertOk()->assertJsonPath('scopes_supported', ['mcp:use']);

    cacheRoutes();

    assertPackageSignIn();
});

it('builds every address on the links\' base in one form, never the request\'s host', function (): void {
    bootSignIn(['campaigns.url' => 'HTTPS://App.Example.com:443/', 'campaigns.mcp.path' => '/agents/news/']);

    expect(CampaignsServer::path())->toBe('agents/news')
        ->and(SignIn::resource())->toBe('https://app.example.com/agents/news')
        ->and(Links::mcpServer())->toBe('https://app.example.com/agents/news');

    $this->getJson('http://other.example.org/.well-known/oauth-protected-resource/agents/news')
        ->assertOk()
        ->assertJsonPath('resource', 'https://app.example.com/agents/news')
        ->assertJsonPath('authorization_servers', ['https://app.example.com/agents/news/oauth']);

    $this->getJson('/.well-known/oauth-authorization-server/agents/news/oauth')
        ->assertOk()
        ->assertJsonPath('issuer', 'https://app.example.com/agents/news/oauth')
        ->assertJsonPath('token_endpoint', 'https://app.example.com/agents/news/oauth/token');

    // A port that isn't https's own stays.
    bootSignIn(['campaigns.url' => 'https://app.example.com:8443']);

    expect(SignIn::resource())->toBe('https://app.example.com:8443/mcp/campaigns');
});

it('stays off, the server answering as before, while anything it needs is missing', function (array $config, string $missing): void {
    bootSignIn($config);

    assertNoSignIn();

    expect(SignIn::missing())->toBe($missing);

    // Asked for by name, it still can't run without it.
    bootSignIn([...$config, 'campaigns.oauth.enabled' => true]);

    assertNoSignIn();
})->with([
    'a user model without HasCampaignRights' => [['auth.providers.users.model' => 'Illuminate\Foundation\Auth\User'], 'the user model doesn\'t implement HasCampaignRights, which says who may use the campaigns server'],
    'a links\' base on http' => [['campaigns.url' => 'http://app.example.com'], 'the links\' base (campaigns.url, else APP_URL) isn\'t an https address with no path'],
    'a links\' base with a path' => [['campaigns.url' => 'https://example.com/app'], 'the links\' base (campaigns.url, else APP_URL) isn\'t an https address with no path'],
    'a links\' base with no host' => [['campaigns.url' => 'https://'], 'the links\' base (campaigns.url, else APP_URL) isn\'t an https address with no path'],
    'guards without the package\'s' => [['campaigns.mcp.guards' => ['api'], 'auth.guards.api' => ['driver' => 'token', 'provider' => 'users']], 'campaigns.mcp.guards doesn\'t list campaigns, the guard that reads the sign-in\'s tokens'],
    'a guard that isn\'t session-based' => [['campaigns.oauth.guard' => 'tokens', 'auth.guards.tokens' => ['driver' => 'token', 'provider' => 'users']], 'its guard (campaigns.oauth.guard) isn\'t session-based, which signing in on a web page needs'],
    'a provider that isn\'t Eloquent' => [['auth.providers.users' => ['driver' => 'database', 'table' => 'members']], 'its guard\'s user provider isn\'t Eloquent'],
    'a guard the app doesn\'t have' => [['campaigns.oauth.guard' => 'staff'], 'its guard (campaigns.oauth.guard) isn\'t one of the app\'s guards'],
]);

it('is turned off by the app, and is gone with the MCP server', function (mixed $setting): void {
    bootSignIn(['campaigns.oauth.enabled' => $setting]);

    assertNoSignIn();

    expect(SignIn::missing())->toBe('it is switched off (campaigns.oauth.enabled)');
})->with([false, 'false', '0']);

it('takes no route at all while the MCP server is off', function (): void {
    bootSignIn(['campaigns.mcp.enabled' => false]);

    expect(app('router')->has(SignIn::RESOURCE_ROUTE))->toBeFalse()
        ->and(app('router')->has('campaigns.mcp'))->toBeFalse()
        ->and(SignIn::missing())->toBe('the MCP server is switched off (campaigns.mcp.enabled)');

    $this->getJson(RESOURCE_DOCUMENT)->assertNotFound();
});

it('reads the guard people sign in with from the app\'s default before any request changes it', function (): void {
    bootSignIn(['auth.guards.staff' => ['driver' => 'session', 'provider' => 'users']]);

    // Registration reads the app's default, as an app's own config has it
    // before any provider registers.
    config(['auth.defaults.guard' => 'staff', 'campaigns.oauth.guard' => null]);
    app()->getProvider(CampaignsServiceProvider::class)?->packageRegistered();

    expect(config('campaigns.oauth.guard'))->toBe('staff');

    // A request the package's token guard signs in rewrites the default
    // guard; the sign-in keeps reading the app's.
    config(['auth.defaults.guard' => 'campaigns']);

    expect(SignIn::missing())->toBeNull()
        ->and(config('campaigns.oauth.guard'))->toBe('staff');

    // An app's own choice stands.
    config(['auth.defaults.guard' => 'web', 'campaigns.oauth.guard' => 'staff']);
    app()->getProvider(CampaignsServiceProvider::class)?->packageRegistered();

    expect(config('campaigns.oauth.guard'))->toBe('staff');
});

it('keeps the 401 with the documents when a provider changes the config after they were registered', function (): void {
    bootSignIn(before: [MovesLinksBaseInBoot::class]);

    expect(SignIn::missing())->not->toBeNull()
        ->and(SignIn::registered())->toBeTrue();

    callServer()
        ->assertUnauthorized()
        ->assertHeader('WWW-Authenticate', 'Bearer resource_metadata="'.SignIn::resourceDocument().'", scope="campaigns"');
});

it('finds the login page when a request arrives, wherever the app registers it', function (array $after, array $config, string $login): void {
    bootSignIn($config, after: $after);

    assertPackageSignIn();

    expect(SignIn::login())->toBe($login);
})->with([
    'a provider\'s boot()' => [[RegistersLogin::class], [], 'https://app.example.com/login'],
    'routes/web.php' => [[RegistersLoginOnceBooted::class], [], 'https://app.example.com/account/sign-in'],
    'a route name in the config' => [[RegistersLoginOnceBooted::class], ['campaigns.oauth.login' => 'login'], 'https://app.example.com/account/sign-in'],
    'a path in the config' => [[], ['campaigns.oauth.login' => '/admin/login'], 'https://app.example.com/admin/login'],
    'an address in the config' => [[], ['campaigns.oauth.login' => 'https://accounts.example.com/login'], 'https://accounts.example.com/login'],
    'a panel\'s route on a host of its own' => [[RegistersLoginOnDomain::class], ['campaigns.oauth.login' => 'filament.admin.auth.login'], 'https://admin.example.com/login'],
    'a panel\'s route on a host its provider fills' => [[RegistersLoginOnPanelHost::class], ['campaigns.oauth.login' => 'filament.panel.auth.login'], 'https://admin.example.com/login'],
]);

it('offers nothing to sign in to while the app has no login page', function (array $config): void {
    bootSignIn($config, after: []);

    expect(app('router')->has(SignIn::RESOURCE_ROUTE))->toBeTrue()
        ->and(SignIn::login())->toBeNull()
        ->and(SignIn::available())->toBeFalse();

    $this->getJson(RESOURCE_DOCUMENT)->assertNotFound();
    $this->getJson(SERVER_DOCUMENT)->assertNotFound();
    $this->postJson('/mcp/campaigns/oauth/register', ['redirect_uris' => ['https://claude.ai/api/mcp/auth_callback']])->assertNotFound();

    callServer()
        ->assertUnauthorized()
        ->assertHeader('WWW-Authenticate', 'Bearer realm="mcp", error="invalid_token"');

    expect(SignIn::note())->toBe('Chat apps (claude.ai, Claude\'s apps, ChatGPT, Claude Code) find no sign-in here: the app has no login page to send a person to. Set campaigns.oauth.login (CAMPAIGNS_OAUTH_LOGIN) to its route name or address. See https://github.com/mozex/laravel-campaigns/blob/main/docs/getting-started/connecting-agents.md.');
})->with([
    'no route named login' => [[]],
    'a route name the app doesn\'t have' => [['campaigns.oauth.login' => 'filament.admin.auth.login']],
]);

it('answers a browser\'s preflight for the documents and registration', function (string $uri, string $methods): void {
    bootSignIn();

    $this->call('OPTIONS', $uri, server: [
        'HTTP_ORIGIN' => 'https://inspector.example.com',
        'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
        'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'content-type, mcp-protocol-version',
    ])
        ->assertNoContent()
        ->assertHeader('Access-Control-Allow-Origin', '*')
        ->assertHeader('Access-Control-Allow-Methods', $methods)
        ->assertHeader('Access-Control-Allow-Headers', 'Content-Type, MCP-Protocol-Version')
        ->assertHeaderMissing('Access-Control-Allow-Credentials');
})->with([
    [RESOURCE_DOCUMENT, 'GET, OPTIONS'],
    [SERVER_DOCUMENT, 'GET, OPTIONS'],
    ['/mcp/campaigns/oauth/register', 'POST, OPTIONS'],
]);

it('tells the agent in the overview where people connect, or why they can\'t', function (): void {
    bootSignIn();

    expect(Overview::build()['sending']['notes'])->toContain('Chat apps (claude.ai, Claude\'s apps, ChatGPT, Claude Code) connect at https://app.example.com/mcp/campaigns: a person signs in with their account of this app, whose campaignRights() decide what the connection may do.');

    // Switched on by name where it can't run.
    bootSignIn(['campaigns.oauth.enabled' => true, 'campaigns.url' => 'http://app.example.com']);

    expect(SignIn::note())->toBe('The sign-in for chat apps is switched on (campaigns.oauth.enabled) but can\'t run: the links\' base (campaigns.url, else APP_URL) isn\'t an https address with no path. See https://github.com/mozex/laravel-campaigns/blob/main/docs/getting-started/connecting-agents.md.');

    // Off, with no other guard: only tokens.
    bootSignIn(['campaigns.oauth.enabled' => false]);

    expect(SignIn::note())->toBe('Chat apps (claude.ai, Claude\'s apps, ChatGPT, Claude Code) can\'t sign in here: it is switched off (campaigns.oauth.enabled), so only the package\'s tokens sign in. See https://github.com/mozex/laravel-campaigns/blob/main/docs/getting-started/connecting-agents.md.');

    // Off, while the app signs people in through a guard of its own.
    bootSignIn(['campaigns.oauth.enabled' => false, 'campaigns.mcp.guards' => ['campaigns', 'api']]);

    expect(SignIn::note())->toBeNull();

    // On in the config, but the cached routes were cached while it was off.
    bootSignIn(after: []);
    app('router')->setRoutes(new RouteCollection);

    expect(SignIn::note())->toBe('The sign-in for chat apps is on in the config but not in the app\'s cached routes: run php artisan route:cache again.');
});
