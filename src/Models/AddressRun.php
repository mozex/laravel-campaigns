<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Models;

use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Mozex\Campaigns\Database\Factories\AddressRunFactory;

/**
 * One run of the address check that wrote what it found, a run over one
 * subscriber aside: who started it (a person, or the schedule), whom it was
 * about, what it read and whether the resolver could be trusted.
 *
 * @property int $id
 * @property bool $by_hand
 * @property string $scope
 * @property int $addresses
 * @property int $domains
 * @property int $domains_left
 * @property bool $canary_failed
 * @property Carbon $started_at
 * @property ?Carbon $finished_at
 */
#[UseFactory(AddressRunFactory::class)]
class AddressRun extends Model
{
    /** @use HasFactory<AddressRunFactory> */
    use HasFactory;

    /** What scope holds for a run over every subscriber, and over one list. */
    public const EVERYONE = 'everyone';

    public const ONE_LIST = 'list';

    public $timestamps = false;

    protected $table = 'campaign_address_runs';

    protected $fillable = [
        'by_hand',
        'scope',
        'addresses',
        'domains',
        'domains_left',
        'canary_failed',
        'started_at',
        'finished_at',
    ];

    /**
     * @return array{by_hand: 'boolean', addresses: 'integer', domains: 'integer', domains_left: 'integer', canary_failed: 'boolean', started_at: 'datetime', finished_at: 'datetime'}
     */
    protected function casts(): array
    {
        return [
            'by_hand' => 'boolean',
            'addresses' => 'integer',
            'domains' => 'integer',
            'domains_left' => 'integer',
            'canary_failed' => 'boolean',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /**
     * Whether a person has run the check for everyone once, which the
     * schedule waits for: an impossible address or a reserved domain counts
     * against its people from the first check, so someone reads a dry run's
     * numbers before any check runs by itself. A run over one list showed
     * them that list's only, and one whose resolver couldn't be trusted
     * nothing about domains, so neither counts.
     */
    public static function startedByHand(): bool
    {
        return static::query()
            ->where('by_hand', true)
            ->where('scope', static::EVERYONE)
            ->where('canary_failed', false)
            ->whereNotNull('finished_at')
            ->exists();
    }
}
