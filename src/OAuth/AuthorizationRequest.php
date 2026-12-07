<?php

declare(strict_types=1);

namespace Mozex\Campaigns\OAuth;

/**
 * A chat app's request to the consent page (RFC 6749 §4.1.1 with PKCE, RFC
 * 7636, and a resource, RFC 8707), read from the query. What can't be
 * trusted until the client is resolved (no client_id or redirect, another
 * response_type, a value that isn't a single string) is refused on the
 * page; the rest (problem()) goes back to the redirect once it is known to
 * be the client's.
 */
class AuthorizationRequest
{
    /** The longest state carried back, far above any client's, and short enough for a cookie session to hold the page's address. */
    public const MAX_STATE = 512;

    /** The parameters read; any other is ignored, prompt among them. */
    public const PARAMETERS = ['response_type', 'client_id', 'redirect_uri', 'state', 'code_challenge', 'code_challenge_method', 'scope', 'resource'];

    /**
     * @param  array<string, string>  $values
     */
    public function __construct(protected array $values) {}

    /**
     * @param  array<array-key, mixed>  $query
     *
     * @throws OAuthException
     */
    public static function fromQuery(array $query): self
    {
        $values = [];

        foreach (static::PARAMETERS as $name) {
            $value = $query[$name] ?? null;

            if ($value !== null && ! is_string($value)) {
                throw new OAuthException('invalid_request', "The sign-in request's {$name} isn't a single value.");
            }

            if ($value !== null && $value !== '') {
                $values[$name] = $value;
            }
        }

        if (($values['response_type'] ?? null) !== 'code') {
            throw new OAuthException('unsupported_response_type', 'The sign-in request must ask for a code (response_type=code).');
        }

        if (! isset($values['client_id'], $values['redirect_uri'])) {
            throw new OAuthException('invalid_request', 'The sign-in request must name its client and where to return to.');
        }

        if (strlen($values['state'] ?? '') > static::MAX_STATE) {
            throw new OAuthException('invalid_request', 'The sign-in request\'s state is too long.');
        }

        // RFC 6749's VSCHAR, so the state goes back as it came.
        if (preg_match('/\A[\x20-\x7E]*\z/', $values['state'] ?? '') !== 1) {
            throw new OAuthException('invalid_request', 'The sign-in request\'s state may hold only printable ASCII characters.');
        }

        return new self($values);
    }

    public function clientId(): string
    {
        return $this->values['client_id'];
    }

    public function redirect(): string
    {
        return $this->values['redirect_uri'];
    }

    public function state(): ?string
    {
        return $this->values['state'] ?? null;
    }

    public function challenge(): string
    {
        return $this->values['code_challenge'] ?? '';
    }

    /**
     * What may go back to the client's redirect as an error, once the
     * redirect is known to be the client's: no S256 challenge
     * (invalid_request), another resource than R (invalid_target), a scope
     * other than campaigns and offline_access (invalid_scope).
     *
     * @return ?array{0: string, 1: string}
     */
    public function problem(): ?array
    {
        if (($this->values['code_challenge_method'] ?? null) !== 'S256' || preg_match('/\A[A-Za-z0-9_-]{43}\z/', $this->challenge()) !== 1) {
            return ['invalid_request', 'An S256 code_challenge (PKCE) is required.'];
        }

        if (isset($this->values['resource']) && ! SignIn::isResource($this->values['resource'])) {
            return ['invalid_target', 'The resource must be '.SignIn::resource().'.'];
        }

        if ($this->scope() === null) {
            return ['invalid_scope', 'The scope may be '.SignIn::SCOPE.' and '.SignIn::OFFLINE_SCOPE.'.'];
        }

        return null;
    }

    /**
     * The scope granted: campaigns, with offline_access when it was asked
     * for (every client gets a refresh token either way); null when the
     * request asks for anything else.
     */
    public function scope(): ?string
    {
        return static::grantable($this->values['scope'] ?? '');
    }

    /**
     * The scope a request's space-separated scopes come to, or null when one
     * of them can't be granted.
     */
    public static function grantable(string $requested): ?string
    {
        $scopes = array_filter(explode(' ', $requested), fn (string $scope): bool => $scope !== '');

        if (array_diff($scopes, [SignIn::SCOPE, SignIn::OFFLINE_SCOPE]) !== []) {
            return null;
        }

        return in_array(SignIn::OFFLINE_SCOPE, $scopes, true) ? SignIn::SCOPE.' '.SignIn::OFFLINE_SCOPE : SignIn::SCOPE;
    }

    /**
     * The consent page's address for this request, on the links' base: where
     * the app's login sends the person back to.
     */
    public function url(): string
    {
        return SignIn::endpoint('authorize').'?'.http_build_query($this->values, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * The client's redirect with the answer and the state and issuer added
     * (RFC 9207), after any query it already has.
     *
     * @param  array<string, string>  $answer
     */
    public function answer(array $answer): string
    {
        // A state of "0" goes back too: array_filter() would drop it.
        $state = $this->state() === null ? [] : ['state' => $this->state()];
        $query = http_build_query([...$answer, ...$state, 'iss' => SignIn::issuer()], '', '&', PHP_QUERY_RFC3986);

        return $this->redirect().(str_contains($this->redirect(), '?') ? '&' : '?').$query;
    }

    /**
     * @return array<string, string>
     */
    public function toArray(): array
    {
        return $this->values;
    }
}
