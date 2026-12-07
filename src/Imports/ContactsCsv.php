<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Imports;

use Generator;
use LogicException;
use Mozex\Campaigns\Actions\SetCustomFieldsAction;
use Mozex\Campaigns\Audiences\SubscriberFilters;
use Mozex\Campaigns\CampaignsException;
use RuntimeException;
use SplFileObject;
use SplTempFileObject;

/**
 * A CSV of contacts read into rows ImportContactsAction takes: a header
 * naming each column by ImportedContact's fields, a custom field as
 * custom_fields.<name> and a value to keep in the consent records as
 * meta.<name>. Commas, semicolons or tabs separate the values (whichever the
 * header uses most), a value holding one is quoted, and the file is UTF-8,
 * with or without a byte order mark. Blank lines are skipped.
 *
 * A file whose header or shape is wrong is refused whole, naming rows by
 * their number (the first after the header is 1, as the import counts
 * them), never by an address; a row whose values are wrong is the import's
 * problem, reported with the rest.
 *
 * An upload is read whole (read()), up to MAX_ROWS. A file on the server
 * is checked whole first (check()), then read a row at a time (stream()),
 * by the same rules and with no cap, so a list of any size never sits in
 * memory and is refused before its first contact is written.
 */
class ContactsCsv
{
    /**
     * The most contacts one file may hold. A larger list is imported by a
     * command on the server, which reads its source directly.
     */
    public const MAX_ROWS = 2000;

    /**
     * How many problems a refusal names.
     */
    protected const MAX_PROBLEMS = 20;

    protected const CUSTOM_FIELDS = 'custom_fields.';

    protected const META = 'meta.';

    protected const DELIMITER_NAMES = [',' => 'comma', ';' => 'semicolon', "\t" => 'tab'];

    /**
     * @return list<array<string, mixed>>
     *
     * @throws CampaignsException naming what is wrong with the file
     */
    public static function read(string $contents): array
    {
        if (str_starts_with($contents, "\u{FEFF}")) {
            $contents = substr($contents, 3);
        }

        if (! mb_check_encoding($contents, 'UTF-8')) {
            throw static::notUtf8();
        }

        $file = new SplTempFileObject;
        $file->fwrite($contents);
        $file->rewind();

        return static::rows($file, static::delimiter($contents));
    }

    /**
     * Checks a file on the server whole without holding it in memory: its
     * encoding, its header and every row's shape, as read() does, with no
     * cap on its rows. Run before an import writes anything.
     *
     * @return int The rows it holds, blank lines not counted.
     *
     * @throws CampaignsException naming what is wrong with the file
     */
    public static function check(string $path): int
    {
        $file = static::open($path);

        // A line at a time: a line break never falls inside a character, as
        // a fixed-size piece's end can.
        while (! $file->eof()) {
            if (! mb_check_encoding($file->fgets(), 'UTF-8')) {
                throw static::notUtf8();
            }
        }

        [$columns, $delimiter] = static::header($file);
        $rows = $found = 0;
        $problems = [];

        while (($values = static::next($file, $delimiter)) !== null) {
            $rows++;
            $problem = static::extraValues($columns, $values, $delimiter, $rows);

            if ($problem !== null && ++$found <= static::MAX_PROBLEMS) {
                $problems[] = $problem;
            }
        }

        if ($problems !== []) {
            throw CampaignsException::invalidCsv(static::listed($problems, $found));
        }

        return $rows;
    }

    /**
     * A checked file's contacts, a row at a time, each keyed by its number
     * (the first after the header is 1).
     *
     * @return Generator<int, array<string, mixed>>
     *
     * @throws CampaignsException for a header or row check() would refuse, should the file change after it
     */
    public static function stream(string $path): Generator
    {
        $file = static::open($path);
        [$columns, $delimiter] = static::header($file);
        $number = 0;

        while (($values = static::next($file, $delimiter)) !== null) {
            $number++;
            $problem = static::extraValues($columns, $values, $delimiter, $number);

            if ($problem !== null) {
                throw CampaignsException::invalidCsv([$problem]);
            }

            yield $number => static::row($columns, $values);
        }
    }

