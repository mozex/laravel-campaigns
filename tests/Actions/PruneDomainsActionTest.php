<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Mozex\Campaigns\Actions\ForgetSubscriberAction;
use Mozex\Campaigns\Actions\PruneDomainsAction;
use Mozex\Campaigns\DatabaseFailedException;
use Mozex\Campaigns\Models\Domain;
use Mozex\Campaigns\Models\Subscriber;

it('deletes the domains no subscriber is on any more, keeping a suppressed address\'s', function (string $driver): void {
    useDatabase($driver);
    $one = Subscriber::factory()->create(['email' => 'mia@family.io']);
    $blocked = Subscriber::factory()->blocked()->create(['email' => 'sam@company.io']);
    Subscriber::factory()->create(['email' => 'lee@company.io']);
    Domain::factory()->create(['domain' => 'family.io']);
    Domain::factory()->create(['domain' => 'company.io']);

    expect(app(PruneDomainsAction::class)->execute())->toBe(0);

    app(ForgetSubscriberAction::class)->execute($one);
    app(ForgetSubscriberAction::class)->execute($blocked);

    expect(Artisan::call('campaigns:prune'))->toBe(0)
        ->and(Artisan::output())->toContain('and 1 domains no subscriber is on.')
        ->and(Domain::query()->pluck('domain')->all())->toBe(['company.io'])
        ->and($blocked->refresh())->domain->toBe('company.io');
})->with('databases');

it('deletes nothing while a subscriber from before the migration has no domain in its row', function (): void {
    $older = Subscriber::factory()->create(['email' => 'mia@company.io']);
    Subscriber::query()->whereKey($older->id)->toBase()->update(['domain' => null]);
    Domain::factory()->create(['domain' => 'company.io']);
    Domain::factory()->create(['domain' => 'gone.io']);

    expect(app(PruneDomainsAction::class)->execute())->toBe(0);

    // One the check has read, whose address has no domain to look up, holds
    // nothing back.
    Subscriber::query()->whereKey($older->id)->toBase()->update(['domain' => 'company.io']);
    $odd = Subscriber::factory()->create(['email' => 'x@[192.0.2.1]']);
    Subscriber::query()->whereKey($odd->id)->toBase()->update(['address_rules' => 1]);

    expect(app(PruneDomainsAction::class)->execute())->toBe(1)
        ->and(Domain::query()->pluck('domain')->all())->toBe(['company.io']);
});

it('names no domain when the database refuses the prune', function (): void {
    Domain::factory()->create(['domain' => 'smith-family.io']);
    DB::connection()->beforeExecuting(function (string $query, array $bindings): void {
        if (str_contains($query, 'campaign_subscribers') && in_array('smith-family.io', $bindings, true)) {
            throw new PDOException('SQLSTATE[HY000]: gone away (SQL: ... in (smith-family.io))');
        }
    });

    expect(fn () => Artisan::call('campaigns:prune'))->toThrow(function (DatabaseFailedException $exception): void {
        expect($exception->getMessage())->toContain('pruning the domains')->not->toContain('smith-family.io')
            ->and($exception->getPrevious())->toBeNull();
    });
});

it('walks more domains than it reads at a time', function (): void {
    Domain::factory()->count(501)->create();
    Subscriber::factory()->create(['email' => 'mia@company.io']);
    Domain::factory()->create(['domain' => 'company.io']);

    expect(app(PruneDomainsAction::class)->execute())->toBe(501)
        ->and(Domain::query()->pluck('domain')->all())->toBe(['company.io']);
});
