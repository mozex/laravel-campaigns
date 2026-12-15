<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Mozex\Campaigns\Actions\ChangeEmailAction;
use Mozex\Campaigns\Actions\ConfirmSubscriptionAction;
use Mozex\Campaigns\Actions\OptInAction;
use Mozex\Campaigns\Actions\OptOutAction;
use Mozex\Campaigns\Actions\PumpCampaignsAction;
use Mozex\Campaigns\Actions\SendConfirmationAction;
use Mozex\Campaigns\Actions\SubscribeAction;
use Mozex\Campaigns\Addresses\GmailInboxes;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\DatabaseFailedException;
use Mozex\Campaigns\Enums\BlockReason;
use Mozex\Campaigns\Enums\ConsentAction;
use Mozex\Campaigns\Enums\ConsentBasis;
use Mozex\Campaigns\Enums\MessageStatus;
use Mozex\Campaigns\Enums\SubscriptionStatus;
use Mozex\Campaigns\Events\SubscriberUnsubscribedEvent;
use Mozex\Campaigns\Jobs\SendConfirmationJob;
use Mozex\Campaigns\Jobs\SendMessageJob;
use Mozex\Campaigns\Models\CampaignList;
use Mozex\Campaigns\Models\CampaignMessage;
use Mozex\Campaigns\Models\ConsentRecord;
use Mozex\Campaigns\Models\Subscriber;
use Mozex\Campaigns\Models\Subscription;
use Mozex\Campaigns\Support\ConsentContext;
use Mozex\Campaigns\Tests\Fixtures\Member;
use Mozex\Campaigns\Tests\Fixtures\MemberList;

/**
 * Runs the send jobs of the campaign's next claimed messages, after $change.
 */
function sendAfter(Closure $change): void
{
    Queue::fake([SendMessageJob::class]);
    app(PumpCampaignsAction::class)->execute();
    $jobs = Queue::pushed(SendMessageJob::class)->all();
    $change();

    foreach ($jobs as $job) {
        app()->call([$job, 'handle']);
    }
}

describe('a campaign', function (): void {
    it('sends nothing to an inbox another address of it opted out of, or was blocked on, since the start', function (string $driver, array $stop): void {
        useDatabase($driver);
        $campaign = sendingCampaign(['ann.lee@gmail.com', 'bob@example.com']);
        $other = Subscriber::factory()->create(['email' => 'annlee+shop@googlemail.com']);

        sendAfter(fn () => $other->update($stop));

        expect(array_column(fakeDriver()->sent(), 'to'))->toBe(['bob@example.com'])
            ->and(CampaignMessage::query()->where('campaign_id', $campaign->id)->pluck('status', 'email')->map->value->all())
            ->toEqual(['ann.lee@gmail.com' => MessageStatus::Skipped->value, 'bob@example.com' => MessageStatus::Sent->value]);
    })->with('databases')->with([
        'opted out' => [['opted_out_at' => '2026-03-01 00:00:00']],
        'blocked' => [['blocked_at' => '2026-03-01 00:00:00', 'blocked_reason' => BlockReason::HardBounce]],
    ]);

    it('tells one inbox only at Gmail, where dots and tags reach the same person', function (): void {
        sendingCampaign(['ann.lee@example.com', 'ann.lee@gmail.com']);
        Subscriber::factory()->optedOut()->create(['email' => 'annlee@example.com']);
        Subscriber::factory()->optedOut()->create(['email' => 'ann-lee@gmail.com']);

        sendAfter(fn () => null);

        expect(fakeDriver()->sent())->toHaveCount(2);
    });
});

