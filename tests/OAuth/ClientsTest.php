<?php

declare(strict_types=1);

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Support\Facades\Http;
use Mozex\Campaigns\Models\OAuthClient;
use Mozex\Campaigns\OAuth\ClientDocuments;
use Mozex\Campaigns\OAuth\Clients;
use Mozex\Campaigns\OAuth\OAuthException;

const CLAUDE_DOCUMENT = 'https://claude.ai/oauth/mcp-oauth-client-metadata';

const CLAUDE_CODE_DOCUMENT = 'https://claude.ai/oauth/claude-code-client-metadata';

/**
 * A client metadata document as Anthropic and OpenAI publish theirs.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function clientDocument(string $url = CLAUDE_DOCUMENT, array $overrides = []): array
{
    return [
        'client_id' => $url,
        'client_name' => 'Claude',
        'client_uri' => 'https://claude.ai',
        'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'],
        'grant_types' => ['authorization_code', 'refresh_token'],
        'response_types' => ['code'],
        'token_endpoint_auth_method' => 'none',
        ...$overrides,
    ];
}

/**
 * The client a signed-in person's sign-in names, resolved as the consent
 * page will.
 */
function resolveClient(string $clientId, string $redirect, string $person = 'web|App\Models\User|1', string $address = '203.0.113.9'): OAuthClient
{
    return app(Clients::class)->resolve($clientId, $redirect, $person, $address);
}

/**
 * The refusal resolving a client ends with.
 */
function resolveRefusal(string $clientId, string $redirect, string $person = 'web|App\Models\User|1', string $address = '203.0.113.9'): OAuthException
{
    try {
        resolveClient($clientId, $redirect, $person, $address);
    } catch (OAuthException $exception) {
        return $exception;
    }

    throw new RuntimeException('The client resolved.');
}

beforeEach(function (): void {
    Http::preventStrayRequests();
    resolveHosts([
        'claude.ai' => '160.79.104.10',
        'chatgpt.com' => '104.18.32.47',
        'internal.example.com' => '10.0.0.7',
    ]);
});

describe('registered clients', function (): void {
    it('resolves a registered client with one of its redirects, before and after sign-in, without a fetch', function (): void {
        $client = app(Clients::class)->register(['client_name' => 'Cursor', 'redirect_uris' => ['https://www.cursor.com/agents/mcp/oauth/callback', 'http://localhost:8787/callback']]);

        expect(app(Clients::class)->precheck($client->client_key, 'http://localhost:61000/callback')?->is($client))->toBeTrue()
            ->and(resolveClient($client->client_key, 'https://www.cursor.com/agents/mcp/oauth/callback')->is($client))->toBeTrue();

        Http::assertNothingSent();
    });

    it('refuses a redirect the client didn\'t register, and a client it doesn\'t know', function (): void {
        $client = OAuthClient::factory()->create(['redirect_uris' => ['https://chat.example.com/callback']]);

        expect(resolveRefusal($client->client_key, 'https://evil.example.com/callback'))
            ->error->toBe('invalid_request')
            ->getMessage()->toBe('The redirect isn\'t one this client registered.')
            ->and(resolveRefusal($client->client_key, 'https://chat.example.com/callback#x')->error)->toBe('invalid_request')
            ->and(resolveRefusal(str_repeat('a', Clients::ID_LENGTH), 'https://chat.example.com/callback'))
            ->error->toBe('invalid_client')
            ->getMessage()->toBe('This client isn\'t registered here.')
            ->and(resolveRefusal("\xC3\x28", 'https://chat.example.com/callback')->error)->toBe('invalid_client');

        // A document client's row is never found by its key as if registered.
        $document = OAuthClient::factory()->document(CLAUDE_DOCUMENT)->create();

        expect(Clients::registered($document->client_key))->toBeNull();
    });
});

