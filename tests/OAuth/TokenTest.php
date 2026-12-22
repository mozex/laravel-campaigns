<?php

declare(strict_types=1);

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Facades\Http;
use Mozex\Campaigns\Http\Controllers\OAuth\TokenController;
use Mozex\Campaigns\Models\OAuthClient;
use Mozex\Campaigns\Models\OAuthConnection;
use Mozex\Campaigns\OAuth\SignIn;
use Mozex\Campaigns\Tests\Fixtures\OAuth\Staff;

const TOKEN_CALLBACK = 'https://chat.example.com/oauth/callback';

beforeEach(function (): void {
    bootSignIn(['app.debug' => false]);
    Http::preventStrayRequests();

    $this->client = OAuthClient::factory()->create(['redirect_uris' => [TOKEN_CALLBACK]]);
    $this->staff = Staff::query()->create(['email' => 'ana@example.com']);
});

/**
 * A code the person approved, with the verifier that spends it.
 *
 * @return array{0: string, 1: string}
 */
function approvedCode(string $clientId): array
{
    [$verifier, $challenge] = pkce();
    $answer = approveSignIn(test()->staff, authorizeUrl($clientId, TOKEN_CALLBACK, $challenge));
    app('auth')->forgetGuards();

    return [(string) $answer['code'], $verifier];
}

/**
 * @param  array<string, string>  $overrides
 * @return array<string, string>
 */
function codeForm(string $code, string $verifier, string $clientId, array $overrides = []): array
{
    return [
        'grant_type' => 'authorization_code',
        'code' => $code,
        'code_verifier' => $verifier,
        'client_id' => $clientId,
        'redirect_uri' => TOKEN_CALLBACK,
        ...$overrides,
    ];
}

it('checks everything a code is bound to before spending it', function (array $overrides, int $status, string $error): void {
    [$code, $verifier] = approvedCode($this->client->client_key);
    $reported = [];
    app(ExceptionHandler::class)->reportable(function (Throwable $exception) use (&$reported): void {
        $reported[] = $exception;
    });

    $response = tokenRequest(codeForm($code, $verifier, $this->client->client_key, $overrides))
        ->assertStatus($status)
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonPath('error', $error);

    expect((string) $response->getContent())->not->toContain($code)->not->toContain($verifier);

    // The code still works for its client.
    tokenRequest(codeForm($code, $verifier, $this->client->client_key))->assertOk();

    expect($reported)->toBe([]);
})->with([
    'another verifier' => [['code_verifier' => str_repeat('v', 64)], 400, 'invalid_grant'],
    'a malformed verifier' => [['code_verifier' => 'short'], 400, 'invalid_request'],
    'another client' => [['client_id' => 'someotherclientidsomeotherclientidsomeot'], 400, 'invalid_grant'],
    'another redirect' => [['redirect_uri' => 'https://chat.example.com/other'], 400, 'invalid_grant'],
    'another resource' => [['resource' => 'https://app.example.com/mcp/other'], 400, 'invalid_target'],
    'no client' => [['client_id' => ''], 400, 'invalid_request'],
    'no verifier' => [['code_verifier' => ''], 400, 'invalid_request'],
    'a made-up code' => [['code' => 'made-up'], 400, 'invalid_grant'],
]);

it('ignores a client secret, and takes no redirect or resource the client didn\'t send', function (): void {
    [$code, $verifier] = approvedCode($this->client->client_key);

    tokenRequest(['grant_type' => 'authorization_code', 'code' => $code, 'code_verifier' => $verifier, 'client_id' => $this->client->client_key, 'client_secret' => 'anything'])
        ->assertOk();
});

it('refuses a code whose person lost their rights or left before it was traded', function (Closure $change): void {
    [$code, $verifier] = approvedCode($this->client->client_key);

    $change($this->staff);

    tokenRequest(codeForm($code, $verifier, $this->client->client_key))->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

    expect(OAuthConnection::query()->count())->toBe(0);
})->with([
    'banned' => [fn (Staff $staff) => Staff::query()->whereKey($staff->id)->update(['banned_at' => now()])],
    'deleted' => [fn (Staff $staff) => Staff::query()->whereKey($staff->id)->delete()],
]);