describe('a new consent', function (): void {
    it('lifts the opt-out of every address of the inbox, with a record on each, and never a block', function (string $driver): void {
        useDatabase($driver);
        $this->travelTo(now()->startOfSecond());
        $list = CampaignList::factory()->create();
        $optedOut = subscriberOn([$list], ['email' => 'ann.lee@gmail.com', 'opted_out_at' => now()->subYear()]);
        $blocked = subscriberOn([$list], ['email' => 'annlee+old@gmail.com', 'opted_out_at' => now()->subYear(), 'blocked_at' => now()->subYear(), 'blocked_reason' => BlockReason::Complaint]);
        $stranger = subscriberOn([$list], ['email' => 'annalee@gmail.com', 'opted_out_at' => now()->subYear()]);
        $person = Subscriber::forEmail('AnnLee@Gmail.com');

        app(SubscribeAction::class)->execute($person, $list, new ConsentContext('newsletter', ConsentBasis::Consent, '2026-01', accepted: true, ipAddress: '203.0.113.9', userAgent: 'Firefox'));

        expect($optedOut->refresh()->opted_out_at)->toBeNull()
            ->and($blocked->refresh())->opted_out_at->toBeNull()->blocked_reason->toBe(BlockReason::Complaint)
            ->and($stranger->refresh()->opted_out_at)->not->toBeNull()
            // Blocked still, so nothing goes to the inbox.
            ->and($person->refresh()->isMailable())->toBeFalse()
            ->and(GmailInboxes::suppression($person))->toBe(['blocked' => true, 'opted_out' => false]);

        $records = ConsentRecord::query()->where('action', ConsentAction::OptIn)->orderBy('subscriber_id')->get();

        expect($records->pluck('subscriber_id')->all())->toBe([$optedOut->id, $blocked->id])
            ->and($records[0])->source->toBe('newsletter')->notice_version->toBe('2026-01')->meta->toBe(['through' => $person->id])
            ->ip_address->toBeNull()->user_agent->toBeNull();

        $blocked->update(['blocked_at' => null, 'blocked_reason' => null]);
        expect($person->refresh()->isMailable())->toBeTrue();
    })->with('databases');

    it('lifts it from a confirmed double opt-in, not from the sign-up that waits for one', function (): void {
        $list = CampaignList::factory()->doubleOptIn()->create();
        $optedOut = subscriberOn([CampaignList::factory()->create()], ['email' => 'ann.lee@gmail.com', 'opted_out_at' => now()]);
        $waiting = app(SubscribeAction::class)->execute(Subscriber::forEmail('annlee@gmail.com'), $list, new ConsentContext('newsletter', accepted: true));

        expect($optedOut->refresh()->opted_out_at)->not->toBeNull();

        app(ConfirmSubscriptionAction::class)->execute($waiting, new ConsentContext(ConfirmSubscriptionAction::PAGE));

        expect($optedOut->refresh()->opted_out_at)->toBeNull();
    });

    it('is never an import\'s, a sync\'s or an agent\'s', function (): void {
        $list = CampaignList::factory()->create();
        $optedOut = subscriberOn([$list], ['email' => 'ann.lee@gmail.com', 'opted_out_at' => now()]);

        app(SubscribeAction::class)->execute(Subscriber::forEmail('annlee@gmail.com'), $list, new ConsentContext('import'));

        expect($optedOut->refresh()->opted_out_at)->not->toBeNull()
            ->and(Subscriber::findByEmail('annlee@gmail.com')?->isMailable())->toBeFalse();
    });

    it('forgets an address kept for its opt-out alone, keeping the record', function (): void {
        $kept = Subscriber::factory()->create(['email' => 'ann.lee@gmail.com', 'name' => null, 'first_name' => null, 'locale' => null, 'timezone' => null, 'country' => null, 'custom_fields' => null, 'opted_out_at' => now()]);
        $person = Subscriber::factory()->create(['email' => 'annlee@gmail.com']);

        expect(app(OptInAction::class)->execute($person, new ConsentContext('settings', accepted: true)))->toBeTrue()
            ->and(Subscriber::query()->whereKey($kept->id)->exists())->toBeFalse()
            ->and(ConsentRecord::query()->sole())->subscriber_id->toBeNull()->meta->toBe(['through' => $person->id]);
    });

    it('finds the rows from before the 1.1 migration by their own inbox alone, and works without that migration', function (): void {
        $optedOut = Subscriber::factory()->optedOut()->create(['email' => 'ann.lee@gmail.com']);
        $person = Subscriber::factory()->create(['email' => 'annlee@gmail.com']);
        // The person's own row holds none yet: the address tells it.
        Subscriber::query()->whereKey($person->id)->toBase()->update(['inbox' => null]);

        expect(app(OptInAction::class)->execute($person->refresh(), new ConsentContext('settings', accepted: true)))->toBeTrue()
            ->and($optedOut->refresh()->opted_out_at)->toBeNull();

        withoutAddressStub();
        $alone = Subscriber::query()->create(['email' => 'bob@gmail.com', 'opted_out_at' => now()]);

        expect(app(OptInAction::class)->execute($alone, new ConsentContext('settings', accepted: true)))->toBeTrue()
            ->and(app(OptInAction::class)->execute($alone, new ConsentContext('settings', accepted: true)))->toBeFalse();
    });

    it('tries again when another opt-in of the inbox meets it over rows both opted out', function (Closure $optIn): void {
        $list = CampaignList::factory()->create();
        $person = subscriberOn([$list], ['email' => 'ann.lee@gmail.com', 'opted_out_at' => now()]);
        $other = subscriberOn([$list], ['email' => 'annlee@gmail.com', 'opted_out_at' => now()]);
        $met = 0;
        DB::beforeExecuting(function (string $query, array $bindings) use (&$met, $other): void {
            if ($met === 0 && str_starts_with($query, 'update "campaign_subscribers" set "opted_out_at"') && in_array($other->id, $bindings, true)) {
                $met++;

                throw new QueryException('testing', $query, $bindings, new PDOException('Deadlock found when trying to get lock'));
            }
        });

        $optIn($person, $list);

        expect($met)->toBe(1)
            ->and($person->refresh()->opted_out_at)->toBeNull()
            ->and($other->refresh()->opted_out_at)->toBeNull()
            ->and(ConsentRecord::query()->where('action', ConsentAction::OptIn)->count())->toBe(2);
    })->with([
        'the switch' => [fn (Subscriber $person) => app(OptInAction::class)->execute($person, new ConsentContext('settings', accepted: true))],
        'a sign-up' => [fn (Subscriber $person, CampaignList $list) => app(SubscribeAction::class)->execute($person, $list, new ConsentContext('newsletter', accepted: true))],
        'a confirmation' => [fn (Subscriber $person) => app(ConfirmSubscriptionAction::class)->execute(Subscription::factory()->for($person)->for(CampaignList::factory()->doubleOptIn()->create(), 'list')->pending()->create(), new ConsentContext(ConfirmSubscriptionAction::PAGE))],
    ]);

    it('waits on no row another sign-up of the inbox holds', function (): void {
        useDatabase('mysql');
        config()->set('database.connections.other', config('database.connections.mysql'));
        $list = CampaignList::factory()->create();
        $here = subscriberOn([$list], ['email' => 'ann.lee@gmail.com']);
        $there = subscriberOn([$list], ['email' => 'annlee@gmail.com']);
        DB::statement('set session innodb_lock_wait_timeout = 1');

        // The other sign-up, half way: its own row written and not committed.
        DB::connection('other')->beginTransaction();
        DB::connection('other')->table('campaign_subscribers')->where('id', $there->id)->update(['last_active_at' => now()]);

        try {
            expect(app(OptInAction::class)->execute($here, new ConsentContext('newsletter', accepted: true)))->toBeFalse();
        } finally {
            DB::connection('other')->rollBack();
            DB::purge('other');
        }
    });
});

