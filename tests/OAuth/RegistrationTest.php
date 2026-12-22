<?php

declare(strict_types=1);

use Illuminate\Testing\TestResponse;
use Mozex\Campaigns\Models\OAuthClient;
use Mozex\Campaigns\OAuth\Clients;
use Mozex\Campaigns\OAuth\SignIn;
use Symfony\Component\HttpFoundation\Response;

/**
 * A dynamic registration, as a chat app sends it.
 *
 * @param  array<string, mixed>  $metadata
 * @return TestResponse<Response>
 */
function register(array $metadata): TestResponse
{
    return test()->postJson('/mcp/campaigns/oauth/register', $metadata);
}

beforeEach(function (): void {
    bootSignIn();
});

it('registers a client once per name and set of redirects, as Claude registers on every fresh connection', function (string $driver): void {
    useDatabase($driver);

    $claude = ['client_name' => 'Claude', 'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'], 'grant_types' => ['authorization_code', 'refresh_token'], 'response_types' => ['code'], 'token_endpoint_auth_method' => 'none'];

    $first = register($claude)
        ->assertCreated()
        ->assertHeader('Access-Control-Allow-Origin', '*')
        ->assertHeader('Cache-Control', 'no-store, private');

    $client = OAuthClient::query()->sole();

    expect($first->json())->toBe([
        'client_id' => $client->client_key,
        'client_id_issued_at' => $client->created_at?->getTimestamp(),
        'client_name' => 'Claude',
        'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'],
        'grant_types' => ['authorization_code', 'refresh_token'],
        'response_types' => ['code'],
        'token_endpoint_auth_method' => 'none',
        'scope' => 'campaigns',
    ])
        ->and($client->client_key)->toHaveLength(Clients::ID_LENGTH)->toMatch('/\A[A-Za-z0-9]+\z/')
        ->and($client->document_url)->toBeNull();

    register($claude)->assertCreated()->assertJsonPath('client_id', $client->client_key);

    // The same redirects in another order are the same client; another name isn't.
    $both = ['https://claude.ai/api/mcp/auth_callback', 'http://localhost/callback'];
    $second = register([...$claude, 'redirect_uris' => $both])->assertCreated()->json('client_id');
    register([...$claude, 'redirect_uris' => array_reverse($both)])->assertJsonPath('client_id', $second);
    register([...$claude, 'client_name' => 'Claude Desktop'])->assertCreated();

    expect(OAuthClient::query()->count())->toBe(3)
        ->and(Clients::registered($client->client_key)?->is($client))->toBeTrue();
})->with('databases');

it('keeps a registration\'s allowed redirects and drops the rest, as Cursor registers its own scheme', function (): void {
    register([
        'client_name' => 'Cursor',
        'redirect_uris' => [
            'https://www.cursor.com/agents/mcp/oauth/callback',
            'cursor://anysphere.cursor-retrieval/oauth/callback',
            'http://localhost:8787/callback',
        ],
    ])
        ->assertCreated()
        ->assertJsonPath('redirect_uris', ['http://localhost:8787/callback', 'https://www.cursor.com/agents/mcp/oauth/callback']);

    register([
        'client_name' => 'Cursor',
        'redirect_uris' => ['http://localhost:8787/callback', 'https://www.cursor.com/agents/mcp/oauth/callback', 'cursor://other'],
    ])->assertCreated();

    expect(OAuthClient::query()->sole()->redirect_uris)->toBe(['http://localhost:8787/callback', 'https://www.cursor.com/agents/mcp/oauth/callback']);
});

it('answers a registration asking for a secret as a public client, issuing none', function (): void {
    $response = register([
        'client_name' => 'Confidential',
        'redirect_uris' => ['https://chat.example.com/callback'],
        'token_endpoint_auth_method' => 'client_secret_basic',
        'client_secret' => 'chosen-by-the-client',
    ])->assertCreated();

    expect($response->json('token_endpoint_auth_method'))->toBe('none')
        ->and($response->json())->not->toHaveKeys(['client_secret', 'client_secret_expires_at', 'registration_access_token'])
        ->and(json_encode(OAuthClient::query()->sole()->toArray()))->not->toContain('chosen-by-the-client');
});

