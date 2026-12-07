<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Exceptions;
use Mozex\Campaigns\Contracts\Lists\LeavesStaticLists;
use Mozex\Campaigns\Enums\ConsentBasis;
use Mozex\Campaigns\Enums\SubscriptionStatus;
use Mozex\Campaigns\Facades\Campaigns;
use Mozex\Campaigns\Lists\AccountList;
use Mozex\Campaigns\Models\Subscriber;
use Mozex\Campaigns\Models\Subscription;
use Mozex\Campaigns\Support\ConsentContext;
use Mozex\Campaigns\Tests\Fixtures\Lists\Account;
use Mozex\Campaigns\Tests\Fixtures\Member;
use Mozex\Campaigns\Tests\Fixtures\MemberList;

/**
 * Accounts opened since the launch, read through created_at as a date.
 */
class AccountsSinceLaunch extends AccountList
{
    public function isEligible(Model $record): bool
    {
        return parent::isEligible($record) && ! $record->getAttribute('created_at')->lessThan('2026-01-01');
    }
}

/**
 * The same accounts, taken off the newsletter when they stop being eligible.
 */
class AccountsSinceLaunchLeaving extends AccountsSinceLaunch implements LeavesStaticLists
{
    public function leavesStaticLists(Model $record): bool
    {
        return true;
    }
}

/**
 * Members who joined since the launch, read through created_at as a date.
 */
class MembersSinceLaunch extends MemberList
{
    public function isEligible(Model $record): bool
    {
        return parent::isEligible($record) && ! $record->getAttribute('created_at')->lessThan('2026-01-01');
    }
}

beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-06-01 12:00:00', 'UTC'));
});

it('gives list sources the timestamps as dates when a remember-me sign-in and its logout save the account', function (): void {
    config()->set('auth.providers.users.model', Account::class);
    config()->set('campaigns.list_sources', ['accounts' => AccountsSinceLaunch::class]);

    $account = Account::query()->create(['email' => 'ana@example.com', 'email_verified_at' => now()]);
    Exceptions::fake();

    // Laravel saves the new remember token with the account's timestamps
    // switched off, at the sign-in and again at the logout.
    Auth::guard('web')->login($account, remember: true);
    $token = $account->fresh()?->getRememberToken();
    Auth::guard('web')->logout();

    Exceptions::assertNothingReported();

    expect($token)->toBeString()
        ->and($account->fresh()?->getRememberToken())->toBeString()->not->toBe($token)
        ->and($account->timestamps)->toBeTrue()
        ->and(Subscriber::findFor($account)?->subscriptions()->sole()->status)->toBe(SubscriptionStatus::Subscribed);
});

it('gives a source that leaves static lists the timestamps as dates when the sign-in and logout save the account', function (): void {
    config()->set('auth.providers.users.model', Account::class);
    config()->set('campaigns.list_sources', ['accounts' => AccountsSinceLaunchLeaving::class]);

    $account = Account::query()->create(['email' => 'ana@example.com', 'email_verified_at' => now()]);
    Exceptions::fake();

    Auth::guard('web')->login($account, remember: true);
    Auth::guard('web')->logout();

    Exceptions::assertNothingReported();

    expect(Subscriber::findFor($account)?->subscriptions()->sole()->status)->toBe(SubscriptionStatus::Subscribed);
});

it('gives list sources the timestamps as dates when a remember-me sign-in saves the account under a consent context', function (): void {
    config()->set('auth.providers.users.model', Account::class);
    config()->set('campaigns.list_sources', ['accounts' => AccountsSinceLaunch::class]);

    $account = Account::query()->create(['email' => 'ana@example.com', 'email_verified_at' => now()]);
    Exceptions::fake();

    // A registration that signs the new account in inside its context.
    Account::withCampaignConsent(new ConsentContext('registration'), fn () => Auth::guard('web')->login($account, remember: true));

    Exceptions::assertNothingReported();

    expect($account->fresh()?->getRememberToken())->toBeString()
        ->and(Subscriber::findFor($account)?->subscriptions()->sole()->status)->toBe(SubscriptionStatus::Subscribed);
});

it('gives list sources the timestamps as dates in a save under withoutTimestamps(), and dates the join by them', function (): void {
    config()->set('campaigns.list_sources', ['members' => MembersSinceLaunch::class]);
    $list = Campaigns::list('members');
    $this->travel(1)->days();

    $member = Member::withoutEvents(fn (): Member => Member::query()->create(['email' => 'jane@example.com']));
    Exceptions::fake();

    Member::withoutTimestamps(fn (): bool => $member->update(['name' => 'Jane Doe']));

    Exceptions::assertNothingReported();

    // Created after its list, so it was offered the choice: the list's own
    // basis, never the legacy one of a record older than its list.
    expect(Subscription::query()->where('subscriber_id', Subscriber::findFor($member)?->id)->sole())
        ->status->toBe(SubscriptionStatus::Subscribed)
        ->source->toBe('sync')
        ->basis->toBe($list->default_basis)->not->toBe(ConsentBasis::Legacy);
});

it('dates the join by both dates when every model\'s timestamps are off', function (): void {
    $list = Campaigns::list('members');
    $this->travel(9)->days();

    $member = Member::withoutEvents(fn (): Member => Member::query()->create(['email' => 'jane@example.com']));
    Exceptions::fake();

    // A date written in another format compares wrongly as a string: the
    // list's own date has to be read as a date too.
    Carbon::setToStringFormat('jS \o\f F, Y');

    try {
        Model::withoutTimestamps(fn (): bool => $member->update(['name' => 'Jane Doe']));
    } finally {
        Carbon::resetToStringFormat();
    }

    Exceptions::assertNothingReported();

    expect(Subscription::query()->where('subscriber_id', Subscriber::findFor($member)?->id)->sole())
        ->source->toBe('sync')
        ->basis->toBe($list->default_basis)->not->toBe(ConsentBasis::Legacy);
});
