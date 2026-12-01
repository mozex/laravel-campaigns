<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Mozex\Campaigns\Actions\AddTestAddressAction;
use Mozex\Campaigns\Actions\BlockAction;
use Mozex\Campaigns\Actions\OptOutAction;
use Mozex\Campaigns\Actions\RemoveTestAddressAction;
use Mozex\Campaigns\Actions\SendTestAction;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Enums\BlockReason;
use Mozex\Campaigns\Jobs\SendTestJob;
use Mozex\Campaigns\Models\Campaign;
use Mozex\Campaigns\Models\Revision;
use Mozex\Campaigns\Models\Subscriber;
use Mozex\Campaigns\Models\TestAddress;
use Mozex\Campaigns\Sending\OutgoingMessage;
use Mozex\Campaigns\Support\ConsentContext;
use Mozex\Campaigns\Support\TestAddresses;

beforeEach(function (): void {
    sendFromExample();
    config()->set('campaigns.test_addresses', ['owner@example.com']);
});

it('sends tests to an address added while the app runs, and stops once it is removed', function (): void {
    $campaign = Campaign::factory()->create();
    Revision::factory()->of($campaign)->withContent('en')->create();

    $added = app(AddTestAddressAction::class)->execute(' Reviewer@Example.org ', 'Claude Code');
    $row = TestAddress::query()->sole()->only(['email', 'added_by']);
    app(SendTestAction::class)->execute($campaign);

    Queue::fake();
    [$queued] = app(SendTestAction::class)->execute($campaign, ['reviewer@example.org']);
    $removed = app(RemoveTestAddressAction::class)->execute('REVIEWER@example.org');
    app()->call([new SendTestJob($queued->id), 'handle']);

    expect($added)->toBeTrue()
        ->and($row)->toBe(['email' => 'reviewer@example.org', 'added_by' => 'Claude Code'])
        ->and(array_map(fn (OutgoingMessage $message): string => $message->to, fakeDriver()->sent()))->toBe(['owner@example.com', 'reviewer@example.org'])
        ->and($removed)->toBeTrue()
        ->and($queued->fresh()->failure)->toContain('no longer one of the test addresses')
        ->and(TestAddresses::configured())->toBe(['owner@example.com'])
        ->and(fn () => app(SendTestAction::class)->execute($campaign, ['reviewer@example.org']))->toThrow(CampaignsException::class, '1 of the addresses given is not among them');
});

it('lists the configured addresses first, then the added ones oldest first, each once', function (): void {
    config()->set('campaigns.test_addresses', ['owner@example.com', 'Team@Example.com']);
    TestAddress::factory()->create(['email' => 'second@example.org']);
    TestAddress::factory()->create(['email' => 'team@example.com']);
    TestAddress::factory()->create(['email' => 'third@example.org']);

    expect(TestAddresses::configured())->toBe(['owner@example.com', 'team@example.com', 'second@example.org', 'third@example.org'])
        ->and(TestAddresses::fromEnvironment())->toBe(['owner@example.com', 'team@example.com'])
        ->and(TestAddresses::added())->toBe(['second@example.org', 'team@example.com', 'third@example.org']);
});

it('adds nothing for an address that already is a test address, and removes only added ones', function (): void {
    app(AddTestAddressAction::class)->execute('reviewer@example.org');

    expect(app(AddTestAddressAction::class)->execute('OWNER@example.com'))->toBeFalse()
        ->and(app(AddTestAddressAction::class)->execute('Reviewer@example.org', 'someone else'))->toBeFalse()
        ->and(TestAddress::query()->pluck('added_by', 'email')->all())->toBe(['reviewer@example.org' => null])
        ->and(app(RemoveTestAddressAction::class)->execute('owner@example.com'))->toBeFalse()
        ->and(app(RemoveTestAddressAction::class)->execute('nobody@example.org'))->toBeFalse()
        ->and(TestAddresses::configured())->toBe(['owner@example.com', 'reviewer@example.org']);
});

