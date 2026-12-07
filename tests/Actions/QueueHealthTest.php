<?php

declare(strict_types=1);

use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Queue\Connectors\ConnectorInterface;
use Illuminate\Queue\NullQueue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Mozex\Campaigns\Actions\PumpCampaignsAction;
use Mozex\Campaigns\Enums\Rights;
use Mozex\Campaigns\Events\CampaignQueueStalledEvent;
use Mozex\Campaigns\Events\QueueStalledEvent;
use Mozex\Campaigns\Mail\CampaignAlertMail;
use Mozex\Campaigns\Mcp\Tools\OverviewTool;
use Mozex\Campaigns\Models\Campaign;
use Mozex\Campaigns\Support\CampaignsQueue;

beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-03-02 12:00:00'));
    config()->set('campaigns.alert_address', 'alerts@example.com');
    config()->set('campaigns.name', 'Example');
});

/**
 * The campaigns queue on the database, its jobs table made as Laravel's own
 * migration makes it.
 */
function onDatabaseQueue(): void
{
    Schema::dropIfExists('jobs');
    Schema::create('jobs', function (Blueprint $table): void {
        $table->id();
        $table->string('queue')->index();
        $table->longText('payload');
        $table->unsignedTinyInteger('attempts');
        $table->unsignedInteger('reserved_at')->nullable();
        $table->unsignedInteger('available_at');
        $table->unsignedInteger('created_at');
    });

    config()->set('queue.connections.campaigns-database', ['driver' => 'database', 'connection' => null, 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 400]);
    config()->set('campaigns.queue.connection', 'campaigns-database');
}

/**
 * Pushes a job onto the database queue as a dispatch does, this many
 * minutes ago.
 */
function queuedMinutesAgo(int $minutes, string $queue = 'campaigns'): void
{
    test()->travel(-$minutes)->minutes();
    Queue::connection('campaigns-database')->pushRaw('{"job":"Example"}', $queue);
    test()->travel($minutes)->minutes();
}

/**
 * The campaigns queue on a Redis connection whose queue answers what the
 * callback returns for the queue it is asked about, as Redis would.
 */
function onRedisAnswering(Closure $answer): void
{
    Queue::extend('redis', fn (): ConnectorInterface => new class($answer) implements ConnectorInterface
    {
        public function __construct(private Closure $answer) {}

        public function connect(array $config): NullQueue
        {
            return new class($this->answer) extends NullQueue
            {
                public function __construct(private Closure $answer) {}

                public function creationTimeOfOldestPendingJob($queue = null): mixed
                {
                    return ($this->answer)($queue);
                }
            };
        }
    });

    config()->set('queue.connections.campaigns-redis', ['driver' => 'redis', 'connection' => 'default', 'queue' => 'default', 'retry_after' => 400]);
    config()->set('campaigns.queue.connection', 'campaigns-redis');
}

/**
 * The overview's sending section, read by an agent.
 *
 * @return array<string, mixed>
 */
function overviewSending(): array
{
    return structuredContent(agent(Rights::Read)->tool(OverviewTool::class)->assertOk())['sending'];
}

