<?php

declare(strict_types=1);

namespace Mozex\Campaigns\OAuth;

/**
 * A client known by its metadata document: the document's address, which
 * is its client id, the name it gives and the redirects it lists that pass
 * the rule.
 */
readonly class ClientDocument
{
    /**
     * @param  list<string>  $redirectUris
     */
    public function __construct(
        public string $url,
        public string $name,
        public array $redirectUris,
    ) {}

    /**
     * The document as fetched, checked: a JSON object whose client_id is its
     * own address, that signs in as a public client (none as its method, or
     * among the methods it supports), carries no secret, names itself and
     * lists at least one redirect the rule allows (the rest are dropped).
     *
     * @throws OAuthException
     */
    public static function parse(string $url, string $body): self
    {
        $data = json_decode($body, true, 32);

        if (! is_array($data) || ($data !== [] && array_is_list($data))) {
            throw static::refused('isn\'t a JSON object');
        }

        if (($data['client_id'] ?? null) !== $url) {
            throw static::refused('names a client_id other than its own address');
        }

        if (array_key_exists('client_secret', $data)) {
            throw static::refused('carries a client_secret, which a public client never has');
        }

        $methods = $data['token_endpoint_auth_methods_supported'] ?? [];

        if (($data['token_endpoint_auth_method'] ?? null) !== 'none' && ! (is_array($methods) && in_array('none', $methods, true))) {
            throw static::refused('doesn\'t sign in as a public client (token_endpoint_auth_method none)');
        }

        $name = Clients::name($data['client_name'] ?? null) ?? throw static::refused('has no client_name');
        $redirects = Redirects::kept(is_array($data['redirect_uris'] ?? null) ? $data['redirect_uris'] : []);

        if ($redirects === []) {
            throw static::refused('lists no redirect_uris the sign-in allows: an https address on a host name, or http on localhost or 127.0.0.1');
        }

        return new self($url, $name, $redirects);
    }

    /**
     * @param  array<array-key, mixed>  $cached
     */
    public static function fromCache(string $url, array $cached): ?self
    {
        $name = $cached['name'] ?? null;
        $redirects = $cached['redirect_uris'] ?? null;

        if (! is_string($name) || ! is_array($redirects) || $redirects === []) {
            return null;
        }

        return new self($url, $name, Redirects::kept($redirects));
    }

    /**
     * @return array{name: string, redirect_uris: list<string>}
     */
    public function toCache(): array
    {
        return ['name' => $this->name, 'redirect_uris' => $this->redirectUris];
    }

    protected static function refused(string $reason): OAuthException
    {
        return OAuthException::invalidMetadata("The client's metadata document {$reason}.");
    }
}
