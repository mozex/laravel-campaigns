<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Models;

use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Mozex\Campaigns\Database\Factories\OAuthClientFactory;

/**
 * A chat app that signs people in to the MCP server: one registered through
 * dynamic registration (its client_key the id it was given, one row per name
 * and set of redirects), or one known by its client metadata document
 * (client_key the SHA-256 of document_url, its row written when it is first
 * given a code). Every client is public: no secret is ever issued or read.
 *
 * @property int $id
 * @property string $client_key
 * @property ?string $registration_hash
 * @property ?string $name
 * @property list<string> $redirect_uris
 * @property ?string $document_url
 * @property ?Carbon $first_connected_at
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 */
#[UseFactory(OAuthClientFactory::class)]
class OAuthClient extends Model
{
    /** @use HasFactory<OAuthClientFactory> */
    use HasFactory;

    protected $table = 'campaign_oauth_clients';

    protected $fillable = [
        'client_key',
        'registration_hash',
        'name',
        'redirect_uris',
        'document_url',
        'first_connected_at',
    ];

    /**
     * @return array{redirect_uris: 'array', first_connected_at: 'datetime'}
     */
    protected function casts(): array
    {
        return [
            'redirect_uris' => 'array',
            'first_connected_at' => 'datetime',
        ];
    }

    /**
     * The id the client signs in with: its metadata document's address, or
     * the id registration gave it.
     */
    public function clientId(): string
    {
        return $this->document_url ?? $this->client_key;
    }

    /**
     * @return HasMany<OAuthConnection, $this>
     */
    public function connections(): HasMany
    {
        return $this->hasMany(OAuthConnection::class, 'client_id');
    }
}
