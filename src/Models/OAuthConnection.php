<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Models;

use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Mozex\Campaigns\Database\Factories\OAuthConnectionFactory;

/**
 * A person's approval of a chat app: who signed in (the sign-in guard, the
 * user model's class and its identifier, found again through that guard's
 * provider) and the scope they granted. Revoking it ends every token it
 * holds.
 *
 * @property int $id
 * @property int $client_id
 * @property string $guard
 * @property string $user_type
 * @property string $user_id
 * @property string $scope
 * @property ?Carbon $last_used_at
 * @property ?Carbon $revoked_at
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 * @property-read OAuthClient $client
 */
#[UseFactory(OAuthConnectionFactory::class)]
class OAuthConnection extends Model
{
    /** @use HasFactory<OAuthConnectionFactory> */
    use HasFactory;

    protected $table = 'campaign_oauth_connections';

    protected $fillable = [
        'client_id',
        'guard',
        'user_type',
        'user_id',
        'scope',
        'last_used_at',
        'revoked_at',
    ];

    /**
     * @return array{client_id: 'integer', last_used_at: 'datetime', revoked_at: 'datetime'}
     */
    protected function casts(): array
    {
        return [
            'client_id' => 'integer',
            'last_used_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<OAuthClient, $this>
     */
    public function client(): BelongsTo
    {
        return $this->belongsTo(OAuthClient::class, 'client_id');
    }

    /**
     * @return HasMany<OAuthToken, $this>
     */
    public function tokens(): HasMany
    {
        return $this->hasMany(OAuthToken::class, 'connection_id');
    }
}
