<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Actions;

use Illuminate\Database\Eloquent\Builder;
use Mozex\Campaigns\Models\OAuthClient;
use Mozex\Campaigns\Models\OAuthCode;
use Mozex\Campaigns\Models\OAuthConnection;
use Mozex\Campaigns\Models\OAuthToken;
use Mozex\Campaigns\OAuth\Connections;

/**
 * Clears what the sign-in no longer needs: expired codes and tokens (a
 * consumed refresh token stays until its own expiry, since presenting it
 * again is what ends a stolen connection), connections ended or expired
 * KEEP_DAYS ago, and clients nobody connected within KEEP_DAYS of
 * registering.
 */
class PruneSignInAction
{
    public const KEEP_DAYS = 30;

    /**
     * @return int how many rows were deleted
     */
    public function execute(): int
    {
        $now = now();
        $cutoff = $now->copy()->subDays(static::KEEP_DAYS);

        // A connection expires once its last refresh token does, REFRESH
        // days after it was last refreshed (which counts as a use).
        $expired = $cutoff->copy()->subSeconds(Connections::REFRESH_SECONDS);

        $deleted = OAuthCode::query()->where('expires_at', '<=', $now)->delete();
        $deleted += OAuthToken::query()->where('expires_at', '<=', $now)->delete();

        $deleted += OAuthConnection::query()
            ->where(fn (Builder $query): Builder => $query
                ->where('revoked_at', '<=', $cutoff)
                ->orWhere('last_used_at', '<=', $expired)
                ->orWhere(fn (Builder $query): Builder => $query->whereNull('last_used_at')->where('created_at', '<=', $expired)))
            ->delete();

        return $deleted + OAuthClient::query()
            ->whereNull('first_connected_at')
            ->where('created_at', '<=', $cutoff)
            ->whereDoesntHave('connections')
            ->delete();
    }
}
