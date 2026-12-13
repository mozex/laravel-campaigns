<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Mozex\Campaigns\Actions\OptOutAction;
use Mozex\Campaigns\Enums\ConsentAction;
use Mozex\Campaigns\Enums\ConsentBasis;
use Mozex\Campaigns\Enums\SubscriptionStatus;
use Mozex\Campaigns\Models\CampaignList;
use Mozex\Campaigns\Models\ConsentRecord;
use Mozex\Campaigns\Models\Subscriber;
use Mozex\Campaigns\Models\Subscription;
use Mozex\Campaigns\Support\ConsentContext;
use Mozex\Campaigns\Tests\Fixtures\Member;
use Mozex\Campaigns\Tests\Fixtures\ShopCustomer;
use Mozex\Campaigns\Tests\Fixtures\ShopCustomerList;

/**
 * Members as they were before the app installed the package: made a day
 * ago, with no observer to put them on a list.
 *
 * @param  array<string, mixed>  $attributes
 */
function existingMember(array $attributes): Member
{
    return Member::withoutEvents(fn (): Member => Member::query()->create([...$attributes, 'created_at' => now()->subDay()]));
}

function syncList(string ...$options): string
{
    Artisan::call('campaigns:sync-list', ['list' => 'members', ...array_fill_keys($options, true)]);

    return Artisan::output();
}

it('brings existing records onto the list as legacy, writing nothing on a dry run', function (string $driver): void {
    useDatabase($driver);

    existingMember(['email' => 'jane@example.com', 'name' => 'Jane Doe']);
    existingMember(['email' => ' Contact@Example.com ']);
    existingMember(['email' => 'banned@example.com', 'banned_at' => now()]);
    $broken = existingMember(['email' => 'not an address']);
    Subscriber::factory()->optedOut()->create(['email' => 'contact@example.com']);

    $dryRun = syncList();
    $written = [Subscriber::query()->count(), CampaignList::query()->count(), ConsentRecord::query()->count()];

    $forced = syncList('--force');

    expect($written)->toBe([1, 0, 0])
        ->and($dryRun)
        ->toContain('Dry run: nothing was written.')
        ->toMatch('/Checked\s*\|\s*4\s/')
        ->toMatch('/New subscribers\s*\|\s*1\s/')
        ->toMatch('/Linked to an existing address\s*\|\s*1\s/')
        ->toMatch('/Added to the list\s*\|\s*2\s/')
        ->toMatch('/Unchanged\s*\|\s*1\s/')
        ->toMatch('/Opted out or blocked, so never mailed\s*\|\s*1\s/')
        ->toContain("Record {$broken->id}: It has no email address that can be mailed.")
        ->and($forced)
        ->not->toContain('Dry run')
        ->toMatch('/Added to the list\s*\|\s*2\s/')
        ->and(Subscriber::query()->orderBy('email')->pluck('email')->all())->toBe(['contact@example.com', 'jane@example.com'])
        ->and(Subscription::query()->pluck('basis')->unique()->all())->toBe([ConsentBasis::Legacy])
        ->and(ConsentRecord::query()->pluck('source')->all())->toBe(['sync', 'sync'])
        ->and(Subscriber::findByEmail('contact@example.com')?->opted_out_at)->not->toBeNull();
})->with('databases');

it('changes nothing on a second run, and syncs one record with --id', function (): void {
    $jane = existingMember(['email' => 'jane@example.com']);
    existingMember(['email' => 'john@example.com']);
    syncList('--force');
    app(OptOutAction::class)->execute(Subscriber::findFor($jane), new ConsentContext('unsubscribe-page'));
    $jane->update(['banned_at' => now()]);

    Artisan::call('campaigns:sync-list', ['list' => 'members', '--id' => (string) $jane->id, '--force' => true]);
    $one = Artisan::output();
    $again = syncList('--force');

    expect($one)
        ->toMatch('/Checked\s*\|\s*1\s/')
        ->and($again)
        ->toMatch('/Checked\s*\|\s*2\s/')
        ->toMatch('/Unchanged\s*\|\s*2\s/')
        ->and(Subscription::query()->where('subscriber_id', Subscriber::findFor($jane)?->id)->sole()->status)->toBe(SubscriptionStatus::Unsubscribed)
        ->and(Subscriber::findFor($jane)?->opted_out_at)->not->toBeNull()
        ->and(ConsentRecord::query()->where('action', ConsentAction::OptOut)->count())->toBe(1);
});