it('refuses an address that can\'t be mailed, isn\'t plain or is blocked, and one past the most added', function (): void {
    app(BlockAction::class)->execute(Subscriber::forEmail('bounced@example.org'), BlockReason::HardBounce, new ConsentContext('system'));
    app(OptOutAction::class)->execute(Subscriber::forEmail('left@example.org'), new ConsentContext('system'));

    expect(fn () => app(AddTestAddressAction::class)->execute('not an address'))->toThrow(CampaignsException::class, 'not an email address')
        ->and(fn () => app(AddTestAddressAction::class)->execute('"ab"@example.org'))->toThrow(CampaignsException::class, 'can\'t hold a quote')
        ->and(fn () => app(AddTestAddressAction::class)->execute("\"a\x01b\"@example.org"))->toThrow(CampaignsException::class, 'can\'t hold a quote')
        ->and(fn () => app(AddTestAddressAction::class)->execute('Bounced@example.org'))->toThrow(CampaignsException::class, 'blocked (hard_bounce)')
        // An opt-out stops marketing, not a test the person asked to review.
        ->and(app(AddTestAddressAction::class)->execute('left@example.org'))->toBeTrue();

    foreach (range(2, AddTestAddressAction::MAX) as $n) {
        app(AddTestAddressAction::class)->execute("reviewer{$n}@example.org");
    }

    expect(TestAddresses::added())->toHaveCount(AddTestAddressAction::MAX)
        ->and(fn () => app(AddTestAddressAction::class)->execute('one-more@example.org'))->toThrow(CampaignsException::class, '10 test addresses are already added')
        // An address already a test address is no new one.
        ->and(app(AddTestAddressAction::class)->execute('reviewer3@example.org'))->toBeFalse()
        ->and(app(AddTestAddressAction::class)->execute('owner@example.com'))->toBeFalse()
        ->and(TestAddress::query()->count())->toBe(AddTestAddressAction::MAX);
});

it('reads only the first addresses added when two adds at once passed the most', function (): void {
    TestAddress::factory()->count(AddTestAddressAction::MAX + 1)->sequence(fn ($sequence): array => ['email' => "reviewer{$sequence->index}@example.org"])->create();

    expect(TestAddresses::added())->toHaveCount(AddTestAddressAction::MAX)
        ->and(TestAddresses::allows('reviewer10@example.org'))->toBeFalse()
        ->and(TestAddresses::allows('reviewer9@example.org'))->toBeTrue();
});

it('keeps addresses apart that differ only in an accent', function (string $driver): void {
    useDatabase($driver);
    config()->set('campaigns.test_addresses', []);

    expect(app(AddTestAddressAction::class)->execute('josé@example.org'))->toBeTrue()
        ->and(app(AddTestAddressAction::class)->execute('jose@example.org'))->toBeTrue()
        ->and(TestAddresses::added())->toBe(['josé@example.org', 'jose@example.org'])
        ->and(app(RemoveTestAddressAction::class)->execute('JOSÉ@example.org'))->toBeTrue()
        ->and(TestAddresses::added())->toBe(['jose@example.org']);
})->with('databases');

it('answers that nothing changed when another request added the same address first', function (string $driver): void {
    useDatabase($driver);
    $raced = false;

    // A second connection to the same database stands in for the other
    // request, committing after this one read the list, just before its
    // own insert.
    config()->set('database.connections.other', config("database.connections.{$driver}"));

    TestAddress::creating(function () use (&$raced): void {
        if (! $raced) {
            $raced = true;
            DB::connection('other')->table('campaign_test_addresses')->insert(['email' => 'race@example.org', 'added_by' => 'other', 'created_at' => now(), 'updated_at' => now()]);
        }
    });

    expect(app(AddTestAddressAction::class)->execute('race@example.org', 'this one'))->toBeFalse()
        ->and(TestAddress::query()->pluck('added_by', 'email')->all())->toBe(['race@example.org' => 'other']);
})->with(['mysql', 'pgsql']);

it('sends no more tests to an added address once it is blocked', function (): void {
    $campaign = Campaign::factory()->create();
    Revision::factory()->of($campaign)->withContent('en')->create();
    app(AddTestAddressAction::class)->execute('reviewer@example.org');

    Queue::fake();
    [, $queued] = app(SendTestAction::class)->execute($campaign);
    app(BlockAction::class)->execute(Subscriber::forEmail('reviewer@example.org'), BlockReason::Complaint, new ConsentContext('webhook'));
    app()->call([new SendTestJob($queued->id), 'handle']);

    expect(TestAddresses::configured())->toBe(['owner@example.com'])
        ->and($queued->fresh()->failure)->toContain('no longer one of the test addresses')
        ->and(TestAddress::query()->pluck('email')->all())->toBe(['reviewer@example.org'])
        ->and(fn () => app(SendTestAction::class)->execute($campaign, ['reviewer@example.org']))->toThrow(CampaignsException::class, '1 of the addresses given is not among them');
});

it('reads the added addresses with none of them among the query\'s bindings', function (): void {
    // The send job reads them outside any scrubbing, and a database
    // error's message carries its bindings.
    TestAddress::factory()->create(['email' => 'reviewer@example.org']);
    app(BlockAction::class)->execute(Subscriber::forEmail('blocked@example.org'), BlockReason::Manual, new ConsentContext('system'));
    TestAddress::factory()->create(['email' => 'blocked@example.org']);

    DB::enableQueryLog();
    $added = TestAddresses::added();
    $bindings = array_merge(...array_column(DB::getQueryLog(), 'bindings'));

    expect($added)->toBe(['reviewer@example.org'])
        ->and(array_filter($bindings, fn (mixed $binding): bool => is_string($binding) && str_contains($binding, '@')))->toBe([]);
});
