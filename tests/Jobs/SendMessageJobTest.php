<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Mozex\Campaigns\Actions\PumpCampaignsAction;
use Mozex\Campaigns\DatabaseFailedException;
use Mozex\Campaigns\Enums\BlockReason;
use Mozex\Campaigns\Enums\CampaignStatus;
use Mozex\Campaigns\Enums\DeliveryFailure;
use Mozex\Campaigns\Enums\DomainState;
use Mozex\Campaigns\Enums\FeedbackType;
use Mozex\Campaigns\Enums\MessageStatus;
use Mozex\Campaigns\Enums\SendFailure;
use Mozex\Campaigns\Enums\SubscriptionStatus;
use Mozex\Campaigns\Events\CampaignPausedEvent;
use Mozex\Campaigns\Jobs\ProcessFeedbackJob;
use Mozex\Campaigns\Jobs\SendMessageJob;
use Mozex\Campaigns\Models\Campaign;
use Mozex\Campaigns\Models\CampaignMessage;
use Mozex\Campaigns\Models\Domain;
use Mozex\Campaigns\Models\ProviderEvent;
use Mozex\Campaigns\Models\Subscriber;
use Mozex\Campaigns\Sending\Drivers\DriverManager;
use Mozex\Campaigns\Sending\Drivers\FakeDriver;
use Mozex\Campaigns\Sending\Drivers\FakeSendOnlyDriver;
use Mozex\Campaigns\Sending\OutgoingMessage;
use Mozex\Campaigns\Sending\SendFailed;
use Mozex\Campaigns\Sending\SendReceipt;
use Mozex\Campaigns\Support\Token;

beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-03-02 12:00:00'));
});

/**
 * Claims the campaign's next messages and returns their send jobs, unrun.
 *
 * @return list<SendMessageJob>
 */
function claimedJobs(): array
{
    // Only the send jobs: a campaign started after this still freezes.
    Queue::fake([SendMessageJob::class]);
    app(PumpCampaignsAction::class)->execute();

    return Queue::pushed(SendMessageJob::class)->values()->all();
}

function runJob(SendMessageJob $job): void
{
    app()->call([$job, 'handle']);
}

it('sends a claimed message once, and nothing for a duplicate or another claim', function (string $driver): void {
    useDatabase($driver);
    $campaign = sendingCampaign(1);
    [$job] = claimedJobs();

    runJob(new SendMessageJob($job->messageId, (string) Str::uuid()));

    expect(fakeDriver()->sent())->toBe([])
        ->and(CampaignMessage::query()->sole())
        ->status->toBe(MessageStatus::Queued)
        ->claim_id->toBe($job->claimId)
        ->driver->toBeNull();

    runJob($job);
    runJob($job);

    $message = CampaignMessage::query()->sole();
    [$sent] = fakeDriver()->sent();
    $token = Str::after($sent->unsubscribeUrl, '/campaigns/u/');
    $tracking = preg_match('#/campaigns/o/([A-Za-z0-9]+)"#', $sent->html, $pixel) === 1 ? $pixel[1] : null;

    expect(fakeDriver()->sent())->toHaveCount(1)
        // The pixel's token is its own, never the pages' one.
        ->and($tracking)->not->toBeNull()->not->toBe($token)
        ->and($message->tracking_token_hash)->toBe(Token::hash((string) $tracking))
        ->and($sent)
        ->uuid->toBe($message->uuid)
        ->to->toBe('news-1@example.org')
        ->tag->toBe('news')
        ->and($message)
        ->status->toBe(MessageStatus::Sent)
        ->provider_message_id->toBe("fake.{$message->uuid}@campaigns.test")
        ->driver->toBe('fake')
        ->sent_at->toEqual(now())
        ->token_hash->toBe(Token::hash($token))
        ->and($message->subscriber->first_mailed_at)->toEqual(now())
        ->and($campaign->fresh()->status)->toBe(CampaignStatus::Sending);

    // A later campaign to the same list keeps the address's first email date.
    $this->travel(1)->days();
    sendingCampaign([], key: 'later');
    runJob(claimedJobs()[0]);

    expect($message->subscriber->fresh()->first_mailed_at)->toEqual(now()->subDay());
})->with('databases');