it('forgets the people whose record was deleted without a model event, writing nothing on a dry run', function (string $driver): void {
    useDatabase($driver);
    // Created through the model, so the observer put them on the list.
    $kept = Member::query()->create(['email' => 'kept@example.com']);
    $gone = Member::query()->create(['email' => 'gone@example.com']);
    $unsubscribed = Member::query()->create(['email' => 'left@example.com']);
    app(OptOutAction::class)->execute(Subscriber::findFor($unsubscribed), new ConsentContext('unsubscribe-page'));

    // A query-builder delete fires no model event, so the observer never hears of it.
    Member::query()->whereKey([$gone->id, $unsubscribed->id])->delete();

    $dryRun = syncList();
    $before = Subscriber::query()->whereNotNull('subscribable_type')->count();
    $forced = syncList('--force');

    expect($dryRun)->toMatch('/Forgotten: their record is gone\s*\|\s*2\s/')
        ->and($before)->toBe(3)
        ->and($forced)->toMatch('/Forgotten: their record is gone\s*\|\s*2\s/')
        ->and(Subscriber::findFor($kept))->not->toBeNull()
        ->and(Subscriber::findByEmail('gone@example.com'))->toBeNull()
        // An opted-out address keeps its row, stripped, so an import can't mail it again.
        ->and(Subscriber::findByEmail('left@example.com'))
        ->subscribable_type->toBeNull()
        ->opted_out_at->not->toBeNull()
        ->and(syncList('--force'))->toMatch('/Forgotten: their record is gone\s*\|\s*0\s/');
})->with('databases');

it('forgets nobody while the records\' table is empty, which looks like everyone gone', function (): void {
    $member = Member::query()->create(['email' => 'kept@example.com']);
    // Emptied the way a truncate or a half-done restore leaves it.
    DB::table('members')->delete();

    $output = syncList('--force');

    expect($output)
        ->toContain('The members table holds no records, so no subscriber was forgotten.')
        ->toMatch('/Forgotten: their record is gone\s*\|\s*0\s/')
        ->and(Subscriber::findByEmail('kept@example.com')?->subscribable_type)->not->toBeNull()
        ->and($member->exists)->toBeTrue();
});

it('forgets the people gone from a source on another database, and nobody while that can\'t be read', function (string $driver): void {
    useDatabase($driver);
    ShopCustomer::connectShop();
    config()->set('campaigns.list_sources.customers', ShopCustomerList::class);
    $sync = function (): string {
        Artisan::call('campaigns:sync-list', ['list' => 'customers', '--force' => true]);

        return Artisan::output();
    };
    [$kept, $gone] = array_map(fn (string $name): ShopCustomer => ShopCustomer::query()->create(['email' => "{$name}@example.com"]), ['kept', 'gone']);
    // A member of the app's own with the same key as the customer who stays,
    // and none with the key of the one who goes.
    $member = Member::query()->create(['email' => 'member@example.com']);

    ShopCustomer::query()->whereKey($gone->id)->toBase()->delete();
    // Changed a moment ago: its account may still be being made there, in a
    // transaction of its own.
    $tooSoon = $sync();

    expect($tooSoon)->toMatch('/Forgotten: their record is gone\s*\|\s*0\s/')
        ->toContain('1 more changed in the last 10 minutes, so they were left')
        ->and(Subscriber::findByEmail('gone@example.com'))->not->toBeNull();

    $this->travel(11)->minutes();
    $output = $sync();

    expect($output)->not->toContain('so they were left')->toMatch('/Forgotten: their record is gone\s*\|\s*1\s/')
        ->and(Subscriber::findByEmail('gone@example.com'))->toBeNull()
        ->and(Subscriber::findFor($kept))->not->toBeNull()
        ->and(Subscriber::findFor($member))->not->toBeNull()
        ->and($member->id)->toBe($kept->id);

    DB::connection('shop')->table('customers')->delete();

    expect($sync())->toContain('The customers table holds no records, so no subscriber was forgotten.')
        ->and(Subscriber::findFor($kept))->not->toBeNull();
})->with('databases');

it('refuses a list without a source and a record that does not exist', function (): void {
    $missingList = Artisan::call('campaigns:sync-list', ['list' => 'missing']);
    $missingListOutput = Artisan::output();
    $missingRecord = Artisan::call('campaigns:sync-list', ['list' => 'members', '--id' => '999']);

    expect($missingList)->toBe(1)
        ->and($missingListOutput)->toContain('No list source is configured for the list "missing"')
        ->and($missingRecord)->toBe(1)
        ->and(Artisan::output())->toContain('No record has the key 999.');
});

it('refuses a key of the wrong type as a record that does not exist, on every database', function (string $driver): void {
    useDatabase($driver);

    // PostgreSQL answers "abc" for an integer key with an error, not nothing.
    expect(Artisan::call('campaigns:sync-list', ['list' => 'members', '--id' => 'abc']))->toBe(1)
        ->and(Artisan::output())->toContain('No record has the key abc.');
})->with('databases');
