<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Models;

use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;
use Mozex\Campaigns\Addresses\Address;
use Mozex\Campaigns\Addresses\GmailInboxes;
use Mozex\Campaigns\Addresses\Verdicts;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Database\Factories\SubscriberFactory;
use Mozex\Campaigns\Enums\AddressState;
use Mozex\Campaigns\Enums\AddressValidation;
use Mozex\Campaigns\Enums\BlockReason;
use Mozex\Campaigns\Enums\EngagementTier;
use Mozex\Campaigns\Support\EmailAddress;
use Mozex\Campaigns\Support\Engagement;
use Mozex\Campaigns\Support\Rows;
use Mozex\Campaigns\Support\Stubs;
use Throwable;

/**
 * One email address in the app, optionally linked to the app record it
 * belongs to (usually a user). Opting out is the person's choice and can be
 * undone; a block is a fact about the address.
 *
 * The free-form data the app keeps per subscriber lives in custom_fields, not
 * a column called attributes, which would collide with Eloquent's own
 * $attributes property inside the model.
 *
 * What is known about the address itself is kept apart from the person:
 * its domain and Gmail inbox are written with it, and what the address
 * checks read (address_*) is cleared when it changes, since it was about
 * the old one.
 *
 * @property int $id
 * @property string $email
 * @property ?string $subscribable_type
 * @property int|string|null $subscribable_id
 * @property ?string $name
 * @property ?string $first_name
 * @property ?string $locale
 * @property ?string $timezone
 * @property ?string $country
 * @property ?array<string, mixed> $custom_fields
 * @property ?Carbon $last_opened_at
 * @property ?Carbon $last_clicked_at
 * @property ?Carbon $last_active_at
 * @property ?Carbon $first_mailed_at
 * @property ?Carbon $opted_out_at
 * @property ?Carbon $blocked_at
 * @property ?BlockReason $blocked_reason
 * @property ?int $blocked_batch_id
 * @property int $soft_bounces
 * @property ?Carbon $confirmation_sent_at
 * @property ?string $domain
 * @property ?string $inbox
 * @property ?AddressState $address_state
 * @property ?list<string> $address_reasons
 * @property ?int $address_rules
 * @property ?int $address_checksum
 * @property ?Carbon $proven_at
 * @property ?string $proven_by
 * @property ?Carbon $failed_at
 * @property ?string $failure_status
 * @property ?Carbon $real_person_at
 * @property ?Carbon $address_checked_at
 * @property ?AddressValidation $validation
 * @property ?list<string> $validation_reasons
 * @property ?int $validation_checksum
 * @property ?Carbon $validated_at
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 */
#[UseFactory(SubscriberFactory::class)]
class Subscriber extends Model
{
    /** @use HasFactory<SubscriberFactory> */
    use HasFactory;

    /**
     * What mail and the app showed about the address and the person behind
     * it, as nothing has shown it yet.
     */
    public const UNPROVEN = [
        'proven_at' => null,
        'proven_by' => null,
        'failed_at' => null,
        'failure_status' => null,
        'real_person_at' => null,
    ];

    /**
     * What is known about an address as an address nothing has checked or
     * proven has it: all of it goes when the address changes.
     */
    public const UNCHECKED = [
        'address_state' => null,
        'address_reasons' => null,
        'address_rules' => null,
        'address_checksum' => null,
        'address_checked_at' => null,
        ...self::UNPROVEN,
    ];

    /**
     * What a validation service said of an address, as one nobody was asked
     * about has it. It counts only for the address it was about, so it needs
     * no clearing when that changes.
     */
    public const UNVALIDATED = [
        'validation' => null,
        'validation_reasons' => null,
        'validation_checksum' => null,
        'validated_at' => null,
    ];

    protected $table = 'campaign_subscribers';

    protected $fillable = [
        'email',
        'name',
        'first_name',
        'locale',
        'timezone',
        'country',
        'custom_fields',
        'last_opened_at',
        'last_clicked_at',
        'last_active_at',
        'first_mailed_at',
        'opted_out_at',
        'blocked_at',
        'blocked_reason',
        'soft_bounces',
        'confirmation_sent_at',
    ];

    /**
     * @return array{custom_fields: 'array', last_opened_at: 'datetime', last_clicked_at: 'datetime', last_active_at: 'datetime', first_mailed_at: 'datetime', opted_out_at: 'datetime', blocked_at: 'datetime', blocked_reason: class-string<BlockReason>, blocked_batch_id: 'integer', soft_bounces: 'integer', confirmation_sent_at: 'datetime', address_state: class-string<AddressState>, address_reasons: 'array', address_rules: 'integer', address_checksum: 'integer', address_checked_at: 'datetime', proven_at: 'datetime', failed_at: 'datetime', real_person_at: 'datetime', validation: class-string<AddressValidation>, validation_reasons: 'array', validation_checksum: 'integer', validated_at: 'datetime'}
     */
    protected function casts(): array
    {
        return [
            'custom_fields' => 'array',
            'last_opened_at' => 'datetime',
            'last_clicked_at' => 'datetime',
            'last_active_at' => 'datetime',
            'first_mailed_at' => 'datetime',
            'opted_out_at' => 'datetime',
            'blocked_at' => 'datetime',
            'blocked_reason' => BlockReason::class,
            'blocked_batch_id' => 'integer',
            'soft_bounces' => 'integer',
            'confirmation_sent_at' => 'datetime',
            'address_state' => AddressState::class,
            'address_reasons' => 'array',
            'address_rules' => 'integer',
            'address_checksum' => 'integer',
            'address_checked_at' => 'datetime',
            'proven_at' => 'datetime',
            'failed_at' => 'datetime',
            'real_person_at' => 'datetime',
            'validation' => AddressValidation::class,
            'validation_reasons' => 'array',
            'validation_checksum' => 'integer',
            'validated_at' => 'datetime',
        ];
    }