it('skips a message whose person can no longer get it', function (Closure $change, string $driver): void {
    useDatabase($driver);
    $campaign = sendingCampaign(['reader@example.org']);
    [$job] = claimedJobs();

    $change(Subscriber::query()->sole(), $campaign);
    runJob($job);

    expect(fakeDriver()->sent())->toBe([])
        ->and(CampaignMessage::query()->where('campaign_id', $campaign->id)->sole())
        ->status->toBe(MessageStatus::Skipped)
        ->token_hash->toBeNull()
        ->tracking_token_hash->toBeNull();
})->with([
    'opted out' => [fn (Subscriber $subscriber) => $subscriber->update(['opted_out_at' => now()])],
    'blocked' => [fn (Subscriber $subscriber) => $subscriber->update(['blocked_at' => now(), 'blocked_reason' => BlockReason::Complaint])],
    'sunset' => [fn (Subscriber $subscriber) => $subscriber->update(['first_mailed_at' => now()->subMonths(13)])],
    'sunset by the emails they ignored' => [function (Subscriber $subscriber): void {
        config()->set('campaigns.engagement.sunset_emails', 2);
        CampaignMessage::factory()->count(2)->for($subscriber)->state(['campaign_id' => Campaign::factory()->state(['pixel_seen_at' => now()])])->create(['status' => MessageStatus::Delivered, 'sent_at' => now()->subDays(10), 'delivered_at' => now()->subDays(10), 'opens_tracked' => true]);
    }],
    'undeliverable, as a check found since' => [function (Subscriber $subscriber): void {
        Domain::factory()->dead()->create(['domain' => 'example.org']);
        $subscriber->forceFill(['address_checked_at' => now()])->save();
    }],
    'off its lists' => [fn (Subscriber $subscriber) => $subscriber->subscriptions()->delete()],
    'no longer subscribed on its lists' => [fn (Subscriber $subscriber) => $subscriber->subscriptions()->update(['status' => SubscriptionStatus::Unsubscribed])],
    'moved to another address' => [fn (Subscriber $subscriber) => $subscriber->update(['email' => 'moved@example.org'])],
    'deleted' => [fn (Subscriber $subscriber) => $subscriber->delete()],
    'left with its email gone' => [fn (Subscriber $subscriber, Campaign $campaign) => $campaign->update(['frozen_revision_id' => null])],
])->with('databases');

it('puts a message back when the provider took nothing, and halves the campaign\'s rate for ten minutes', function (string $driver): void {
    useDatabase($driver);
    $campaign = sendingCampaign(10, ['per_minute' => 4]);
    $jobs = claimedJobs();
    fakeDriver()->failNext(new SendFailed(SendFailure::NotAccepted, 'Mailgun answered 429.', 429));

    foreach ($jobs as $job) {
        runJob($job);
    }

    expect(fakeDriver()->sent())->toHaveCount(3)
        ->and(CampaignMessage::query()->find($jobs[0]->messageId))
        ->status->toBe(MessageStatus::Pending)
        ->claim_id->toBeNull()
        ->claimed_at->toBeNull()
        ->sending_at->toBeNull()
        ->token_hash->toBeNull()
        ->tracking_token_hash->toBeNull()
        ->failure_reason->toBeNull()
        ->and($campaign->fresh()->rate_halved_until)->toEqual(now()->addMinutes(10));

    $this->travel(1)->minutes();
    $halved = claimedJobs();
    array_map(runJob(...), $halved);
    $this->travel(10)->minutes();

    expect($halved)->toHaveCount(2)
        ->and(claimedJobs())->toHaveCount(4);
})->with('databases');

