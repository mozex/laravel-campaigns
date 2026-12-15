<?php

declare(strict_types=1);

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Mozex\Campaigns\Actions\CreateCampaignAction;
use Mozex\Campaigns\Actions\FreezeReportAction;
use Mozex\Campaigns\Content\EmailSource;
use Mozex\Campaigns\DatabaseFailedException;
use Mozex\Campaigns\Enums\CampaignStatus;
use Mozex\Campaigns\Enums\Rights;
use Mozex\Campaigns\Jobs\FreezeCampaignJob;
use Mozex\Campaigns\Jobs\RunChecksJob;
use Mozex\Campaigns\Jobs\SendMessageJob;
use Mozex\Campaigns\Mcp\Tools\CampaignsTool;
use Mozex\Campaigns\Mcp\Tools\ForecastCampaignTool;
use Mozex\Campaigns\Mcp\Tools\GetCampaignReportTool;
use Mozex\Campaigns\Mcp\Tools\GetCheckResultsTool;
use Mozex\Campaigns\Mcp\Tools\PreviewAudienceTool;
use Mozex\Campaigns\Mcp\Tools\RunChecksTool;
use Mozex\Campaigns\Mcp\Tools\StartCampaignTool;
use Mozex\Campaigns\Models\Campaign;
use Mozex\Campaigns\Models\CampaignList;
use Mozex\Campaigns\Models\Domain;
use Mozex\Campaigns\Models\Subscriber;
use Mozex\Campaigns\Models\Subscription;
use Mozex\Campaigns\Reports\CampaignReport;
use Mozex\Campaigns\Reports\ReportSummary;
use Mozex\Campaigns\Sending\Drivers\DriverManager;
use Mozex\Campaigns\Sending\Drivers\FakeSendOnlyDriver;

beforeEach(function (): void {
    sendFromExample();
    config(['campaigns.driver' => 'fake', 'campaigns.enabled' => true, 'campaigns.addresses.rates.reasons.our_own' => 30]);
    Domain::factory()->create(['domain' => 'company.io']);
});

/**
 * A draft to a list of its own: so many readers mail has reached, and so
 * many nothing is known of but the facts given.
 *
 * @param  array<string, mixed>  $facts
 */
