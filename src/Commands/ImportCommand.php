<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Commands;

use Closure;
use Generator;
use Illuminate\Console\Command;
use Illuminate\Database\DeadlockException;
use Illuminate\Support\Str;
use Mozex\Campaigns\Actions\CreateListAction;
use Mozex\Campaigns\Actions\ImportContactsAction;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\DatabaseFailedException;
use Mozex\Campaigns\Enums\ConsentBasis;
use Mozex\Campaigns\Enums\ImportChange;
use Mozex\Campaigns\Enums\ListKind;
use Mozex\Campaigns\Imports\ContactsCsv;
use Mozex\Campaigns\Imports\ImportResult;
use Mozex\Campaigns\Models\CampaignList;
use Mozex\Campaigns\Support\ConsentContext;
use Mozex\Campaigns\Support\DatabaseErrors;

/**
 * Imports a CSV of contacts kept on the server, for a list larger than an
 * agent's upload holds (ContactsCsv::MAX_ROWS). The file is checked whole
 * first (ContactsCsv::check()), so one that can't be read is refused before
 * anything is written, then read a row at a time through
 * ImportContactsAction, never held in memory, each row its own transaction.
 * An import never speaks for the person: its context is the basis imported,
 * --source and --notice, with no choice of theirs.
 *
 * A dry run, the default, is the real import with each row rolled back.
 * --row runs one row alone, named by its number in the file, as if it were
 * the file's only row. The list is refused where the tools refuse it
 * (unknown, dynamic, archived). --create-list makes the static list --list
 * names when none has that key, through CreateListAction with its defaults
 * (single opt-in, consent as its basis): a forced run once before the rows;
 * a dry run inside each row's transaction, rolled back with the row, so its
 * counts are the forced run's and no lock outlives a row. On MySQL and
 * PostgreSQL each of those rows, and the dry run's first check of the
 * creation, spends a list id, since their sequences don't roll back: a gap
 * in the ids, accepted. A list that exists is imported into as it is, with
 * a line saying so, so the careful order (a dry run, one row, everything)
 * runs on one command line.
 *
 * A database error's message holds the SQL with the row's address, so every
 * one reaching here is rethrown scrubbed (Support\DatabaseErrors), printed
 * and reported; problems name rows, never addresses.
 */