describe('a sign-up whose address nobody has proved', function (): void {
    beforeEach(function (): void {
        $this->list = CampaignList::factory()->dynamic()->create(['key' => 'members']);
        config()->set('campaigns.list_sources', ['members' => ConfirmedMembers::class]);
    });

    $signUp = fn (string $email): Member => Member::withCampaignConsent(
        new ConsentContext('registration', noticeVersion: '2026-01', accepted: true),
        fn (): Member => Member::query()->create(['email' => $email]),
    );

    it('lifts nobody else\'s opt-out until the record can join, then only the ones from before it', function (string $driver) use ($signUp): void {
        useDatabase($driver);
        CampaignList::query()->delete();
        CampaignList::factory()->dynamic()->create(['key' => 'members']);
        $this->travelTo(now()->startOfSecond());
        $news = CampaignList::factory()->create();
        $optedOut = subscriberOn([$news], ['email' => 'ann.lee@gmail.com', 'opted_out_at' => now()->subYear()]);

        $member = $signUp('annlee+1@gmail.com');

        expect($optedOut->refresh()->opted_out_at)->not->toBeNull()
            ->and(ConsentRecord::query()->where('action', ConsentAction::Subscribe)->sole()->meta)->toBe([OptInAction::UNPROVEN => true]);

        // Someone else of the inbox opts out between the two.
        $this->travel(1)->hour();
        $later = subscriberOn([$news], ['email' => 'annlee+2@gmail.com']);
        app(OptOutAction::class)->execute($later, new ConsentContext('unsubscribe_page'));
        $this->travel(1)->hour();
        $member->update(['email_verified_at' => now()]);

        expect($optedOut->refresh()->opted_out_at)->toBeNull()
            ->and($later->refresh()->opted_out_at)->not->toBeNull()
            ->and(ConsentRecord::query()->where('action', ConsentAction::OptIn)->sole())
            ->subscriber_id->toBe($optedOut->id)->source->toBe('registration')->notice_version->toBe('2026-01')
            ->meta->toBe(['through' => Subscriber::findFor($member)?->id]);
    })->with('databases');

    it('keeps the choice through a change of address before it is proved, but not an opt-out from after it', function (string $driver) use ($signUp): void {
        useDatabase($driver);
        CampaignList::query()->delete();
        CampaignList::factory()->dynamic()->create(['key' => 'members']);
        $this->travelTo(now()->startOfSecond());
        Subscriber::factory()->create(['email' => 'ann.lee@gmail.com', 'opted_out_at' => now()->subYear()]);
        Subscriber::factory()->create(['email' => 'bob.lee@gmail.com', 'opted_out_at' => now()->subYear()]);
        $ann = $signUp('annlee@gmail.com');
        $bob = $signUp('boblee@gmail.com');

        $this->travel(1)->hour();
        app(OptOutAction::class)->execute(Subscriber::forEmail('bob.lee+2@gmail.com'), new ConsentContext('unsubscribe_page'));
        $this->travel(1)->hour();
        $ann->update(['email' => 'ann@company.io']);
        $bob->update(['email' => 'bob@company.io']);
        $ann->update(['email_verified_at' => now()]);
        $bob->update(['email_verified_at' => now()]);

        expect(Subscriber::findFor($ann))->email->toBe('ann@company.io')->isMailable()->toBeTrue()
            ->and(Subscriber::findFor($bob))->email->toBe('bob@company.io')->isMailable()->toBeFalse();
    })->with('databases');

    it('lifts nothing once the person opted out again, or for a box left unticked', function () use ($signUp): void {
        $optedOut = Subscriber::factory()->optedOut()->create(['email' => 'ann.lee@gmail.com']);
        $member = $signUp('annlee+1@gmail.com');
        app(OptOutAction::class)->execute(Subscriber::findFor($member), new ConsentContext('unsubscribe_page'));
        $member->update(['email_verified_at' => now()]);

        $declined = Member::withCampaignConsent(new ConsentContext('registration', accepted: false), fn (): Member => Member::query()->create(['email' => 'annlee+2@gmail.com']));
        $declined->update(['email_verified_at' => now()]);

        expect($optedOut->refresh()->opted_out_at)->not->toBeNull()
            ->and(ConsentRecord::query()->where('action', ConsentAction::OptIn)->count())->toBe(0);
    });

    it('lifts them at once when the record can join as it is made', function () use ($signUp): void {
        config()->set('campaigns.list_sources', ['members' => MemberList::class]);
        $optedOut = Subscriber::factory()->optedOut()->create(['email' => 'ann.lee@gmail.com']);

        $signUp('annlee+1@gmail.com');

        expect($optedOut->refresh()->opted_out_at)->toBeNull();
    });
});

