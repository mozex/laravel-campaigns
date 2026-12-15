<?php

declare(strict_types=1);

use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;
use Mozex\Campaigns\DatabaseFailedException;
use Mozex\Campaigns\Enums\ConsentBasis;
use Mozex\Campaigns\Enums\ListKind;
use Mozex\Campaigns\Models\CampaignList;
use Mozex\Campaigns\Models\ConsentRecord;
use Mozex\Campaigns\Models\Subscriber;
use Mozex\Campaigns\Models\Subscription;

/**
 * A CSV written where the command reads it, deleted after the test.
 */
function csvOnDisk(string $contents): string
{
    $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'campaigns-import-'.getmypid().'-'.Str::random(16).'.csv';
    file_put_contents($path, $contents);

    return $path;
}

/**
 * @param  array<string, mixed>  $options
 * @return array{int, string}
 */
function importCommand(string $path, array $options = []): array
{
    $status = Artisan::call('campaigns:import', ['file' => $path, ...$options]);

    return [$status, Artisan::output()];
}

/**
 * The output's table rows and problems, the part a dry run and its forced
 * run share.
 *
 * @return list<string>
 */
function importReport(string $output): array
{
    return array_values(array_filter(
        array_map(trim(...), explode("\n", $output)),
        fn (string $line): bool => str_starts_with($line, '|') || str_starts_with($line, 'Row '),
    ));
}

afterEach(function (): void {
    foreach (glob(sys_get_temp_dir().DIRECTORY_SEPARATOR.'campaigns-import-'.getmypid().'-*.csv') ?: [] as $file) {
        unlink($file);
    }
});

it('counts a dry run into a list it would create exactly as the forced run, leaving nothing behind', function (string $driver): void {
    useDatabase($driver);
    Subscriber::factory()->create(['email' => 'bob@example.com', 'name' => null]);
    $path = csvOnDisk("email,name,opted_out,blocked\n"
        ."ann@example.com,Ann,,\n"
        ."Bob@Example.com,Bob,,\n"
        ."carol@example.com,Carol,yes,\n"
        ."not an address,Nobody,,\n"
        ."ann@example.com,Ann again,,\n"
        ."dave@example.com,Dave,,complaint\n");
    $options = ['--list' => 'expo', '--create-list' => 'Expo 2026', '--source' => 'expo-2026', '--notice' => 'v3'];

    [$dryStatus, $dryRun] = importCommand($path, $options);
    $left = [CampaignList::query()->count(), Subscriber::query()->count(), Subscription::query()->count(), ConsentRecord::query()->count()];

    [$forcedStatus, $forced] = importCommand($path, [...$options, '--force' => true]);
    $list = CampaignList::forKey('expo');

    expect([$dryStatus, $forcedStatus])->toBe([0, 0])
        ->and($left)->toBe([0, 1, 0, 0])
        ->and($dryRun)
        ->toContain('Dry run: nothing was written.')
        ->toContain('No list has the key "expo": a forced run creates it, a static list named "Expo 2026", before the rows.')
        ->and($forced)
        ->not->toContain('Dry run')
        ->toContain('Created the static list "expo".')
        ->and(importReport($dryRun))->toBe(importReport($forced))
        ->and($forced)
        ->toMatch('/Read\s*\|\s*6\s/')
        ->toMatch('/New subscribers\s*\|\s*3\s/')
        ->toMatch('/Added to the list\s*\|\s*4\s/')
        ->toMatch('/Opted out\s*\|\s*1\s/')
        ->toMatch('/Blocked\s*\|\s*1\s/')
        ->toMatch('/Problems \(see below\)\s*\|\s*2\s/')
        ->toContain('Row 4: it has no email address that can be mailed.')
        ->toContain('Row 5: the same address as row 1, which counts instead.')
        ->and(str_contains($dryRun.$forced, '@'))->toBeFalse()
        ->and([$list->name, $list->kind, $list->double_opt_in, $list->default_basis])->toBe(['Expo 2026', ListKind::Static, false, ConsentBasis::Consent])
        ->and(Subscription::query()->where('list_id', $list->id)->count())->toBe(4)
        ->and(Subscription::query()->pluck('basis')->unique()->all())->toBe([ConsentBasis::Imported])
        ->and(ConsentRecord::query()->pluck('source')->unique()->all())->toBe(['expo-2026'])
        ->and(ConsentRecord::query()->pluck('notice_version')->unique()->all())->toBe(['v3'])
        ->and(Subscriber::findByEmail('bob@example.com')?->name)->toBe('Bob');
})->with('databases');