it('pauses every campaign on the domain the provider refuses, and only those', function (string $driver): void {
    useDatabase($driver);
    $news = sendingCampaign(2);
    $promo = sendingCampaign(1, key: 'promo', list: 'promo-readers', at: now()->addDay());
    $other = Campaign::factory()->sending()->create(['from_email' => 'team@other.example.net']);
    CampaignMessage::factory()->for($other)->create();
    [$job] = claimedJobs();
    fakeDriver()->failNext(new SendFailed(SendFailure::DomainRefused, 'Mailgun answered 401: Forbidden', 401));
    Event::fake([CampaignPausedEvent::class]);

    runJob($job);

    expect(CampaignMessage::query()->find($job->messageId)->status)->toBe(MessageStatus::Pending)
        ->and($news->fresh())
        ->status->toBe(CampaignStatus::Paused)
        ->pause_reason->toBe('The provider refused the sending domain news.example.com: Mailgun answered 401: Forbidden')
        ->and($promo->fresh()->status)->toBe(CampaignStatus::Paused)
        ->and($other->fresh()->status)->toBe(CampaignStatus::Sending);

    Event::assertDispatchedTimes(CampaignPausedEvent::class, 2);
    Event::assertDispatched(CampaignPausedEvent::class, fn (CampaignPausedEvent $event): bool => $event->automatic);
})->with('databases');

it('leaves a message unknown when the provider may have it', function (string $driver): void {
    useDatabase($driver);
    sendingCampaign(1);
    [$job] = claimedJobs();
    fakeDriver()->failNext(new SendFailed(SendFailure::Unclear, 'Mailgun answered 504.', 504));

    runJob($job);

    expect(CampaignMessage::query()->sole())
        ->status->toBe(MessageStatus::Unknown)
        ->failure_reason->toBe('unclear')
        ->failure_code->toBe(504)
        ->token_hash->not->toBeNull()
        ->and(Subscriber::query()->sole()->first_mailed_at)->toBeNull()
        // One unclear send slows the campaign; it takes a run of them to pause it.
        ->and(Campaign::query()->sole())
        ->rate_halved_until->toEqual(now()->addMinutes(10))
        ->status->toBe(CampaignStatus::Sending);
})->with('databases');

it('keeps a driver\'s status out of the message when the column can\'t hold it', function (string $driver): void {
    useDatabase($driver);
    sendingCampaign(1);
    [$job] = claimedJobs();
    fakeDriver()->failNext(new SendFailed(SendFailure::Unclear, 'An app\'s own driver gave its own number.', 70000));

    runJob($job);

    expect(CampaignMessage::query()->sole())
        ->status->toBe(MessageStatus::Unknown)
        ->failure_code->toBeNull();
})->with('databases');

it('pauses a campaign whose sends keep ending unclear, before it spends its audience', function (): void {
    $campaign = sendingCampaign(SendMessageJob::UNCLEAR_LIMIT + 2, ['per_minute' => SendMessageJob::UNCLEAR_LIMIT + 2]);
    $jobs = claimedJobs();
    fakeDriver()->failNext(...array_fill(0, SendMessageJob::UNCLEAR_LIMIT, new SendFailed(SendFailure::Unclear, 'Connection lost.')));
    Event::fake([CampaignPausedEvent::class]);

    array_map(runJob(...), $jobs);

    expect(CampaignMessage::query()->where('status', MessageStatus::Unknown)->count())->toBe(SendMessageJob::UNCLEAR_LIMIT)
        // The rest go back to waiting rather than out.
        ->and(fakeDriver()->sent())->toBe([])
        ->and(CampaignMessage::query()->where('status', MessageStatus::Pending)->count())->toBe(2)
        ->and($campaign->fresh())
        ->status->toBe(CampaignStatus::Paused)
        ->pause_reason->toStartWith(SendMessageJob::UNCLEAR_LIMIT.' sends in the last 5 minutes ended without a clear answer');

    Event::assertDispatched(CampaignPausedEvent::class, fn (CampaignPausedEvent $event): bool => $event->automatic);
});

