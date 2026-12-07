<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Http\Controllers\OAuth;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Mozex\Campaigns\OAuth\Connections;
use Mozex\Campaigns\OAuth\OAuthException;

/**
 * Token revocation (RFC 7009): a chat app ending its own connection when a
 * person disconnects it. It acts only on a token the named client holds,
 * and answers 200 whether or not it found one, so it tells nobody which
 * tokens exist.
 */
class RevocationController
{
    public function __invoke(Request $request, Connections $connections): Response
    {
        TokenController::limit($request);

        $token = TokenController::parameter($request, 'token') ?? throw new OAuthException('invalid_request', 'The token is missing.');
        $client = TokenController::parameter($request, 'client_id');

        if ($client !== null) {
            $connections->revokeToken($token, $client);
        }

        return response('', 200);
    }
}
