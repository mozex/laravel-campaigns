<?php

declare(strict_types=1);

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Mozex\Campaigns\Http\Controllers\OAuth\AuthorizationController;
use Mozex\Campaigns\Http\Middleware\PageHeaders;
use Mozex\Campaigns\Models\OAuthClient;
use Mozex\Campaigns\Models\OAuthCode;
use Mozex\Campaigns\OAuth\AuthorizationRequest;
use Mozex\Campaigns\Tests\Fixtures\OAuth\Reader;
use Mozex\Campaigns\Tests\Fixtures\OAuth\SetsNarrowPolicy;
use Mozex\Campaigns\Tests\Fixtures\OAuth\Staff;
use Mozex\Campaigns\Tests\Http\CsrfCheckedEvenInTests;
use Symfony\Component\HttpFoundation\Cookie;

const CLAUDE_CALLBACK = 'https://claude.ai/api/mcp/auth_callback';

beforeEach(function (): void {
    bootSignIn(['app.debug' => false]);
    Http::preventStrayRequests();
    resolveHosts(['claude.ai' => '160.79.104.10']);
    Http::fake([
        CLAUDE_DOCUMENT => Http::response(clientDocument()),
        CLAUDE_CODE_DOCUMENT => Http::response(clientDocument(CLAUDE_CODE_DOCUMENT, [
            'client_name' => 'Claude Code',
            'redirect_uris' => ['http://localhost/callback', 'http://127.0.0.1/callback'],
        ])),
    ]);
});

/**
 * The approve form's post, as the shown page sends it.
 */
function decide(string $nonce, string $decision = 'approve'): TestResponse
{
    return test()->post('/mcp/campaigns/oauth/authorize', ['approval' => $nonce, 'decision' => $decision]);
}

it('shows the app, the client, where the code goes, the account and its rights, under its own policy', function (): void {
    $staff = Staff::query()->create(['email' => 'ana@example.com', 'name' => 'Ana']);
    config()->set('campaigns.name', 'Acme News');

    $response = $this->actingAs($staff, 'web')->get(authorizeUrl(CLAUDE_DOCUMENT, CLAUDE_CALLBACK, pkce()[1]))
        ->assertOk()
        ->assertSee('Connect Claude to Acme News&#039;s email campaigns?', false)
        ->assertSee('Signed in as ana@example.com, it will be able to read and change lists, subscribers, emails and campaigns, and start sending.')
        ->assertSee('Approving sends you back to claude.ai.')
        ->assertSee('claude.ai describes this app.')
        ->assertDontSee('runs on your own computer')
        ->assertSee('<form method="POST" action="https://app.example.com/mcp/campaigns/oauth/authorize">', false)
        ->assertSee('name="_token"', false)
        ->assertHeader('X-Frame-Options', 'DENY')
        ->assertHeader('Referrer-Policy', 'no-referrer')
        ->assertHeader('Content-Security-Policy', str_replace("form-action 'self'", "form-action 'self' https://app.example.com https://claude.ai", PageHeaders::POLICY));

    expect($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->headers->get('Content-Security-Policy'))->toContain("script-src 'none'")->toContain("frame-ancestors 'none'");
});

it('warns when every redirect a client may use is on the person\'s own machine, and names its port in the policy', function (): void {
    $staff = Staff::query()->create(['email' => 'ana@example.com']);

    $this->actingAs($staff, 'web')->get(authorizeUrl(CLAUDE_CODE_DOCUMENT, 'http://127.0.0.1:1455/callback', pkce()[1]))
        ->assertOk()
        ->assertSee('Approving sends you back to 127.0.0.1:1455.')
        ->assertSee('This app runs on your own computer. Approve only if you started this connection yourself, just now.')
        ->assertHeader('Content-Security-Policy', str_replace("form-action 'self'", "form-action 'self' https://app.example.com http://127.0.0.1:1455", PageHeaders::POLICY));
});