it('writes nothing without --force, and imports one row with --row, named by its number in the file', function (): void {
    $list = CampaignList::factory()->create(['key' => 'readers']);
    $path = csvOnDisk("\u{FEFF}email;name\r\nann@example.com;Ann\r\n\r\nnot an address;Nobody\r\ncarol@example.com;\"Carol; Jr\"\r\n");

    [$dryStatus, $dryRun] = importCommand($path, ['--list' => 'readers']);
    $written = Subscriber::query()->count();
    [$badStatus, $bad] = importCommand($path, ['--list' => 'readers', '--row' => '2', '--force' => true]);
    [$oneStatus, $one] = importCommand($path, ['--list' => 'readers', '--row' => '3', '--force' => true]);

    expect([$dryStatus, $badStatus, $oneStatus])->toBe([0, 0, 0])
        ->and($written)->toBe(0)
        ->and($dryRun)
        ->toMatch('/Read\s*\|\s*3\s/')
        ->toMatch('/New subscribers\s*\|\s*2\s/')
        ->toContain('Row 2: it has no email address that can be mailed.')
        ->and($bad)
        ->toMatch('/Read\s*\|\s*1\s/')
        ->toContain('Row 2: it has no email address that can be mailed.')
        ->not->toContain('Row 1')
        ->and($one)
        ->toMatch('/Read\s*\|\s*1\s/')
        ->toMatch('/Added to the list\s*\|\s*1\s/')
        ->and(Subscriber::query()->pluck('name', 'email')->all())->toBe(['carol@example.com' => 'Carol; Jr'])
        ->and(Subscription::query()->sole()->list_id)->toBe($list->id);
});

it('proves the addresses that exist by a file of opens and clicks with no list, a dry run, one row, then the rest', function (): void {
    $this->freezeSecond();
    Subscriber::factory()->create(['email' => 'ann@example.com']);
    Subscriber::factory()->create(['email' => 'bob@example.com']);
    $opened = now()->subMonths(3)->toIso8601String();
    $clicked = now()->subMonth()->toIso8601String();
    $path = csvOnDisk("email,last_opened_at,last_clicked_at\n"
        ."ann@example.com,{$opened},\n"
        ."bob@example.com,{$opened},{$clicked}\n"
        ."carol@example.com,{$opened},\n");
    $proof = fn (): array => Subscriber::query()->orderBy('email')->get()->map(fn (Subscriber $subscriber): array => [$subscriber->email, $subscriber->proven_at?->toIso8601String(), $subscriber->proven_by])->all();

    [$dryStatus, $dryRun] = importCommand($path);
    $afterDry = $proof();
    [$oneStatus, $one] = importCommand($path, ['--row' => '1', '--force' => true]);
    $afterOne = $proof();
    [$forcedStatus, $forced] = importCommand($path, ['--force' => true]);

    expect([$dryStatus, $oneStatus, $forcedStatus])->toBe([0, 0, 0])
        ->and($dryRun)
        ->toContain('No --list')
        ->toMatch('/Details, engagement or proof updated\s*\|\s*2\s/')
        ->toMatch('/Not found, and no list to add it to\s*\|\s*1\s/')
        ->and($afterDry)->toBe([['ann@example.com', null, null], ['bob@example.com', null, null]])
        ->and($one)->toMatch('/Details, engagement or proof updated\s*\|\s*1\s/')
        ->and($afterOne)->toBe([['ann@example.com', $opened, 'import_engaged'], ['bob@example.com', null, null]])
        // Ann's row only repeats what she has, so it changes nothing.
        ->and($forced)->toMatch('/Details, engagement or proof updated\s*\|\s*1\s/')
        ->and($proof())->toBe([['ann@example.com', $opened, 'import_engaged'], ['bob@example.com', $clicked, 'import_engaged']])
        ->and(Subscriber::findByEmail('carol@example.com'))->toBeNull();
});

