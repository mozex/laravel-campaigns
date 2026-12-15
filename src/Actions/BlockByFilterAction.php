<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Actions;

use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Mozex\Campaigns\Addresses\AddressScope;
use Mozex\Campaigns\Addresses\BounceRates;
use Mozex\Campaigns\Addresses\GmailInboxes;
use Mozex\Campaigns\Addresses\Risks;
use Mozex\Campaigns\Audiences\AudienceDefinition;
use Mozex\Campaigns\Audiences\SubscriberFilters;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Enums\AddressVerdict;
use Mozex\Campaigns\Enums\BlockReason;
use Mozex\Campaigns\Jobs\BlockBatchJob;
use Mozex\Campaigns\Models\BlockBatch;
use Mozex\Campaigns\Models\Subscriber;
use Mozex\Campaigns\Support\ConsentContext;
use Mozex\Campaigns\Support\DatabaseErrors;
use Mozex\Campaigns\Support\Stubs;

/**
 * Blocks many people at once by lists, a saved audience or filters, as one
 * batch its undo lifts (UndoBlockBatchAction): people a wrong filter caught
 * get their mail back, while a block made since for another reason stays.
 *
 * The count is approved first, of the people not blocked yet, and the run
 * is refused when it reads another number, as a campaign's start is. The
 * blocks are made on the queue a chunk at a time, by subscriber id, never
 * past the highest id at the approval, under the batch's row lock, so an
 * undo started meanwhile stops it and sees every block it made. People
 * blocked already keep their first reason.
 */
class BlockByFilterAction
{
    /**
     * Subscribers blocked at a time, in one transaction.
     */
    public const CHUNK = 500;

    /**
     * Rows the dry run reads at a time.
     */
    protected const ROW_CHUNK = 5000;

    /**
     * The lock in campaigns.cache_store a run holds while it looks for an
     * open batch of the same people and makes one.
     */
    protected const LOCK = 'campaigns:block-by-filter';

    /**
     * How long the lock holds at most, past a slow count.
     */
    protected const LOCK_SECONDS = 300;

    public function __construct(protected BlockAction $block) {}

    /**
     * What a block of the people would do: how many it blocks, their
     * verdicts, and how many people outside it share a Gmail inbox with
     * someone it blocks, whom it stops too.
     *
     * While a batch of the same people hasn't ended, it counts what that
     * batch has left, which a run carries on with (open_batch).
     *
     * @return array{people: int, by_verdict: array<value-of<AddressVerdict>, int>, shared_inbox: int, open_batch: ?BlockBatch}
     *
     * @throws CampaignsException when it narrows nothing, or a part of it can't be read
     */
    public function preview(AddressScope $scope): array
    {
        $stored = static::usable($scope);
        $risks = new Risks(BounceRates::current());

        // One pass over plain rows, the verdicts worked out as the preview
        // works them out: every pass works the audience's filters out again.
        $tally = function (int $max) use ($stored, $risks): array {
            $verdicts = array_fill_keys(array_column(AddressVerdict::cases(), 'value'), 0);

            BlockBatch::unblockedIn($stored, $max)->toBase()->select(['id', 'email', ...$risks->columns()])->chunkById(static::ROW_CHUNK, function (Collection $rows) use ($risks, &$verdicts): void {
                $risks->load($rows);

                foreach ($rows as $row) {
                    $verdicts[$risks->of($row)->verdict->value]++;
                }
            }, 'id');

            return $verdicts;
        };

        $open = static::openBatch($stored);
        $max = $open->max_id ?? (int) Subscriber::query()->max('id');
        $verdicts = $tally($max);

        // One with nobody left ends at the next run, which starts afresh.
        if ($open !== null && array_sum($verdicts) === 0) {
            $open = null;
            $verdicts = $tally($max = (int) Subscriber::query()->max('id'));
        }

        $people = array_sum($verdicts);
        static::refuseEveryone($people, $max);

        return [
            'people' => $people,
            'by_verdict' => $verdicts,
            'shared_inbox' => $people === 0 ? 0 : static::sharedInbox($stored, $max),
            'open_batch' => $open,
        ];
    }

    /**
     * Starts the batch once the people not blocked yet are the number
     * approved, and queues its job. The same people asked for again while
     * a batch of theirs hasn't ended (its job still waiting, stopped, or
     * lost) queue that batch's job again once the number approved is what
     * it has left, rather than a second batch, whose undo would lift only
     * the half it blocked. One with nobody left is marked ended, and a new
     * batch takes those who joined since.
     *
     * The consent records the job writes carry the context's source and
     * who asked (its meta's "by", kept on the batch) only, since a queued
     * job's payload holds no name; a batch carried on keeps its first
     * asker.
     *
     * @throws CampaignsException when it narrows nothing, names nobody to block, the count differs, or another run is starting
     */
    public function execute(AddressScope $scope, int $approved, ConsentContext $context): BlockBatch
    {
        $stored = static::usable($scope);

        $make = function () use ($stored, $approved, $context): BlockBatch {
            $open = static::openBatch($stored);
            $left = $open === null ? 0 : BlockBatch::unblockedIn($stored, $open->max_id)->count();

            if ($open !== null && $left > 0) {
                if ($left !== $approved) {
                    throw CampaignsException::blockCountChanged($approved, $left);
                }

                $open->update(['error' => null]);

                return $open;
            }

            $open?->update(['finished_at' => now(), 'error' => null]);

            $max = (int) Subscriber::query()->max('id');
            $people = BlockBatch::unblockedIn($stored, $max)->count();

            if ($people === 0) {
                throw CampaignsException::nobodyToBlock();
            }

            static::refuseEveryone($people, $max);

            if ($people !== $approved) {
                throw CampaignsException::blockCountChanged($approved, $people);
            }

            return BlockBatch::query()->create([
                'by' => static::by($context),
                'audience' => $stored,
                'people' => $people,
                'max_id' => $max,
            ]);
        };

        // So two runs asked for at once can't both find no batch.
        $store = Cache::store(config('campaigns.cache_store'))->getStore();
        try {
            $batch = $store instanceof LockProvider ? $store->lock(static::LOCK, static::LOCK_SECONDS)->block(10, $make) : $make();
        } catch (LockTimeoutException) {
            throw CampaignsException::blockStarting();
        }

        BlockBatchJob::dispatch($batch->id, false, $context->source)->afterCommit();

        // As it stands once queued, which a sync queue has already run.
        return $batch->refresh();
    }

