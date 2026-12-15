<?php

declare(strict_types=1);

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Artisan;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Enums\SubscriptionStatus;
use Mozex\Campaigns\Lists\AccountList;
use Mozex\Campaigns\Models\Subscriber;
use Mozex\Campaigns\Tests\Fixtures\Lists\Account;
use Mozex\Campaigns\Tests\Fixtures\Lists\PlainAccount;

beforeEach(function (): void {
    config()->set('auth.providers.users.model', Account::class);
    config()->set('campaigns.list_sources', ['accounts' => AccountList::class]);
});

it('lists the sign-in guard\'s accounts, each joining once its address is confirmed', function (): void {
    $account = Account::query()->create(['email' => 'ana@example.com', 'name' => 'Ana Silva']);

    expect(Subscriber::findFor($account))->toBeNull()
        ->and((new AccountList)->query()->getModel())->toBeInstanceOf(Account::class)
        ->and((new AccountList)->name())->toBe('Accounts');

    $account->markEmailAsVerified();
    $subscriber = Subscriber::findFor($account);

    expect($subscriber?->email)->toBe('ana@example.com')
        ->and($subscriber?->name)->toBe('Ana Silva')
        ->and($subscriber?->first_name)->toBe('Ana')
        ->and($subscriber?->subscriptions()->sole()->status)->toBe(SubscriptionStatus::Subscribed);
});

it('takes an account at once when the model doesn\'t confirm addresses', function (): void {
    config()->set('auth.providers.users.model', PlainAccount::class);

    $account = PlainAccount::query()->create(['email' => 'ana@example.com']);

    expect(Subscriber::findFor($account)?->email)->toBe('ana@example.com');
});

it('maps the name, the first name and the language only when the row holds them', function (): void {
    $account = Account::query()->create(['email' => 'ana@example.com', 'name' => '  Ana   Maria Silva ', 'locale' => 'pt_BR']);
    $partial = Account::query()->select(['id', 'email'])->findOrFail($account->id);

    expect((new AccountList)->fields($account))->toBe([
        'email' => 'ana@example.com',
        'name' => 'Ana   Maria Silva',
        'first_name' => 'Ana',
        'locale' => 'pt_BR',
    ])
        ->and((new AccountList)->fields($partial))->toBe(['email' => 'ana@example.com', 'locale' => null]);
});

it('gives no first name when the name is the address\'s local part, as a sign-up fills it in', function (string $name, ?string $first): void {
    $account = Account::query()->create(['email' => 'ana.silva@example.com', 'name' => $name]);

    expect((new AccountList)->fields($account)['first_name'] ?? null)->toBe($first);
})->with([
    'the local part' => ['ana.silva', null],
    'the local part as a person types it' => ['Ana.Silva', 'Ana.Silva'],
    'a name starting like the address' => ['Ana Silva', 'Ana'],
    'a single word' => ['Ana', 'Ana'],
    'an address' => ['ana.silva@example.com', null],
    'blank' => ['   ', null],
]);

it('refuses a sign-in guard whose provider isn\'t Eloquent', function (): void {
    config()->set('auth.providers.users', ['driver' => 'database', 'table' => 'members']);

    expect(fn () => (new AccountList)->query())->toThrow(CampaignsException::class, 'campaigns.accounts.guard');
});

it('reads its own guard, never the sign-in\'s', function (): void {
    bootWithConfig([
        'auth.guards.admin' => ['driver' => 'session', 'provider' => 'admins'],
        'auth.providers.admins' => ['driver' => 'eloquent', 'model' => PlainAccount::class],
        'auth.providers.users.model' => Account::class,
        'campaigns.oauth.guard' => 'admin',
    ]);

    expect((new AccountList)->query()->getModel())->toBeInstanceOf(Account::class);

    config()->set('campaigns.accounts.guard', 'admin');

    expect((new AccountList)->query()->getModel())->toBeInstanceOf(PlainAccount::class);
});

it('keeps the confirmed address while a change waits, never taking another person\'s row', function (): void {
    $stranger = Subscriber::factory()->create(['email' => 'xavier@example.com', 'name' => 'Xavier']);
    $account = Account::query()->create(['email' => 'ana@example.com', 'name' => 'Ana Silva', 'email_verified_at' => now()]);
    $ours = Subscriber::findFor($account);

    // As Fortify's profile update writes it: the address at once, unconfirmed.
    $account->update(['email' => 'xavier@example.com', 'email_verified_at' => null]);
    $whileWaiting = [$ours?->fresh()?->email, $stranger->fresh()?->subscribable_type, $stranger->fresh()?->name];

    $account->update(['email' => 'ana.new@example.com']);
    $afterCorrection = $ours?->fresh()?->email;

    $account->markEmailAsVerified();

    expect($whileWaiting)->toBe(['ana@example.com', null, 'Xavier'])
        ->and($afterCorrection)->toBe('ana@example.com')
        ->and($ours?->fresh()?->email)->toBe('ana.new@example.com')
        ->and($stranger->fresh())->email->toBe('xavier@example.com')->subscribable_type->toBeNull();
});

it('proves a confirmed address at its confirmation, or at a later proof the app adds, never while a change waits', function (): void {
    $this->freezeSecond();
    $account = Account::query()->create(['email' => 'ana@example.com']);
    $account->forceFill(['email_verified_at' => now()->subYear()])->save();

    Artisan::call('campaigns:sync-list', ['list' => 'accounts', '--force' => true]);
    $atConfirmation = [Subscriber::findFor($account)?->proven_at?->toIso8601String(), Subscriber::findFor($account)?->proven_by];

    // A reset sent to the new address while it waits proves nothing about
    // the confirmed one the list keeps.
    config()->set('campaigns.list_sources', ['accounts' => AccountsWithResets::class]);
    $account->forceFill(['email' => 'ana@new.example', 'email_verified_at' => null])->save();
    Artisan::call('campaigns:sync-list', ['list' => 'accounts', '--force' => true]);
    $whileWaiting = Subscriber::findFor($account)?->proven_at?->toIso8601String();

    $account->markEmailAsVerified();
    Artisan::call('campaigns:sync-list', ['list' => 'accounts', '--force' => true]);

    expect($atConfirmation)->toBe([now()->subYear()->toIso8601String(), 'app_record'])
        ->and($whileWaiting)->toBe($atConfirmation[0])
        ->and(Subscriber::findFor($account)?->email)->toBe('ana@new.example')
        ->and(Subscriber::findFor($account)?->proven_at?->toIso8601String())->toBe(now()->toIso8601String());
});

/**
 * Accounts whose last used password reset proves their address: now, as a
 * stand-in for a resets table.
 */
class AccountsWithResets extends AccountList
{
    protected function otherProofAt(Model $record): ?CarbonInterface
    {
        return now();
    }
}
