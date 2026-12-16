<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Models;

use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Mozex\Campaigns\Addresses\AddressScope;
use Mozex\Campaigns\Addresses\Verdicts;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Database\Factories\ValidationRunFactory;
use Mozex\Campaigns\Enums\ValidationRunStatus;

/**
 * One approval to ask a paid validation service about people's addresses
 * (validate_addresses): who gave it, for how many at what cost, and how far
 * the schedule got with it (AskValidatorAction). It never asks about more
 * people than were approved, nor about anyone past the highest subscriber
 * id then.
 *
 * Whom it is about is kept as AddressScope::copy() has it, until it ends;
 * it never holds an address. The answers are on the subscribers.
 *
 * @property int $id
 * @property ?string $by
 * @property ?array{lists: list<int>, audience: ?array<string, mixed>, saved_filters?: ?array<string, mixed>} $audience
 * @property int $people
 * @property ?string $cost
 * @property int $max_id
 * @property int $last_id
 * @property int $asked
 * @property int $failures
 * @property ?Carbon $finished_at
 * @property ?Carbon $cancelled_at
 * @property ?string $error
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
#[UseFactory(ValidationRunFactory::class)]
class ValidationRun extends Model
{
    /** @use HasFactory<ValidationRunFactory> */
    use HasFactory;

    /**
     * What an error's message is cut to.
     */
    protected const ERROR_LENGTH = 500;

    protected $table = 'campaign_validation_runs';

    protected $fillable = [
        'by',
        'audience',
        'people',
        'cost',
        'max_id',
        'last_id',
        'asked',
        'failures',
        'finished_at',
        'cancelled_at',
        'error',
    ];

    /**
     * @return array{audience: 'array', people: 'integer', cost: 'decimal:2', max_id: 'integer', last_id: 'integer', asked: 'integer', failures: 'integer', finished_at: 'datetime', cancelled_at: 'datetime'}
     */
    protected function casts(): array
    {
        return [
            'audience' => 'array',
            'people' => 'integer',
            'cost' => 'decimal:2',
            'max_id' => 'integer',
            'last_id' => 'integer',
            'asked' => 'integer',
            'failures' => 'integer',
            'finished_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    /**
     * Those still asking.
     *
     * @param  Builder<self>  $query
     */
    public function scopeOpen(Builder $query): void
    {
        $query->whereNull('finished_at')->whereNull('cancelled_at');
    }

    /**
     * Everyone in a stored scope the service may be asked about: mailable,
     * and only where its answer can move the verdict on their address.
     *
     * @param  array{lists: list<int>, audience: ?array<string, mixed>, saved_filters?: ?array<string, mixed>}  $stored
     * @return Builder<Subscriber>
     *
     * @throws CampaignsException for a part of the audience that no longer exists
     */
    public static function askableIn(array $stored): Builder
    {
        return Verdicts::whereAskable(AddressScope::copied($stored)->mailable());
    }

    /**
     * Ends it, once, whom it was about forgotten with it. Returns whether it
     * hadn't ended.
     */
    public function finish(?string $error = null): bool
    {
        $ended = static::query()->open()->whereKey($this->id)->update([
            'finished_at' => now(),
            'audience' => null,
            'error' => $error === null ? null : mb_strimwidth($error, 0, static::ERROR_LENGTH, '...'),
            'updated_at' => now(),
        ]) === 1;

        $this->refresh();

        return $ended;
    }

    public function status(): ValidationRunStatus
    {
        return match (true) {
            $this->cancelled_at !== null => ValidationRunStatus::Cancelled,
            $this->error !== null => ValidationRunStatus::Stopped,
            $this->finished_at !== null => ValidationRunStatus::Finished,
            default => ValidationRunStatus::Asking,
        };
    }
}
