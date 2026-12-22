<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Http\Controllers\OAuth;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Mozex\Campaigns\OAuth\Connections;
use Mozex\Campaigns\OAuth\OAuthException;
use Mozex\Campaigns\OAuth\SignIn;

/**
 * The token endpoint (RFC 6749 §3.2): a code traded for the first pair, a
 * refresh token for the next. Public clients only, so any client_secret or
 * client_assertion sent is ignored. Its refusals are RFC 6749 §5.2's.
 *
 * There is no limit on failures per client: a metadata document's client
 * id is shared by everyone who uses that client, so one would let anyone
 * lock them all out. Each address may call it PER_MINUTE times a minute,
 * far above what one app's people need, though cloud clients share their
 * addresses.
 */
class TokenController
{
    public const PER_MINUTE = 300;

    public function __invoke(Request $request, Connections $connections): JsonResponse
    {
        static::limit($request);

        $answer = match (static::parameter($request, 'grant_type')) {
            'authorization_code' => $connections->exchange(
                static::required($request, 'code'),
                static::required($request, 'code_verifier'),
                static::required($request, 'client_id'),
                static::parameter($request, 'redirect_uri'),
                static::parameter($request, 'resource'),
            ),
            'refresh_token' => $connections->refresh(
                static::required($request, 'refresh_token'),
                static::parameter($request, 'client_id'),
                static::parameter($request, 'resource'),
                static::parameter($request, 'scope'),
            ),
            null => throw new OAuthException('invalid_request', 'The grant_type is missing.'),
            default => throw new OAuthException('unsupported_grant_type', 'The grant_type may be authorization_code or refresh_token.'),
        };

        return response()->json($answer, 200, ['Pragma' => 'no-cache'], JSON_UNESCAPED_SLASHES);
    }

    /**
     * Counts a call against its address's limit.
     *
     * @throws OAuthException
     */
    public static function limit(Request $request): void
    {
        $limiter = SignIn::limiter();
        $key = 'campaigns.oauth.token-address:'.hash('sha256', (string) $request->ip());

        if ($limiter->tooManyAttempts($key, static::PER_MINUTE)) {
            throw OAuthException::busy('Too many requests from this address; try again in a minute.', $limiter->availableIn($key));
        }

        $limiter->increment($key, 60);
    }

    /**
     * A parameter from the body (a form, as RFC 6749 says, or JSON), never
     * the query, where a code or token would reach the logs; null when
     * absent or empty.
     *
     * @throws OAuthException
     */
    public static function parameter(Request $request, string $name): ?string
    {
        $value = $request->post($name);

        if ($value !== null && ! is_string($value)) {
            throw new OAuthException('invalid_request', "The {$name} must be a single value.");
        }

        return $value === null || $value === '' ? null : $value;
    }

    /**
     * @throws OAuthException
     */
    protected static function required(Request $request, string $name): string
    {
        return static::parameter($request, $name) ?? throw new OAuthException('invalid_request', "The {$name} is missing.");
    }
}
