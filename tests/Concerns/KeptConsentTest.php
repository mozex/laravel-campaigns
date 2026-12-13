<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Builder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Mozex\Campaigns\Enums\ConsentAction;
use Mozex\Campaigns\Enums\ConsentBasis;
use Mozex\Campaigns\Models\ConsentRecord;
use Mozex\Campaigns\Models\KeptConsent;
use Mozex\Campaigns\Models\Subscriber;
use Mozex\Campaigns\Models\Subscription;
use Mozex\Campaigns\Support\ConsentContext;
use Mozex\Campaigns\Tests\Fixtures\Member;
use Mozex\Campaigns\Tests\Fixtures\MemberList;
use Mozex\Campaigns\Tests\Fixtures\ShopCustomer;
use Mozex\Campaigns\Tests\Fixtures\ShopCustomerList;

/**
 * Every member, banned or not: a second list a record can join at once.
 */
class EveryMemberList extends MemberList
{
    public function name(): string
    {
        return 'Everyone';
    }

    public function isEligible(Model $record): bool
    {
        return true;
    }
}

/**
 * A sign-up shown a note and no box, while the account can't join its list
 * yet: what decision 108's kept context is for.
 */
function keptSignUp(string $email, array $meta = ['form' => 'register']): Member
{
    return Member::withCampaignConsent(
        new ConsentContext('registration', ConsentBasis::SoftOptIn, 'v3', null, '203.0.113.9', 'Browser/1.0', $meta),
        fn (): Member => Member::query()->create(['email' => $email, 'banned_at' => now()]),
    );
}

it('keeps a sign-up\'s context while the record can\'t join, with no subscriber and no address', function (string $driver): void {
    useDatabase($driver);

    $this->travelTo('2026-12-07 10:00:00');
    $member = keptSignUp('jane@example.com');
    $staffMade = Member::query()->create(['email' => 'staff@example.com', 'banned_at' => now()]);

    expect(Subscriber::query()->count())->toBe(0)
        ->and(KeptConsent::query()->sole())
        ->subscribable_type->toBe($member->getMorphClass())
        ->and((string) KeptConsent::query()->sole()->subscribable_id)->toBe((string) $member->id)
        ->and(KeptConsent::query()->sole()->toArray())->not->toHaveKeys(['ip_address', 'user_agent'])
        ->and(KeptConsent::query()->sole())
        ->list_key->toBe('members')
        ->source->toBe('registration')
        ->basis->toBe(ConsentBasis::SoftOptIn)
        ->notice_version->toBe('v3')
        ->ip_address->toBe('203.0.113.9')
        ->user_agent->toBe('Browser/1.0')
        ->meta->toEqual(['form' => 'register'])
        ->and(KeptConsent::query()->where('subscribable_id', $staffMade->id)->exists())->toBeFalse();
})->with('databases');

it('joins under the kept context when the record becomes eligible outside one, then drops it', function (string $driver): void {
    useDatabase($driver);

    $this->travelTo('2026-12-07 10:00:00');
    $member = keptSignUp('jane@example.com');
    $this->travelTo('2026-12-08 09:30:00');

    $member->update(['banned_at' => null]);
    $record = ConsentRecord::query()->sole();

    expect(KeptConsent::query()->count())->toBe(0)
        ->and(Subscription::query()->sole())->source->toBe('registration')->basis->toBe(ConsentBasis::SoftOptIn)
        ->and($record)
        ->action->toBe(ConsentAction::Subscribe)
        ->source->toBe('registration')
        ->notice_version->toBe('v3')
        ->ip_address->toBe('203.0.113.9')
        ->user_agent->toBe('Browser/1.0')
        ->and($record->meta)->toEqual(['form' => 'register', 'signed_up_at' => '2026-12-07T10:00:00+00:00'])
        ->and($record->occurred_at->toDateTimeString())->toBe('2026-12-08 09:30:00');
})->with('databases');

it('lets a context set around the save win over the kept one, and still drops it', function (): void {
    $member = keptSignUp('jane@example.com');

    Member::withCampaignConsent(
        new ConsentContext('email-confirmation', ConsentBasis::SoftOptIn, 'v4', null, '198.51.100.4'),
        fn (): bool => $member->update(['banned_at' => null]),
    );

    expect(KeptConsent::query()->count())->toBe(0)
        ->and(ConsentRecord::query()->sole())->source->toBe('email-confirmation')->notice_version->toBe('v4')
        ->and(ConsentRecord::query()->sole()->meta)->toBeNull();
});