it('dates the oldest job waiting on the campaigns queue from the database\'s rows', function (string $driver): void {
    useDatabase($driver);
    onDatabaseQueue();

    // Another queue's older job, one a worker took, and one not due yet
    // count for nothing.
    queuedMinutesAgo(30, 'default');
    queuedMinutesAgo(20);
    Queue::connection('campaigns-database')->pop('campaigns');
    queuedMinutesAgo(12);
    queuedMinutesAgo(5);
    Queue::connection('campaigns-database')->later(now()->addMinutes(10), 'Example', '', 'campaigns');

    $waiting = CampaignsQueue::oldestJob();

    expect($waiting['unread'])->toBeNull()
        ->and($waiting['oldest']?->equalTo(now()->subMinutes(12)))->toBeTrue();

    // The overview shows it, checked against its schema.
    $sending = overviewSending();

    expect($sending['oldest_job_at'])->toBe(now()->subMinutes(12)->toIso8601String())
        ->and(implode(' ', $sending['notes']))->not->toContain('how long its jobs wait');

    // Under campaigns.alerts.queue_minutes nothing fires; past it, it does.
    Event::fake([QueueStalledEvent::class]);

    expect(app(PumpCampaignsAction::class)->execute()->queueStalledSince)->toBeNull();

    Event::assertNotDispatched(QueueStalledEvent::class);

    $this->travel(4)->minutes();
    $result = app(PumpCampaignsAction::class)->execute();

    expect($result->queueStalledSince?->equalTo(now()->subMinutes(16)))->toBeTrue();

    Event::assertDispatched(QueueStalledEvent::class, fn (QueueStalledEvent $event): bool => $event->connection === 'campaigns-database'
        && $event->queue === 'campaigns'
        && $event->oldestJobAt->equalTo(now()->subMinutes(16)));
})->with('databases');

it('reads the queue and mails its stall while sending is off, once every six hours', function (): void {
    Mail::fake();
    onDatabaseQueue();
    config()->set('campaigns.enabled', false);
    queuedMinutesAgo(16);

    $result = app(PumpCampaignsAction::class)->execute();

    expect($result->enabled)->toBeFalse()
        ->and($result->queueStalledSince?->equalTo(now()->subMinutes(16)))->toBeTrue();

    Mail::assertSent(CampaignAlertMail::class, fn (CampaignAlertMail $mail): bool => $mail->hasTo('alerts@example.com')
        && $mail->heading === 'Example: jobs are waiting on the campaigns queue'
        && $mail->lines === [
            'The oldest job on the "campaigns" queue (connection "campaigns-database") has waited since 2026-03-02 11:44 UTC. Double opt-in emails, the sending service\'s feedback, campaign starts and their emails all wait behind it.',
            'Check that a worker runs that queue. This notice comes at most once every 6 hours.',
        ]);

    $this->artisan('campaigns:pump')
        ->expectsOutputToContain('The oldest job on the campaigns queue has waited since 2026-03-02 11:44 UTC')
        ->expectsOutputToContain('Sending is switched off')
        ->assertSuccessful();

    Mail::assertSentCount(1);

    $this->travel(6)->hours();
    app(PumpCampaignsAction::class)->execute();

    Mail::assertSentCount(2);
});

it('reads nothing while queue_minutes is null, the overview still dating the queue', function (): void {
    Event::fake([QueueStalledEvent::class]);
    onDatabaseQueue();
    queuedMinutesAgo(60);
    config()->set('campaigns.alerts.queue_minutes', null);

    $reads = 0;
    DB::listen(function (QueryExecuted $query) use (&$reads): void {
        $reads += str_contains($query->sql, '"jobs"') ? 1 : 0;
    });

    expect(app(PumpCampaignsAction::class)->execute()->queueStalledSince)->toBeNull()
        ->and($reads)->toBe(0);

    Event::assertNotDispatched(QueueStalledEvent::class);

    expect(overviewSending()['oldest_job_at'])->toBe(now()->subHour()->toIso8601String());
});

it('gives nothing and says nothing for a queue that never holds a job', function (string $driver): void {
    Event::fake([QueueStalledEvent::class]);
    config()->set('queue.connections.campaigns-now', ['driver' => $driver]);
    config()->set('campaigns.queue.connection', 'campaigns-now');

    expect(CampaignsQueue::oldestJob())->toBe(['oldest' => null, 'unread' => null])
        ->and(app(PumpCampaignsAction::class)->execute()->queueStalledSince)->toBeNull();

    $sending = overviewSending();

    expect($sending['oldest_job_at'])->toBeNull()
        ->and(implode(' ', $sending['notes']))->not->toContain('how long its jobs wait');

    Event::assertNotDispatched(QueueStalledEvent::class);
})->with(['sync', 'deferred', 'background', 'null']);

