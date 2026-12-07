<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Mozex\Campaigns\Enums\OAuthTokenKind;
use Mozex\Campaigns\Models\OAuthClient;
use Mozex\Campaigns\Models\OAuthCode;
use Mozex\Campaigns\Models\OAuthConnection;
use Mozex\Campaigns\Models\OAuthToken;
use Mozex\Campaigns\Tests\Fixtures\OAuth\CallsOAuthRoutes;
use Mozex\Campaigns\Tests\Fixtures\OAuth\Staff;

/*
 * The whole sign-in as Claude and Claude Code go through it: from the
 * consent page to a tool call, then the refreshes.
 */

it('signs in as Claude does, to a tool call, a refresh, two refreshes of one token at once and a reuse that ends the connection', function (string $driver, string $kind, bool $cached): void {
    // An app whose routes/ai.php serves laravel/mcp's own OAuth routes.
    bootSignIn(before: [CallsOAuthRoutes::class]);
    useDatabase($driver);

    if ($cached) {
        cacheRoutes();
    }

    Http::preventStrayRequests();
    resolveHosts(['claude.ai' => '160.79.104.10']);
    Http::fake([CLAUDE_CODE_DOCUMENT => Http::response(clientDocument(CLAUDE_CODE_DOCUMENT, [
        'client_name' => 'Claude Code',
        'redirect_uris' => ['http://localhost/callback', 'http://127.0.0.1/callback'],
    ]))]);

    // Claude Code names its metadata document, and listens on a port of
    // its choosing; Claude registers.
    if ($kind === 'document') {
        $clientId = CLAUDE_CODE_DOCUMENT;
        $redirect = 'http://localhost:53682/callback';
    } else {
        $clientId = (string) $this->postJson('/mcp/campaigns/oauth/register', [
            'client_name' => 'Claude',
            'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'],
            'token_endpoint_auth_method' => 'none',
        ])->assertCreated()->json('client_id');
        $redirect = 'https://claude.ai/api/mcp/auth_callback';
    }

    $staff = Staff::query()->create(['email' => 'ana@example.com', 'name' => 'Ana']);
    [$verifier, $challenge] = pkce();
    $url = authorizeUrl($clientId, $redirect, $challenge);

    // Not signed in: to the app's login, which sends the person back to the
    // page on the links' base. Nothing is fetched before sign-in.
    $this->get($url)->assertRedirect('https://app.example.com/login');

    expect(session('url.intended'))->toBe('https://app.example.com'.$url);
    Http::assertNothingSent();

    $answer = approveSignIn($staff, $url);

    expect($answer)->toHaveKeys(['code', 'state', 'iss'])
        ->and($answer['state'])->toBe('state-123')
        ->and($answer['iss'])->toBe('https://app.example.com/mcp/campaigns/oauth');

    app('auth')->forgetGuards();

    $first = tokenRequest([
        'grant_type' => 'authorization_code',
        'code' => (string) $answer['code'],
        'code_verifier' => $verifier,
        'client_id' => $clientId,
        'redirect_uri' => $redirect,
        'resource' => 'https://app.example.com/mcp/campaigns',
    ])->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertHeader('Access-Control-Allow-Origin', '*')
        ->assertJsonPath('token_type', 'Bearer')
        ->assertJsonPath('expires_in', 3600)
        ->assertJsonPath('scope', 'campaigns')
        ->json();

    expect($first['access_token'])->toStartWith('campaigns_at_')
        ->and($first['refresh_token'])->toStartWith('campaigns_rt_');

    // Signed in as the person, with their rights.
    bearerCall($first['access_token'])->assertOk()->assertJsonPath('result.isError', false);

    $connection = OAuthConnection::query()->sole();

    expect($connection)
        ->guard->toBe('web')
        ->user_type->toBe(Staff::class)
        ->user_id->toBe((string) $staff->id)
        ->last_used_at->not->toBeNull()
        ->and($connection->client->clientId())->toBe($clientId)
        ->and($connection->client->first_connected_at)->not->toBeNull();

    // A refresh; the access token it replaces works until its own expiry.
    $second = tokenRequest(['grant_type' => 'refresh_token', 'refresh_token' => $first['refresh_token'], 'client_id' => $clientId])->assertOk()->json();

    bearerCall($first['access_token'])->assertOk();
    bearerCall($second['access_token'])->assertOk();

    // Two sessions sharing the stored token refresh it at once: both get a pair.
    $a = tokenRequest(['grant_type' => 'refresh_token', 'refresh_token' => $second['refresh_token'], 'client_id' => $clientId])->assertOk()->json();
    $b = tokenRequest(['grant_type' => 'refresh_token', 'refresh_token' => $second['refresh_token'], 'client_id' => $clientId])->assertOk()->json();

    expect($a['refresh_token'])->not->toBe($b['refresh_token']);
    bearerCall($a['access_token'])->assertOk();
    bearerCall($b['access_token'])->assertOk();

    // Presented again past the leeway, it ends the connection.
    $this->travel(31)->seconds();

    tokenRequest(['grant_type' => 'refresh_token', 'refresh_token' => $second['refresh_token'], 'client_id' => $clientId])
        ->assertStatus(400)
        ->assertJsonPath('error', 'invalid_grant');

    expect($connection->fresh()?->revoked_at)->not->toBeNull();

    bearerCall($a['access_token'])->assertUnauthorized();
    tokenRequest(['grant_type' => 'refresh_token', 'refresh_token' => $b['refresh_token'], 'client_id' => $clientId])->assertStatus(400);

    // Only hashes are stored.
    $stored = json_encode([OAuthToken::query()->get()->makeVisible('token_hash')->toArray(), OAuthCode::query()->get()->toArray(), OAuthClient::query()->get()->toArray()]);

    foreach ([$answer['code'], $first['access_token'], $first['refresh_token'], $verifier] as $secret) {
        expect($stored)->not->toContain((string) $secret);
    }

    expect(OAuthToken::query()->where('kind', OAuthTokenKind::Refresh)->whereNotNull('consumed_at')->count())->toBe(2);
})->with('databases')->with(['a metadata document client' => 'document', 'a registered client' => 'registered'])->with(['uncached' => false, 'cached' => true]);