it('refuses a code past its five minutes', function (): void {
    [$code, $verifier] = approvedCode($this->client->client_key);

    $this->travel(301)->seconds();

    tokenRequest(codeForm($code, $verifier, $this->client->client_key))->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

    expect(OAuthConnection::query()->count())->toBe(0);
});

it('ends the connection a code made when the code comes again with its verifier, and only then', function (string $driver): void {
    useDatabase($driver);
    $client = OAuthClient::factory()->create(['redirect_uris' => [TOKEN_CALLBACK]]);
    $this->staff = Staff::query()->create(['email' => 'ana@example.com']);

    [$code, $verifier] = approvedCode($client->client_key);
    $first = tokenRequest(codeForm($code, $verifier, $client->client_key))->assertOk()->json();

    // Without its verifier, a taken code can't end anything.
    tokenRequest(codeForm($code, str_repeat('v', 64), $client->client_key))->assertStatus(400);

    expect(OAuthConnection::query()->sole()->revoked_at)->toBeNull();
    bearerCall($first['access_token'])->assertOk();

    tokenRequest(codeForm($code, $verifier, $client->client_key))->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

    expect(OAuthConnection::query()->sole()->revoked_at)->not->toBeNull();
    bearerCall($first['access_token'])->assertUnauthorized();
    tokenRequest(['grant_type' => 'refresh_token', 'refresh_token' => $first['refresh_token']])->assertStatus(400);
})->with('databases');

it('refuses what a refresh can\'t be', function (Closure $form, string $error): void {
    $tokens = connectThroughSignIn($this->staff, $this->client->client_key, TOKEN_CALLBACK);

    tokenRequest($form($tokens, $this->client->client_key))->assertStatus(400)->assertJsonPath('error', $error);

    expect(OAuthConnection::query()->sole()->revoked_at)->toBeNull();
    tokenRequest(['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token']])->assertOk();
})->with([
    'an access token' => [fn (array $tokens): array => ['grant_type' => 'refresh_token', 'refresh_token' => $tokens['access_token']], 'invalid_grant'],
    'another client' => [fn (array $tokens): array => ['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token'], 'client_id' => 'someotherclientidsomeotherclientidsomeot'], 'invalid_grant'],
    'another resource' => [fn (array $tokens): array => ['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token'], 'resource' => 'https://other.example.com/mcp/campaigns'], 'invalid_target'],
    'another scope' => [fn (array $tokens): array => ['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token'], 'scope' => 'openid'], 'invalid_scope'],
    'no token' => [fn (): array => ['grant_type' => 'refresh_token'], 'invalid_request'],
    'a list of tokens' => [fn (array $tokens): array => ['grant_type' => 'refresh_token', 'refresh_token' => [$tokens['refresh_token']]], 'invalid_request'],
    'no grant' => [fn (array $tokens): array => ['refresh_token' => $tokens['refresh_token']], 'invalid_request'],
    'another grant' => [fn (array $tokens): array => ['grant_type' => 'password', 'username' => 'ana'], 'unsupported_grant_type'],
]);

it('reads a refresh\'s parameters from the body only, never the query', function (): void {
    $tokens = connectThroughSignIn($this->staff, $this->client->client_key, TOKEN_CALLBACK);

    $this->post('/mcp/campaigns/oauth/token?grant_type=refresh_token&refresh_token='.$tokens['refresh_token'])
        ->assertStatus(400)
        ->assertJsonPath('error', 'invalid_request');
});

it('refuses an expired refresh token, and renews its 30 days on each use', function (): void {
    $tokens = connectThroughSignIn($this->staff, $this->client->client_key, TOKEN_CALLBACK);

    $this->travel(29)->days();
    $next = tokenRequest(['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token']])->assertOk()->json();

    $this->travel(29)->days();
    $last = tokenRequest(['grant_type' => 'refresh_token', 'refresh_token' => $next['refresh_token']])->assertOk()->json();

    $this->travel(30 * 86400 + 1)->seconds();
    tokenRequest(['grant_type' => 'refresh_token', 'refresh_token' => $last['refresh_token']])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
});