function forecastDraft(string $key, int $proven, int $others, array $facts = []): Campaign
{
    $list = CampaignList::factory()->create(['key' => "{$key}-readers"]);
    $rows = [];

    foreach (range(1, $proven + $others) as $i) {
        $rows[] = [
            'email' => "{$key}-{$i}@company.io",
            'domain' => 'company.io',
            'address_state' => 'pass',
            'address_reasons' => '[]',
            'address_checked_at' => now(),
            'proven_at' => $i <= $proven ? now()->subWeek() : null,
            'created_at' => now(),
            'updated_at' => now(),
            ...$i <= $proven ? [] : $facts,
        ];
    }

    foreach (array_chunk($rows, 500) as $chunk) {
        Subscriber::query()->insert($chunk);
    }

    Subscription::query()->insert(Subscriber::query()->where('email', 'like', "{$key}-%")->pluck('id')->map(fn (int $id): array => [
        'list_id' => $list->id, 'subscriber_id' => $id, 'status' => 'subscribed', 'basis' => 'consent', 'source' => 'test', 'subscribed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ])->all());

    return app(CreateCampaignAction::class)->execute($key, ucfirst($key), EmailSource::template('starter'), ['lists' => ["{$key}-readers"]])->campaign;
}

/**
 * @param  class-string  $tool
 * @param  array<string, mixed>  $arguments
 * @return array<string, mixed>
 */
function forecastAnswer(string $tool, array $arguments): array
{
    return structuredContent(agent()->tool($tool, $arguments)->assertOk()->assertHasNoErrors());
}

/**
 * The campaign's list_health check, run as its queued job runs it.
 *
 * @return array<string, mixed>
 */
function listHealthCheck(string $key): array
{
    Http::fake();
    Queue::fake([RunChecksJob::class]);
    agent()->tool(RunChecksTool::class, ['campaign' => $key])->assertOk();
    app()->call([Queue::pushed(RunChecksJob::class)->sole(), 'handle']);

    return collect(forecastAnswer(GetCheckResultsTool::class, ['campaign' => $key])['checks'])->firstOrFail('check', 'list_health');
}

it('forecasts a draft campaign, and lists not on a campaign yet, with where the bounces come from and what would lower the chance', function (string $driver): void {
    useDatabase($driver);
    Domain::query()->firstOrCreate(['domain' => 'company.io'], Domain::factory()->raw(['domain' => 'company.io']));
    forecastDraft('march', proven: 300, others: 100, facts: ['address_state' => 'warn', 'address_reasons' => '["gibberish"]']);

    $answer = structuredContent(agent(Rights::Read)->tool(ForecastCampaignTool::class, ['campaign' => 'march'])->assertOk()->assertHasNoErrors());

    expect($answer['forecast'])->toMatchArray(['recipients' => 400, 'expected_hard_bounces' => 43.5, 'pause_chance' => 100, 'likely_to_pause' => true, 'may_pause' => true, 'unchecked' => 0, 'on_dead_domains' => 0, 'domains_due' => 0])
        ->and($answer['forecast']['warning'])->toStartWith('Hard bounces are likely to pause it (a chance of about 100%)')
        ->and($answer['by_verdict'])->toMatchArray(['proven' => 300, 'risky' => 100])
        ->and($answer['groups'])->toHaveCount(2)
        ->and($answer['groups'][0])->toMatchArray(['provider' => null, 'verdict' => 'risky', 'reason' => 'gibberish', 'people' => 100, 'expected_hard_bounces' => 42, 'rate' => 42])
        ->and($answer['groups'][1])->toMatchArray(['provider' => 'other', 'verdict' => 'proven', 'reason' => null, 'people' => 300, 'expected_hard_bounces' => 1.5])
        ->and($answer['advice'])->toHaveCount(1)
        ->and($answer['advice'][0])->toMatchArray(['leave_out' => [['provider' => null, 'verdict' => 'risky']], 'people' => 100, 'recipients' => 300, 'expected_hard_bounces' => 1.5])
        ->and($answer['advice'][0]['pause_chance'])->toBeLessThan(5)
        ->and(json_encode($answer))->not->toContain('company.io');

    $lists = forecastAnswer(ForecastCampaignTool::class, ['lists' => ['march-readers']]);
    expect($lists)->toBe($answer);

    // A campaign's own limits and pace are its forecast's.
    Campaign::forKey('march')->forceFill(['thresholds' => ['hard_bounce_rate' => 90, 'early_hard_bounces' => 500, 'early_hard_bounce_rate' => 99], 'pace' => ['first_day' => 1000]])->save();
    config(['campaigns.stop_loss.hard_bounce_rate' => 90, 'campaigns.stop_loss.early_hard_bounces' => 500, 'campaigns.stop_loss.early_hard_bounce_rate' => 99]);
    expect(forecastAnswer(ForecastCampaignTool::class, ['campaign' => 'march']))->advice->toBe([])
        ->forecast->toMatchArray(['pause_chance' => 0, 'days' => 1, 'warning' => null]);
})->with('databases');

it('refuses a forecast of a campaign that has started, and its preview holds none', function (): void {
    forecastDraft('march', proven: 5, others: 0)->forceFill(['status' => CampaignStatus::Sending])->save();

    agent(Rights::Read)->tool(ForecastCampaignTool::class, ['campaign' => 'march'])->assertHasErrors(['The campaign has started']);
    agent(Rights::Read)->tool(ForecastCampaignTool::class, [])->assertHasErrors(['campaign']);

    expect(forecastAnswer(PreviewAudienceTool::class, ['campaign' => 'march']))->forecast->toBeNull()->by_verdict->toMatchArray(['proven' => 5]);
});

it('previews an audience with its verdicts and its forecast', function (): void {
    forecastDraft('march', proven: 10, others: 390, facts: ['address_state' => 'warn', 'address_reasons' => '["our_own"]']);
    $preview = forecastAnswer(PreviewAudienceTool::class, ['campaign' => 'march']);

    expect($preview['by_verdict'])->toBe(['proven' => 10, 'likely' => 0, 'unknown' => 0, 'risky' => 390, 'undeliverable' => 0, 'unchecked' => 0])
        ->and($preview['forecast'])->toBe(forecastAnswer(ForecastCampaignTool::class, ['campaign' => 'march'])['forecast'])
        ->and($preview['forecast']['expected_hard_bounces'])->toBe(117.1);
});

describe('a start', function (): void {
    beforeEach(fn () => Queue::fake([FreezeCampaignJob::class, SendMessageJob::class]));

    it('warns of hard bounces that may pause it, and only then', function (): void {
        forecastDraft('march', proven: 100, others: 100, facts: ['address_state' => 'warn', 'address_reasons' => '["gibberish"]']);
        forecastDraft('april', proven: 200, others: 0);
        $forecast = forecastAnswer(PreviewAudienceTool::class, ['campaign' => 'march'])['forecast'];

        expect(forecastAnswer(StartCampaignTool::class, ['key' => 'march', 'recipients' => 200])['warnings'])->toBe([$forecast['warning']])
            ->and(forecastAnswer(StartCampaignTool::class, ['key' => 'april', 'recipients' => 200])['warnings'])->toBe([]);
    });

    it('is made whether or not it can be forecast, and says which', function (): void {
        Exceptions::fake();
        $campaign = forecastDraft('march', proven: 1, others: 0);
        $hurried = new class extends StartCampaignTool
        {
            protected const FORECAST_SECONDS = 0;

            public function warned(Campaign $campaign): ?string
            {
                return self::forecastWarning($campaign);
            }
        };

        expect($hurried->warned($campaign))->toBeNull()
            ->and($hurried->warned($campaign->forceFill(['status' => CampaignStatus::Starting])))->toContain('weren\'t forecast again here');

        Schema::drop('campaign_domains');
        $warnings = forecastAnswer(StartCampaignTool::class, ['key' => 'march', 'recipients' => 1])['warnings'];

        expect($warnings)->toBe(['Its hard bounces couldn\'t be forecast (QueryException): go by the forecast preview_audience gave before the start.'])
            ->and(Campaign::forKey('march')->status)->toBe(CampaignStatus::Starting);
        Exceptions::assertReported(fn (DatabaseFailedException $exception): bool => ! str_contains($exception->getMessage(), 'company.io') && $exception->getPrevious() === null);
    });
});

describe('the list_health check', function (): void {
    it('passes a campaign whose hard bounces won\'t pause it and fails one whose may', function (): void {
        forecastDraft('march', proven: 200, others: 0);
        forecastDraft('april', proven: 100, others: 100, facts: ['address_state' => 'warn', 'address_reasons' => '["gibberish"]']);

        expect(listHealthCheck('march'))->status->toBe('passed')->message->toStartWith('1.0 of its 200 emails are expected to bounce hard, with a chance of about 0%')
            ->and(listHealthCheck('april'))->status->toBe('failed')->message->toBe(forecastAnswer(PreviewAudienceTool::class, ['campaign' => 'april'])['forecast']['warning']);
    });

    it('is skipped where nobody can tell', function (): void {
        $skipped = fn (string $key): array => [listHealthCheck($key)['status'], listHealthCheck($key)['message']];
        Exceptions::fake();

        forecastDraft('unread', proven: 0, others: 400, facts: ['address_checked_at' => null]);
        expect($skipped('unread'))->sequence('skipped', fn ($message) => $message->toContain('can\'t be told', 'check_addresses'));

        forecastDraft('nowhere', proven: 1, others: 0)->forceFill(['target_lists' => null])->save();
        expect($skipped('nowhere'))->toBe(['skipped', 'It has no lists yet, so nobody to judge.']);

        forecastDraft('sent', proven: 1, others: 0)->forceFill(['status' => CampaignStatus::Sending])->save();
        expect($skipped('sent'))->sequence('skipped', fn ($message) => $message->toStartWith('It has started'));

        forecastDraft('dropped', proven: 1, others: 0)->forceFill(['audience' => ['audience' => ['name' => 'gone', 'parameters' => []]]])->save();
        $revision = Campaign::forKey('dropped')->currentRevision()->firstOrFail();
        $revision->forceFill(['check_results' => ['status' => 'queued', 'run' => 'r', 'queued_at' => now()->toIso8601String()]])->save();
        Http::fake();
        app()->call([new RunChecksJob($revision->id, 'r', null, true, Campaign::forKey('dropped')->id), 'handle']);
        expect(collect($revision->refresh()->check_results['checks'])->firstWhere('check', 'list_health'))->status->toBe('skipped')->message->toContain('gone');

        app(DriverManager::class)->swap('fake', new FakeSendOnlyDriver);
        forecastDraft('deaf', proven: 200, others: 0);
        expect($skipped('deaf'))->sequence('skipped', fn ($message) => $message->toContain('driver hears of few bounces'));

        forecastDraft('broken', proven: 1, others: 0);
        Schema::drop('campaign_domains');
        expect($skipped('broken'))->toBe(['skipped', 'Its recipients couldn\'t be read.']);
        Exceptions::assertReported(fn (DatabaseFailedException $exception): bool => ! str_contains($exception->getMessage(), 'company.io'));
    });

    it('is left out of a template\'s checks, and of a job queued before the check was there', function (): void {
        $campaign = forecastDraft('march', proven: 1, others: 0);
        $revision = $campaign->currentRevision()->firstOrFail();
        $revision->forceFill(['check_results' => ['status' => 'queued', 'run' => 'r', 'queued_at' => now()->toIso8601String()]])->save();

        // As an earlier version left it on the queue, without the property.
        $job = (new ReflectionClass(RunChecksJob::class))->newInstanceWithoutConstructor();

        foreach (['revisionId' => $revision->id, 'run' => 'r', 'locales' => null, 'clickTracking' => true] as $property => $value) {
            $job->{$property} = $value;
        }

        Http::fake();
        app()->call([$job, 'handle']);

        expect(array_column((array) ($revision->refresh()->check_results['checks'] ?? []), 'check'))->toContain('links')->not->toContain('list_health');
    });
});

describe('the report', function (): void {
    it('shows the hard bounces expected of each group beside those that came', function (string $driver): void {
        useDatabase($driver);
        $campaign = Campaign::factory()->create(['key' => 'march', 'status' => CampaignStatus::Completed, 'started_at' => now()->subDays(3), 'completed_at' => now()->subDay()]);
        $yahoo = ['risk_group' => 'yahoo:unknown', 'bounce_risk' => 1170, 'reads_back' => true];
        sends($campaign, 35, $yahoo);
        sends($campaign, 5, [...$yahoo, ...hardBounce()]);
        sends($campaign, 10, ['risk_group' => 'risky:gibberish', 'bounce_risk' => 4200, 'reads_back' => true]);
        sends($campaign, 3, ['risk_group' => 'risky:dead_once', 'bounce_risk' => null, 'reads_back' => true]);
        // Never sent, or through a driver that would hear of no bounce.
        sends($campaign, 20, [...$yahoo, 'status' => 'skipped', 'sent_at' => null, 'delivered_at' => null]);
        sends($campaign, 20, [...$yahoo, 'reads_back' => false]);

        $expected = [
            ['provider' => 'yahoo', 'verdict' => 'unknown', 'reason' => null, 'sends' => 40, 'expected_hard_bounces' => 4.7, 'hard_bounces' => 5],
            ['provider' => null, 'verdict' => 'risky', 'reason' => 'gibberish', 'sends' => 10, 'expected_hard_bounces' => 4.2, 'hard_bounces' => 0],
            ['provider' => null, 'verdict' => 'risky', 'reason' => 'dead_once', 'sends' => 3, 'expected_hard_bounces' => null, 'hard_bounces' => 0],
        ];

        expect(forecastAnswer(GetCampaignReportTool::class, ['key' => 'march']))->bounces_by_group->toBe($expected)->bounce_groups_total->toBe(3);

        app(FreezeReportAction::class)->execute($campaign);
        expect(CampaignReport::for($campaign->refresh())['bounces_by_group'])->toEqual($expected);

        // A report kept before the estimates were.
        $campaign->forceFill(['report' => Arr::except($campaign->report, 'bounces_by_group')])->save();
        expect(forecastAnswer(GetCampaignReportTool::class, ['key' => 'march']))->bounces_by_group->toBeNull()->bounce_groups_total->toBeNull();
    })->with('databases');

    it('shows the largest groups', function (): void {
        $campaign = Campaign::factory()->create(['key' => 'march', 'status' => CampaignStatus::Completed, 'started_at' => now()->subDays(3)]);

        foreach (range(1, ReportSummary::BREAKDOWN + 5) as $n) {
            sends($campaign, $n, ['risk_group' => "risky:our_{$n}", 'bounce_risk' => 100, 'reads_back' => true]);
        }

        expect(forecastAnswer(GetCampaignReportTool::class, ['key' => 'march']))
            ->bounces_by_group->toHaveCount(ReportSummary::BREAKDOWN)
            ->bounces_by_group->{0}->sends->toBe(ReportSummary::BREAKDOWN + 5)
            ->bounce_groups_total->toBe(ReportSummary::BREAKDOWN + 5);
    });
});

it('answers the longest forecast under the limit', function (): void {
    // More reasons than the groups shown, each at its longest, of an app's
    // own checks.
    $reasons = array_map(fn (int $n): string => str_pad("r{$n}_", 32, 'r'), range(1, ForecastCampaignTool::GROUPS + 10));
    config(['campaigns.addresses.rates.reasons' => array_fill_keys($reasons, 60.123)]);
    $campaign = forecastDraft('march', proven: 5, others: 300, facts: ['address_checked_at' => null]);
    $list = CampaignList::query()->sole();

    foreach ($reasons as $n => $reason) {
        subscriberOn([$list], ['email' => "own-{$n}@yahoo.com"])->forceFill(['address_state' => 'warn', 'address_reasons' => [$reason], 'address_checked_at' => now()])->save();
        subscriberOn([$list], ['email' => "new-{$n}@yahoo.com"])->forceFill(['address_state' => 'pass', 'address_reasons' => [], 'address_checked_at' => now()])->save();
        subscriberOn([$list], ['email' => "not-{$n}@yahoo.com"])->forceFill(['address_state' => 'fail', 'address_reasons' => [$reason], 'address_checked_at' => now()])->save();
    }

    $answer = forecastAnswer(ForecastCampaignTool::class, ['campaign' => $campaign->key]);

    expect($answer['groups'])->toHaveCount(ForecastCampaignTool::GROUPS)
        ->and($answer['groups_total'])->toBe(count($reasons) + 4)
        ->and($answer['advice'])->toHaveCount(5)
        ->and(mb_strlen((string) json_encode($answer, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)))->toBeLessThan(CampaignsTool::RESULT_LIMIT / 3);
});