it('puts a queued message back, sending nothing', function (Closure $arrange): void {
    sendingCampaign(1);
    [$job] = claimedJobs();
    $arrange();

    runJob($job);

    expect(fakeDriver()->sent())->toBe([])
        ->and(CampaignMessage::query()->sole())
        ->status->toBe(MessageStatus::Pending)
        ->claim_id->toBeNull()
        ->claimed_at->toBeNull();
})->with([
    'while sending is switched off' => [fn () => config()->set('campaigns.enabled', false)],
    'when its claim went stale waiting for a worker' => [fn () => test()->travel(SendMessageJob::CLAIM_EXPIRES + 1)->seconds()],
]);

it('marks a message sent that was taken for unknown while its send went on', function (): void {
    sendingCampaign(1);
    [$job] = claimedJobs();
    app(DriverManager::class)->swap('fake', new class extends FakeDriver
    {
        public function send(OutgoingMessage $message): SendReceipt
        {
            // What failed() does when the queue gives up on a slow job.
            CampaignMessage::query()->where('uuid', $message->uuid)->update(['status' => MessageStatus::Unknown]);

            return parent::send($message);
        }
    });

    runJob($job);

    expect(CampaignMessage::query()->sole())
        ->status->toBe(MessageStatus::Sent)
        ->failure_reason->toBeNull();
});

it('keeps whether the email went out with its pixel and whether its deliveries are reported, as it was when the service got it', function (Closure $arrange, ?bool $tracked, string $driver): void {
    useDatabase($driver);
    $campaign = sendingCampaign(1);
    [$job] = claimedJobs();
    $arrange($campaign, $job);

    runJob($job);

    // What may change later: the campaign's record and the person's country.
    Subscriber::query()->update(['country' => 'FR']);

    expect(CampaignMessage::query()->sole())
        ->opens_tracked->toBe($tracked)
        ->reads_back->toBe($tracked === null ? null : ! app(DriverManager::class)->get('fake') instanceof FakeSendOnlyDriver);

    foreach (app(DriverManager::class)->get('fake')->sent() as $sent) {
        expect(str_contains($sent->html, '/campaigns/o/'))->toBe($tracked);
    }
})->with([
    'tracked' => [fn () => null, true],
    'a driver that reads nothing back' => [fn () => app(DriverManager::class)->swap('fake', new FakeSendOnlyDriver), true],
    'a campaign that tracks no opens' => [fn (Campaign $campaign) => $campaign->update(['track_opens' => false]), false],
    'a person where a pixel needs consent' => [fn () => Subscriber::query()->update(['country' => 'FR']), false],
    'an unclear answer, the email perhaps sent' => [fn () => fakeDriver()->failNext(new SendFailed(SendFailure::Unclear, 'Timed out')), true],
    'a job taken for dead during its send' => [function (Campaign $campaign, SendMessageJob $job): void {
        app(DriverManager::class)->swap('fake', new class($job) extends FakeDriver
        {
            public function __construct(protected SendMessageJob $job) {}

            public function send(OutgoingMessage $message): SendReceipt
            {
                $this->job->failed();

                return parent::send($message);
            }
        });
    }, true],
    'nothing taken, so it waits again' => [fn () => fakeDriver()->failNext(new SendFailed(SendFailure::NotAccepted, 'Rate limited', 429)), null],
])->with('databases');

it('sends nothing and loses nothing while the migration the send needs hasn\'t run', function (): void {
    sendingCampaign(1);
    [$job] = claimedJobs();
    Schema::dropColumns('campaign_messages', ['opens_tracked', 'reads_back']);

    expect(fn () => runJob($job))->toThrow(QueryException::class)
        ->and(fn () => $job->failed())->toThrow(QueryException::class)
        ->and(fakeDriver()->sent())->toBe([])
        ->and(CampaignMessage::query()->sole()->status)->toBe(MessageStatus::Queued);
});

it('mails the undeliverable like the rest once the setting is off', function (): void {
    config()->set('campaigns.addresses.leave_out_undeliverable', false);
    sendingCampaign(['reader@example.org']);
    Domain::factory()->dead()->create(['domain' => 'example.org']);
    Subscriber::query()->toBase()->update(['address_checked_at' => now()]);

    runJob(claimedJobs()[0]);

    expect(fakeDriver()->sent())->toHaveCount(1);
});

