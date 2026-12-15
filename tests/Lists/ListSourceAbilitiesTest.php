<?php

declare(strict_types=1);

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Mozex\Campaigns\Actions\SubscribeAction;
use Mozex\Campaigns\Concerns\HasCampaignSubscriber;
use Mozex\Campaigns\Contracts\Lists\KnowsAddressEvidence;
use Mozex\Campaigns\Contracts\Lists\KnowsLastActivity;
use Mozex\Campaigns\Contracts\Lists\KnowsRealPeople;
use Mozex\Campaigns\Contracts\Lists\LeavesStaticLists;
use Mozex\Campaigns\Enums\ConsentAction;
use Mozex\Campaigns\Enums\ConsentBasis;
use Mozex\Campaigns\Models\CampaignList;
use Mozex\Campaigns\Models\ConsentRecord;
use Mozex\Campaigns\Models\KeptConsent;
use Mozex\Campaigns\Models\Subscriber;
use Mozex\Campaigns\Models\Subscription;
use Mozex\Campaigns\Support\ConsentContext;
use Mozex\Campaigns\Tests\Fixtures\Member;
use Mozex\Campaigns\Tests\Fixtures\MemberList;

/**
 * Members a ban takes off the newsletter too, unless they're staff.
 */
class BannedLeaveEverything extends MemberList implements LeavesStaticLists
{
    public function leavesStaticLists(Model $record): bool
    {
        return $record->getAttribute('name') !== 'Staff';
    }
}

/**
 * Members whose last sign-in the app keeps in their locale column, as a
 * stand-in for a withMax() on a sign-ins table.
 */
class MembersWithLastSignIn extends MemberList implements KnowsLastActivity
{
    public function lastActiveAt(Model $record): ?CarbonInterface
    {
        $value = $record->getAttribute('country');

        return $value === null ? null : Carbon::parse('2026-0'.$value.'-01 12:00:00', 'UTC');
    }
}

/**
 * Members whose app proves their address and knows them as real people by
 * dates kept in its email_verified_at and banned_at columns, as stand-ins
 * for a confirmation and an order.
 */
class MembersWithEvidence extends MemberList implements KnowsAddressEvidence, KnowsRealPeople
{
    public function isEligible(Model $record): bool
    {
        return true;
    }

    public function addressProvenAt(Model $record): ?CarbonInterface
    {
        $value = $record->getAttribute('email_verified_at');

        return $value === null ? null : Carbon::parse($value);
    }

    public function realPersonAt(Model $record): ?CarbonInterface
    {
        $value = $record->getAttribute('banned_at');

        return $value === null ? null : Carbon::parse($value);
    }
}

/**
 * An account the app deletes for good, with no soft deletes.
 */
class HardMember extends Model
{
    use HasCampaignSubscriber;

    protected $table = 'members';

    protected $guarded = [];
}

class HardMemberList extends MemberList
{
    public function query(): Builder
    {
        return HardMember::query();
    }
}

it('drops a kept sign-up with a record deleted for good', function (): void {
    config()->set('campaigns.list_sources', ['members' => HardMemberList::class]);

    $member = HardMember::withCampaignConsent(
        new ConsentContext('registration', ConsentBasis::SoftOptIn),
        fn (): HardMember => HardMember::query()->create(['email' => 'jane@example.com', 'banned_at' => now()]),
    );
    $kept = KeptConsent::query()->count();

    $member->delete();

    expect($kept)->toBe(1)
        ->and(KeptConsent::query()->count())->toBe(0);
});

it('never moves a record that can\'t join onto an address another subscriber holds, until it can', function (): void {
    $contact = Subscriber::factory()->create(['email' => 'contact@example.com', 'name' => 'Someone Else']);
    $member = Member::query()->create(['email' => 'jane@example.com']);
    $ours = Subscriber::findFor($member);

    $member->update(['email' => 'contact@example.com', 'banned_at' => now()]);
    $whileBanned = [$ours?->fresh()?->email, $contact->fresh()?->subscribable_type];

    $member->update(['banned_at' => null]);

    expect($whileBanned)->toBe(['jane@example.com', null])
        ->and(Subscriber::findFor($member)?->email)->toBe('contact@example.com');
});

it('forgets nobody whose record is gone with --keep-orphans, so a forced run is safe to schedule', function (): void {
    $kept = Member::query()->create(['email' => 'kept@example.com']);
    $gone = Member::query()->create(['email' => 'gone@example.com']);
    DB::table('members')->where('id', $gone->id)->delete();

    Artisan::call('campaigns:sync-list', ['list' => 'members', '--keep-orphans' => true, '--force' => true]);
    $output = Artisan::output();

    expect($output)->toMatch('/Forgotten: their record is gone\s*\|\s*0\s/')
        ->and(Subscriber::query()->pluck('email')->sort()->values()->all())->toBe(['gone@example.com', 'kept@example.com'])
        ->and(Subscriber::findFor($kept))->not->toBeNull();
});