it('keeps its policy over one the app\'s web middleware sets', function (): void {
    $staff = Staff::query()->create(['email' => 'ana@example.com']);
    app(Kernel::class)->appendMiddlewareToGroup('web', SetsNarrowPolicy::class);

    // The app's own answers carry its policy.
    Route::middleware('web')->get('/account', fn (): string => 'Account');
    $this->get('/account')->assertHeader('Content-Security-Policy', "form-action 'self'");

    $this->actingAs($staff, 'web')->get(authorizeUrl(CLAUDE_DOCUMENT, CLAUDE_CALLBACK, pkce()[1]))
        ->assertOk()
        ->assertHeader('Content-Security-Policy', AuthorizationController::policy(CLAUDE_CALLBACK));
});

it('says what a read-only account may do', function (): void {
    bootSignIn(['auth.providers.users.model' => Reader::class]);
    resolveHosts(['claude.ai' => '160.79.104.10']);
    Http::fake([CLAUDE_DOCUMENT => Http::response(clientDocument())]);

    $this->actingAs(Reader::query()->create(['name' => 'Rita']), 'web')->get(authorizeUrl(CLAUDE_DOCUMENT, CLAUDE_CALLBACK, pkce()[1]))
        ->assertOk()
        ->assertSee('Signed in as Rita, it will be able to read lists, subscribers, emails and campaigns, and change nothing.');
});

it('refuses on a page, never at the redirect, until the client and the redirect are known to be each other\'s', function (string $query, string $message): void {
    $client = OAuthClient::factory()->create(['redirect_uris' => [CLAUDE_CALLBACK]]);
    $staff = Staff::query()->create(['email' => 'ana@example.com']);
    $query = str_replace('{client}', $client->client_key, $query);

    $this->get("/mcp/campaigns/oauth/authorize?{$query}")
        ->assertStatus(400)
        ->assertHeaderMissing('Location')
        ->assertSee('This connection can&#039;t continue', false)
        ->assertSee($message, false);

    // Signed in, a document client's redirect is checked against its document.
    $this->actingAs($staff, 'web')->get("/mcp/campaigns/oauth/authorize?{$query}")->assertStatus(400)->assertHeaderMissing('Location');
})->with([
    'an unknown client' => ['response_type=code&client_id=nobodyknowsthisclientidnobodyknowsthiscli&redirect_uri='.urlencode(CLAUDE_CALLBACK), 'This client isn&#039;t registered here.'],
    'a redirect the client didn\'t register' => ['response_type=code&client_id={client}&redirect_uri='.urlencode('https://evil.example.com/callback'), 'The redirect isn&#039;t one this client registered.'],
    'no response_type' => ['client_id={client}&redirect_uri='.urlencode(CLAUDE_CALLBACK), 'must ask for a code'],
    'a token response_type' => ['response_type=token&client_id={client}&redirect_uri='.urlencode(CLAUDE_CALLBACK), 'must ask for a code'],
    'no redirect' => ['response_type=code&client_id={client}', 'must name its client and where to return to'],
    'a repeated parameter' => ['response_type=code&client_id[]={client}&redirect_uri='.urlencode(CLAUDE_CALLBACK), 'client_id isn&#039;t a single value'],
    'a long state' => ['response_type=code&client_id={client}&redirect_uri='.urlencode(CLAUDE_CALLBACK).'&state='.str_repeat('s', AuthorizationRequest::MAX_STATE + 1), 'state is too long'],
    'a state that isn\'t printable ASCII' => ['response_type=code&client_id={client}&redirect_uri='.urlencode(CLAUDE_CALLBACK).'&state=ab%FFcd', 'state may hold only printable ASCII characters'],
]);

it('refuses on a page a redirect the client\'s metadata document doesn\'t list, read once someone with rights signed in', function (): void {
    $url = authorizeUrl(CLAUDE_DOCUMENT, 'https://claude.ai/other', pkce()[1]);

    $this->get($url)->assertRedirect('https://app.example.com/login');
    Http::assertNothingSent();

    $this->actingAs(Staff::query()->create(['email' => 'ana@example.com']), 'web')->get($url)
        ->assertStatus(400)
        ->assertHeaderMissing('Location')
        ->assertSee('The redirect isn&#039;t one the client&#039;s metadata document lists.', false);

    Http::assertSentCount(1);
});