it('keeps nothing for a choice, a record that can join, or a save outside a context', function (): void {
    Member::withCampaignConsent(
        new ConsentContext('registration', accepted: false),
        fn (): Member => Member::query()->create(['email' => 'declined@example.com', 'banned_at' => now()]),
    );
    Member::withCampaignConsent(
        new ConsentContext('registration'),
        fn (): Member => Member::query()->create(['email' => 'eligible@example.com']),
    );
    Member::query()->create(['email' => 'staff@example.com', 'banned_at' => now()]);

    expect(KeptConsent::query()->count())->toBe(0);
});

it('keeps the first context kept for a record and list', function (): void {
    $member = keptSignUp('jane@example.com');

    KeptConsent::keep($member, 'members', new ConsentContext('later'));

    expect(KeptConsent::query()->sole()->source)->toBe('registration');
});

it('keeps it while a join fails, so the next sync can still use it', function (): void {
    Member::query()->create(['email' => 'jane@example.com']);
    $member = keptSignUp('second@example.com');

    $member->update(['email' => 'jane@example.com', 'banned_at' => null]);

    expect(KeptConsent::query()->count())->toBe(1)
        ->and(Subscriber::findFor($member))->toBeNull();
});

it('joins from the sync command under the kept context, which a dry run leaves in place', function (): void {
    $member = keptSignUp('jane@example.com');
    Member::withoutEvents(fn (): bool => $member->update(['banned_at' => null]));

    Artisan::call('campaigns:sync-list', ['list' => 'members']);
    $afterDryRun = KeptConsent::query()->count();
    Artisan::call('campaigns:sync-list', ['list' => 'members', '--force' => true]);

    expect($afterDryRun)->toBe(1)
        ->and(KeptConsent::query()->count())->toBe(0)
        ->and(ConsentRecord::query()->sole())->source->toBe('registration')->notice_version->toBe('v3');
});

it('keeps it through a soft delete and drops it with the record', function (string $delete): void {
    $member = keptSignUp('jane@example.com');

    $member->delete();
    $afterSoftDelete = KeptConsent::query()->count();

    match ($delete) {
        'force delete' => $member->forceDelete(),
        'restore' => $member->restore(),
    };

    expect($afterSoftDelete)->toBe(1)
        ->and(KeptConsent::query()->count())->toBe($delete === 'restore' ? 1 : 0);
})->with(['force delete', 'restore']);

it('drops the context of records gone without a model event in the sync and the prune, the prune keeping a soft-deleted one', function (string $command, string $driver): void {
    useDatabase($driver);

    $kept = keptSignUp('kept@example.com');
    $gone = keptSignUp('gone@example.com');
    $trashed = keptSignUp('trashed@example.com');
    DB::table('members')->where('id', $gone->id)->delete();
    DB::table('members')->where('id', $trashed->id)->update(['deleted_at' => now()]);

    if ($command === 'sync-list') {
        Artisan::call('campaigns:sync-list', ['list' => 'members', '--keep-orphans' => true, '--force' => true]);
        $keptOrphans = KeptConsent::query()->count();
        Artisan::call('campaigns:sync-list', ['list' => 'members', '--id' => (string) $kept->id, '--force' => true]);
        $withId = KeptConsent::query()->count();
        Artisan::call('campaigns:sync-list', ['list' => 'members']);
        $dryRun = KeptConsent::query()->count();
        Artisan::call('campaigns:sync-list', ['list' => 'members', '--force' => true]);

        expect([$keptOrphans, $withId, $dryRun])->toBe([3, 3, 3])
            ->and(Artisan::output())->toMatch('/Kept sign-ups dropped: their record is gone\s*\|\s*2\s/');
    } else {
        Artisan::call('campaigns:prune');

        expect(Artisan::output())->toContain('1 sign-up consents kept for records that are gone');
    }

    $left = KeptConsent::query()->orderBy('id')->pluck('subscribable_id')->map(fn (mixed $id): string => (string) $id)->all();

    expect($left)->toBe($command === 'prune' ? [(string) $kept->id, (string) $trashed->id] : [(string) $kept->id]);
})->with(['sync-list', 'prune'])->with('databases');

