<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Models;

use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Mozex\Campaigns\Database\Factories\OAuthCodeFactory;

/**
 * The one-time code a person's approval sends back to a chat app, stored as
 * its hash and bound to the client, the person, the redirect, the PKCE
 * challenge, the resource and the scope, which the token request must
 * match. connection_id is the connection its use made.
 *
 * @property int $id
 * @property string $code_hash
 * @property int $client_id
 * @property string $guard
 * @property string $user_type
 * @property string $user_id
 * @property string $redirect_uri
 * @property string $code_challenge
 * @property string $resource
 * @property string $scope
 * @property Carbon $expires_at
 * @property ?Carbon $used_at
 * @property ?int $connection_id
 * @property Carbon $created_at
 * @property-read OAuthClient $client
 * @property-read ?OAuthConnection $connection
 */
#[UseFactory(OAuthCodeFactory::class)]
class OAuthCode extends Model
{
    /** @use HasFactory<OAuthCodeFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    protected $table = 'campaign_oauth_codes';

    protected $fillable = [
        'code_hash',
        'client_id',
        'guard',
        'user_type',
        'user_id',
        'redirect_uri',
        'code_challenge',
        'resource',
        'scope',
        'expires_at',
        'used_at',
        'connection_id',
    ];

    protected $hidden = [
        'code_hash',
        'code_challenge',
    ];

    /**
     * @return array{client_id: 'integer', expires_at: 'datetime', used_at: 'datetime', connection_id: 'integer'}
     */
    protected function casts(): array
    {
        return [
            'client_id' => 'integer',
            'expires_at' => 'datetime',
            'used_at' => 'datetime',
            'connection_id' => 'integer',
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
     * @return BelongsTo<OAuthConnection, $this>
     */
    public function connection(): BelongsTo
    {
        return $this->belongsTo(OAuthConnection::class, 'connection_id');
    }
}
