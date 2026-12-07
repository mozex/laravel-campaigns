<?php

declare(strict_types=1);

namespace Mozex\Campaigns\OAuth;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Mozex\Campaigns\Enums\OAuthTokenKind;
use Mozex\Campaigns\Models\OAuthClient;
use Mozex\Campaigns\Models\OAuthCode;
use Mozex\Campaigns\Models\OAuthConnection;
use Mozex\Campaigns\Models\OAuthToken;
use Mozex\Campaigns\Support\Token;
use SensitiveParameter;

/**
 * A person's connections to chat apps: the code their approval sends back,
 * the tokens it is traded for, the refreshes, the bearer the campaigns
 * guard reads, and revoking.
 *
 * Every code and token is random, stored only as its SHA-256 hash, the raw
 * value existing only in the answer that carries it. A code lives 5
 * minutes and is used once; an access token an hour (an earlier one stays
 * valid until its own expiry, so calls in flight survive a refresh); a
 * refresh token 30 days, renewed on each use. A refresh rotates: the token
 * presented is consumed, and presenting it again within LEEWAY_SECONDS
 * gives another pair (two sessions of one account sharing their stored
 * credentials refresh at once), after that ends the connection. A code
 * used twice ends the connection it made. A person gone, or no longer
 * allowed, ends theirs at their next request or refresh.
 */
class Connections
{
    /** What an access token starts with, which the campaigns guard reads; Str::random() never writes "_". */
    public const ACCESS_PREFIX = 'campaigns_at_';

    public const REFRESH_PREFIX = 'campaigns_rt_';

    public const CODE_SECONDS = 300;

    public const ACCESS_SECONDS = 3600;

    public const REFRESH_SECONDS = 2592000;

    /** How long after a refresh token is consumed it still gives a pair. */
    public const LEEWAY_SECONDS = 30;

    /** Attempts at a transaction that SQLite or a deadlock turned away. */
    public const ATTEMPTS = 3;

    /** The exchange's refusal for a code past its time, or gone. */
    protected const EXPIRED = -1;

    /**
     * The code a person's approval sends back, bound to the client, the
     * redirect, the challenge, the resource, the scope and the person.
     */
    public function issueCode(OAuthClient $client, Authenticatable $person, AuthorizationRequest $request): string
    {
        $code = Token::generate();

        OAuthCode::query()->create([
            ...People::key($person),
            'code_hash' => Token::hash($code),
            'client_id' => $client->id,
            'redirect_uri' => $request->redirect(),
            'code_challenge' => $request->challenge(),
            'resource' => SignIn::resource(),
            'scope' => (string) $request->scope(),
            'expires_at' => now()->addSeconds(static::CODE_SECONDS),
        ]);

        return $code;
    }