it('refuses options it can\'t use, and a row the file doesn\'t have, before reading a contact', function (array $options, string $refusal): void {
    CampaignList::factory()->create(['key' => 'readers']);
    $path = csvOnDisk("email\nann@example.com\n");

    [$status, $output] = importCommand($path, ['--list' => 'readers', '--force' => true, ...$options]);

    expect($status)->toBe(1)
        ->and($output)->toContain($refusal)
        ->and(Subscriber::query()->count())->toBe(0);
})->with([
    'row zero' => [['--row' => '0'], '--row takes a row\'s number: 1 is the first row after the header.'],
    'a row that isn\'t a number' => [['--row' => 'ann'], '--row takes a row\'s number'],
    'a row past the end' => [['--row' => '2'], 'The file has 1 row, so no row 2.'],
    'a blank source' => [['--source' => ' '], '--source names the import in its consent records, so it can\'t be blank.'],
    'a notice too long' => [['--notice' => str_repeat('v', 65)], 'The consent notice version may be at most 64 characters long.'],
    'a new list without its key' => [['--list' => null, '--create-list' => 'Expo'], '--create-list names a new list: give its key with --list.'],
]);

it('refuses a list that doesn\'t exist unless asked to create it, and one only the app\'s records fill', function (): void {
    CampaignList::factory()->dynamic()->create(['key' => 'customers']);
    CampaignList::factory()->archived()->create(['key' => 'old']);
    $path = csvOnDisk("email\nann@example.com\n");

    [$missingStatus, $missing] = importCommand($path, ['--list' => 'expo', '--force' => true]);
    [, $dynamic] = importCommand($path, ['--list' => 'customers', '--force' => true]);
    [, $source] = importCommand($path, ['--list' => 'members', '--create-list' => 'Members', '--force' => true]);
    [, $archived] = importCommand($path, ['--list' => 'old', '--force' => true]);
    [, $badKey] = importCommand($path, ['--list' => 'Not A Key', '--create-list' => 'Expo']);

    expect($missingStatus)->toBe(1)
        ->and($missing)->toContain('No list has the key "expo". Give --create-list=<name> to create it as a static list.')
        ->and($dynamic)->toContain('The list "customers" follows the app\'s records')
        ->and($source)->toContain('The list "members" follows the app\'s records')
        ->and($archived)->toContain('The list "old" is archived. Restore it first.')
        ->and($badKey)->toContain('"Not A Key" can\'t be a key')
        ->and($badKey)->not->toContain('Row ')
        ->and(CampaignList::query()->pluck('key')->sort()->values()->all())->toBe(['customers', 'old'])
        ->and(Subscriber::query()->count())->toBe(0);
});

it('imports into a list that exists when asked to create it, saying so, so one command line runs every step', function (): void {
    $path = csvOnDisk("email\nann@example.com\nbob@example.com\n");
    $options = ['--list' => 'expo', '--create-list' => 'Expo', '--force' => true];

    importCommand($path, [...$options, '--row' => '1']);
    [$status, $output] = importCommand($path, $options);

    expect($status)->toBe(0)
        ->and($output)->toContain('The list "expo" exists, so the contacts join it as it is: --create-list only makes a list no key names yet.')
        ->toMatch('/Added to the list\s*\|\s*1\s/')
        ->toMatch('/Already on the list\s*\|\s*1\s/')
        ->and(CampaignList::query()->count())->toBe(1)
        ->and(Subscription::query()->count())->toBe(2);
});

it('refuses a file of the wrong shape whole before creating the list or writing a row', function (string $csv, string $refusal): void {
    [$status, $output] = importCommand(csvOnDisk($csv), ['--list' => 'expo', '--create-list' => 'Expo', '--force' => true]);

    expect($status)->toBe(1)
        ->and($output)->toContain($refusal)
        ->and(str_contains($output, '@'))->toBeFalse()
        ->and(CampaignList::query()->count())->toBe(0)
        ->and(Subscriber::query()->count())->toBe(0);
})->with([
    'a value past the header' => ["email,name\nann@example.com,Ann\nbob@example.com,Doe, Bob\n", 'Row 2 has more values than the header has columns. Quote a value that holds a comma.'],
    'not UTF-8' => ["email,name\nann@example.com,Ann\n\xE9t\xE9@example.com,Et\n", 'It isn\'t UTF-8 text.'],
    'no header line' => ["ann@example.com\nbob@example.com\n", 'The first line looks like a contact.'],
    'empty' => ["\n\n", 'It is empty'],
    'an unknown column' => ["email,segment\nann@example.com,a\n", 'Column 2 ("segment") isn\'t a contact field.'],
    'many rows past the header' => ["email\n".str_repeat("a@example.com,extra\n", 25), 'And 5 more like these.'],
]);