it('refuses a registration with no redirect it can use', function (array $metadata, string $error, string $description): void {
    register($metadata)
        ->assertBadRequest()
        ->assertHeader('Access-Control-Allow-Origin', '*')
        ->assertExactJson(['error' => $error, 'error_description' => $description]);

    expect(OAuthClient::query()->count())->toBe(0);
})->with([
    'no redirects' => [['client_name' => 'App'], 'invalid_redirect_uri', 'redirect_uris must list the addresses a sign-in may return to.'],
    'an empty list' => [['redirect_uris' => []], 'invalid_redirect_uri', 'redirect_uris must list the addresses a sign-in may return to.'],
    'a map' => [['redirect_uris' => ['a' => 'https://chat.example.com/callback']], 'invalid_redirect_uri', 'redirect_uris must list the addresses a sign-in may return to.'],
    'a string' => [['redirect_uris' => 'https://chat.example.com/callback'], 'invalid_redirect_uri', 'redirect_uris must list the addresses a sign-in may return to.'],
    'too many' => [['redirect_uris' => array_map(fn (int $n): string => "https://chat.example.com/{$n}", range(1, 11))], 'invalid_redirect_uri', 'redirect_uris may list at most 10 addresses.'],
    'none allowed' => [['redirect_uris' => ['cursor://callback', 'http://chat.example.com/callback', 'https://chat.example.com/callback#x']], 'invalid_redirect_uri', 'None of redirect_uris is allowed: an https address on a host name, or http on localhost or 127.0.0.1, with no fragment.'],
]);

it('refuses a body that isn\'t a JSON object', function (string $body): void {
    $this->call('POST', '/mcp/campaigns/oauth/register', server: ['CONTENT_TYPE' => 'application/json'], content: $body)
        ->assertBadRequest()
        ->assertExactJson(['error' => 'invalid_client_metadata', 'error_description' => 'The registration must be a JSON object.']);
})->with(['', 'not json', '["https://chat.example.com/callback"]', '"text"']);

it('shows a client\'s name without control or bidirectional characters, at most 255 long', function (): void {
    register(['client_name' => "  Cla\u{202E}ude\u{2066}\n\tApp\x07  ", 'redirect_uris' => ['https://chat.example.com/a']])
        ->assertJsonPath('client_name', 'Claude App');

    register(['client_name' => str_repeat('é', 300), 'redirect_uris' => ['https://chat.example.com/b']])
        ->assertJsonPath('client_name', str_repeat('é', Clients::NAME_LENGTH));

    // No name, or one that is only what's stripped: none.
    register(['client_name' => "\u{202E}\u{200F}", 'redirect_uris' => ['https://chat.example.com/c']])
        ->assertCreated()
        ->assertJsonMissingPath('client_name');

    expect(Clients::name("\xC3\x28"))->toBeNull()
        ->and(Clients::name(['Claude']))->toBeNull();
});

it('takes in a capped number of new clients an hour across the app, while known ones still register', function (): void {
    register(['client_name' => 'Claude', 'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback']])->assertCreated();

    for ($i = 1; $i < Clients::NEW_PER_HOUR; $i++) {
        SignIn::limiter()->increment('campaigns.oauth.new-clients', 3600);
    }

    register(['client_name' => 'Flood', 'redirect_uris' => ['https://flood.example.com/callback']])
        ->assertTooManyRequests()
        ->assertHeader('Retry-After')
        ->assertJsonPath('error', 'temporarily_unavailable');

    register(['client_name' => 'Claude', 'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback']])->assertCreated();

    expect(OAuthClient::query()->count())->toBe(1);

    $this->travel(61)->minutes();

    register(['client_name' => 'Cursor', 'redirect_uris' => ['https://www.cursor.com/agents/mcp/oauth/callback']])->assertCreated();
});

it('counts the cap on campaigns.cache_store, which deploys don\'t flush', function (): void {
    config(['cache.stores.campaigns' => ['driver' => 'array'], 'campaigns.cache_store' => 'campaigns']);

    register(['client_name' => 'Claude', 'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback']])->assertCreated();

    expect(cache()->store('campaigns')->get('campaigns.oauth.new-clients'))->toBe(1)
        ->and(cache()->store()->get('campaigns.oauth.new-clients'))->toBeNull();
});