describe('metadata documents', function (): void {
    it('reads a document only once someone has signed in, and resolves its client unsaved until it is given a code', function (string $driver): void {
        useDatabase($driver);
        $name = 'Claude';
        Http::fake([CLAUDE_DOCUMENT => function () use (&$name): PromiseInterface {
            return Http::response(clientDocument(overrides: ['client_name' => $name]));
        }]);

        // Before sign-in: only what needs no fetch.
        expect(app(Clients::class)->precheck(CLAUDE_DOCUMENT, 'https://claude.ai/api/mcp/auth_callback'))->toBeNull();

        Http::assertNothingSent();

        $client = resolveClient(CLAUDE_DOCUMENT, 'https://claude.ai/api/mcp/auth_callback');

        expect($client->exists)->toBeFalse()
            ->and($client->clientId())->toBe(CLAUDE_DOCUMENT)
            ->and($client->name)->toBe('Claude')
            ->and($client->redirect_uris)->toBe(['https://claude.ai/api/mcp/auth_callback'])
            ->and(OAuthClient::query()->count())->toBe(0);

        $saved = app(Clients::class)->save($client);

        expect($saved->exists)->toBeTrue()
            ->and(OAuthClient::query()->sole())
            ->client_key->toBe(hash('sha256', CLAUDE_DOCUMENT))
            ->document_url->toBe(CLAUDE_DOCUMENT)
            ->registration_hash->toBeNull()
            ->name->toBe('Claude');

        // Its row is found again, and follows a renamed document.
        $name = 'Claude (new)';
        cache()->flush();
        $this->travel(1)->minute();

        $again = resolveClient(CLAUDE_DOCUMENT, 'https://claude.ai/api/mcp/auth_callback');

        expect($again->exists)->toBeTrue()
            ->and($again->is($saved))->toBeTrue()
            ->and(app(Clients::class)->save($again)->fresh()?->name)->toBe('Claude (new)')
            ->and(OAuthClient::query()->count())->toBe(1);

        // Two sign-ins giving a new client its first code at once keep one row.
        $other = 'https://chatgpt.com/oauth/client.json';
        $first = new OAuthClient(['client_key' => hash('sha256', $other), 'document_url' => $other, 'name' => 'ChatGPT', 'redirect_uris' => ['https://chatgpt.com/connector_platform_oauth_redirect']]);
        $second = $first->replicate();

        expect(app(Clients::class)->save($first)->is(app(Clients::class)->save($second)))->toBeTrue()
            ->and(OAuthClient::query()->count())->toBe(2);
    })->with('databases');

    it('takes a loopback redirect on any port, as Claude Code\'s document lists them', function (): void {
        Http::fake([CLAUDE_CODE_DOCUMENT => Http::response(clientDocument(CLAUDE_CODE_DOCUMENT, [
            'client_name' => 'Claude Code',
            'redirect_uris' => ['http://localhost/callback', 'http://127.0.0.1/callback'],
        ]))]);

        expect(resolveClient(CLAUDE_CODE_DOCUMENT, 'http://localhost:53682/callback')->name)->toBe('Claude Code')
            ->and(resolveClient(CLAUDE_CODE_DOCUMENT, 'http://127.0.0.1:1455/callback')->name)->toBe('Claude Code')
            ->and(resolveRefusal(CLAUDE_CODE_DOCUMENT, 'http://localhost:53682/other'))
            ->error->toBe('invalid_request')
            ->getMessage()->toBe('The redirect isn\'t one the client\'s metadata document lists.');
    });

    it('accepts a document that prefers another method while it supports none, as ChatGPT\'s does', function (): void {
        $url = 'https://chatgpt.com/oauth/client.json';

        Http::fake([$url => Http::response(clientDocument($url, [
            'client_name' => 'ChatGPT',
            'redirect_uris' => ['https://chatgpt.com/connector_platform_oauth_redirect'],
            'token_endpoint_auth_method' => 'private_key_jwt',
            'token_endpoint_auth_methods_supported' => ['private_key_jwt', 'none'],
            'jwks_uri' => 'https://chatgpt.com/oauth/jwks.json',
        ]))]);

        expect(resolveClient($url, 'https://chatgpt.com/connector_platform_oauth_redirect')->name)->toBe('ChatGPT');
    });

    it('keeps a valid document for its max-age, held to five minutes to a day, an hour without one', function (string $cacheControl, int $seconds): void {
        Http::fake([CLAUDE_DOCUMENT => Http::response(clientDocument(), 200, ['Cache-Control' => $cacheControl])]);

        resolveClient(CLAUDE_DOCUMENT, 'https://claude.ai/api/mcp/auth_callback');
        $this->travel($seconds - 1)->seconds();
        resolveClient(CLAUDE_DOCUMENT, 'https://claude.ai/api/mcp/auth_callback');

        Http::assertSentCount(1);

        $this->travel(2)->seconds();
        resolveClient(CLAUDE_DOCUMENT, 'https://claude.ai/api/mcp/auth_callback');

        Http::assertSentCount(2);
        expect(ClientDocuments::lifetime($cacheControl))->toBe($seconds);
    })->with([
        'its max-age' => ['public, max-age=1800', 1800],
        'too short' => ['max-age=10', ClientDocuments::MIN_SECONDS],
        'too long' => ['max-age=9999999', ClientDocuments::MAX_SECONDS],
        'no max-age' => ['no-cache', ClientDocuments::DEFAULT_SECONDS],
        'none at all' => ['', ClientDocuments::DEFAULT_SECONDS],
    ]);

    it('keeps documents on campaigns.cache_store', function (): void {
        config(['cache.stores.campaigns' => ['driver' => 'array'], 'campaigns.cache_store' => 'campaigns']);
        Http::fake([CLAUDE_DOCUMENT => Http::response(clientDocument())]);

        resolveClient(CLAUDE_DOCUMENT, 'https://claude.ai/api/mcp/auth_callback');

        expect(cache()->store('campaigns')->get('campaigns.oauth.document:'.hash('sha256', CLAUDE_DOCUMENT)))->toBe([
            'name' => 'Claude',
            'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'],
        ])
            ->and(cache()->store()->get('campaigns.oauth.document:'.hash('sha256', CLAUDE_DOCUMENT)))->toBeNull();
    });

    it('refuses a document that isn\'t a public client\'s own, and never keeps the refusal', function (array $document, string $reason): void {
        Http::fakeSequence(CLAUDE_DOCUMENT)
            ->push($document)
            ->push(clientDocument());

        expect(resolveRefusal(CLAUDE_DOCUMENT, 'https://claude.ai/api/mcp/auth_callback'))
            ->error->toBe('invalid_client_metadata')
            ->getMessage()->toBe("The client's metadata document {$reason}.");

        // Fixed, it is read again once a moment has passed.
        $this->travel(ClientDocuments::RETRY_SECONDS + 1)->seconds();

        expect(resolveClient(CLAUDE_DOCUMENT, 'https://claude.ai/api/mcp/auth_callback')->name)->toBe('Claude');
    })->with([
        'another client_id' => [clientDocument(overrides: ['client_id' => 'https://claude.ai/oauth/other']), 'names a client_id other than its own address'],
        'a client_id with a trailing slash' => [clientDocument(overrides: ['client_id' => CLAUDE_DOCUMENT.'/']), 'names a client_id other than its own address'],
        'a secret' => [clientDocument(overrides: ['client_secret' => 'shh']), 'carries a client_secret, which a public client never has'],
        'a secret method only' => [clientDocument(overrides: ['token_endpoint_auth_method' => 'client_secret_basic']), 'doesn\'t sign in as a public client (token_endpoint_auth_method none)'],
        'no method' => [array_diff_key(clientDocument(), ['token_endpoint_auth_method' => true]), 'doesn\'t sign in as a public client (token_endpoint_auth_method none)'],
        'no name' => [array_diff_key(clientDocument(), ['client_name' => true]), 'has no client_name'],
        'no redirect it allows' => [clientDocument(overrides: ['redirect_uris' => ['claude://callback', 'http://claude.ai/callback']]), 'lists no redirect_uris the sign-in allows: an https address on a host name, or http on localhost or 127.0.0.1'],
        'a list' => [[CLAUDE_DOCUMENT], 'isn\'t a JSON object'],
    ]);

    it('refuses a document it can\'t read: a redirect, an error, too big, too slow or inside the server\'s network', function (Closure $fake, string $clientId, string $reason): void {
        $fake();

        expect(resolveRefusal($clientId, 'https://claude.ai/api/mcp/auth_callback'))
            ->error->toBe('invalid_client')
            ->getMessage()->toContain($reason);
    })->with([
        'a redirect' => [fn () => Http::fake([CLAUDE_DOCUMENT => Http::response('', 302, ['Location' => 'https://claude.ai/other.json'])]), CLAUDE_DOCUMENT, 'redirects elsewhere, which is not followed here'],
        'a status other than 200' => [fn () => Http::fake([CLAUDE_DOCUMENT => Http::response(clientDocument(), 203)]), CLAUDE_DOCUMENT, 'it answered 203'],
        'an error' => [fn () => Http::fake([CLAUDE_DOCUMENT => Http::response('', 404)]), CLAUDE_DOCUMENT, 'it answered 404'],
        'over 16 KB' => [fn () => Http::fake([CLAUDE_DOCUMENT => Http::response(clientDocument(overrides: ['logo' => str_repeat('x', ClientDocuments::MAX_BYTES)]))]), CLAUDE_DOCUMENT, 'is over 16 KB'],
        'no answer' => [fn () => Http::fake([CLAUDE_DOCUMENT => Http::failedConnection()]), CLAUDE_DOCUMENT, 'could not be reached'],
        'a private address' => [fn () => null, 'https://internal.example.com/client.json', 'private or reserved network'],
    ]);

    it('tries a document at most once in 30 seconds, and limits each person and each address', function (): void {
        Http::fake([
            CLAUDE_DOCUMENT => Http::response('', 500),
            'https://chatgpt.com/*' => Http::response('', 500),
        ]);

        resolveRefusal(CLAUDE_DOCUMENT, 'https://claude.ai/api/mcp/auth_callback');

        expect(resolveRefusal(CLAUDE_DOCUMENT, 'https://claude.ai/api/mcp/auth_callback', 'someone else', '198.51.100.1')->getMessage())
            ->toBe('The client\'s metadata document was tried moments ago; try again in a minute.');

        Http::assertSentCount(1);

        // One person, documents at many addresses.
        for ($n = 1; $n < ClientDocuments::PER_PERSON; $n++) {
            resolveRefusal("https://chatgpt.com/oauth/{$n}/client.json", 'https://chatgpt.com/connector/oauth/x');
        }

        expect(resolveRefusal('https://chatgpt.com/oauth/x/client.json', 'https://chatgpt.com/connector/oauth/x')->getMessage())->toContain('tried moments ago')
            ->and(resolveRefusal('https://chatgpt.com/oauth/x/client.json', 'https://chatgpt.com/connector/oauth/x', 'another person', '198.51.100.2')->getMessage())->toContain('couldn\'t be read: it answered 500');

        // Many people, one address.
        for ($n = 1; $n <= ClientDocuments::PER_ADDRESS; $n++) {
            resolveRefusal("https://chatgpt.com/oauth/a{$n}/client.json", 'https://chatgpt.com/connector/oauth/x', "person {$n}", '198.51.100.3');
        }

        expect(resolveRefusal('https://chatgpt.com/oauth/y/client.json', 'https://chatgpt.com/connector/oauth/x', 'one more person', '198.51.100.3')->getMessage())->toContain('tried moments ago')
            ->and(resolveRefusal('https://chatgpt.com/oauth/y/client.json', 'https://chatgpt.com/connector/oauth/x', 'one more person', '198.51.100.4')->getMessage())->toContain('couldn\'t be read: it answered 500');

        // A minute on, each may try again.
        $this->travel(61)->seconds();

        expect(resolveRefusal('https://chatgpt.com/oauth/z/client.json', 'https://chatgpt.com/connector/oauth/x', 'one more person', '198.51.100.3')->getMessage())->toContain('couldn\'t be read: it answered 500');
    });

    it('takes only an https address with a path, and no query or fragment, as a document\'s client id', function (string $clientId, bool $document): void {
        expect(ClientDocuments::isDocumentUrl($clientId))->toBe($document);
    })->with([
        [CLAUDE_DOCUMENT, true],
        ['https://chatgpt.com/oauth/abc/client.json', true],
        ['https://claude.ai', false],
        ['https://claude.ai/', false],
        ['http://claude.ai/oauth/client.json', false],
        ['http://localhost/client.json', false],
        ['https://claude.ai/client.json?v=2', false],
        ['https://claude.ai/client.json#x', false],
        ['https://user@claude.ai/client.json', false],
        ['https://10.0.0.7/client.json', false],
        ['abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMN', false],
    ]);

    it('checks a document client\'s redirect against the rule before anyone signs in', function (): void {
        expect(fn () => app(Clients::class)->precheck(CLAUDE_DOCUMENT, 'cursor://callback'))
            ->toThrow(OAuthException::class, 'The redirect isn\'t allowed');

        Http::assertNothingSent();
    });
});
