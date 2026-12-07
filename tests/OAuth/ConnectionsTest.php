<?php

declare(strict_types=1);

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Mozex\Campaigns\Actions\PruneSignInAction;
use Mozex\Campaigns\Enums\OAuthTokenKind;
use Mozex\Campaigns\Models\ApiToken;
use Mozex\Campaigns\Models\OAuthClient;
use Mozex\Campaigns\Models\OAuthCode;
use Mozex\Campaigns\Models\OAuthConnection;
use Mozex\Campaigns\Models\OAuthToken;
use Mozex\Campaigns\Tests\Fixtures\OAuth\Reader;
use Mozex\Campaigns\Tests\Fixtures\OAuth\Staff;
use Mozex\Campaigns\Tests\Fixtures\OAuth\StaffByEmail;

const CONNECTION_CALLBACK = 'https://chat.example.com/oauth/callback';

beforeEach(function (): void {
    bootSignIn(['app.debug' => false]);
    Http::preventStrayRequests();

    $this->client = OAuthClient::factory()->create(['name' => 'Claude', 'redirect_uris' => [CONNECTION_CALLBACK]]);
    $this->staff = Staff::query()->create(['email' => 'ana@example.com', 'name' => 'Ana']);
});

describe('the campaigns guard', function (): void {
    it('signs in the person behind an access token, with their own rights, and keeps reading package tokens', function (): void {
        $tokens = connectThroughSignIn($this->staff, $this->client->client_key, CONNECTION_CALLBACK);

        bearerCall($tokens['access_token'])->assertOk()->assertJsonPath('result.isError', false);

        expect(auth()->user()?->is($this->staff))->toBeTrue();

        $token = ApiToken::factory()->create(['token_hash' => hash('sha256', 'package-token')]);
        bearerCall('package-token')->assertOk();

        expect(auth()->user()?->is($token))->toBeTrue();
    });

    it('refuses a refresh token, an expired access token and a revoked connection\'s', function (): void {
        $tokens = connectThroughSignIn($this->staff, $this->client->client_key, CONNECTION_CALLBACK);

        bearerCall($tokens['refresh_token'])->assertUnauthorized();

        $this->travel(3601)->seconds();
        bearerCall($tokens['access_token'])->assertUnauthorized();

        $fresh = tokenRequest(['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token']])->assertOk()->json();
        bearerCall($fresh['access_token'])->assertOk();

        $this->artisan('campaigns:connections', ['action' => 'revoke', 'id' => OAuthConnection::query()->sole()->id])->assertSuccessful();
        bearerCall($fresh['access_token'])->assertUnauthorized();
    });

    it('takes no access token once the sign-in is off', function (): void {
        $tokens = connectThroughSignIn($this->staff, $this->client->client_key, CONNECTION_CALLBACK);
        bearerCall($tokens['access_token'])->assertOk();

        // The routes as an app registers or caches them with the sign-in off.
        $routes = new RouteCollection;

        foreach (app('router')->getRoutes() as $route) {
            if (! str_starts_with((string) $route->getName(), 'campaigns.oauth.')) {
                $routes->add($route);
            }
        }

        app('router')->setRoutes($routes);

        bearerCall($tokens['access_token'])->assertUnauthorized();
    });

    it('opens nothing but the campaigns server', function (): void {
        $tokens = connectThroughSignIn($this->staff, $this->client->client_key, CONNECTION_CALLBACK);
        Route::middleware('auth:campaigns')->get('/api/elsewhere', fn (): string => 'opened');

        app('auth')->forgetGuards();
        $this->getJson('/api/elsewhere', ['Authorization' => "Bearer {$tokens['access_token']}"])->assertUnauthorized();
    });

    it('ends the connection when the person can\'t be found as they were', function (Closure $change): void {
        $tokens = connectThroughSignIn($this->staff, $this->client->client_key, CONNECTION_CALLBACK);

        $change($this->staff);

        bearerCall($tokens['access_token'])->assertUnauthorized();

        expect(OAuthConnection::query()->sole()->revoked_at)->not->toBeNull();
    })->with([
        'deleted without an event' => [fn (Staff $staff) => Staff::query()->whereKey($staff->id)->delete()],
        'the sign-in guard changed' => [fn () => config()->set(['campaigns.oauth.guard' => 'admin', 'auth.guards.admin' => ['driver' => 'session', 'provider' => 'users']])],
        'the guard no longer defined' => [fn () => config()->set('auth.guards.web', null)],
        'the model of another class' => [fn () => config()->set('auth.providers.users.model', Reader::class)],
    ]);

    it('refuses a person whose rights were taken away, without ending the connection', function (): void {
        $tokens = connectThroughSignIn($this->staff, $this->client->client_key, CONNECTION_CALLBACK);
        Staff::query()->whereKey($this->staff->id)->update(['banned_at' => now()]);

        bearerCall($tokens['access_token'])->assertForbidden();

        expect(OAuthConnection::query()->sole()->revoked_at)->toBeNull();
    });

    it('writes a connection\'s last use at most once a minute', function (): void {
        $tokens = connectThroughSignIn($this->staff, $this->client->client_key, CONNECTION_CALLBACK);

        bearerCall($tokens['access_token'])->assertOk();
        $first = OAuthConnection::query()->sole()->last_used_at;

        $this->travel(30)->seconds();
        bearerCall($tokens['access_token'])->assertOk();

        expect(OAuthConnection::query()->sole()->last_used_at?->equalTo($first))->toBeTrue();

        $this->travel(31)->seconds();
        bearerCall($tokens['access_token'])->assertOk();

        expect(OAuthConnection::query()->sole()->last_used_at?->gt($first))->toBeTrue();
    });
});