it('leaves the context of a record in another database until its own transaction there must be over', function (): void {
    ShopCustomer::connectShop();
    config()->set('campaigns.list_sources.customers', ShopCustomerList::class);
    $signUp = fn (string $email): ShopCustomer => ShopCustomer::withCampaignConsent(
        new ConsentContext('registration', ConsentBasis::SoftOptIn, 'v3'),
        fn (): ShopCustomer => ShopCustomer::query()->create(['email' => $email, 'banned_at' => now()]),
    );
    $kept = $signUp('kept@example.com');
    $gone = $signUp('gone@example.com');
    DB::connection('shop')->table('customers')->where('id', $gone->id)->delete();

    Artisan::call('campaigns:prune');
    $atOnce = KeptConsent::query()->count();
    $this->travel(11)->minutes();
    Artisan::call('campaigns:prune');

    expect($atOnce)->toBe(2)
        ->and(KeptConsent::query()->sole()->subscribable_id)->toEqual($kept->id);
});

it('prunes the context kept on a list no longer configured once its record is gone', function (): void {
    $kept = keptSignUp('kept@example.com');
    $gone = keptSignUp('gone@example.com');
    DB::table('members')->where('id', $gone->id)->delete();
    config()->set('campaigns.list_sources', []);

    Artisan::call('campaigns:prune');

    expect(KeptConsent::query()->pluck('subscribable_id')->map(fn (mixed $id): string => (string) $id)->all())->toBe([(string) $kept->id]);
});

it('keeps the context of a record created with no address it can join with, for when it has one', function (): void {
    $member = Member::withCampaignConsent(
        new ConsentContext('registration', ConsentBasis::SoftOptIn, 'v3'),
        fn (): Member => Member::query()->create(['email' => null]),
    );
    $whileWithout = [KeptConsent::query()->count(), Subscriber::query()->count()];

    $member->update(['email' => 'jane@example.com']);

    expect($whileWithout)->toBe([1, 0])
        ->and(KeptConsent::query()->count())->toBe(0)
        ->and(ConsentRecord::query()->sole())->source->toBe('registration')->notice_version->toBe('v3');
});

it('reads no kept context on the saves of a record already on its list', function (): void {
    $member = Member::query()->create(['email' => 'jane@example.com']);
    $read = 0;
    DB::listen(function ($query) use (&$read): void {
        $read += str_contains($query->sql, 'campaign_kept_consents') ? 1 : 0;
    });

    $member->update(['name' => 'Jane']);

    expect($read)->toBe(0);
});

it('keeps and uses each list\'s context for a record on two lists, whichever list makes its subscriber', function (array $sources): void {
    config()->set('campaigns.list_sources', $sources);

    $member = keptSignUp('jane@example.com');
    $kept = KeptConsent::query()->pluck('list_key')->all();

    $member->update(['banned_at' => null]);

    expect($kept)->toBe(['members'])
        ->and(KeptConsent::query()->count())->toBe(0)
        ->and(Subscription::query()->with('list')->get()->mapWithKeys(fn (Subscription $subscription): array => [$subscription->list->key => $subscription->source])->sortKeys()->all())
        ->toBe(['everyone' => 'registration', 'members' => 'registration']);
})->with([
    'the gated list first' => [['members' => MemberList::class, 'everyone' => EveryMemberList::class]],
    'the open list first' => [['everyone' => EveryMemberList::class, 'members' => MemberList::class]],
]);

it('drops nothing while the records\' table holds no rows at all', function (string $command): void {
    keptSignUp('jane@example.com');
    DB::table('members')->delete();

    $command === 'sync-list'
        ? Artisan::call('campaigns:sync-list', ['list' => 'members', '--force' => true])
        : Artisan::call('campaigns:prune');

    expect(KeptConsent::query()->count())->toBe(1);
})->with(['sync-list', 'prune']);

it('keys a kept sign-up by UUID when the app keys its morphs that way', function (string $driver): void {
    Builder::morphUsingUuids();

    try {
        useDatabase($driver);
    } finally {
        Builder::defaultMorphKeyType('int');
    }

    $record = new class extends Model
    {
        public $incrementing = false;

        protected $table = 'members';

        protected $keyType = 'string';
    };
    $record->setAttribute($record->getKeyName(), $uuid = (string) Str::uuid());

    KeptConsent::keep($record, 'members', new ConsentContext('registration'));

    expect((string) KeptConsent::query()->sole()->subscribable_id)->toBe($uuid);
})->with(['mysql', 'pgsql']);