    /**
     * @throws CampaignsException for a file that can't be opened
     */
    protected static function open(string $path): SplFileObject
    {
        try {
            return new SplFileObject($path, 'rb');
        } catch (RuntimeException|LogicException) {
            throw CampaignsException::invalidCsv(['It can\'t be opened.']);
        }
    }

    /**
     * Reads a file's header, leaving the file at its first row: the
     * separator from the first line that isn't blank (as read() takes it),
     * past a byte order mark, which would otherwise be read as part of the
     * first column's name.
     *
     * @return array{list<array{string, ?string}>, string}
     *
     * @throws CampaignsException for a header that is missing or wrong
     */
    protected static function header(SplFileObject $file): array
    {
        static::start($file);
        $delimiter = ',';

        while (! $file->eof()) {
            $line = strtok($file->fgets(), "\r\n");

            if ($line !== false) {
                $delimiter = static::delimiter($line);

                break;
            }
        }

        static::start($file);
        $header = static::next($file, $delimiter);

        if ($header === null) {
            throw CampaignsException::invalidCsv(['It is empty: the first line names the columns, and every line after it is a contact.']);
        }

        return [static::columns($header), $delimiter];
    }

    /**
     * Moves to the file's start, past a byte order mark.
     */
    protected static function start(SplFileObject $file): void
    {
        $file->fseek(0);
        $file->fseek($file->fread(3) === "\u{FEFF}" ? 3 : 0);
    }