    /**
     * Blocks a chunk at a time until everyone is blocked, an undo has
     * started, or the time given (microtime) has passed. Returns whether
     * any is left.
     */
    public function run(BlockBatch $batch, ConsentContext $context, float $until): bool
    {
        do {
            $more = DatabaseErrors::scrubbed('blocking by filter', fn (): bool => DB::connection((new BlockBatch)->getConnectionName())->transaction(function () use ($batch, $context): bool {
                $locked = BlockBatch::query()->lockForUpdate()->find($batch->id);

                if ($locked === null || $locked->undone_at !== null || $locked->finished_at !== null) {
                    return false;
                }

                $ids = $locked->targets()->where('id', '>', $locked->last_id)->orderBy('id')->limit(static::CHUNK)->pluck('id')->map(intval(...))->all();

                if ($ids === []) {
                    $locked->update(['finished_at' => now(), 'error' => null]);

                    return false;
                }

                $blocked = 0;
                $batchContext = $context->withMeta(['batch' => $locked->id]);

                foreach (Subscriber::query()->whereKey($ids)->orderBy('id')->get() as $subscriber) {
                    $blocked += (int) $this->block->execute($subscriber, BlockReason::Bulk, $batchContext, $locked);
                }

                $locked->update(['last_id' => max($ids), 'blocked' => $locked->blocked + $blocked, 'error' => null]);

                return true;
            }));
        } while ($more && microtime(true) < $until);

        return $more;
    }

    /**
     * The scope as the batch keeps it, once it narrows who is blocked: no
     * lists, and no part of an audience that narrows, would be everyone.
     *
     * @return array{lists: list<int>, audience: ?array<string, mixed>, saved_filters: ?array<string, mixed>}
     *
     * @throws CampaignsException
     */
    protected static function usable(AddressScope $scope): array
    {
        if (! Stubs::ran('1.1', (new Subscriber)->getConnection())) {
            throw CampaignsException::blockNeedsMigration();
        }

        $stored = BlockBatch::storedScope($scope);
        $narrows = $stored['lists'] !== []
            || AudienceDefinition::fromStored($stored['audience'])->toArray() !== []
            || SubscriberFilters::fromArray($stored['saved_filters'] ?? [])->toArray() !== [];

        return $narrows ? $stored : throw CampaignsException::blockNarrowsNothing();
    }

    /**
     * The batch of these people that hasn't ended, if any.
     *
     * @param  array{lists: list<int>, audience: ?array<string, mixed>, saved_filters: ?array<string, mixed>}  $stored
     */
    protected static function openBatch(array $stored): ?BlockBatch
    {
        return BlockBatch::query()->whereNull('finished_at')->whereNull('undone_at')->orderBy('id')->get()
            ->first(fn (BlockBatch $batch): bool => BlockBatch::sameScope($batch->audience, $stored));
    }

    /**
     * Refuses a block of everyone not blocked yet, however its filters put
     * it ("blocked": false, every verdict).
     *
     * @throws CampaignsException
     */
    protected static function refuseEveryone(int $people, int $max): void
    {
        if ($people > 0 && $people === Subscriber::query()->whereNull('blocked_at')->where('id', '<=', $max)->count()) {
            throw CampaignsException::blockNarrowsNothing();
        }
    }

    /**
     * People outside the block whom it stops through their Gmail inbox: not
     * opted out or blocked, on an inbox nothing stops yet that someone it
     * blocks reaches. Everyone mailable on those inboxes, less those in the
     * block.
     *
     * @param  array{lists: list<int>, audience: ?array<string, mixed>, saved_filters?: ?array<string, mixed>}  $stored
     */
    protected static function sharedInbox(array $stored, int $max): int
    {
        if (! GmailInboxes::known()) {
            return 0;
        }

        $onThem = static::mailableOnInbox(Subscriber::query())->whereIn('inbox', BlockBatch::unblockedIn($stored, $max)->whereNotNull('inbox')->select('inbox'))->count();

        return max(0, $onThem - static::mailableOnInbox(BlockBatch::unblockedIn($stored, $max))->count());
    }

    /**
     * @param  Builder<Subscriber>  $query
     * @return Builder<Subscriber>
     */
    protected static function mailableOnInbox(Builder $query): Builder
    {
        return GmailInboxes::whereNotStopped($query->whereNotNull('inbox')->whereNull('blocked_at')->whereNull('opted_out_at'));
    }

    /**
     * Who asked, as the consent records name them.
     */
    public static function by(ConsentContext $context): ?string
    {
        $by = $context->meta['by'] ?? null;

        return is_string($by) ? mb_substr($by, 0, 125) : null;
    }
}