describe('a change of address', function (): void {
    it('takes an opt-out of another address of the inbox with the person', function (string $driver, ?string $existing): void {
        useDatabase($driver);
        $list = CampaignList::factory()->create();
        $person = subscriberOn([$list], ['email' => 'annlee@gmail.com', 'name' => 'Ann']);
        Subscriber::factory()->optedOut()->create(['email' => 'ann.lee@gmail.com']);
        $existing === null || Subscriber::factory()->create(['email' => $existing, 'name' => null]);

        $told = [];
        Event::listen(SubscriberUnsubscribedEvent::class, function (SubscriberUnsubscribedEvent $event) use (&$told): void {
            $told[] = [$event->subscriber->id, $event->subscriber->email];
        });
        $moved = app(ChangeEmailAction::class)->execute($person, 'ann@company.io', new ConsentContext('settings'));

        // The row that holds them now, which a queued listener finds later.
        expect($told)->toBe([[$moved->id, 'ann@company.io']]);

        expect($moved->refresh())->email->toBe('ann@company.io')->name->toBe('Ann')->opted_out_at->not->toBeNull()
            ->and($moved->isMailable())->toBeFalse()
            ->and(ConsentRecord::query()->where('subscriber_id', $moved->id)->where('action', ConsentAction::OptOut)->sole())
            ->source->toBe('settings')->meta->toBe(['shared_inbox' => true]);

        // Their own new consent, for the address they hold now.
        app(OptInAction::class)->execute($moved, new ConsentContext('settings', accepted: true));
        expect($moved->refresh()->isMailable())->toBeTrue();
    })->with('databases')->with(['a new address' => null, 'one that has a row' => 'ann@company.io']);

    it('leaves a block of another address behind, and changes nothing within the inbox', function (): void {
        $list = CampaignList::factory()->create();
        $blocked = subscriberOn([$list], ['email' => 'annlee@gmail.com']);
        Subscriber::factory()->blocked(BlockReason::HardBounce)->create(['email' => 'ann.lee@gmail.com']);
        $within = subscriberOn([$list], ['email' => 'boblee@gmail.com']);
        Subscriber::factory()->optedOut()->create(['email' => 'bob.lee@gmail.com']);

        expect(app(ChangeEmailAction::class)->execute($blocked, 'ann@company.io', new ConsentContext('settings'))->refresh()->isMailable())->toBeTrue()
            ->and(app(ChangeEmailAction::class)->execute($within, 'boblee+new@gmail.com', new ConsentContext('settings'))->refresh())
            ->opted_out_at->toBeNull()->isMailable()->toBeFalse()
            ->and(ConsentRecord::query()->where('action', ConsentAction::OptOut)->count())->toBe(0);
    });

    it('changes as before in an app that hasn\'t run the 1.1 migration', function (): void {
        withoutAddressStub();
        $person = Subscriber::query()->create(['email' => 'annlee@gmail.com']);
        Subscriber::query()->create(['email' => 'ann.lee@gmail.com', 'opted_out_at' => now()]);

        expect(app(ChangeEmailAction::class)->execute($person->refresh(), 'ann@company.io', new ConsentContext('settings'))->refresh()->opted_out_at)->toBeNull();
    });
});

