<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Models;

use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Mozex\Campaigns\Addresses\AddressScope;
use Mozex\Campaigns\Audiences\SubscriberFilters;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Database\Factories\BlockBatchFactory;
use Mozex\Campaigns\Enums\BlockBatchStatus;
use Throwable;

/**
 * One block of many people at once by filter (block_by_filter), and its
 * undo. Its job blocks a chunk at a time under this row's lock and stops
 * once undone_at is set, so an undo started while it runs sees every block
 * it made; the undo unblocks only who is still blocked by it.
 *
 * Whom it is about is kept as the lists' ids and a stored audience, a saved
 * audience's filters copied in at the approval, so editing that audience
 * changes nothing here. It never holds an address.
 *
 * @property int $id
 * @property ?string $by
 * @property ?string $undone_by
 * @property array{lists: list<int>, audience: ?array<string, mixed>, saved_filters?: ?array<string, mixed>} $audience
 * @property int $people
 * @property int $max_id
 * @property int $last_id
 * @property int $undo_last_id
 * @property int $blocked
 * @property int $unblocked
 * @property ?Carbon $finished_at
 * @property ?Carbon $undone_at
 * @property ?Carbon $undo_finished_at
 * @property ?string $error
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
#[UseFactory(BlockBatchFactory::class)]
class BlockBatch extends Model
{
    /** @use HasFactory<BlockBatchFactory> */
    use HasFactory;

    /**
     * What an error's message is cut to.
     */
    protected const ERROR_LENGTH = 500;

    protected $table = 'campaign_block_batches';

    protected $fillable = [
        'by',
        'undone_by',
        'audience',
        'people',
        'max_id',
        'last_id',
        'undo_last_id',
        'blocked',
        'unblocked',
        'finished_at',
        'undone_at',
        'undo_finished_at',
        'error',
    ];

    /**
     * @return array{audience: 'array', people: 'integer', max_id: 'integer', last_id: 'integer', undo_last_id: 'integer', blocked: 'integer', unblocked: 'integer', finished_at: 'datetime', undone_at: 'datetime', undo_finished_at: 'datetime'}
     */
    protected function casts(): array
    {
        return [
            'audience' => 'array',
            'people' => 'integer',
            'max_id' => 'integer',
            'last_id' => 'integer',
            'undo_last_id' => 'integer',
            'blocked' => 'integer',
            'unblocked' => 'integer',
            'finished_at' => 'datetime',
            'undone_at' => 'datetime',
            'undo_finished_at' => 'datetime',
        ];
    }

    /**
     * The scope as a batch keeps it: a saved audience's filters copied in,
     * so the batch reads them as they were approved.
     *
     * @return array{lists: list<int>, audience: ?array<string, mixed>, saved_filters: ?array<string, mixed>}
     *
     * @throws CampaignsException for a saved audience that no longer exists
     */
    public static function storedScope(AddressScope $scope): array
    {
        ['lists' => $lists, 'audience' => $audience] = $scope->toArray();
        $saved = null;

        if (isset($audience['saved_audience'])) {
            $saved = SavedAudience::query()->where('key', $audience['saved_audience'])->value('filters')
                ?? throw CampaignsException::invalidAudience('saved_audience', "no saved audience has the key \"{$audience['saved_audience']}\" any more");
            unset($audience['saved_audience']);
        }

        return ['lists' => $lists, 'audience' => $audience ?: null, 'saved_filters' => $saved];
    }

    /**
     * Whether two stored scopes name the same people, compared strictly
     * ("1" and "01" are two custom field values) whatever order the
     * database gave a map's keys in, or an agent gave a filter's values.
     * A named audience's parameters keep their order, which the app's
     * audience may read.
     *
     * @param  array<array-key, mixed>  $one
     * @param  array<array-key, mixed>  $other
     */
    public static function sameScope(array $one, array $other): bool
    {
        return static::canonical($one) === static::canonical($other);
    }

    protected static function canonical(mixed $value, bool $ordered = false): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        foreach ($value as $key => $item) {
            $value[$key] = static::canonical($item, $ordered || $key === 'parameters');
        }

        if (! array_is_list($value)) {
            ksort($value);
        } elseif (! $ordered) {
            // A filter's values, dates and outcomes are sets. Compared as
            // JSON, since "1" and "01" tie when compared as numbers.
            usort($value, fn (mixed $one, mixed $other): int => strcmp((string) json_encode($one), (string) json_encode($other)));
        }

        return $value;
    }

    /**
     * Everyone in a stored scope not blocked yet, up to the highest id
     * given.
     *
     * @param  array{lists: list<int>, audience: ?array<string, mixed>, saved_filters?: ?array<string, mixed>}  $stored
     * @return Builder<Subscriber>
     *
     * @throws CampaignsException for a part of the audience that no longer exists
     */
    public static function unblockedIn(array $stored, int $maxId): Builder
    {
        $query = AddressScope::audience($stored['lists'], $stored['audience'])->query();

        if (! empty($stored['saved_filters'])) {
            SubscriberFilters::fromArray($stored['saved_filters'])->apply($query);
        }

        return $query->whereNull($query->qualifyColumn('blocked_at'))->where($query->qualifyColumn('id'), '<=', $maxId);
    }

    /**
     * Everyone it may still block.
     *
     * @return Builder<Subscriber>
     */
    public function targets(): Builder
    {
        return static::unblockedIn($this->audience, $this->max_id);
    }

    public function status(): BlockBatchStatus
    {
        return match (true) {
            $this->undo_finished_at !== null => BlockBatchStatus::Undone,
            $this->undone_at !== null => $this->error === null ? BlockBatchStatus::Undoing : BlockBatchStatus::Stopped,
            $this->finished_at !== null => BlockBatchStatus::Blocked,
            $this->error !== null => BlockBatchStatus::Stopped,
            default => BlockBatchStatus::Blocking,
        };
    }

    /**
     * Notes why its job stopped. Only the package's own words are kept: any
     * other message may hold an address.
     */
    public function fail(Throwable $exception): void
    {
        static::query()->whereKey($this->id)->update([
            'error' => mb_strimwidth($exception instanceof CampaignsException
                ? $exception->getMessage()
                : 'It stopped with an error ('.class_basename($exception).'), which the app\'s error tracker or log holds.', 0, static::ERROR_LENGTH, '...'),
            'updated_at' => now(),
        ]);
    }
}