it('sends as before in an app that hasn\'t run the 1.1 migration', function (string $driver): void {
    useDatabase($driver);
    withoutAddressStub();
    sendingCampaign(['ann.lee@gmail.com']);
    Subscriber::query()->create(['email' => 'annlee@gmail.com', 'opted_out_at' => now()]);

    runJob(claimedJobs()[0]);

    expect(fakeDriver()->sent())->toHaveCount(1);
})->with('databases');

it('puts a message back when asking who may still be mailed fails, since nothing went', function (string $reading): void {
    sendingCampaign(['ann.lee@gmail.com']);
    [$job] = claimedJobs();
    Subscriber::query()->toBase()->update(['address_checked_at' => now()]);
    $failing = true;
    DB::beforeExecuting(function (string $query, array $bindings) use (&$failing, $reading): void {
        if ($failing && str_starts_with($query, $reading)) {
            $failing = false;

            throw new QueryException('testing', $query, $bindings, new PDOException('The connection was lost.'));
        }
    });

    // The queries name the person's inbox and domain, which failed_jobs
    // must never show.
    expect(fn () => runJob($job))->toThrow(function (DatabaseFailedException $exception): void {
        expect($exception->getMessage())->not->toContain('gmail.com')->and($exception->getPrevious())->toBeNull();
    });
    $job->failed();

    expect($failing)->toBeFalse()
        ->and(fakeDriver()->sent())->toBe([])
        ->and(CampaignMessage::query()->sole())
        ->status->toBe(MessageStatus::Pending)
        ->claim_id->toBeNull();
})->with([
    'the message' => 'select * from "campaign_messages"',
    'the domain' => 'select "domain", "state"',
    'the inbox' => 'select "id", "inbox" from "campaign_subscribers"',
]);

it('puts a message back when noting what it carried fails, since nothing went', function (): void {
    sendingCampaign(1);
    [$job] = claimedJobs();
    $failing = true;
    DB::beforeExecuting(function (string $query) use (&$failing): void {
        if ($failing && str_starts_with($query, 'update "campaign_messages" set "opens_tracked"')) {
            $failing = false;

            throw new RuntimeException('The connection was lost.');
        }
    });

    expect(fn () => runJob($job))->toThrow(RuntimeException::class);
    $job->failed();

    expect(fakeDriver()->sent())->toBe([])
        ->and(CampaignMessage::query()->sole())
        ->status->toBe(MessageStatus::Pending)
        ->claim_id->toBeNull();
});

it('keeps the provider\'s id on a message its events moved on before its send job finished', function (): void {
    sendingCampaign(1);
    [$job] = claimedJobs();
    $provider = new class extends FakeDriver
    {
        public ?string $id = null;

        public function send(OutgoingMessage $message): SendReceipt
        {
            $receipt = parent::send($message);
            $this->id = $receipt->providerMessageId;

            // Delivered and applied while the answer was on its way back,
            // reported by the message's uuid alone.
            $event = ProviderEvent::factory()->create([
                'message_id' => CampaignMessage::query()->where('uuid', $message->uuid)->value('id'),
                'type' => FeedbackType::Delivered,
            ]);
            app()->call([new ProcessFeedbackJob($event->id), 'handle']);

            return $receipt;
        }
    };
    app(DriverManager::class)->swap('fake', $provider);

    runJob($job);

    expect(CampaignMessage::query()->sole())
        ->status->toBe(MessageStatus::Delivered)
        ->provider_message_id->toBe($provider->id)
        ->sent_at->not->toBeNull()
        ->and($provider->id)->not->toBeNull();
});

it('settles a message whose job died: waiting again before its send, unknown during it', function (): void {
    sendingCampaign(2);
    [$before, $during] = claimedJobs();
    CampaignMessage::query()->whereKey($during->messageId)->update(['status' => MessageStatus::Sending]);

    $before->failed(new RuntimeException('Timed out'));
    $during->failed(new RuntimeException('Timed out'));

    expect(CampaignMessage::query()->find($before->messageId))
        ->status->toBe(MessageStatus::Pending)
        ->claim_id->toBeNull()
        ->and(CampaignMessage::query()->find($during->messageId))
        ->status->toBe(MessageStatus::Unknown)
        ->failure_reason->toBe('unclear');
});