class ImportCommand extends Command
{
    protected $signature = 'campaigns:import
        {file : The CSV of contacts, its first line naming the columns}
        {--list= : The key of the static list the contacts join; without it, only opt-outs, blocks, engagement and proof are recorded}
        {--create-list= : The name to create the list --list names under, when no list has that key}
        {--source=import : A name for this import, kept in each contact\'s consent records}
        {--notice= : The version of the notice the contacts were shown, kept in their consent records}
        {--row= : Import only this row (1 is the first after the header), to try the import on one contact first}
        {--force : Write the changes; without it nothing is written}';

    protected $description = 'Import contacts from a CSV file on the server';

    public function handle(ImportContactsAction $import, CreateListAction $create): int
    {
        $path = (string) $this->argument('file');
        $key = $this->text('list');
        $name = $this->text('create-list');
        $source = $this->text('source');
        $row = $this->text('row');
        $dryRun = ! $this->option('force');

        $refusal = match (true) {
            $source === null => '--source names the import in its consent records, so it can\'t be blank.',
            $row !== null && (! ctype_digit($row) || (int) $row < 1) => '--row takes a row\'s number: 1 is the first row after the header.',
            $name !== null && $key === null => '--create-list names a new list: give its key with --list.',
            ! is_file($path) || ! is_readable($path) => "No file can be read at {$path}.",
            default => null,
        };

        if ($refusal !== null) {
            $this->error($refusal);

            return self::FAILURE;
        }

        $only = $row === null ? null : (int) $row;
        $started = false;

        try {
            $context = new ConsentContext(source: (string) $source, basis: ConsentBasis::Imported, noticeVersion: $this->text('notice'));
            $total = ContactsCsv::check($path);

            if ($only !== null && $only > $total) {
                $this->error("The file has {$total} ".Str::plural('row', $total).", so no row {$only}.");

                return self::FAILURE;
            }

            $list = DatabaseErrors::scrubbed('the import\'s list', fn (): CampaignList|Closure|null => $this->list($create, $key, $name, $dryRun));
            $started = true;

            $result = DatabaseErrors::scrubbed('the import', fn (): ImportResult => $import->execute(
                $this->contacts($path, $only),
                $list,
                $context,
                $dryRun,
                firstRow: $only ?? 1,
            ));
        } catch (CampaignsException|DeadlockException $exception) {
            // A refusal is the operator's to read; a database error goes to
            // the error tracker too.
            if (! $exception instanceof CampaignsException || $exception instanceof DatabaseFailedException) {
                report($exception);
            }

            $this->error($exception->getMessage());

            if ($started && ! $dryRun) {
                $this->warn('The rows imported before it stopped stay imported; running it again picks up the rest.');
            }

            return self::FAILURE;
        }

        if ($dryRun) {
            $this->warn('Dry run: nothing was written. Run it again with --force to make these changes.');
        }

        $this->table(['Rows', 'Count'], [
            ['Read', $result->rows],
            ...array_map(fn (ImportChange $change): array => [$change->label(), $result->count($change)], ImportChange::cases()),
            ['Opted out or blocked, so never mailed', $result->suppressed],
            ['Opt-outs or blocks not recorded (see below)', $result->suppressionsLost],
            ['Problems (see below)', count($result->problems)],
        ]);

        foreach ($result->problems as $problem) {
            $this->line($problem);
        }

        // The action stops at a row the database refused, naming it among
        // the problems; the rows after it were never read. That is a
        // failure even on the file's last row or a --row run, so a script
        // chaining on the exit code never reads it as done.
        if ($result->stoppedAt !== null) {
            $this->error("The import stopped at row {$result->stoppedAt}.".($dryRun || $result->stoppedAt >= $total || $only !== null ? '' : ' The rows before it stay imported; running it again picks up the rest.'));

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * The list the contacts join: one that exists, made now on a forced
     * run, or a closure making it inside each row's transaction on a dry
     * run.
     *
     * @return CampaignList|(Closure(): CampaignList)|null
     *
     * @throws CampaignsException for a list the import can't join, or one it can't make
     */
    protected function list(CreateListAction $create, ?string $key, ?string $name, bool $dryRun): CampaignList|Closure|null
    {
        if ($key === null) {
            $this->warn('No --list: only opt-outs and blocks, and engagement and proof for subscribers that exist, are recorded.');

            return null;
        }

        $list = CampaignList::query()->where('key', $key)->first();

        // A list source's key is a dynamic list, made or not yet.
        if ($list?->kind === ListKind::Dynamic || ($list === null && array_key_exists($key, (array) config('campaigns.list_sources', [])))) {
            throw CampaignsException::dynamicList($key);
        }

        if ($list?->archived_at !== null) {
            throw CampaignsException::listArchived($key);
        }

        if ($list !== null) {
            if ($name !== null) {
                $this->warn("The list \"{$key}\" exists, so the contacts join it as it is: --create-list only makes a list no key names yet.");
            }

            return $list;
        }

        if ($name === null) {
            throw new CampaignsException(CampaignsException::unknownLists([$key])->getMessage().' Give --create-list=<name> to create it as a static list.');
        }

        $make = fn (): CampaignList => $create->execute($key, $name);

        if (! $dryRun) {
            $list = $make();
            $this->info("Created the static list \"{$key}\".");

            return $list;
        }

        // Made once and rolled back first, so a key or name the forced run
        // would refuse is refused here, rather than once for every row.
        $connection = (new CampaignList)->getConnection();
        $connection->beginTransaction();

        try {
            $make();
        } finally {
            $connection->rollBack();
        }

        $this->info("No list has the key \"{$key}\": a forced run creates it, a static list named \"{$name}\", before the rows.");

        return $make;
    }

    /**
     * The file's rows, or the one --row names.
     *
     * @return Generator<int, array<string, mixed>>
     */
    protected function contacts(string $path, ?int $only): Generator
    {
        foreach (ContactsCsv::stream($path) as $number => $contact) {
            if ($only === null || $number === $only) {
                yield $contact;
            }

            if ($number === $only) {
                return;
            }
        }
    }

    /**
     * An option's value, null when it is missing or blank.
     */
    protected function text(string $option): ?string
    {
        $value = $this->option($option);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
