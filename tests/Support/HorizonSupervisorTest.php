<?php

declare(strict_types=1);

use Laravel\Horizon\HorizonServiceProvider;
use Laravel\Horizon\ProvisioningPlan;
use Mozex\Campaigns\Mcp\Tools\OverviewTool;
use Mozex\Campaigns\Support\CampaignsQueue;

/**
 * An app running Horizon: its supervisors, its Redis connections and the
 * campaigns queue's connection, loaded as its config files hold them.
 *
 * @param  array<string, mixed>  $horizon
 * @param  array<string, mixed>  $config
 */
function bootHorizon(array $horizon, array $config = []): void
{
    bootWithConfig([
        'queue.default' => 'redis',
        'queue.connections.redis' => ['driver' => 'redis', 'connection' => 'default', 'queue' => 'default', 'retry_after' => 660],
        'queue.connections.campaigns-redis' => ['driver' => 'redis', 'connection' => 'default', 'queue' => 'campaigns', 'retry_after' => 360],
        'queue.connections.database' => ['driver' => 'database', 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 400],
        'horizon.waits' => ['redis:default' => 60],
        ...$horizon,
        ...$config,
    ], [HorizonServiceProvider::class]);
}

/**
 * The supervisors Horizon would start in an environment, by name.
 *
 * @return array<string, mixed>
 */
function horizonPlan(string $environment = 'production'): array
{
    return ProvisioningPlan::get('host')->parsed[$environment]->all();
}

const OTHER_QUEUES = [
    'horizon.defaults' => ['supervisor-1' => ['connection' => 'redis', 'queue' => ['default', 'mail'], 'maxProcesses' => 4]],
    'horizon.environments' => ['production' => ['supervisor-1' => ['maxProcesses' => 10]], 'local' => ['supervisor-1' => ['maxProcesses' => 2]]],
];

it('adds a supervisor for the queue, in every environment, when none works it', function (): void {
    bootHorizon(OTHER_QUEUES);

    $supervisor = horizonPlan()['campaigns'];

    expect($supervisor->connection)->toBe('redis')
        ->and($supervisor->queue)->toBe('campaigns')
        ->and($supervisor->timeout)->toBe(CampaignsQueue::TIMEOUT)
        ->and($supervisor->maxTries)->toBe(1)
        ->and($supervisor->maxProcesses)->toBe(2)
        ->and(horizonPlan('local'))->toHaveKey('campaigns')
        ->and(horizonPlan()['supervisor-1']->maxProcesses)->toBe(10)
        ->and(config('horizon.waits'))->toBe(['redis:default' => 60, 'redis:campaigns' => CampaignsQueue::RETRY_AFTER]);
});

it('uses the campaigns connection, and keeps a wait threshold the app set', function (): void {
    bootHorizon(OTHER_QUEUES, [
        'campaigns.queue.connection' => 'campaigns-redis',
        'horizon.waits' => ['campaigns-redis:campaigns' => 600],
    ]);

    expect(horizonPlan()['campaigns']->connection)->toBe('campaigns-redis')
        ->and(config('horizon.waits'))->toBe(['campaigns-redis:campaigns' => 600]);
});

it('adds nothing when a supervisor of the app works the queue on that connection', function (array $horizon, array $config): void {
    bootHorizon($horizon, $config);

    expect(config('horizon.defaults.campaigns'))->toBe($horizon['horizon.defaults']['campaigns'] ?? null)
        ->and(collect(horizonPlan())->filter(fn ($supervisor): bool => str_contains((string) $supervisor->queue, 'campaigns')))->toHaveCount(1);
})->with([
    'its own connection, under the defaults, the environments setting processes' => [[
        'horizon.defaults' => [
            'supervisor-1' => ['connection' => 'redis', 'queue' => ['default']],
            'supervisor-6' => ['connection' => 'campaigns-redis', 'queue' => ['campaigns'], 'timeout' => 330],
        ],
        'horizon.environments' => ['production' => ['supervisor-6' => ['maxProcesses' => 2]]],
    ], ['campaigns.queue.connection' => 'campaigns-redis']],
    'named campaigns, under the defaults, on the default connection' => [[
        'horizon.defaults' => ['campaigns' => ['connection' => 'redis', 'queue' => ['campaigns'], 'maxProcesses' => 1]],
        'horizon.environments' => ['production' => ['campaigns' => ['maxProcesses' => 2]]],
    ], []],
    'in one environment only, as a comma list' => [[
        'horizon.defaults' => [],
        'horizon.environments' => ['production' => ['workers' => ['connection' => 'redis', 'queue' => 'default,campaigns']]],
    ], []],
    'with no queue of its own, taking its connection\'s' => [[
        'horizon.defaults' => [],
        'horizon.environments' => ['production' => ['workers' => ['connection' => 'campaigns-redis']]],
    ], ['campaigns.queue.connection' => 'campaigns-redis']],
]);

it('adds nothing off Redis, with a retry_after shorter than the longest jobs, or switched off', function (array $config): void {
    bootHorizon(OTHER_QUEUES, $config);

    expect(horizonPlan())->not->toHaveKey('campaigns')
        ->and(config('horizon.waits'))->toBe(['redis:default' => 60]);
})->with([
    'a database connection' => [['campaigns.queue.connection' => 'database']],
    'retry_after under 360' => [['queue.connections.redis.retry_after' => 90]],
    'switched off' => [['campaigns.queue.horizon' => false]],
]);

it('tells agents when the queue\'s connection hands jobs over before the longest can finish', function (string $connection, ?int $retryAfter, bool $noted): void {
    config()->set('campaigns.queue.connection', $connection);
    config()->set('queue.connections.redis', ['driver' => 'redis', 'retry_after' => $retryAfter]);
    config()->set('queue.connections.database', ['driver' => 'database', 'retry_after' => $retryAfter]);

    $notes = structuredContent(agent()->tool(OverviewTool::class)->assertOk())['sending']['notes'];
    $note = collect($notes)->first(fn (string $note): bool => str_contains($note, 'retry_after'));

    expect($note !== null)->toBe($noted);

    if ($noted) {
        expect($note)->toContain("({$connection})")->toContain('after '.($retryAfter ?? 60).' seconds');
    }
})->with([
    'redis at 90' => ['redis', 90, true],
    'the database at Laravel\'s default' => ['database', null, true],
    'redis at 360' => ['redis', 360, false],
    'sync' => ['sync', null, false],
]);
