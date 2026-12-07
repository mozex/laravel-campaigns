<?php

declare(strict_types=1);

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
    'in another case' => ['Ana.Silva', null],
    'a name starting like the address' => ['Ana Silva', 'Ana'],
    'a single word' => ['Ana', 'Ana'],
    'blank' => ['   ', null],
]);

it('refuses a sign-in guard whose provider isn\'t Eloquent', function (): void {
    config()->set('auth.providers.users', ['driver' => 'database', 'table' => 'members']);

    expect(fn () => (new AccountList)->query())->toThrow(CampaignsException::class, 'campaigns.oauth.guard');
});