it('never takes a database error for a reason an address can\'t change', function (): void {
    CampaignList::factory()->dynamic()->create(['key' => 'members']);
    $member = Member::query()->create(['email' => 'annlee@gmail.com']);
    Exceptions::fake();
    $failed = false;
    DB::beforeExecuting(function (string $query, array $bindings) use (&$failed): void {
        if (! $failed && str_contains($query, '"inbox" = ?') && str_contains($query, 'exists')) {
            $failed = true;

            throw new QueryException('testing', $query, $bindings, new PDOException('Query execution was interrupted'));
        }
    });

    $member->update(['email' => 'ann@company.io']);

    // Reported, and the person left as they were for the next sync.
    Exceptions::assertReported(fn (CampaignsException $exception): bool => str_contains($exception->getMessage(), 'couldn\'t be synced') && ! str_contains($exception->getMessage(), 'annlee'));
    expect($failed)->toBeTrue()
        ->and(Subscriber::findFor($member)?->subscriptions()->sole()->status)->toBe(SubscriptionStatus::Subscribed);
});

it('names nobody in an error while it reads who shares an inbox', function (): void {
    $person = Subscriber::factory()->create(['email' => 'annlee@gmail.com']);
    Subscriber::query()->whereKey($person->id)->toBase()->update(['address_checked_at' => null]);
    DB::beforeExecuting(function (string $query, array $bindings): void {
        if (in_array('annlee@gmail.com', $bindings, true)) {
            throw new QueryException('testing', $query, $bindings, new PDOException('The connection was lost.'));
        }
    });
    $unnamed = function (DatabaseFailedException $exception): void {
        expect($exception->getMessage())->toContain('who shares a Gmail inbox')->not->toContain('annlee')->and($exception->getPrevious())->toBeNull();
    };

    expect(fn () => $person->isMailable())->toThrow($unnamed)
        ->and(fn () => GmailInboxes::suppression($person))->toThrow($unnamed);
});

it('mails no confirmation to an inbox blocked under another address, and still one that opted out', function (): void {
    config()->set(['campaigns.enabled' => true, 'campaigns.driver' => 'fake']);
    sendFromExample();
    $list = CampaignList::factory()->doubleOptIn()->create();
    $waiting = fn (string $email): Subscription => app(SubscribeAction::class)->execute(Subscriber::forEmail($email), $list, new ConsentContext('newsletter', accepted: true));
    Subscriber::factory()->blocked(BlockReason::Complaint)->create(['email' => 'ann.lee@gmail.com']);
    Subscriber::factory()->optedOut()->create(['email' => 'bob.lee@gmail.com']);

    expect(app(SendConfirmationAction::class)->execute($waiting('annlee@gmail.com')))->toBeFalse()
        ->and(app(SendConfirmationAction::class)->execute($waiting('boblee@gmail.com')))->toBeTrue();

    // Blocked after it was queued.
    Queue::fake();
    $queued = $waiting('cat@gmail.com');
    app(SendConfirmationAction::class)->execute($queued);
    Subscriber::factory()->blocked(BlockReason::Complaint)->create(['email' => 'c.at@gmail.com']);
    app()->call([Queue::pushed(SendConfirmationJob::class)->sole(), 'handle']);

    expect(array_column(fakeDriver()->sent(), 'to'))->toBe(['boblee@gmail.com']);
});

/**
 * Members who confirmed their address.
 */
class ConfirmedMembers extends MemberList
{
    public function isEligible(Model $record): bool
    {
        return $record->getAttribute('email_verified_at') !== null;
    }
}
