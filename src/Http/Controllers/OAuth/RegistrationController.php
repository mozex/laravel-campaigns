<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Http\Controllers\OAuth;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Mozex\Campaigns\OAuth\Clients;
use Mozex\Campaigns\OAuth\OAuthException;
use Mozex\Campaigns\OAuth\SignIn;

/**
 * Dynamic client registration (RFC 7591), which Cursor needs and other
 * clients fall back to. The body is read as JSON as sent, past the app's
 * input middleware.
 */
class RegistrationController
{
    public function __invoke(Request $request, Clients $clients): JsonResponse
    {
        $metadata = json_decode($request->getContent(), true, 32);

        if (! is_array($metadata) || ($metadata !== [] && array_is_list($metadata))) {
            throw OAuthException::invalidMetadata('The registration must be a JSON object.');
        }

        $client = $clients->register($metadata);

        return response()->json(array_filter([
            'client_id' => $client->client_key,
            'client_id_issued_at' => $client->created_at?->getTimestamp(),
            'client_name' => $client->name,
            'redirect_uris' => $client->redirect_uris,
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
            'scope' => SignIn::SCOPE,
        ], fn (mixed $value): bool => $value !== null), 201, options: JSON_UNESCAPED_SLASHES);
    }
}