it('refuses a file that isn\'t there', function (): void {
    [$status, $output] = importCommand(sys_get_temp_dir().DIRECTORY_SEPARATOR.'campaigns-import-missing.csv');

    expect($status)->toBe(1)
        ->and($output)->toContain('No file can be read at');
});

it('imports a file past the 2,000 contacts an upload holds', function (): void {
    $rows = implode('', array_map(fn (int $number): string => "reader{$number}@example.com,yes\n", range(1, 2050)));

    [$status, $output] = importCommand(csvOnDisk("email,opted_out\n".$rows), ['--force' => true]);

    expect($status)->toBe(0)
        ->and($output)
        ->toContain('No --list: only opt-outs and blocks, and engagement and proof for subscribers that exist, are recorded.')
        ->toMatch('/Read\s*\|\s*2050\s/')
        ->toMatch('/Opted out\s*\|\s*2050\s/')
        ->and(Subscriber::query()->whereNotNull('opted_out_at')->count())->toBe(2050);
});

it('stops at a row the database refuses, naming the row and never its address', function (): void {
    CampaignList::factory()->create(['key' => 'readers']);
    DB::statement("CREATE TRIGGER refuse_import_subscribers BEFORE INSERT ON campaign_subscribers BEGIN SELECT RAISE(ABORT, 'refused'); END");

    [$status, $output] = importCommand(csvOnDisk("email\nsecret-reader@example.com\nother-reader@example.com\n"), ['--list' => 'readers', '--force' => true]);

    expect($status)->toBe(1)
        ->and($output)
        ->toContain('Row 1: the database refused it (SQLSTATE 23000), so the import stopped there.')
        ->toContain('The import stopped at row 1. The rows before it stay imported; running it again picks up the rest.')
        ->not->toContain('@');
});

it('fails when the database refuses the file\'s last row or the one row it was asked for', function (array $options): void {
    CampaignList::factory()->create(['key' => 'readers']);
    $path = csvOnDisk("email\nfirst-reader@example.com\nsecond-reader@example.com\n");

    if ($options === []) {
        importCommand($path, ['--list' => 'readers', '--force' => true, '--row' => '1']);
    }

    DB::statement("CREATE TRIGGER refuse_import_subscribers BEFORE INSERT ON campaign_subscribers BEGIN SELECT RAISE(ABORT, 'refused'); END");

    [$status, $output] = importCommand($path, ['--list' => 'readers', '--force' => true, ...$options]);

    expect($status)->toBe(1)
        ->and($output)
        ->toContain('Row 2: the database refused it (SQLSTATE 23000), so the import stopped there.')
        ->toContain('The import stopped at row 2.')
        ->not->toContain('running it again')
        ->not->toContain('@');
})->with([
    'the last row' => [[]],
    'a --row run' => [['--row' => '2']],
]);

it('reports a database error that reaches it without the address, and the list\'s too', function (): void {
    Exceptions::fake();
    CampaignList::factory()->create(['key' => 'readers']);
    Subscriber::creating(function (): void {
        throw new DeadlockException('Deadlock found when inserting secret-reader@example.com', 0);
    });

    [$deadlockStatus, $deadlock] = importCommand(csvOnDisk("email\nsecret-reader@example.com\n"), ['--list' => 'readers', '--force' => true]);

    DB::statement("CREATE TRIGGER refuse_import_lists BEFORE INSERT ON campaign_lists BEGIN SELECT RAISE(ABORT, 'refused'); END");
    [$listStatus, $list] = importCommand(csvOnDisk("email\nsecret-reader@example.com\n"), ['--list' => 'expo', '--create-list' => 'Expo', '--force' => true]);

    expect([$deadlockStatus, $listStatus])->toBe([1, 1])
        ->and($deadlock)
        ->toContain('The database refused the import (SQLSTATE 40001).')
        ->not->toContain('@')
        ->and($list)
        ->toContain('The database refused the import\'s list (SQLSTATE 23000).')
        ->not->toContain('The rows imported before it stopped');

    Exceptions::assertReported(fn (DeadlockException $exception): bool => $exception->getPrevious() === null && ! str_contains($exception->getMessage(), '@'));
    Exceptions::assertReported(fn (DatabaseFailedException $exception): bool => $exception->getMessage() === 'The database refused the import\'s list (SQLSTATE 23000).' && $exception->getPrevious() === null);
    Exceptions::assertNotReported(QueryException::class);
});