it('ends the connection at a refresh when the person is gone or has no rights', function (Closure $change): void {
    $tokens = connectThroughSignIn($this->staff, $this->client->client_key, TOKEN_CALLBACK);

    $change($this->staff);

    tokenRequest(['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token']])
        ->assertStatus(400)
        ->assertJsonPath('error', 'invalid_grant');

    expect(OAuthConnection::query()->sole()->revoked_at)->not->toBeNull();
})->with([
    'banned' => [fn (Staff $staff) => Staff::query()->whereKey($staff->id)->update(['banned_at' => now()])],
    'deleted without an event' => [fn (Staff $staff) => Staff::query()->whereKey($staff->id)->delete()],
    'the sign-in guard changed' => [fn () => config()->set(['campaigns.oauth.guard' => 'admin', 'auth.guards.admin' => ['driver' => 'session', 'provider' => 'users']])],
]);

it('lets a client end its own connection, and no other', function (): void {
    $tokens = connectThroughSignIn($this->staff, $this->client->client_key, TOKEN_CALLBACK);

    $this->post('/mcp/campaigns/oauth/revoke', ['token' => $tokens['access_token'], 'client_id' => 'someotherclientidsomeotherclientidsomeot'])->assertOk();
    $this->post('/mcp/campaigns/oauth/revoke', ['token' => 'made-up', 'client_id' => $this->client->client_key])->assertOk();
    $this->post('/mcp/campaigns/oauth/revoke', ['token' => $tokens['access_token']])->assertOk();

    expect(OAuthConnection::query()->sole()->revoked_at)->toBeNull();

    $this->post('/mcp/campaigns/oauth/revoke', ['token' => $tokens['refresh_token'], 'client_id' => $this->client->client_key, 'token_type_hint' => 'refresh_token'])
        ->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertHeaderMissing('Access-Control-Allow-Origin');

    expect(OAuthConnection::query()->sole()->revoked_at)->not->toBeNull();
    bearerCall($tokens['access_token'])->assertUnauthorized();

    $this->post('/mcp/campaigns/oauth/revoke', ['client_id' => $this->client->client_key])->assertStatus(400)->assertJsonPath('error', 'invalid_request');
});

it('answers a browser\'s preflight to the token endpoint, and lets any origin read its answers', function (): void {
    $this->call('OPTIONS', '/mcp/campaigns/oauth/token', server: ['HTTP_ORIGIN' => 'https://chat.example.com', 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST'])
        ->assertNoContent()
        ->assertHeader('Access-Control-Allow-Origin', '*')
        ->assertHeader('Access-Control-Allow-Methods', 'POST, OPTIONS');

    tokenRequest(['grant_type' => 'password'])->assertStatus(400)->assertHeader('Access-Control-Allow-Origin', '*');
});

it('holds each address to a ceiling far above one app\'s people, never a limit per client', function (): void {
    $key = 'campaigns.oauth.token-address:'.hash('sha256', '127.0.0.1');

    foreach (range(1, TokenController::PER_MINUTE) as $ignored) {
        SignIn::limiter()->increment($key, 60);
    }

    tokenRequest(['grant_type' => 'refresh_token', 'refresh_token' => 'x'])
        ->assertStatus(429)
        ->assertHeader('Retry-After')
        ->assertJsonPath('error', 'temporarily_unavailable');

    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])
        ->post('/mcp/campaigns/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => 'x'])
        ->assertStatus(400);
});

it('answers 404 on every endpoint while the app has no login page', function (): void {
    bootSignIn(after: []);

    tokenRequest(['grant_type' => 'refresh_token', 'refresh_token' => 'x'])->assertNotFound();
    $this->post('/mcp/campaigns/oauth/revoke', ['token' => 'x'])->assertNotFound();
    $this->get('/mcp/campaigns/oauth/authorize')->assertNotFound();
});