describe('a person the app deletes', function (): void {
    it('loses every connection', function (): void {
        $tokens = connectThroughSignIn($this->staff, $this->client->client_key, CONNECTION_CALLBACK);
        $other = Staff::query()->create(['email' => 'omar@example.com']);
        $kept = connectThroughSignIn($other, $this->client->client_key, CONNECTION_CALLBACK);

        $this->staff->delete();

        expect(OAuthConnection::query()->where('user_id', (string) $this->staff->id)->sole()->revoked_at)->not->toBeNull()
            ->and(OAuthConnection::query()->where('user_id', (string) $other->id)->sole()->revoked_at)->toBeNull();

        bearerCall($tokens['access_token'])->assertUnauthorized();
        bearerCall($kept['access_token'])->assertOk();
    });

    it('is deleted even when revoking fails, inside the app\'s transaction or not, and the failure is reported', function (string $driver, bool $inTransaction): void {
        useDatabase($driver);
        $staff = Staff::query()->create(['email' => 'ana@example.com']);
        $reported = [];
        app(ExceptionHandler::class)->reportable(function (Throwable $exception) use (&$reported): void {
            $reported[] = $exception;
        });

        Schema::drop('campaign_oauth_tokens');
        Schema::drop('campaign_oauth_codes');
        Schema::drop('campaign_oauth_connections');

        $delete = fn () => $staff->delete();
        $inTransaction ? DB::transaction($delete) : $delete();

        expect(Staff::query()->whereKey($staff->id)->exists())->toBeFalse()
            ->and($reported)->toHaveCount(1);
    })->with('databases')->with(['in a transaction' => true, 'alone' => false]);

    it('loses them by the identifier they signed in with, which may be another column than the key', function (): void {
        bootSignIn(['auth.providers.users.model' => StaffByEmail::class]);
        $client = OAuthClient::factory()->create(['redirect_uris' => [CONNECTION_CALLBACK]]);
        $staff = StaffByEmail::query()->create(['email' => 'ana@example.com']);
        $tokens = connectThroughSignIn($staff, $client->client_key, CONNECTION_CALLBACK);

        expect(OAuthConnection::query()->sole()->user_id)->toBe('ana@example.com');
        bearerCall($tokens['access_token'])->assertOk();

        $staff->delete();

        expect(OAuthConnection::query()->sole()->revoked_at)->not->toBeNull();
    });
});