it('leaves a message unknown when a provider breaks its contract, and lets the error through', function (): void {
    sendingCampaign(1);
    [$job] = claimedJobs();
    app(DriverManager::class)->swap('fake', new class extends FakeDriver
    {
        public function send(OutgoingMessage $message): SendReceipt
        {
            throw new RuntimeException('Broken provider');
        }
    });

    expect(fn () => runJob($job))->toThrow(RuntimeException::class, 'Broken provider')
        ->and(CampaignMessage::query()->sole())
        ->status->toBe(MessageStatus::Unknown)
        ->failure_reason->toBe('unclear');
});

it('fails an email refused for a mailbox that doesn\'t exist as a hard bounce: sent, its bounce recorded, the address blocked', function (string $driver): void {
    useDatabase($driver);
    $campaign = sendingCampaign(2);
    [$job] = claimedJobs();
    fakeDriver()->failNext(new SendFailed(SendFailure::Rejected, 'The SMTP server refused the email for good (550 5.1.1): the mailbox doesn\'t exist.', 550, DeliveryFailure::HardBounce));

    runJob($job);

    $message = CampaignMessage::query()->with('subscriber')->find($job->messageId);

    expect($message)
        ->status->toBe(MessageStatus::Failed)
        ->failure_reason->toBe('hard_bounce')
        ->failure_code->toBe(550)
        ->sent_at->toEqual(now())
        ->failed_at->toEqual(now())
        ->and($message->events()->sole())
        ->type->toBe(FeedbackType::Failed)
        ->driver->toBe('fake')
        ->processed_at->not->toBeNull()
        ->and($message->events()->sole()->payload)->toMatchArray(['failure' => 'hard_bounce', 'code' => 550, 'severity' => 'permanent'])
        ->and($message->subscriber->blocked_at)->not->toBeNull()
        ->and($message->subscriber->blocked_reason)->toBe(BlockReason::HardBounce)
        // One bounce is under the stop-loss's limits.
        ->and($campaign->fresh()->status)->toBe(CampaignStatus::Sending);
})->with('databases');

it('keeps a refusal\'s enhanced code, and takes one saying the domain takes no mail as news about the domain too', function (string $driver): void {
    useDatabase($driver);
    $campaign = sendingCampaign(['a@quiet.io', 'b@quiet.io']);
    Domain::factory()->create(['domain' => 'quiet.io', 'state' => DomainState::Mail, 'checked_at' => now()->subDays(3), 'check_after' => now()->addDays(20)]);
    [$noRoute, $bounce] = claimedJobs();
    fakeDriver()->failNext(
        new SendFailed(SendFailure::Rejected, 'The SMTP server refused the email for good (550 5.4.4).', 550, null, '5.4.4', true),
        new SendFailed(SendFailure::Rejected, 'The SMTP server refused the email for good (550 5.1.1): the mailbox doesn\'t exist.', 550, DeliveryFailure::HardBounce, '5.1.1'),
    );

    runJob($noRoute);
    runJob($bounce);

    $refused = CampaignMessage::query()->with('subscriber')->find($noRoute->messageId);
    $bounced = CampaignMessage::query()->with('subscriber')->find($bounce->messageId);

    expect($refused)
        ->status->toBe(MessageStatus::Failed)
        // Still a refusal the pause counts: a relay may answer so for everyone.
        ->failure_reason->toBe('rejected')
        ->failure_status->toBe('5.4.4')
        ->failure_no_mail->toBeTrue()
        ->sent_at->toBeNull()
        ->and($refused->events()->sole()->payload)->toMatchArray(['failure' => 'other', 'status' => '5.4.4', 'no_mail' => true])
        ->and($refused->subscriber)->blocked_at->toBeNull()->failed_at->toBeNull()
        ->and(Domain::query()->where('domain', 'quiet.io')->value('state'))->toBe(DomainState::DeadOnce)
        ->and($bounced)->failure_status->toBe('5.1.1')
        ->and($bounced->subscriber)->failure_status->toBe('5.1.1')->blocked_reason->toBe(BlockReason::HardBounce)
        ->and($campaign->fresh()->status)->toBe(CampaignStatus::Sending);
})->with('databases');

