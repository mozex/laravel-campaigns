<?php

declare(strict_types=1);

namespace Mozex\Campaigns\OAuth;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * A refusal the sign-in answers with an OAuth error (RFC 6749 §5.2, RFC
 * 7591 §3.2.2): its code, a description in words, and the status. It is
 * answered, never reported: a client's mistake isn't the app's error, and
 * its text never holds a secret the request carried.
 */
class OAuthException extends RuntimeException
{
    /** Seconds until a refusal for being busy lifts. */
    public ?int $retryAfter = null;

    public function __construct(public readonly string $error, string $description, public readonly int $status = 400)
    {
        parent::__construct($description);
    }

    public static function invalidRedirect(string $description): self
    {
        return new self('invalid_redirect_uri', $description);
    }

    public static function invalidMetadata(string $description): self
    {
        return new self('invalid_client_metadata', $description);
    }

    public static function invalidClient(string $description): self
    {
        return new self('invalid_client', $description, 401);
    }

    public static function busy(string $description, int $retryAfter): self
    {
        $exception = new self('temporarily_unavailable', $description, 429);
        $exception->retryAfter = $retryAfter;

        return $exception;
    }

    /**
     * Answered, never reported (Laravel skips reporting when this returns
     * anything but false).
     */
    public function report(): bool
    {
        return true;
    }

    public function render(): JsonResponse
    {
        $response = response()->json(['error' => $this->error, 'error_description' => $this->getMessage()], $this->status, [
            'Cache-Control' => 'no-store',
        ]);

        if ($this->retryAfter !== null) {
            $response->headers->set('Retry-After', (string) $this->retryAfter);
        }

        return $response;
    }
}