describe('campaigns:connections', function (): void {
    it('lists the active connections and revokes one by id, or a person\'s all', function (): void {
        connectThroughSignIn($this->staff, $this->client->client_key, CONNECTION_CALLBACK);
        connectThroughSignIn($this->staff, $this->client->client_key, CONNECTION_CALLBACK);
        $other = Staff::query()->create(['email' => 'omar@example.com']);
        connectThroughSignIn($other, $this->client->client_key, CONNECTION_CALLBACK);
        [$first, $second, $third] = OAuthConnection::query()->orderBy('id')->pluck('id')->all();

        $this->artisan('campaigns:connections')
            ->expectsTable(['Id', 'App', 'Person', 'Connected', 'Last used'], OAuthConnection::query()->orderBy('id')->get()->map(fn (OAuthConnection $connection): array => [
                $connection->id, 'Claude', 'Staff '.$connection->user_id, $connection->created_at?->toDateTimeString(), 'never',
            ])->all())
            ->assertSuccessful();

        $this->artisan('campaigns:connections', ['action' => 'revoke', 'id' => $third])->expectsOutput("Revoked the connection {$third}.")->assertSuccessful();
        $this->artisan('campaigns:connections', ['action' => 'revoke', 'id' => $third])->expectsOutput("No connection with the id {$third} is active.")->assertFailed();
        $this->artisan('campaigns:connections', ['action' => 'revoke', '--user' => (string) $this->staff->id])
            ->expectsOutput("Revoked 2 connections of the person with the id {$this->staff->id}.")
            ->assertSuccessful();

        expect(OAuthConnection::query()->whereNull('revoked_at')->count())->toBe(0);

        $this->artisan('campaigns:connections')->expectsOutput('No chat app is connected.')->assertSuccessful();
        $this->artisan('campaigns:connections', ['action' => 'revoke'])->assertFailed();
        $this->artisan('campaigns:connections', ['action' => 'forget'])->expectsOutput('The action is list or revoke.')->assertFailed();

        expect([$first, $second])->each->toBeInt();
    });

    it('lists a connection only while its refresh token lasts', function (): void {
        connectThroughSignIn($this->staff, $this->client->client_key, CONNECTION_CALLBACK);

        $this->travel(29)->days();
        $this->artisan('campaigns:connections')->doesntExpectOutput('No chat app is connected.')->assertSuccessful();

        $this->travel(2)->days();
        $this->artisan('campaigns:connections')->expectsOutput('No chat app is connected.')->assertSuccessful();

        // Nor is it counted or revoked as one.
        $this->artisan('campaigns:connections', ['action' => 'revoke', '--user' => (string) $this->staff->id])
            ->expectsOutput("Revoked 0 connections of the person with the id {$this->staff->id}.")
            ->assertSuccessful();
        $this->artisan('campaigns:connections', ['action' => 'revoke', 'id' => OAuthConnection::query()->sole()->id])->assertFailed();
    });
});

it('prunes what the sign-in no longer needs, and keeps what reuse detection reads', function (string $driver): void {
    useDatabase($driver);
    $now = now()->startOfSecond();
    $this->travelTo($now);

    $client = OAuthClient::factory()->create(['first_connected_at' => $now]);
    $live = OAuthConnection::factory()->for($client, 'client')->create(['last_used_at' => $now->copy()->subDays(59)]);
    $consumed = OAuthToken::factory()->for($live, 'connection')->create(['kind' => OAuthTokenKind::Refresh, 'consumed_at' => $now->copy()->subDay(), 'expires_at' => $now->copy()->addDays(29)]);
    $expiredToken = OAuthToken::factory()->for($live, 'connection')->create(['expires_at' => $now->copy()->subSecond()]);
    $usedCode = OAuthCode::factory()->for($client, 'client')->create(['used_at' => $now->copy()->subMinute(), 'expires_at' => $now->copy()->addMinutes(4)]);
    $expiredCode = OAuthCode::factory()->for($client, 'client')->create(['expires_at' => $now->copy()->subSecond()]);

    $revokedLongAgo = OAuthConnection::factory()->for($client, 'client')->create(['revoked_at' => $now->copy()->subDays(31)]);
    $revokedLately = OAuthConnection::factory()->for($client, 'client')->create(['revoked_at' => $now->copy()->subDays(29)]);
    $unused = OAuthConnection::factory()->for($client, 'client')->create(['last_used_at' => $now->copy()->subDays(61)]);
    $neverUsed = OAuthConnection::factory()->for($client, 'client')->create(['created_at' => $now->copy()->subDays(61)]);

    $abandoned = OAuthClient::factory()->create(['created_at' => $now->copy()->subDays(31)]);
    $recent = OAuthClient::factory()->create(['created_at' => $now->copy()->subDays(29)]);
    $connectedLongAgo = OAuthClient::factory()->create(['created_at' => $now->copy()->subDays(90), 'first_connected_at' => $now->copy()->subDays(89)]);

    expect(app(PruneSignInAction::class)->execute())->toBe(6);

    expect(OAuthToken::query()->pluck('id')->all())->toBe([$consumed->id])
        ->and(OAuthCode::query()->pluck('id')->all())->toBe([$usedCode->id])
        ->and(OAuthConnection::query()->orderBy('id')->pluck('id')->all())->toBe([$live->id, $revokedLately->id])
        ->and(OAuthClient::query()->pluck('id')->all())->toContain($client->id, $recent->id, $connectedLongAgo->id)->not->toContain($abandoned->id);

    expect([$expiredToken, $expiredCode, $revokedLongAgo, $unused, $neverUsed, $abandoned])->each->not->toBeNull();

    $this->artisan('campaigns:prune')->expectsOutputToContain('and 0 old sign-in records.')->assertSuccessful();
})->with('databases');
