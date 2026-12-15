<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Commands;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Mozex\Campaigns\Actions\ForgetSubscriberAction;
use Mozex\Campaigns\Actions\SyncRecordAction;
use Mozex\Campaigns\Campaigns;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Contracts\Lists\KnowsAddressEvidence;
use Mozex\Campaigns\Contracts\Lists\KnowsLastActivity;
use Mozex\Campaigns\Contracts\Lists\KnowsRealPeople;
use Mozex\Campaigns\Contracts\ListSource;
use Mozex\Campaigns\DatabaseFailedException;
use Mozex\Campaigns\Enums\ProofSource;
use Mozex\Campaigns\Enums\SyncChange;
use Mozex\Campaigns\Lists\SyncResult;
use Mozex\Campaigns\Models\KeptConsent;
use Mozex\Campaigns\Models\Subscriber;
use Mozex\Campaigns\Support\DatabaseErrors;
use Mozex\Campaigns\Support\EmailAddress;
use Mozex\Campaigns\Support\MissingRecords;
use Mozex\Campaigns\Support\Stubs;
use PDOException;
use Throwable;

class SyncListCommand extends Command
{
    protected $signature = 'campaigns:sync-list
        {list : The key of the dynamic list, as in campaigns.list_sources}
        {--id= : Sync only the record with this key}
        {--keep-orphans : Forget nobody whose record is gone, so a forced run is safe to schedule}
        {--force : Write the changes; without it nothing is written}';

    protected $description = 'Bring a dynamic list in step with the app records behind it';

    /**
     * Records whose address the app's proof moved, and whose real person it
     * newly showed, in this run.
     */
    protected int $proven = 0;

    protected int $realPeople = 0;