it('shows a person without rights a page saying so, with no approve button and no fetch', function (): void {
    $banned = Staff::query()->create(['email' => 'ben@example.com', 'banned_at' => now()]);
    config()->set('campaigns.name', 'Acme News');

    $this->actingAs($banned, 'web')->get(authorizeUrl(CLAUDE_DOCUMENT, CLAUDE_CALLBACK, pkce()[1]))
        ->assertForbidden()
        ->assertSee('This account can&#039;t use the email campaigns', false)
        ->assertSee('ben@example.com isn&#039;t allowed to use Acme News&#039;s email campaigns.', false)
        ->assertDontSee('name="approval"', false);

    Http::assertNothingSent();
});

it('sends what the client must fix back to its redirect, with the state and the issuer', function (array $overrides, string $error): void {
    $staff = Staff::query()->create(['email' => 'ana@example.com']);

    $response = $this->actingAs($staff, 'web')->get(authorizeUrl(CLAUDE_DOCUMENT, CLAUDE_CALLBACK, pkce()[1], $overrides));

    expect((string) $response->headers->get('Location'))->toStartWith(CLAUDE_CALLBACK.'?')
        ->and(redirectAnswer($response))
        ->toMatchArray(['error' => $error, 'state' => 'state-123', 'iss' => 'https://app.example.com/mcp/campaigns/oauth'])
        ->not->toHaveKey('code');
})->with([
    'no challenge' => [['code_challenge' => ''], 'invalid_request'],
    'a plain challenge' => [['code_challenge_method' => 'plain'], 'invalid_request'],
    'no challenge method' => [['code_challenge_method' => ''], 'invalid_request'],
    'a challenge that isn\'t S256\'s' => [['code_challenge' => str_repeat('a', 128)], 'invalid_request'],
    'another resource' => [['resource' => 'https://other.example.com/mcp/campaigns'], 'invalid_target'],
    'another scope' => [['scope' => 'campaigns openid'], 'invalid_scope'],
]);

it('binds a request with no resource, or R written another way, to R, and grants offline_access when asked', function (array $overrides, string $scope): void {
    $staff = Staff::query()->create(['email' => 'ana@example.com']);
    $answer = approveSignIn($staff, authorizeUrl(CLAUDE_DOCUMENT, CLAUDE_CALLBACK, pkce()[1], $overrides));

    expect($answer)->toHaveKey('code')
        ->and(OAuthCode::query()->sole())
        ->resource->toBe('https://app.example.com/mcp/campaigns')
        ->scope->toBe($scope);
})->with([
    'no resource' => [['resource' => ''], 'campaigns'],
    'R with a slash and the default port' => [['resource' => 'HTTPS://App.Example.com:443/mcp/campaigns/'], 'campaigns'],
    'no scope' => [['scope' => ''], 'campaigns'],
    'offline_access' => [['scope' => 'campaigns offline_access'], 'campaigns offline_access'],
]);

it('sends a denial back as access_denied, and gives no code', function (): void {
    $staff = Staff::query()->create(['email' => 'ana@example.com']);
    $client = OAuthClient::factory()->create(['redirect_uris' => [CLAUDE_CALLBACK.'?from=connector']]);
    $page = $this->actingAs($staff, 'web')->get(authorizeUrl($client->client_key, CLAUDE_CALLBACK.'?from=connector', pkce()[1]))->assertOk();

    $response = decide(consentApproval($page), 'deny');

    expect((string) $response->headers->get('Location'))->toStartWith(CLAUDE_CALLBACK.'?from=connector&')
        ->and(redirectAnswer($response))->toMatchArray(['from' => 'connector', 'error' => 'access_denied', 'state' => 'state-123'])
        ->and(OAuthCode::query()->count())->toBe(0);
});

