<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Models;

use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Mozex\Campaigns\Actions\CheckAddressesAction;
use Mozex\Campaigns\Addresses\AddressScope;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Database\Factories\AddressRunFactory;
use Mozex\Campaigns\Enums\AddressRunStatus;
use Throwable;

/**
 * One run of the address check that wrote what it found, a run over one
 * subscriber aside: who started it (a person, or the schedule), whom it was
 * about, what it read and whether the resolver could be trusted.
 *
 * One with a requested_at was asked for through the MCP server: its row
 * waits with its scope until the schedule's next look (claim()), since a
 * request can't wait for DNS and the campaigns queue's workers send mail.
 *
 * @property int $id
 * @property bool $by_hand
 * @property value-of<self::SCOPES> $scope
 * @property ?Carbon $requested_at
 * @property ?array{lists: list<int>, audience: ?array<string, mixed>} $audience
 * @property int $addresses
 * @property int $domains
 * @property int $domains_left
 * @property bool $canary_failed
 * @property int $newly_undeliverable
 * @property ?Carbon $started_at
 * @property ?Carbon $finished_at
 * @property ?string $error
 */
#[UseFactory(AddressRunFactory::class)]
class AddressRun extends Model
{
    /** @use HasFactory<AddressRunFactory> */
    use HasFactory;

    /** What scope holds for a run over every subscriber, one list, and people picked any other way. */
    public const EVERYONE = 'everyone';

    public const ONE_LIST = 'list';

    public const AUDIENCE = 'audience';

    public const SCOPES = [self::EVERYONE, self::ONE_LIST, self::AUDIENCE];

    /**
     * How many minutes a request may wait for a scheduler that looks every
     * five before it counts as never taken.
     */
    protected const CLAIMED_WITHIN = 15;

    /**
     * How many minutes past its lookups' own limit a run may take for the
     * rest before it counts as stopped.
     */
    protected const FINISHED_WITHIN = 60;

    /**
     * What an error's message is cut to.
     */
    protected const ERROR_LENGTH = 500;

    public $timestamps = false;

    protected $table = 'campaign_address_runs';

    protected $fillable = [
        'by_hand',
        'scope',
        'requested_at',
        'audience',
        'addresses',
        'domains',
        'domains_left',
        'canary_failed',
        'newly_undeliverable',
        'started_at',
        'finished_at',
        'error',
    ];

    /**
     * @return array{by_hand: 'boolean', requested_at: 'datetime', audience: 'array', addresses: 'integer', domains: 'integer', domains_left: 'integer', canary_failed: 'boolean', newly_undeliverable: 'integer', started_at: 'datetime', finished_at: 'datetime'}
     */
    protected function casts(): array
    {
        return [
            'by_hand' => 'boolean',
            'requested_at' => 'datetime',
            'audience' => 'array',
            'addresses' => 'integer',
            'domains' => 'integer',
            'domains_left' => 'integer',
            'canary_failed' => 'boolean',
            'newly_undeliverable' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /**
     * Whether a person has run the check for everyone once, which the
     * schedule waits for: an impossible address or a reserved domain counts
     * against its people from the first check, so someone reads a dry run's
     * numbers before any check runs by itself. A run over one list showed
     * them that list's only, one whose resolver couldn't be trusted nothing
     * about domains, and one an agent asked for had no dry run that looked
     * a domain up, so none of these counts.
     */
    public static function startedByHand(): bool
    {
        return static::query()
            ->where('by_hand', true)
            ->whereNull('requested_at')
            ->where('scope', static::EVERYONE)
            ->where('canary_failed', false)
            ->whereNotNull('finished_at')
            ->whereNull('error')
            ->exists();
    }

    /**
     * Takes the request that has waited longest, or null when none waits.
     * Two schedulers looking at once take it once.
     */
    public static function claim(): ?self
    {
        $run = static::query()->whereNotNull('requested_at')->whereNull('started_at')->orderBy('id')->first();

        if ($run === null || static::query()->whereKey($run->id)->whereNull('started_at')->update(['started_at' => now()]) !== 1) {
            return null;
        }

        return $run->refresh();
    }

    public function status(): AddressRunStatus
    {
        $past = fn (?Carbon $date, int $minutes): bool => $date !== null && $date->lt(now()->subMinutes($minutes));

        return match (true) {
            $this->error !== null => AddressRunStatus::Failed,
            $this->finished_at !== null => AddressRunStatus::Finished,
            $this->started_at !== null => $past($this->started_at, CheckAddressesAction::minutes() + static::FINISHED_WITHIN) ? AddressRunStatus::Stopped : AddressRunStatus::Running,
            default => $past($this->requested_at, static::CLAIMED_WITHIN) ? AddressRunStatus::Unclaimed : AddressRunStatus::Requested,
        };
    }

    /**
     * Whom a run asked for is about.
     */
    public function about(): AddressScope
    {
        return $this->audience === null ? AddressScope::everyone() : AddressScope::fromArray($this->audience);
    }

    /**
     * Ends a run that can't go on, once. Only the package's own words are kept:
     * any other message may hold an address or a domain.
     */
    public function fail(Throwable $exception): void
    {
        // As the database has it: a last write that failed leaves the date
        // on the model alone.
        if ($this->getRawOriginal('finished_at') !== null) {
            return;
        }

        $this->update([
            'audience' => null,
            'finished_at' => now(),
            'error' => mb_strimwidth($exception instanceof CampaignsException
                ? $exception->getMessage()
                : 'It stopped with an error ('.class_basename($exception).'), which the app\'s error tracker or log holds.', 0, static::ERROR_LENGTH, '...'),
        ]);
    }
}
