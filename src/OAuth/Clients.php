<?php

declare(strict_types=1);

namespace Mozex\Campaigns\OAuth;

use Illuminate\Support\Str;
use Mozex\Campaigns\Models\OAuthClient;
use Mozex\Campaigns\Support\Rows;

/**
 * The chat apps that sign people in: registered through dynamic
 * registration (RFC 7591), or known by their client metadata document.
 * Public clients only: no secret is issued or read, a registration asking
 * for a secret method is answered as none.
 */
class Clients
{
    /** The most redirects a registration may list. */
    public const MAX_REDIRECTS = 10;

    /**
     * New registered clients a whole app takes in an hour. Counted across
     * the app, never per address, since cloud clients share theirs; a
     * registration matching a client already there doesn't count.
     */
    public const NEW_PER_HOUR = 100;

    public const NAME_LENGTH = 255;

    /** The length of the id a registered client is given. */
    public const ID_LENGTH = 40;

    public function __construct(protected ClientDocuments $documents) {}

    /**
     * A registration: one client per name and set of redirects, so Claude's
     * registration on every fresh connection keeps one row. Redirects
     * outside the rule are dropped (Cursor also registers a cursor://
     * address) and the rest kept; refused only when none remain.
     *
     * @param  array<array-key, mixed>  $metadata
     *
     * @throws OAuthException
     */
    public function register(array $metadata): OAuthClient
    {
        $uris = $metadata['redirect_uris'] ?? null;

        if (! is_array($uris) || $uris === [] || ! array_is_list($uris)) {
            throw OAuthException::invalidRedirect('redirect_uris must list the addresses a sign-in may return to.');
        }

        if (count($uris) > static::MAX_REDIRECTS) {
            throw OAuthException::invalidRedirect('redirect_uris may list at most '.static::MAX_REDIRECTS.' addresses.');
        }

        $redirects = Redirects::kept($uris);

        if ($redirects === []) {
            throw OAuthException::invalidRedirect('None of redirect_uris is allowed: an https address on a host name, or http on localhost or 127.0.0.1, with no fragment.');
        }

        sort($redirects, SORT_STRING);
        $name = static::name($metadata['client_name'] ?? null);
        $hash = hash('sha256', (string) json_encode([$name, $redirects], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        $existing = OAuthClient::query()->where('registration_hash', $hash)->first();

        if ($existing !== null) {
            return $existing;
        }

        $limiter = SignIn::limiter();

        if ($limiter->tooManyAttempts('campaigns.oauth.new-clients', static::NEW_PER_HOUR)) {
            throw OAuthException::busy('Too many new clients registered this hour; try again later.', $limiter->availableIn('campaigns.oauth.new-clients'));
        }

        $limiter->increment('campaigns.oauth.new-clients', 3600);

        return Rows::firstOrCreate(OAuthClient::query(), ['registration_hash' => $hash], [
            'client_key' => Str::random(static::ID_LENGTH),
            'name' => $name,
            'redirect_uris' => $redirects,
        ]);
    }

    /**
     * What a sign-in can check before the person signs in, with no fetch: a
     * registered client and one of its redirects, or a metadata document's
     * address and a redirect under the rule. The registered client, or null
     * for a document's, whose document is read only once someone with
     * rights has signed in (resolve()).
     *
     * @throws OAuthException
     */
    public function precheck(string $clientId, string $redirect): ?OAuthClient
    {
        if (ClientDocuments::isDocumentUrl($clientId)) {
            if (! Redirects::allowed($redirect)) {
                throw new OAuthException('invalid_request', 'The redirect isn\'t allowed: an https address on a host name, or http on localhost or 127.0.0.1, with no fragment.');
            }

            return null;
        }

        $client = static::registered($clientId) ?? throw OAuthException::invalidClient('This client isn\'t registered here.');

        if (! Redirects::matchesAny($redirect, $client->redirect_uris)) {
            throw new OAuthException('invalid_request', 'The redirect isn\'t one this client registered.');
        }

        return $client;
    }

    /**
     * The client and its redirect, once someone with rights has signed in
     * ($person, from $address): a registered client, or a metadata
     * document's, read now and its redirect matched against it. A document
     * client that has never been given a code comes back unsaved (save()).
     *
     * @throws OAuthException
     */
    public function resolve(string $clientId, string $redirect, string $person, string $address): OAuthClient
    {
        if (! ClientDocuments::isDocumentUrl($clientId)) {
            return $this->precheck($clientId, $redirect) ?? throw OAuthException::invalidClient('This client isn\'t registered here.');
        }

        $document = $this->documents->read($clientId, $person, $address);

        if (! Redirects::matchesAny($redirect, $document->redirectUris)) {
            throw new OAuthException('invalid_request', 'The redirect isn\'t one the client\'s metadata document lists.');
        }

        $client = OAuthClient::query()->where('client_key', hash('sha256', $clientId))->first()
            ?? new OAuthClient(['client_key' => hash('sha256', $clientId), 'document_url' => $clientId]);

        return $client->fill(['name' => $document->name, 'redirect_uris' => $document->redirectUris]);
    }

    /**
     * A resolved client's row: a document client's is written when it is
     * first given a code, and its name and redirects follow its document.
     */
    public function save(OAuthClient $client): OAuthClient
    {
        if (! $client->exists) {
            $client = Rows::firstOrCreate(OAuthClient::query(), ['client_key' => $client->client_key], $client->only(['document_url', 'name', 'redirect_uris']))
                ->fill($client->only(['name', 'redirect_uris']));
        }

        if ($client->isDirty()) {
            $client->save();
        }

        return $client;
    }

    /**
     * A registered client by the id it was given.
     */
    public static function registered(string $clientId): ?OAuthClient
    {
        if (strlen($clientId) !== static::ID_LENGTH || ! ctype_alnum($clientId)) {
            return null;
        }

        return OAuthClient::query()->where('client_key', $clientId)->whereNull('document_url')->first();
    }

    /**
     * A client's name as shown: control and bidirectional characters out,
     * whitespace collapsed, at most NAME_LENGTH characters; null for none.
     */
    public static function name(mixed $value): ?string
    {
        if (! is_string($value) || ! mb_check_encoding($value, 'UTF-8')) {
            return null;
        }

        $value = (string) preg_replace('/[\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $value);
        $value = trim((string) preg_replace('/[\p{Cc}\p{Z}\s]+/u', ' ', $value));

        return $value === '' ? null : mb_substr($value, 0, static::NAME_LENGTH);
    }
}
