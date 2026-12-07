<?php

declare(strict_types=1);

use Carbon\CarbonInterface;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Mozex\Campaigns\Campaigns;
use Mozex\Campaigns\Lists\AccountList;
use Mozex\Campaigns\Models\ApiToken;
use Mozex\Campaigns\Models\Subscriber;
use Mozex\Campaigns\Tests\Fixtures\Lists\Account;

beforeEach(function (): void {
    config()->set('auth.providers.users.model', Account::class);
    config()->set('campaigns.list_sources', ['accounts' => AccountList::class]);
});

function signIn(mixed $user): void
{
    event(new Login('web', $user, false));
}

it('counts a sign-in as the person\'s activity, once the sign-in\'s transaction commits', function (): void {
    $this->travelTo('2026-12-07 10:00:00');
    $account = Account::query()->create(['email' => 'ana@example.com', 'email_verified_at' => now()]);
    $this->travelTo('2026-12-08 09:00:00');

    DB::transaction(function () use ($account): void {
        signIn($account);

        expect(Subscriber::findFor($account)?->last_active_at)->toBeNull();
    });

    expect(Subscriber::findFor($account)?->last_active_at?->toDateTimeString())->toBe('2026-12-08 09:00:00');
});

it('ignores a user that feeds no list, or isn\'t a model, and records nothing while switched off', function (): void {
    signIn(ApiToken::factory()->create());
    signIn(new GenericUser(['id' => 1]));

    bootWithConfig(['campaigns.activity.sign_ins' => false, 'auth.providers.users.model' => Account::class, 'campaigns.list_sources' => ['accounts' => AccountList::class]]);
    config()->set('campaigns.list_sources', ['accounts' => AccountList::class]);
    $account = Account::query()->create(['email' => 'ana@example.com', 'email_verified_at' => now()]);
    signIn($account);

    expect(Subscriber::findFor($account)?->last_active_at)->toBeNull();
});

it('reports a failure, never failing the sign-in', function (): void {
    Exceptions::fake();
    $account = Account::query()->create(['email' => 'ana@example.com', 'email_verified_at' => now()]);
    app()->scoped(Campaigns::class, fn (): Campaigns => new class extends Campaigns
    {
        public function recordActivity(Model $record, ?CarbonInterface $at = null): bool
        {
            throw new RuntimeException('The database is gone.');
        }
    });

    signIn($account);

    Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'The database is gone.');
});
