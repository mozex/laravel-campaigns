<?php

declare(strict_types=1);

namespace Mozex\Campaigns\OAuth;

use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Fetching\Fetcher;

/**
 * Client metadata documents: a client id that is an https address names the
 * JSON document describing the client. One is fetched only for a person
 * signed in with rights, never before sign-in and never by the token
 * endpoint, through the package's guarded fetcher (public addresses only,
 * no redirect followed, 16 KB, about 5 seconds), and limited per person,
 * per address and per document. A valid one is kept for its max-age (5
 * minutes to a day; an hour without one); a failure is never kept, so a
 * fixed document works on the next try.
 */
class ClientDocuments
{
    public const MAX_BYTES = 16384;

    public const SECONDS = 5;

    /** A document is tried at most once in this many seconds. */
    public const RETRY_SECONDS = 30;

    /** Fetches a minute for one person, and for one address. */
    public const PER_PERSON = 10;

    public const PER_ADDRESS = 30;

    public const MIN_SECONDS = 300;

    public const MAX_SECONDS = 86400;

    public const DEFAULT_SECONDS = 3600;

    public function __construct(protected Fetcher $fetcher) {}

    /**
     * Whether a client id names a metadata document: an https address on a
     * host name with a path, under the redirect rule's characters, and no
     * query.
     */
    public static function isDocumentUrl(string $clientId): bool
    {
        if (! str_starts_with($clientId, 'https://') || str_contains($clientId, '?') || ! Redirects::allowed($clientId)) {
            return false;
        }

        $path = parse_url($clientId, PHP_URL_PATH);

        return is_string($path) && $path !== '/';
    }

    /**
     * The document's client, kept or fetched for $person (who is signed in)
     * from $address (their request's).
     *
     * @throws OAuthException
     */
    public function read(string $url, string $person, string $address): ClientDocument
    {
        $key = 'campaigns.oauth.document:'.hash('sha256', $url);
        $cached = SignIn::cache()->get($key);

        if (is_array($cached) && ($document = ClientDocument::fromCache($url, $cached)) !== null) {
            return $document;
        }

        $limiter = SignIn::limiter();
        $limits = [
            'campaigns.oauth.document-url:'.hash('sha256', $url) => [1, static::RETRY_SECONDS],
            'campaigns.oauth.document-person:'.hash('sha256', $person) => [static::PER_PERSON, 60],
            'campaigns.oauth.document-address:'.hash('sha256', $address) => [static::PER_ADDRESS, 60],
        ];

        foreach ($limits as $name => [$max]) {
            if ($limiter->tooManyAttempts($name, $max)) {
                throw OAuthException::invalidClient('The client\'s metadata document was tried moments ago; try again in a minute.');
            }
        }

        foreach ($limits as $name => [, $seconds]) {
            $limiter->increment($name, $seconds);
        }

        try {
            $response = $this->fetcher->fetch($url, static::MAX_BYTES, deadline: microtime(true) + static::SECONDS, redirects: false);
        } catch (CampaignsException $exception) {
            throw OAuthException::invalidClient('The client\'s metadata document couldn\'t be read: '.$exception->getMessage());
        }

        if ($response->status !== 200) {
            throw OAuthException::invalidClient("The client's metadata document couldn't be read: it answered {$response->status}.");
        }

        $document = ClientDocument::parse($url, $response->body);

        SignIn::cache()->put($key, $document->toCache(), static::lifetime($response->cacheControl));

        return $document;
    }

    /**
     * How long a document is kept: its max-age, held to 5 minutes to a day,
     * else an hour.
     */
    public static function lifetime(string $cacheControl): int
    {
        if (preg_match('/(?:^|[\s,])max-age\s*=\s*"?(\d{1,10})"?/i', $cacheControl, $match) !== 1) {
            return static::DEFAULT_SECONDS;
        }

        return max(static::MIN_SECONDS, min(static::MAX_SECONDS, (int) $match[1]));
    }
}