it('reads no failure but a hard bounce from a refusal at send, so a driver\'s soft bounce there is a plain refusal', function (): void {
    sendingCampaign(1);
    [$job] = claimedJobs();
    fakeDriver()->failNext(new SendFailed(SendFailure::Rejected, 'Refused for good.', 552, DeliveryFailure::SoftBounce));

    runJob($job);

    expect(CampaignMessage::query()->find($job->messageId))
        ->status->toBe(MessageStatus::Failed)
        ->failure_reason->toBe('rejected')
        ->sent_at->toBeNull()
        ->and(ProviderEvent::query()->count())->toBe(0)
        ->and(Subscriber::query()->sole()->soft_bounces)->toBe(0);
});

it('counts bounces refused at send toward the stop-loss, which pauses the campaign', function (): void {
    config()->set('campaigns.stop_loss.early_hard_bounces', 2);
    $campaign = sendingCampaign(3, ['per_minute' => 3]);
    $jobs = claimedJobs();
    $bounce = fn (): SendFailed => new SendFailed(SendFailure::Rejected, 'The SMTP server refused the email for good (550 5.1.1): the mailbox doesn\'t exist.', 550, DeliveryFailure::HardBounce);
    fakeDriver()->failNext($bounce(), $bounce());

    array_map(runJob(...), $jobs);

    expect($campaign->fresh())
        ->status->toBe(CampaignStatus::Paused)
        ->pause_reason->toStartWith('The stop-loss paused it: 2 of 2 emails bounced hard')
        ->and(fakeDriver()->sent())->toBe([])
        ->and(Subscriber::query()->whereNotNull('blocked_at')->count())->toBe(2);
});

it('fails an email refused for good, leaving its address alone, and pauses a campaign whose last sends were all refused, however slow its pace', function (): void {
    $campaign = sendingCampaign(SendMessageJob::REJECTED_LIMIT + 2, ['per_minute' => 1]);
    Event::fake([CampaignPausedEvent::class]);
    $refusal = fn (): SendFailed => new SendFailed(SendFailure::Rejected, 'The SMTP server refused the email for good (554 5.7.1).', 554);
    $next = function (?SendFailed $failure = null): void {
        $this->travel(1)->minutes();

        if ($failure !== null) {
            fakeDriver()->failNext($failure);
        }

        [$job] = claimedJobs();
        runJob($job);
    };

    // A refusal, then one that went: the run starts again after it.
    $next($refusal());
    $next();

    foreach (range(1, SendMessageJob::REJECTED_LIMIT - 1) as $ignored) {
        $next($refusal());
    }

    $before = $campaign->fresh()->status;
    $next($refusal());

    expect($before)->toBe(CampaignStatus::Sending)
        ->and(CampaignMessage::query()->where('failure_reason', 'rejected')->count())->toBe(SendMessageJob::REJECTED_LIMIT + 1)
        ->and(CampaignMessage::query()->where('failure_reason', 'rejected')->first())
        ->status->toBe(MessageStatus::Failed)
        ->sent_at->toBeNull()
        ->failure_code->toBe(554)
        ->and(ProviderEvent::query()->count())->toBe(0)
        ->and(Subscriber::query()->whereNotNull('blocked_at')->count())->toBe(0)
        ->and($campaign->fresh())
        ->status->toBe(CampaignStatus::Paused)
        ->pause_reason->toStartWith('The last '.SendMessageJob::REJECTED_LIMIT.' emails were each refused for good by the sending service');

    Event::assertDispatched(CampaignPausedEvent::class, fn (CampaignPausedEvent $event): bool => $event->automatic);
});