    /**
     * Trades a code for the connection's first pair. Everything the code is
     * bound to is checked before it is used, so a code taken without its
     * verifier can't spend it; a code used before, presented with its
     * verifier, ends the connection its first use made.
     *
     * @return array<string, int|string>
     *
     * @throws OAuthException
     */
    public function exchange(#[SensitiveParameter] string $code, #[SensitiveParameter] string $verifier, string $clientId, ?string $redirect, ?string $resource): array
    {
        if (preg_match('/\A[A-Za-z0-9\-._~]{43,128}\z/', $verifier) !== 1) {
            throw new OAuthException('invalid_request', 'The code_verifier must be 43 to 128 letters, digits and "-._~".');
        }

        if ($resource !== null && ! SignIn::isResource($resource)) {
            throw new OAuthException('invalid_target', 'The resource must be '.SignIn::resource().'.');
        }

        $row = OAuthCode::query()->with('client')->where('code_hash', Token::hash($code))->first();

        if ($row === null || $row->client->clientId() !== $clientId || ! hash_equals($row->code_challenge, static::challenge($verifier))) {
            throw static::invalidGrant('The code isn\'t valid for this client and verifier.');
        }

        if ($redirect !== null && $redirect !== $row->redirect_uri) {
            throw static::invalidGrant('The redirect_uri isn\'t the one the code was sent to.');
        }

        $person = People::find($row->guard, $row->user_type, $row->user_id);

        if ($person === null || People::rights($person) === null) {
            throw static::invalidGrant('The account that approved the code can\'t use the campaigns server.');
        }

        // A locking read in a transaction of its own, so a second use waits
        // for the first and sees the connection it made. An int is a refusal:
        // the connection a used code made (0 for none), or EXPIRED.
        $answer = DB::connection($row->getConnectionName())->transaction(function () use ($row): array|int {
            $code = OAuthCode::query()->whereKey($row->id)->lockForUpdate()->first();

            if ($code === null) {
                return static::EXPIRED;
            }

            if ($code->used_at !== null) {
                return $code->connection_id ?? 0;
            }

            if ($code->expires_at->lte(now())) {
                return static::EXPIRED;
            }

            $connection = OAuthConnection::query()->create([
                'client_id' => $code->client_id,
                'guard' => $code->guard,
                'user_type' => $code->user_type,
                'user_id' => $code->user_id,
                'scope' => $code->scope,
            ]);

            OAuthCode::query()->whereKey($code->id)->whereNull('used_at')->update(['used_at' => now(), 'connection_id' => $connection->id]);
            OAuthClient::query()->whereKey($code->client_id)->whereNull('first_connected_at')->update(['first_connected_at' => now()]);

            return $this->pair($connection);
        }, static::ATTEMPTS);

        if ($answer === static::EXPIRED) {
            throw static::invalidGrant('The code has expired.');
        }

        if (is_int($answer)) {
            $this->revoke($answer);

            throw static::invalidGrant('The code was used already, so the connection it made is ended.');
        }

        return $answer;
    }

    /**
     * Trades a refresh token for the next pair.
     *
     * @return array<string, int|string>
     *
     * @throws OAuthException
     */
    public function refresh(#[SensitiveParameter] string $token, ?string $clientId, ?string $resource, ?string $scope): array
    {
        if ($resource !== null && ! SignIn::isResource($resource)) {
            throw new OAuthException('invalid_target', 'The resource must be '.SignIn::resource().'.');
        }

        $row = str_starts_with($token, static::REFRESH_PREFIX)
            ? OAuthToken::query()->with('connection.client')->where('token_hash', Token::hash($token))->where('kind', OAuthTokenKind::Refresh)->first()
            : null;
        $connection = $row?->connection;

        if ($row === null || $connection === null || $connection->revoked_at !== null || $row->expires_at->lte(now())
            || ($clientId !== null && $clientId !== $connection->client->clientId())) {
            throw static::invalidGrant('The refresh token isn\'t valid.');
        }

        // Every connection holds campaigns, the one scope that grants
        // anything, so any scope the sign-in knows is within it.
        if ($scope !== null && AuthorizationRequest::grantable($scope) === null) {
            throw new OAuthException('invalid_scope', 'The scope may be '.SignIn::SCOPE.' and '.SignIn::OFFLINE_SCOPE.'.');
        }

        $person = People::find($connection->guard, $connection->user_type, $connection->user_id);

        if ($person === null || People::rights($person) === null) {
            $this->revoke($connection->id);

            throw static::invalidGrant('The account behind this connection can\'t use the campaigns server any more.');
        }

        $answer = DB::connection($row->getConnectionName())->transaction(function () use ($row, $connection): ?array {
            $locked = OAuthToken::query()->whereKey($row->id)->lockForUpdate()->first();
            $now = now();

            if ($locked === null) {
                return null;
            }

            if ($locked->consumed_at === null) {
                OAuthToken::query()->whereKey($locked->id)->whereNull('consumed_at')->update(['consumed_at' => $now]);
            } elseif ($locked->consumed_at->lt($now->copy()->subSeconds(static::LEEWAY_SECONDS))) {
                return null;
            }

            return $this->pair($connection);
        }, static::ATTEMPTS);

        if ($answer === null) {
            $this->revoke($connection->id);

            throw static::invalidGrant('The refresh token was used already, so the connection is ended.');
        }

        $this->touch($connection);

        return $answer;
    }

    /**
     * The person an access token signs in, for the campaigns guard: only on
     * the campaigns server's own route, so the token opens nothing else, and
     * only while the sign-in is on, so switching it off ends its tokens.
     */
    public function user(#[SensitiveParameter] string $token, Request $request): ?Authenticatable
    {
        if ($request->route()?->getName() !== 'campaigns.mcp' || ! SignIn::registered()) {
            return null;
        }

        $row = OAuthToken::query()
            ->with('connection')
            ->where('token_hash', Token::hash($token))
            ->where('kind', OAuthTokenKind::Access)
            ->where('expires_at', '>', now())
            ->first();
        $connection = $row?->connection;

        if ($connection === null || $connection->revoked_at !== null) {
            return null;
        }

        $person = People::find($connection->guard, $connection->user_type, $connection->user_id);

        if ($person === null) {
            $this->revoke($connection->id);

            return null;
        }

        $this->touch($connection);

        return $person;
    }

    /**
     * RFC 7009: ends the connection of a token the named client holds.
     * Anything else is left alone, and the endpoint answers 200 either way.
     */
    public function revokeToken(#[SensitiveParameter] string $token, string $clientId): void
    {
        $row = OAuthToken::query()->with('connection.client')->where('token_hash', Token::hash($token))->first();

        if ($row !== null && $row->connection->client->clientId() === $clientId) {
            $this->revoke($row->connection_id);
        }
    }

    /**
     * Ends a connection: its tokens stop working at once. False when it was
     * ended already or doesn't exist.
     */
    public function revoke(int $connection): bool
    {
        return OAuthConnection::query()->whereKey($connection)->whereNull('revoked_at')->update(['revoked_at' => now()]) > 0;
    }

    /**
     * Ends every connection of a person, by their model's class and
     * identifier.
     */
    public function revokeFor(string $type, string $id): int
    {
        return OAuthConnection::query()
            ->where('user_type', $type)
            ->where('user_id', $id)
            ->whereNull('revoked_at')
            ->update(['revoked_at' => now()]);
    }

    /**
     * S256: the challenge a verifier answers.
     */
    public static function challenge(#[SensitiveParameter] string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    /**
     * A new access and refresh token for a connection.
     *
     * @return array<string, int|string>
     */
    protected function pair(OAuthConnection $connection): array
    {
        $access = static::ACCESS_PREFIX.Token::generate();
        $refresh = static::REFRESH_PREFIX.Token::generate();
        $now = now();

        foreach ([[OAuthTokenKind::Access, $access, static::ACCESS_SECONDS], [OAuthTokenKind::Refresh, $refresh, static::REFRESH_SECONDS]] as [$kind, $token, $seconds]) {
            OAuthToken::query()->create([
                'connection_id' => $connection->id,
                'kind' => $kind,
                'token_hash' => Token::hash($token),
                'expires_at' => $now->copy()->addSeconds($seconds),
            ]);
        }

        return [
            'access_token' => $access,
            'token_type' => 'Bearer',
            'expires_in' => static::ACCESS_SECONDS,
            'refresh_token' => $refresh,
            'scope' => $connection->scope,
        ];
    }

    /**
     * Writes the connection's last use when it is older than a minute.
     */
    protected function touch(OAuthConnection $connection): void
    {
        $now = now();

        if ($connection->last_used_at !== null && $connection->last_used_at->gt($now->copy()->subSeconds(60))) {
            return;
        }

        OAuthConnection::query()->whereKey($connection->id)->toBase()->update(['last_used_at' => $now]);
    }

    protected static function invalidGrant(string $description): OAuthException
    {
        return new OAuthException('invalid_grant', $description);
    }
}