it('gives a code only once per page, only to the person it was shown to, and only while they still have rights', function (): void {
    // Loaded whole, as a guard loads the person it signs in, since signing
    // out reads the remember token.
    $staff = Staff::query()->create(['email' => 'ana@example.com'])->refresh();
    $other = Staff::query()->create(['email' => 'omar@example.com'])->refresh();
    $url = authorizeUrl(CLAUDE_DOCUMENT, CLAUDE_CALLBACK, pkce()[1]);

    // A used value.
    $nonce = consentApproval($this->actingAs($staff, 'web')->get($url));
    decide($nonce)->assertRedirect();
    decide($nonce)->assertStatus(400)->assertSee('This page has expired');

    // Another person signed in since the page was shown.
    $nonce = consentApproval($this->get($url));
    $this->actingAs($other, 'web');
    decide($nonce)->assertStatus(400)->assertSee('This page has expired');

    // Nobody signed in any more.
    $nonce = consentApproval($this->get($url));
    auth('web')->logout();
    decide($nonce)->assertStatus(400);

    // A value the session never held.
    $this->actingAs($staff, 'web');
    decide('made-up')->assertStatus(400);
    $this->post('/mcp/campaigns/oauth/authorize', ['decision' => 'approve'])->assertStatus(400);

    // Rights taken away while the page was open.
    $nonce = consentApproval($this->get($url));
    Staff::query()->whereKey($staff->id)->update(['banned_at' => now()]);
    $this->actingAs($staff->fresh() ?? $staff, 'web');
    decide($nonce)->assertForbidden()->assertDontSee('code=');

    expect(OAuthCode::query()->count())->toBe(1);
});

it('fits a cookie session, holding only the pages\' one-time values there', function (): void {
    bootSignIn(['session.driver' => 'cookie']);
    resolveHosts(['claude.ai' => '160.79.104.10']);
    Http::fake([CLAUDE_DOCUMENT => Http::response(clientDocument())]);
    $staff = Staff::query()->create(['email' => 'ana@example.com']);
    $url = authorizeUrl(CLAUDE_DOCUMENT, CLAUDE_CALLBACK, pkce()[1], ['state' => str_repeat('s', AuthorizationRequest::MAX_STATE)]);

    // Signed in through the session itself, as a real login leaves it.
    Route::middleware('web')->get('/sign-in-for-test', fn () => auth('web')->login($staff));
    $this->get('/sign-in-for-test')->assertOk();
    app('auth')->forgetGuards();

    foreach (range(1, AuthorizationController::MAX_PENDING) as $ignored) {
        $page = $this->get($url)->assertOk();
        $cookies = $page->headers->getCookies();

        // The cookie driver writes the session under its id's name. Browsers
        // ignore a cookie over 4,096 bytes, name and value.
        expect($cookies)->not->toBeEmpty()
            ->and(collect($cookies)->map(fn (Cookie $cookie): int => strlen($cookie->getName()) + strlen((string) $cookie->getValue()))->max())->toBeLessThan(4096);
    }

    expect(redirectAnswer(decide(consentApproval($page))->assertRedirect()))->toHaveKey('code');
});

it('approves on any of the app\'s servers, which share nothing but the session', function (): void {
    $staff = Staff::query()->create(['email' => 'ana@example.com']);
    $approval = consentApproval($this->actingAs($staff, 'web')->get(authorizeUrl(CLAUDE_DOCUMENT, CLAUDE_CALLBACK, pkce()[1])));

    // Another server: its own cache, the shared session.
    cache()->flush();

    expect(redirectAnswer(decide($approval)->assertRedirect()))->toHaveKey('code');
});

it('takes no approval the session wasn\'t shown, or one altered', function (): void {
    $staff = Staff::query()->create(['email' => 'ana@example.com']);
    $approval = consentApproval($this->actingAs($staff, 'web')->get(authorizeUrl(CLAUDE_DOCUMENT, CLAUDE_CALLBACK, pkce()[1])));

    decide(substr($approval, 0, -4).'AAAA')->assertStatus(400);

    session()->forget(AuthorizationController::PENDING);
    decide($approval)->assertStatus(400)->assertSee('This page has expired');

    expect(OAuthCode::query()->count())->toBe(0);
});