it('takes a record a save makes ineligible off every static list when its source says so', function (): void {
    config()->set('campaigns.list_sources', ['members' => BannedLeaveEverything::class]);
    $newsletter = CampaignList::factory()->create(['key' => 'newsletter']);
    $offers = CampaignList::factory()->create(['key' => 'offers']);
    $member = Member::query()->create(['email' => 'jane@example.com']);
    $staff = Member::query()->create(['email' => 'staff@example.com', 'name' => 'Staff']);

    foreach ([$member, $staff] as $record) {
        foreach ([$newsletter, $offers] as $list) {
            app(SubscribeAction::class)->execute(Subscriber::findFor($record), $list, new ConsentContext('newsletter-form', accepted: true));
        }
    }

    $member->update(['name' => 'Jane']);
    $whileEligible = Subscription::query()->count();

    $member->update(['banned_at' => now()]);
    $staff->update(['banned_at' => now()]);
    $member->update(['banned_at' => now()->addMinute()]);

    $left = ConsentRecord::query()->where('source', 'ineligible')->get();

    expect($whileEligible)->toBe(6)
        ->and(Subscription::query()->whereIn('list_id', [$newsletter->id, $offers->id])->pluck('subscriber_id')->unique()->values()->all())->toBe([Subscriber::findFor($staff)?->id])
        ->and($left)->toHaveCount(2)
        ->and($left->pluck('action')->unique()->all())->toBe([ConsentAction::Unsubscribe])
        ->and($left->pluck('subscriber_id')->unique()->all())->toBe([Subscriber::findFor($member)?->id]);
});

it('leaves static lists alone for a source that doesn\'t ask', function (): void {
    $newsletter = CampaignList::factory()->create(['key' => 'newsletter']);
    $member = Member::query()->create(['email' => 'jane@example.com']);
    app(SubscribeAction::class)->execute(Subscriber::findFor($member), $newsletter, new ConsentContext('newsletter-form', accepted: true));

    $member->update(['banned_at' => now()]);

    expect(Subscription::query()->where('list_id', $newsletter->id)->count())->toBe(1);
});

it('records the last activity a source knows during the sync alone, rolled back on a dry run', function (): void {
    config()->set('campaigns.list_sources', ['members' => MembersWithLastSignIn::class]);
    $this->travelTo('2026-12-07 10:00:00');
    $member = Member::query()->create(['email' => 'jane@example.com', 'country' => '5']);
    $silent = Member::query()->create(['email' => 'john@example.com']);
    $afterSave = Subscriber::findFor($member)?->last_active_at;

    Artisan::call('campaigns:sync-list', ['list' => 'members']);
    $afterDryRun = Subscriber::findFor($member)?->last_active_at;
    Artisan::call('campaigns:sync-list', ['list' => 'members', '--force' => true]);

    expect($afterSave)->toBeNull()
        ->and($afterDryRun)->toBeNull()
        ->and(Subscriber::findFor($member)?->last_active_at?->toDateTimeString())->toBe('2026-05-01 12:00:00')
        ->and(Subscriber::findFor($silent)?->last_active_at)->toBeNull();
});

it('records the app\'s proof of an address and its real person on the record\'s row, only ever later, counted in a dry run alike', function (string $driver): void {
    useDatabase($driver);
    config()->set('campaigns.list_sources', ['members' => MembersWithEvidence::class]);
    $this->travelTo(Carbon::parse('2026-03-10 12:00:00', 'UTC'));
    $member = Member::query()->create(['email' => 'Jane@Example.com', 'email_verified_at' => now()->subDays(3), 'banned_at' => now()->subDays(2)]);
    $proven = Member::query()->create(['email' => 'proven@example.com', 'email_verified_at' => now()->subDays(3)]);
    Subscriber::findFor($proven)?->forceFill(['proven_at' => now()->subDay(), 'proven_by' => 'delivered'])->save();
    // A date ahead of now is now.
    $ahead = Member::query()->create(['email' => 'ahead@example.com', 'banned_at' => now()->addYear()]);

    Artisan::call('campaigns:sync-list', ['list' => 'members']);
    $dry = Artisan::output();
    $untouched = Subscriber::query()->whereNotNull('real_person_at')->count();

    Artisan::call('campaigns:sync-list', ['list' => 'members', '--force' => true]);
    $run = Artisan::output();
    $subscriber = Subscriber::findFor($member);

    // Older dates move nothing back.
    $member->forceFill(['email_verified_at' => now()->subDays(9), 'banned_at' => now()->subDays(9)])->saveQuietly();
    Artisan::call('campaigns:sync-list', ['list' => 'members', '--force' => true]);

    expect($untouched)->toBe(0)
        ->and($dry)->toMatch('/Addresses the app proved\s*\|\s*1\s/')
        ->and($dry)->toMatch('/Shown to be real people\s*\|\s*2\s/')
        ->and($run)->toMatch('/Addresses the app proved\s*\|\s*1\s/')
        ->and($run)->toMatch('/Shown to be real people\s*\|\s*2\s/')
        ->and([$subscriber?->proven_at?->toIso8601String(), $subscriber?->proven_by])->toBe([now()->subDays(3)->toIso8601String(), 'app_record'])
        ->and($subscriber?->real_person_at?->toIso8601String())->toBe(now()->subDays(2)->toIso8601String())
        ->and(Subscriber::findFor($member)?->real_person_at?->toIso8601String())->toBe(now()->subDays(2)->toIso8601String())
        ->and(Subscriber::findFor($proven)?->proven_by)->toBe('delivered')
        ->and(Subscriber::findFor($ahead)?->real_person_at?->toIso8601String())->toBe(now()->toIso8601String());
})->with('databases');

it('records no evidence before the 1.1 migration ran', function (): void {
    config()->set('campaigns.list_sources', ['members' => MembersWithEvidence::class]);
    withoutAddressStub();
    Member::query()->create(['email' => 'jane@example.com', 'email_verified_at' => now()->subDay(), 'banned_at' => now()->subDay()]);

    expect(Artisan::call('campaigns:sync-list', ['list' => 'members', '--force' => true]))->toBe(0)
        ->and(Artisan::output())->toMatch('/Addresses the app proved\s*\|\s*0\s/');
});