it('says a queue that keeps no such time can\'t say, without connecting to it', function (): void {
    Event::fake([QueueStalledEvent::class]);
    config()->set('queue.connections.campaigns-sqs', ['driver' => 'sqs', 'key' => 'key', 'secret' => 'secret', 'prefix' => 'https://sqs.us-east-1.amazonaws.com/123456789012', 'queue' => 'campaigns', 'region' => 'us-east-1']);
    config()->set('campaigns.queue.connection', 'campaigns-sqs');

    $note = 'The campaigns queue\'s connection (campaigns-sqs) can\'t say how long its jobs wait (its driver, sqs, keeps no such time), so sending.oldest_job_at is null and nobody is alerted when no worker takes them: a Redis or database connection can.';

    expect(CampaignsQueue::oldestJob())->toBe(['oldest' => null, 'unread' => $note])
        ->and(app(PumpCampaignsAction::class)->execute()->queueStalledSince)->toBeNull()
        ->and(Queue::connected('campaigns-sqs'))->toBeFalse();

    $sending = overviewSending();

    expect($sending['oldest_job_at'])->toBeNull()
        ->and($sending['notes'])->toContain($note);

    Event::assertNotDispatched(QueueStalledEvent::class);

    // A failover whose first connection is SQS, and a connection the app
    // doesn't define.
    config()->set('queue.connections.campaigns-failover', ['driver' => 'failover', 'connections' => ['campaigns-sqs', 'sync']]);
    config()->set('campaigns.queue.connection', 'campaigns-failover');

    expect(CampaignsQueue::oldestJob()['unread'])->toStartWith('The campaigns queue\'s connection (campaigns-failover, through campaigns-sqs) can\'t say how long its jobs wait (its driver, sqs, keeps no such time)');

    config()->set('campaigns.queue.connection', 'missing');

    expect(CampaignsQueue::oldestJob()['unread'])->toStartWith('The campaigns queue\'s connection (missing) can\'t say how long its jobs wait (config/queue.php doesn\'t define it)');
});

it('reads a failover connection through its first connection', function (): void {
    onDatabaseQueue();
    config()->set('queue.connections.campaigns-failover', ['driver' => 'failover', 'connections' => ['campaigns-database', 'sync']]);
    config()->set('campaigns.queue.connection', 'campaigns-failover');
    queuedMinutesAgo(20);

    $waiting = CampaignsQueue::oldestJob();

    expect($waiting['unread'])->toBeNull()
        ->and($waiting['oldest']?->equalTo(now()->subMinutes(20)))->toBeTrue();
});

it('reads Redis\'s answer as a time, a numeric string included, and only null as an empty queue', function (): void {
    $asked = [];
    $answer = (string) now()->subMinutes(20)->getTimestamp();
    onRedisAnswering(function (?string $queue) use (&$asked, &$answer): mixed {
        $asked[] = $queue;

        return $answer;
    });

    expect(CampaignsQueue::oldestJob()['oldest']?->equalTo(now()->subMinutes(20)))->toBeTrue()
        ->and($asked)->toBe(['campaigns']);

    $answer = null;

    expect(CampaignsQueue::oldestJob())->toBe(['oldest' => null, 'unread' => null]);

    $answer = 'soon';

    expect(CampaignsQueue::oldestJob())->toBe(['oldest' => null, 'unread' => 'The campaigns queue\'s connection (campaigns-redis) can\'t say how long its jobs wait (its answer wasn\'t a time), so sending.oldest_job_at is null and nobody is alerted when no worker takes them.']);
});