    public function handle(Campaigns $campaigns, SyncRecordAction $sync, ForgetSubscriberAction $forget): int
    {
        $key = (string) $this->argument('list');
        // The command object outlives a run when it is called again in one
        // process (a test, a scheduler running in place).
        $this->proven = $this->realPeople = 0;

        try {
            $source = $campaigns->listSource($key);
            $query = $source->query();
        } catch (CampaignsException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        /** @var ?string $id */
        $id = $this->option('id');

        if ($id !== null) {
            $query->whereKey($id);

            // PostgreSQL refuses a key of the wrong type (abc for an integer
            // key) or out of its range with an error, where the others find
            // nothing. Any other error is the database's, and is thrown.
            try {
                $exists = $query->exists();
            } catch (PDOException $exception) {
                if (! in_array(DatabaseErrors::sqlState($exception), ['22P02', '22003'], true)) {
                    throw $exception;
                }

                $exists = false;
            }

            if (! $exists) {
                $this->error("No record has the key {$id}.");

                return self::FAILURE;
            }
        }

        $dryRun = ! $this->option('force');
        $counts = array_fill_keys(array_column(SyncChange::cases(), 'value'), 0);
        $records = $unchanged = $suppressed = 0;
        $problems = [];

        try {
            $query->chunkById(500, function (Collection $chunk) use ($sync, $campaigns, $source, $key, $dryRun, &$counts, &$records, &$unchanged, &$suppressed, &$problems): void {
                foreach ($chunk as $record) {
                    $result = DatabaseErrors::scrubbed(
                        'record '.Str::limit((string) $record->getKey(), 40).'\'s sync',
                        fn (): SyncResult => $this->syncRecord($sync, $campaigns, $source, $key, $record, $dryRun),
                    );
                    $records++;

                    foreach ($result->changes as $change) {
                        $counts[$change->value]++;
                    }

                    if ($result->problem !== null) {
                        $problems[] = "Record {$record->getKey()}: {$result->problem}";
                    } elseif ($result->changes === []) {
                        $unchanged++;
                    }

                    $suppressed += $result->suppressed ? 1 : 0;
                }
            });
        } catch (CampaignsException $exception) {
            // A refusal is the operator's to read; a database error goes to
            // the error tracker too, since a scheduled run's output is lost.
            if ($exception instanceof DatabaseFailedException) {
                report($exception);
            }

            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        // One record, or a run told to keep orphans, forgets nobody.
        $orphans = $id === null && ! $this->option('keep-orphans');
        $forgotten = $orphans ? DatabaseErrors::scrubbed('forgetting a subscriber', fn (): int => $this->forgetOrphans($query->getModel(), $forget, $dryRun)) : 0;
        $dropped = $orphans ? $this->inTransaction(fn (): int => KeptConsent::forgetOrphans($query->getModel(), $key), $dryRun) : 0;

        if ($dryRun) {
            $this->warn('Dry run: nothing was written. Run it again with --force to make these changes.');
        }

        $this->table(['Records', 'Count'], [
            ['Checked', $records],
            ...array_map(fn (SyncChange $change): array => [$change->label(), $counts[$change->value]], SyncChange::cases()),
            ['Unchanged', $unchanged],
            ['Forgotten: their record is gone', $forgotten],
            ['Kept sign-ups dropped: their record is gone', $dropped],
            ['Not synced (see below)', count($problems)],
            ['Opted out or blocked, so never mailed', $suppressed],
            ['Addresses the app proved', $this->proven],
            ['Shown to be real people', $this->realPeople],
        ]);

        foreach ($problems as $problem) {
            $this->line($problem);
        }

        return self::SUCCESS;
    }

    /**
     * Forgets the subscribers whose record is gone without a model event (a
     * query-builder delete, a database cascade, a mass prune), which the
     * observer never heard of: left alone they would still be mailed. A
     * soft-deleted record counts as gone, as its delete event treats it.
     * The records are looked up on the model's own connection, which may be
     * another database (MissingRecords).
     */
    protected function forgetOrphans(Model $model, ForgetSubscriberAction $forget, bool $dryRun): int
    {
        $unreadable = MissingRecords::unreadable($model);

        if ($unreadable !== null) {
            $this->warn("{$unreadable}, so no subscriber was forgotten.");

            return 0;
        }

        $unsettled = MissingRecords::unsettledSince($model);
        $forgotten = $left = 0;

        Subscriber::query()
            ->where('subscribable_type', $model->getMorphClass())
            ->chunkById(500, function (Collection $subscribers) use ($model, $forget, $dryRun, $unsettled, &$forgotten, &$left): void {
                $gone = MissingRecords::among($model, $subscribers->pluck('subscribable_id')->all());

                foreach ($subscribers->whereInStrict('subscribable_id', $gone) as $orphan) {
                    if ($unsettled !== null && $orphan->updated_at?->greaterThanOrEqualTo($unsettled)) {
                        $left++;

                        continue;
                    }

                    $this->inTransaction(function () use ($forget, $orphan): void {
                        $forget->execute($orphan);
                    }, $dryRun);

                    $forgotten++;
                }
            });

        if ($left > 0) {
            $this->warn("{$left} more changed in the last ".MissingRecords::SETTLE_MINUTES.' minutes, so they were left: their record may still be being made in its own database. Run it again later.');
        }

        return $forgotten;
    }

    /**
     * One record per transaction, so a dry run rolls back what the real run
     * would write and holds its locks only briefly. Its counts match the
     * real run's, except where one record's change would make room for
     * another's, since the first change is rolled back: two records sharing
     * an address both count as new, and a record moving to an address
     * another record is leaving counts as not synced.
     */
    protected function syncRecord(SyncRecordAction $sync, Campaigns $campaigns, ListSource $source, string $key, Model $record, bool $dryRun): SyncResult
    {
        return $this->inTransaction(function () use ($sync, $campaigns, $source, $key, $record): SyncResult {
            $result = $sync->execute($key, $record);

            // When the source knows its people's last activity: here alone,
            // since a model's own saves never carry it.
            if ($source instanceof KnowsLastActivity && ($at = $source->lastActiveAt($record)) !== null) {
                $campaigns->recordActivity($record, $at);
            }

            $this->recordEvidence($source, $record);

            return $result;
        }, $dryRun);
    }

    /**
     * What the app knows about the record's address (KnowsAddressEvidence)
     * and person (KnowsRealPeople), each written only later than what the
     * row holds, and only while the record's subscriber holds the address
     * the source gives now: proof of an address it held before, or of one
     * the list keeps while a change waits, says nothing about this one.
     */
    protected function recordEvidence(ListSource $source, Model $record): void
    {
        $provenAt = $source instanceof KnowsAddressEvidence ? static::moment($source->addressProvenAt($record)) : null;
        $realAt = $source instanceof KnowsRealPeople ? static::moment($source->realPersonAt($record)) : null;

        if (($provenAt === null && $realAt === null) || ! Stubs::ran('1.1')) {
            return;
        }

        $email = EmailAddress::normalize($source->fields($record)['email'] ?? null);

        if ($email === null) {
            return;
        }

        // Read first: almost every record's evidence is already there, and on
        // MySQL an update locks the row before its check, which would wait on
        // a freeze holding it.
        $held = Subscriber::query()->whereMorphedTo('subscribable', $record)->where('email', $email)->toBase()->first(['proven_at', 'real_person_at']);

        if ($held === null) {
            return;
        }

        $later = fn (string $column, CarbonInterface $at): bool => $held->{$column} === null || (string) $held->{$column} < $at->format('Y-m-d H:i:s');

        $row = fn (string $column, CarbonInterface $at): Builder => Subscriber::query()
            ->whereMorphedTo('subscribable', $record)
            ->where('email', $email)
            ->where(fn (Builder $query): Builder => $query->whereNull($column)->orWhere($column, '<', $at));

        if ($provenAt !== null && $later('proven_at', $provenAt) && $row('proven_at', $provenAt)->update(['proven_at' => $provenAt, 'proven_by' => ProofSource::AppRecord->value, 'updated_at' => now()]) > 0) {
            $this->proven++;
        }

        if ($realAt !== null && $later('real_person_at', $realAt) && $row('real_person_at', $realAt)->update(['real_person_at' => $realAt, 'updated_at' => now()]) > 0) {
            $this->realPeople++;
        }
    }

    /**
     * A date a source gave, in the app's timezone as stored timestamps are,
     * never ahead of now and never before stored dates can be.
     */
    protected static function moment(?CarbonInterface $at): ?CarbonInterface
    {
        if ($at === null || $at->lessThan(CarbonImmutable::create(1970, 1, 2, 0, 0, 0, 'UTC'))) {
            return null;
        }

        return $at->greaterThan(now()) ? now() : $at->toImmutable()->setTimezone((string) config('app.timezone'));
    }

    /**
     * Runs one record's change in a transaction of its own, rolled back on a
     * dry run.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $change
     * @return TResult
     */
    protected function inTransaction(Closure $change, bool $dryRun): mixed
    {
        $connection = (new Subscriber)->getConnection();
        $connection->beginTransaction();

        try {
            $result = $change();
        } catch (Throwable $exception) {
            $connection->rollBack();

            throw $exception;
        }

        $dryRun ? $connection->rollBack() : $connection->commit();

        return $result;
    }
}
