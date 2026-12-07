<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Models;

use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Mozex\Campaigns\Database\Factories\OAuthTokenFactory;
use Mozex\Campaigns\Enums\OAuthTokenKind;

/**
 * An access or refresh token of a connection. Only its hash is stored; the
 * token itself exists only in the answer that carried it. A refresh token
 * is consumed when it is traded for the next pair.
 *
 * @property int $id
 * @property int $connection_id
 * @property OAuthTokenKind $kind
 * @property string $token_hash
 * @property Carbon $expires_at
 * @property ?Carbon $consumed_at
 * @property Carbon $created_at
 * @property-read OAuthConnection $connection
 */
#[UseFactory(OAuthTokenFactory::class)]
class OAuthToken extends Model
{
    /** @use HasFactory<OAuthTokenFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    protected $table = 'campaign_oauth_tokens';

    protected $fillable = [
        'connection_id',
        'kind',
        'token_hash',
        'expires_at',
        'consumed_at',
    ];

    protected $hidden = [
        'token_hash',
    ];

    /**
     * @return array{connection_id: 'integer', kind: 'Mozex\Campaigns\Enums\OAuthTokenKind', expires_at: 'datetime', consumed_at: 'datetime'}
     */
    protected function casts(): array
    {
        return [
            'connection_id' => 'integer',
            'kind' => OAuthTokenKind::class,
            'expires_at' => 'datetime',
            'consumed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<OAuthConnection, $this>
     */
    public function connection(): BelongsTo
    {
        return $this->belongsTo(OAuthConnection::class, 'connection_id');
    }
}
