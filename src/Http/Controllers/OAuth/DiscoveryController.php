<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Http\Controllers\OAuth;

use Illuminate\Http\JsonResponse;
use Mozex\Campaigns\OAuth\SignIn;

/**
 * The sign-in's two discovery documents: the protected resource's (RFC
 * 9728), naming R and its one authorization server, and the authorization
 * server's (RFC 8414), which tells a client how to register, sign a person
 * in and trade codes for tokens. Public clients only (no secret), PKCE with
 * S256, metadata documents and dynamic registration both, and RFC 9207's
 * iss on every authorization answer, which ChatGPT's and Codex's stable
 * clients need.
 */
class DiscoveryController
{
    public function resource(): JsonResponse
    {
        return response()->json([
            'resource' => SignIn::resource(),
            'authorization_servers' => [SignIn::issuer()],
            'scopes_supported' => [SignIn::SCOPE],
            'bearer_methods_supported' => ['header'],
        ], options: JSON_UNESCAPED_SLASHES);
    }

    public function server(): JsonResponse
    {
        return response()->json([
            'issuer' => SignIn::issuer(),
            'authorization_endpoint' => SignIn::endpoint('authorize'),
            'token_endpoint' => SignIn::endpoint('token'),
            'registration_endpoint' => SignIn::endpoint('register'),
            'revocation_endpoint' => SignIn::endpoint('revoke'),
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'revocation_endpoint_auth_methods_supported' => ['none'],
            'scopes_supported' => [SignIn::SCOPE, SignIn::OFFLINE_SCOPE],
            'client_id_metadata_document_supported' => true,
            'authorization_response_iss_parameter_supported' => true,
        ], options: JSON_UNESCAPED_SLASHES);
    }
}
