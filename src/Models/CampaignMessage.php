<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Mozex\Campaigns\Database\Factories\CampaignMessageFactory;
use Mozex\Campaigns\Enums\EngagementTier;
use Mozex\Campaigns\Enums\MessageStatus;

/**
 * One campaign's email to one subscriber. Its uuid travels to the provider
 * with the message, so the provider's events and logs lead back to it.
 *
 * @property int $id
 * @property string $uuid
 * @property int $campaign_id
 * @property ?int $subscriber_id
 * @property ?list<int> $list_ids
 * @property ?string $email
 * @property ?string $locale
 * @property int $position
 * @property MessageStatus $status
 * @property ?string $claim_id
 * @property ?string $token_hash
 * @property ?string $tracking_token_hash
 * @property ?string $driver
 * @property ?bool $opens_tracked
 * @property ?bool $reads_back
 * @property ?string $provider_message_id
 * @property ?Carbon $claimed_at
 * @property ?Carbon $sending_at
 * @property ?Carbon $sent_at
 * @property ?Carbon $delivered_at
 * @property ?Carbon $opened_at
 * @property ?Carbon $clicked_at
 * @property ?Carbon $reading_unknown_at
 * @property ?Carbon $unsubscribed_at
 * @property ?Carbon $complained_at
 * @property ?Carbon $failed_at
 * @property ?string $failure_severity
 * @property ?string $failure_reason
 * @property ?int $failure_code
 * @property ?string $failure_status
 * @property ?bool $failure_no_mail
 * @property ?string $risk_group
 * @property ?int $bounce_risk
 * @property ?EngagementTier $tier
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 */
#[UseFactory(CampaignMessageFactory::class)]
class CampaignMessage extends Model
{
    /** @use HasFactory<CampaignMessageFactory> */
    use HasFactory;

    use HasUuids;

    /**
     * What a message going back to pending clears (its claim, the claim's
     * time, when its job took it, its links' tokens and what the send
     * decided), so the pace counts it as never sent, its next claim starts
     * afresh, and a hit on a pixel of an email that never went out records
     * nothing. The send job and the reconciler both write it.
     */
    public const UNCLAIMED = [
        'claim_id' => null,
        'claimed_at' => null,
        'sending_at' => null,
        'token_hash' => null,
        'tracking_token_hash' => null,
        'opens_tracked' => null,
        'reads_back' => null,
    ];

    protected $table = 'campaign_messages';

    protected $fillable = [
        'campaign_id',
        'subscriber_id',
        'list_ids',
        'email',
        'locale',
        'position',
        'status',
        'claim_id',
        'token_hash',
        'tracking_token_hash',
        'opens_tracked',
        'reads_back',
        'driver',
        'provider_message_id',
        'claimed_at',
        'sending_at',
        'sent_at',
        'delivered_at',
        'opened_at',
        'clicked_at',
        'reading_unknown_at',
        'unsubscribed_at',
        'complained_at',
        'failed_at',
        'failure_severity',
        'failure_reason',
        'failure_code',
        'failure_status',
        'failure_no_mail',
        'risk_group',
        'bounce_risk',
        'tier',
    ];

    protected $hidden = [
        'token_hash',
        'tracking_token_hash',
    ];

    /** @return list<string> */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    /**
     * @return array{list_ids: 'array', position: 'integer', status: class-string<MessageStatus>, opens_tracked: 'boolean', reads_back: 'boolean', claimed_at: 'datetime', sending_at: 'datetime', sent_at: 'datetime', delivered_at: 'datetime', opened_at: 'datetime', clicked_at: 'datetime', reading_unknown_at: 'datetime', unsubscribed_at: 'datetime', complained_at: 'datetime', failed_at: 'datetime', failure_code: 'integer', failure_no_mail: 'boolean', bounce_risk: 'integer', tier: class-string<EngagementTier>}
     */
    protected function casts(): array
    {
        return [
            'list_ids' => 'array',
            'position' => 'integer',
            'status' => MessageStatus::class,
            'opens_tracked' => 'boolean',
            'reads_back' => 'boolean',
            'claimed_at' => 'datetime',
            'sending_at' => 'datetime',
            'sent_at' => 'datetime',
            'delivered_at' => 'datetime',
            'opened_at' => 'datetime',
            'clicked_at' => 'datetime',
            'reading_unknown_at' => 'datetime',
            'unsubscribed_at' => 'datetime',
            'complained_at' => 'datetime',
            'failed_at' => 'datetime',
            'failure_code' => 'integer',
            'failure_no_mail' => 'boolean',
            'bounce_risk' => 'integer',
            'tier' => EngagementTier::class,
        ];
    }

    /**
     * Notes that whether the person read the email can't be told any more,
     * from its first such moment: not a sign of reading, but reason enough
     * not to count it as ignored.
     */
    public function readingUnknown(CarbonInterface $at): void
    {
        if ($this->reading_unknown_at === null) {
            static::query()->whereKey($this->id)->whereNull('reading_unknown_at')->update(['reading_unknown_at' => $at, 'updated_at' => now()]);
        }
    }

    /** @return BelongsTo<Campaign, $this> */
    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class);
    }

    /** @return BelongsTo<Subscriber, $this> */
    public function subscriber(): BelongsTo
    {
        return $this->belongsTo(Subscriber::class);
    }

    /** @return HasMany<ProviderEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(ProviderEvent::class, 'message_id');
    }
}