    /**
     * The subscriber with this address, written in any case and with any
     * surrounding spaces.
     */
    public static function findByEmail(string $email): ?self
    {
        return static::query()->where('email', EmailAddress::clean($email))->first();
    }

    /**
     * The subscriber with this address, made when the address is new, such
     * as a newsletter form's sign-up: the address is cleaned and checked
     * first, and two requests racing get the same row. A row made here is
     * only the address; SubscribeAction puts it on a list.
     *
     * @throws CampaignsException for an address that can't be mailed
     */
    public static function forEmail(string $email): self
    {
        $address = EmailAddress::normalize($email) ?? throw CampaignsException::invalidEmail();

        return Rows::firstOrCreate(static::query(), ['email' => $address]);
    }

    /**
     * The subscriber linked to an app record, if it has one.
     */
    public static function findFor(Model $record): ?self
    {
        return static::query()->whereMorphedTo('subscribable', $record)->first();
    }

    /**
     * Whether the address must keep its row when the person behind it
     * leaves: a block is a fact about the address, and an opt-out keeps a
     * later import from bringing the address back.
     */
    public function isSuppressed(): bool
    {
        return $this->blocked_at !== null || $this->opted_out_at !== null;
    }

    public function tier(): EngagementTier
    {
        return Engagement::tier($this);
    }

    /**
     * Whether the address has stayed silent too long to be mailed, by time
     * or by the emails it ignored (campaigns.engagement.sunset_months and
     * sunset_emails).
     */
    public function isSunset(): bool
    {
        return Engagement::isSunset($this);
    }

    /**
     * Whether a campaign may mail the address at all: not opted out, not
     * blocked, not sunset, not one no mail can reach (while campaigns leave
     * those out), and no other spelling of its Gmail inbox opted out or
     * blocked. Whether a list it is on reaches it is the list
     * subscription's status, and a campaign that reaches two spellings of
     * one inbox mails the first.
     */
    public function isMailable(): bool
    {
        return ! $this->isSuppressed()
            && ! $this->isSunset()
            && ! (Verdicts::leavesOut() && Verdicts::isUndeliverable($this))
            && GmailInboxes::stoppedByAnother([$this]) === [];
    }

    /**
     * The subscribers isMailable() accepts.
     *
     * @param  Builder<self>  $query
     */
    public function scopeMailable(Builder $query): void
    {
        $query->notStopped();

        if (Verdicts::leavesOut()) {
            Verdicts::whereNotUndeliverable($query);
        }

        GmailInboxes::whereNotStopped($query);
    }

    /**
     * The subscribers neither opted out, blocked nor sunset: everyone a
     * campaign could mean to mail, whatever the verdict on their address or
     * another spelling of it. What the address checks count is counted
     * among these.
     *
     * @param  Builder<self>  $query
     */
    public function scopeNotStopped(Builder $query): void
    {
        Engagement::whereSunset($query->whereNull('opted_out_at')->whereNull('blocked_at'), false);
    }

    /**
     * Every address is stored trimmed and lower-cased, whichever code
     * writes it, with its domain and Gmail inbox beside it. A row given
     * another address loses what the checks read in the old one. An app
     * that hasn't run the 1.1 migration has only the address.
     *
     * @return Attribute<string, string>
     */
    protected function email(): Attribute
    {
        return Attribute::set(function (string $value, array $attributes): array {
            $address = Address::parse($value);
            $written = ['email' => $address->email];

            if (! $this->keepsFacts()) {
                return $written;
            }

            $written += ['domain' => $address->storedDomain(), 'inbox' => $address->inbox()];

            return $this->exists && ($attributes['email'] ?? null) !== $address->email
                ? $written + static::UNCHECKED
                : $written;
        });
    }

    /**
     * Whether there is somewhere to write what is known about an address.
     * Any failure to ask is a no: a model is also made where no database is
     * in reach (an app's plain unit test), and where one should be, the
     * save itself says what is wrong with it. The next address check fills
     * in what was left out.
     */
    protected function keepsFacts(): bool
    {
        try {
            return Stubs::ran('1.1', $this->getConnection());
        } catch (Throwable) {
            return false;
        }
    }

    /** @return MorphTo<Model, $this> */
    public function subscribable(): MorphTo
    {
        return $this->morphTo();
    }

    /** @return HasMany<Subscription, $this> */
    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    /** @return BelongsToMany<CampaignList, $this> */
    public function lists(): BelongsToMany
    {
        return $this->belongsToMany(CampaignList::class, 'campaign_list_subscriptions', 'subscriber_id', 'list_id')
            ->withPivot('status', 'basis', 'source')
            ->withTimestamps();
    }

    /** @return HasMany<ConsentRecord, $this> */
    public function consentRecords(): HasMany
    {
        return $this->hasMany(ConsentRecord::class);
    }

    /** @return HasMany<CampaignMessage, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(CampaignMessage::class);
    }
}