    protected static function notUtf8(): CampaignsException
    {
        return CampaignsException::invalidCsv(['It isn\'t UTF-8 text. Save it as "CSV UTF-8".']);
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected static function rows(SplFileObject $file, string $delimiter): array
    {
        $header = static::next($file, $delimiter);

        if ($header === null) {
            throw CampaignsException::invalidCsv(['It is empty: the first line names the columns, and every line after it is a contact.']);
        }

        $columns = static::columns($header);
        $rows = $problems = [];
        $number = 0;

        while (($values = static::next($file, $delimiter)) !== null) {
            $number++;

            if ($number > static::MAX_ROWS) {
                throw CampaignsException::invalidCsv(['It holds more than '.number_format(static::MAX_ROWS).' contacts. Split it, or import a list this large with a command on the server.']);
            }

            $problem = static::extraValues($columns, $values, $delimiter, $number);

            if ($problem !== null) {
                $problems[] = $problem;

                continue;
            }

            $rows[] = static::row($columns, $values);
        }

        if ($problems !== []) {
            throw CampaignsException::invalidCsv(static::listed($problems));
        }

        return $rows;
    }

    /**
     * What is wrong with a row holding more values than the header has
     * columns, when it does: a value holding the separator, unquoted, which
     * would move every value after it into the wrong column.
     *
     * @param  list<array{string, ?string}>  $columns
     * @param  list<string>  $values
     */
    protected static function extraValues(array $columns, array $values, string $delimiter, int $number): ?string
    {
        $extra = array_slice($values, count($columns));

        return array_filter($extra, fn (string $value): bool => trim($value) !== '') === []
            ? null
            : "Row {$number} has more values than the header has columns. Quote a value that holds a ".static::DELIMITER_NAMES[$delimiter].'.';
    }

    /**
     * Each column's place in a row: a field, or a custom field or meta value
     * by its name.
     *
     * @param  list<string>  $header
     * @return list<array{string, ?string}>
     */
    protected static function columns(array $header): array
    {
        $fields = array_values(array_diff(ImportedContact::FIELDS, ['custom_fields', 'meta']));

        // A file without its header line starts with a contact, whose
        // address must never be quoted back as a column's name.
        if (array_filter($header, fn (string $cell): bool => str_contains($cell, '@')) !== []) {
            throw CampaignsException::invalidCsv(['The first line looks like a contact. It must name the columns: '.implode(', ', $fields).', custom_fields.<name> or meta.<name>.']);
        }

        $columns = $problems = $seen = [];
        $customFields = 0;

        foreach ($header as $place => $cell) {
            $name = trim($cell);
            $lower = strtolower($name);

            [$field, $key] = match (true) {
                in_array($lower, $fields, true) => [$lower, null],
                str_starts_with($lower, static::CUSTOM_FIELDS) => ['custom_fields', substr($name, strlen(static::CUSTOM_FIELDS))],
                str_starts_with($lower, static::META) => ['meta', substr($name, strlen(static::META))],
                default => [null, null],
            };

            if ($field === null) {
                $problems[] = 'Column '.($place + 1).' ("'.mb_strimwidth($name, 0, 40, '...').'") isn\'t a contact field. Use '.implode(', ', $fields).', custom_fields.<name> or meta.<name>.';

                continue;
            }

            if ($key !== null && preg_match(SubscriberFilters::CUSTOM_FIELD_NAME, $key) !== 1) {
                $problems[] = 'Column '.($place + 1).' needs a name after "'.$field.'.": letters, digits and underscores, starting with a letter or an underscore.';

                continue;
            }

            $id = $field.'.'.$key;

            if (isset($seen[$id])) {
                $problems[] = 'Column '.($place + 1).' repeats column '.$seen[$id].'.';

                continue;
            }

            $seen[$id] = $place + 1;
            $columns[] = [$field, $key];
            $customFields += $field === 'custom_fields' ? 1 : 0;
        }

        if ($problems === [] && ! isset($seen['email.'])) {
            $problems[] = 'No column is named email.';
        }

        if ($customFields > SetCustomFieldsAction::MAX_FIELDS) {
            $problems[] = 'It has '.$customFields.' custom field columns; a contact holds at most '.SetCustomFieldsAction::MAX_FIELDS.'.';
        }

        if ($problems !== []) {
            throw CampaignsException::invalidCsv(static::listed($problems));
        }

        return $columns;
    }

    /**
     * @param  list<array{string, ?string}>  $columns
     * @param  list<string>  $values
     * @return array<string, mixed>
     */
    protected static function row(array $columns, array $values): array
    {
        $row = [];

        foreach ($columns as $place => [$field, $key]) {
            $value = $values[$place] ?? '';

            if ($key === null) {
                $row[$field] = $value;
            } elseif (trim($value) !== '') {
                $row[$field][$key] = $value;
            }
        }

        return $row;
    }

    /**
     * The next record's values, skipping blank lines; null at the end.
     *
     * @return ?list<string>
     */
    protected static function next(SplFileObject $file, string $delimiter): ?array
    {
        while (! $file->eof()) {
            $values = $file->fgetcsv($delimiter, '"', '');

            if ($values === false) {
                break;
            }

            if ($values !== [null]) {
                return array_map(fn (?string $value): string => (string) $value, $values);
            }
        }

        return null;
    }

    /**
     * The separator the header line uses most: a comma, a semicolon (what
     * spreadsheets write where a comma is the decimal mark) or a tab.
     */
    protected static function delimiter(string $contents): string
    {
        $header = strtok($contents, "\r\n") ?: '';
        $best = ',';

        foreach ([';', "\t"] as $delimiter) {
            if (substr_count($header, $delimiter) > substr_count($header, $best)) {
                $best = $delimiter;
            }
        }

        return $best;
    }

    /**
     * @param  list<string>  $problems
     * @param  ?int  $total  How many there were, when only the first were kept.
     * @return list<string>
     */
    protected static function listed(array $problems, ?int $total = null): array
    {
        $more = ($total ?? count($problems)) - static::MAX_PROBLEMS;

        return $more > 0
            ? [...array_slice($problems, 0, static::MAX_PROBLEMS), "And {$more} more like these."]
            : $problems;
    }
}
