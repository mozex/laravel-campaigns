<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Mozex\Campaigns\Models\AddressRun;

it('forgets a request no scheduler took in a day, and whom a killed run was about', function (): void {
    $audience = ['lists' => [], 'audience' => ['subscribers' => [1, 2, 3]]];
    $asked = ['requested_at' => now()->subDays(2), 'scope' => AddressRun::AUDIENCE, 'audience' => $audience, 'finished_at' => null];
    AddressRun::factory()->create([...$asked, 'started_at' => null]);
    $killed = AddressRun::factory()->create([...$asked, 'started_at' => now()->subDays(2)]);
    $waiting = AddressRun::factory()->create([...$asked, 'requested_at' => now()->subHour(), 'started_at' => null]);
    $running = AddressRun::factory()->create([...$asked, 'started_at' => now()->subHour()]);
    $daily = AddressRun::factory()->create();

    expect(Artisan::call('campaigns:prune'))->toBe(0)
        ->and(AddressRun::query()->orderBy('id')->pluck('id')->all())->toBe([$killed->id, $waiting->id, $running->id, $daily->id])
        ->and($killed->refresh()->audience)->toBeNull()
        ->and($waiting->refresh()->audience)->toEqual($audience)
        ->and($running->refresh()->audience)->toEqual($audience);
});