it('takes an approval within half an hour of the page', function (): void {
    $staff = Staff::query()->create(['email' => 'ana@example.com']);
    $url = authorizeUrl(CLAUDE_DOCUMENT, CLAUDE_CALLBACK, pkce()[1]);

    $nonce = consentApproval($this->actingAs($staff, 'web')->get($url));
    $this->travel(AuthorizationController::PENDING_SECONDS + 1)->seconds();

    decide($nonce)->assertStatus(400)->assertSee('This page has expired');
});

it('gives a state of "0" back', function (): void {
    $staff = Staff::query()->create(['email' => 'ana@example.com']);

    expect(approveSignIn($staff, authorizeUrl(CLAUDE_DOCUMENT, CLAUDE_CALLBACK, pkce()[1], ['state' => '0'])))->toMatchArray(['state' => '0']);
});

it('warns when the code goes to the person\'s own machine, whatever else the client may use', function (string $redirect, bool $warned): void {
    $client = OAuthClient::factory()->create(['name' => 'Cursor', 'redirect_uris' => ['https://www.cursor.com/agents/mcp/oauth/callback', 'http://localhost/callback']]);
    $page = $this->actingAs(Staff::query()->create(['email' => 'ana@example.com']), 'web')->get(authorizeUrl($client->client_key, $redirect, pkce()[1]))->assertOk();

    expect(str_contains((string) $page->getContent(), 'runs on your own computer'))->toBe($warned);
})->with([
    'its https redirect' => ['https://www.cursor.com/agents/mcp/oauth/callback', false],
    'its loopback redirect' => ['http://localhost:61000/callback', true],
]);

it('keeps the last few pages a session opened', function (): void {
    $staff = Staff::query()->create(['email' => 'ana@example.com']);
    $url = authorizeUrl(CLAUDE_DOCUMENT, CLAUDE_CALLBACK, pkce()[1]);

    $this->actingAs($staff, 'web');
    $nonces = array_map(fn (): string => consentApproval($this->get($url)), range(1, AuthorizationController::MAX_PENDING + 1));

    decide($nonces[0])->assertStatus(400);
    decide($nonces[1])->assertRedirect();
});

it('refuses an approval without the session\'s CSRF token', function (): void {
    $web = Route::getRoutes()->getByName('campaigns.oauth.decide')?->gatherMiddleware() ?? [];
    $groups = app(Kernel::class)->getMiddlewareGroups()['web'];
    $csrf = array_values(array_filter($groups, fn (string $middleware): bool => preg_match('/Csrf|Forgery/', $middleware) === 1));

    expect($web)->toContain('web')->and($csrf)->toHaveCount(1);

    $this->app->bind($csrf[0], CsrfCheckedEvenInTests::class);
    $staff = Staff::query()->create(['email' => 'ana@example.com']);
    $nonce = consentApproval($this->actingAs($staff, 'web')->get(authorizeUrl(CLAUDE_DOCUMENT, CLAUDE_CALLBACK, pkce()[1])));

    decide($nonce)->assertStatus(419);

    expect(OAuthCode::query()->count())->toBe(0);

    $this->post('/mcp/campaigns/oauth/authorize', ['approval' => $nonce, 'decision' => 'approve', '_token' => session()->token()])->assertRedirect();
});

it('sends the person to the app\'s login on the links\' base, whatever host the request came in on, and ignores prompt', function (): void {
    $challenge = pkce()[1];

    $this->get('http://other.example.org'.authorizeUrl(CLAUDE_DOCUMENT, CLAUDE_CALLBACK, $challenge, ['prompt' => 'none']))
        ->assertRedirect('https://app.example.com/login');

    expect(session('url.intended'))->toBe('https://app.example.com'.authorizeUrl(CLAUDE_DOCUMENT, CLAUDE_CALLBACK, $challenge));
});
