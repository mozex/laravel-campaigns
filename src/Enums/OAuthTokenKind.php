<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Enums;

/**
 * The two tokens a chat app's connection holds: an access token it calls
 * the MCP server with, and a refresh token it trades for the next pair.
 */
enum OAuthTokenKind: string
{
    case Access = 'access';

    case Refresh = 'refresh';
}