it('notes a read that fails, reporting nothing and alerting nobody', function (): void {
    Exceptions::fake();
    Event::fake([QueueStalledEvent::class]);
    onRedisAnswering(fn (): never => throw new RuntimeException('Connection refused [tcp://10.0.0.5:6379].'));

    $waiting = CampaignsQueue::oldestJob();

    expect($waiting['oldest'])->toBeNull()
        ->and($waiting['unread'])->toBe('The campaigns queue\'s connection (campaigns-redis) can\'t say how long its jobs wait (reading it failed), so sending.oldest_job_at is null and nobody is alerted when no worker takes them.')
        ->and(app(PumpCampaignsAction::class)->execute()->queueStalledSince)->toBeNull()
        ->and(overviewSending()['notes'])->toContain($waiting['unread']);

    Exceptions::assertNothingReported();
    Event::assertNotDispatched(QueueStalledEvent::class);
});

it('notes a queue class without the method, as one written to Laravel 12\'s contract may be', function (): void {
    Queue::extend('database', fn (): ConnectorInterface => new class implements ConnectorInterface
    {
        public function connect(array $config): object
        {
            return new class
            {
                public function setConnectionName(string $name): static
                {
                    return $this;
                }

                public function setContainer(Container $container): static
                {
                    return $this;
                }
            };
        }
    });
    config()->set('queue.connections.campaigns-database', ['driver' => 'database', 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 400]);
    config()->set('campaigns.queue.connection', 'campaigns-database');

    expect(CampaignsQueue::oldestJob())->toBe(['oldest' => null, 'unread' => 'The campaigns queue\'s connection (campaigns-database) can\'t say how long its jobs wait (its queue class has no creationTimeOfOldestPendingJob()), so sending.oldest_job_at is null and nobody is alerted when no worker takes them.']);
});

it('shares one mark with a campaign\'s stall: one stalled-queue mail every six hours, whichever fired', function (): void {
    Mail::fake();
    $campaign = Campaign::factory()->sending()->create(['key' => 'spring', 'name' => 'Spring sale']);

    CampaignQueueStalledEvent::dispatch($campaign, 3, now()->subMinutes(6));
    QueueStalledEvent::dispatch('redis', 'campaigns', now()->subMinutes(20));

    Mail::assertSentCount(1);
    Mail::assertSent(CampaignAlertMail::class, fn (CampaignAlertMail $mail): bool => $mail->heading === 'Example: campaign emails are waiting on the queue');

    $this->travel(6)->hours();
    QueueStalledEvent::dispatch('redis', 'campaigns', now()->subMinutes(20));
    CampaignQueueStalledEvent::dispatch($campaign, 3, now()->subMinutes(6));

    Mail::assertSentCount(2);
    Mail::assertSent(CampaignAlertMail::class, fn (CampaignAlertMail $mail): bool => $mail->heading === 'Example: jobs are waiting on the campaigns queue'
        && $mail->lines[0] === 'The oldest job on the "campaigns" queue (connection "redis") has waited since 2026-03-02 17:40 UTC. Double opt-in emails, the sending service\'s feedback, campaign starts and their emails all wait behind it.');

    // Nobody to tell holds no mark.
    config()->set('campaigns.alert_address', null);
    $this->travel(6)->hours();
    QueueStalledEvent::dispatch('redis', 'campaigns', now()->subMinutes(20));
    config()->set('campaigns.alert_address', 'alerts@example.com');
    QueueStalledEvent::dispatch('redis', 'campaigns', now()->subMinutes(20));

    Mail::assertSentCount(3);
});

it('keeps the run going when a listener of the queue\'s stall fails', function (): void {
    Exceptions::fake();
    Mail::fake();
    config()->set('campaigns.enabled', true);
    onDatabaseQueue();
    queuedMinutesAgo(16);
    Event::listen(QueueStalledEvent::class, fn (): never => throw new RuntimeException('The app\'s listener broke.'));

    $result = app(PumpCampaignsAction::class)->execute();

    expect($result->enabled)->toBeTrue()
        ->and($result->queueStalledSince)->not->toBeNull();

    Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'The app\'s listener broke.');
    Mail::assertSentCount(1);
});
