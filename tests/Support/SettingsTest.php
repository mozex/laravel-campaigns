<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Mozex\Campaigns\Actions\CreateCampaignAction;
use Mozex\Campaigns\Actions\PumpCampaignsAction;
use Mozex\Campaigns\Actions\SendConfirmationAction;
use Mozex\Campaigns\Actions\StartCampaignAction;
use Mozex\Campaigns\Actions\UpdateSettingsAction;
use Mozex\Campaigns\Audiences\CampaignAudience;
use Mozex\Campaigns\Content\EmailSource;
use Mozex\Campaigns\Enums\CampaignStatus;
use Mozex\Campaigns\Enums\MessageStatus;
use Mozex\Campaigns\Events\CampaignPausedEvent;
use Mozex\Campaigns\Jobs\SendMessageJob;
use Mozex\Campaigns\Mail\CampaignAlertMail;
use Mozex\Campaigns\Models\Campaign;
use Mozex\Campaigns\Models\CampaignLink;
use Mozex\Campaigns\Models\CampaignList;
use Mozex\Campaigns\Models\CampaignMessage;
use Mozex\Campaigns\Models\Revision;
use Mozex\Campaigns\Models\StoredSetting;
use Mozex\Campaigns\Models\Subscriber;
use Mozex\Campaigns\Models\Subscription;
use Mozex\Campaigns\Sending\Allowance;
use Mozex\Campaigns\Sending\Pace;
use Mozex\Campaigns\Sending\StopLoss;
use Mozex\Campaigns\Support\Engagement;
use Mozex\Campaigns\Support\Links;
use Mozex\Campaigns\Support\Sender;
use Mozex\Campaigns\Support\Settings;
use Mozex\Campaigns\Support\Token;

/**
 * Stores values over the config's, as update_settings does, with the
 * values that hold now as current.
 *
 * @param  array<string, mixed>  $values
 */
function storeSettings(array $values): void
{
    app(UpdateSettingsAction::class)->execute(collect($values)->map(fn (mixed $value, string $key): array => [
        'value' => $value,
        'current' => Settings::value($key),
        ...str_starts_with($key, 'stop_loss.') ? ['default' => Settings::config($key)] : [],
    ])->all(), 'Ada');
}

describe('reading', function (): void {
    it('reads a stored value over the config\'s, gives a reset back to the config, and says where each comes from', function (string $driver): void {
        useDatabase($driver);
        config()->set('campaigns.pace.first_day', '250');
        config()->set('campaigns.stop_loss.complaint_rate', 0.08);

        expect(Settings::value('pace.first_day'))->toBe(250)
            ->and(Settings::current()->source('pace.first_day'))->toBe('config')
            ->and(Settings::current()->source('stop_loss.complaint_rate'))->toBe('default')
            ->and(Settings::current()->source('alert_address'))->toBe('default');

        storeSettings(['pace.first_day' => 400, 'engagement.sunset_months' => null]);

        expect(Settings::value('pace.first_day'))->toBe(400)
            ->and(Settings::current()->source('pace.first_day'))->toBe('stored')
            // A stored null is a value of its own.
            ->and(Settings::value('engagement.sunset_months'))->toBeNull()
            ->and(Settings::current()->source('engagement.sunset_months'))->toBe('stored')
            ->and(Engagement::sunsetMonths())->toBeNull();

        app(UpdateSettingsAction::class)->execute(['pace.first_day' => ['reset' => true, 'current' => 400, 'default' => '250']]);

        expect(Settings::value('pace.first_day'))->toBe(250)
            ->and(Settings::current()->source('pace.first_day'))->toBe('config')
            ->and(StoredSetting::query()->where('key', 'pace.first_day')->orderBy('version')->pluck('version')->all())->toBe([1, 2]);
    })->with('databases');

    it('reads a switch of the config as on or off, and one that says neither as the package\'s own', function (mixed $config, bool $holds): void {
        config()->set('campaigns.addresses.leave_out_undeliverable', $config);

        expect(Settings::value('addresses.leave_out_undeliverable'))->toBe($holds);
    })->with([
        'off' => [false, false],
        'an environment\'s false' => ['false', false],
        'a 0' => [0, false],
        'on' => ['on', true],
        'blank' => ['', true],
        'null' => [null, true],
        'a list' => [[], true],
        'neither' => ['maybe', true],
    ]);

    it('reads the send order of the config, and one it can\'t read as the package\'s own', function (string $key, mixed $config, mixed $holds): void {
        config()->set('campaigns.send_order.'.$key, $config);

        expect(Settings::value('send_order.'.$key))->toBe($holds);
    })->with([
        'an environment\'s order' => ['default', ' Engagement ', 'engagement'],
        'an order it doesn\'t know' => ['default', 'fastest', 'verified'],
        'no order' => ['default', null, 'verified'],
        'a budget in words' => ['risk_budget', '0.3', 0.3],
        'a budget past the whole limit' => ['risk_budget', 1.5, 0.5],
        'no budget' => ['risk_budget', 0, 0.5],
        'a hold back' => ['hold_back', '12.5', 12.5],
        'a hold back below none' => ['hold_back', -1, null],
        'a hold back past the most' => ['hold_back', 2_000_000, null],
    ]);

    it('reads every key\'s newest row once, and again only after a write', function (): void {
        storeSettings(['pace.first_day' => 400]);
        Settings::current()->forget();
        DB::enableQueryLog();

        foreach (Settings::keys() as $key) {
            Settings::value($key);
        }

        expect(DB::getQueryLog())->toHaveCount(1);
    });

    it('keeps no failed read, so a table made since is read', function (): void {
        Schema::rename('campaign_stored_settings', 'campaign_stored_settings_away');

        expect(fn () => Settings::value('pace.first_day'))->toThrow(QueryException::class);

        Schema::rename('campaign_stored_settings_away', 'campaign_stored_settings');

        expect(Settings::value('pace.first_day'))->toBe(100);
    });

    it('reads none of the stored keys from the config anywhere but the settings', function (): void {
        $keys = implode('|', array_map(fn (string $key): string => preg_quote($key, '/'), Settings::keys()));
        $found = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2).'/src')) as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $path = str_replace('\\', '/', $file->getPathname());

            foreach (file($path) ?: [] as $number => $line) {
                if (preg_match("/config\\(\\s*'campaigns\\.(({$keys})'|pace'|stop_loss'|engagement'|addresses'|send_order'|mail')/", $line) === 1) {
                    $found[] = substr($path, strpos($path, '/src/') + 1).':'.($number + 1);
                }
            }
        }

        // The confirmation email's fallback before the migration ran, and
        // the note telling a config that can't be read from one that isn't
        // set; the reader itself names no key.
        sort($found);

        expect(array_map(fn (string $at): string => strstr($at, ':', true), $found))->toBe([
            'src/Mail/ConfirmSubscriptionMail.php',
            'src/Support/Engagement.php',
        ]);
    });
});

describe('where each setting is read', function (): void {
    it('gives a draft the default pace as it stands, and a started campaign the one it started with', function (string $driver): void {
        useDatabase($driver);
        $this->freezeSecond();
        Queue::fake([SendMessageJob::class]);
        $running = sendingCampaign(500, ['per_minute' => 7]);
        $draft = app(CreateCampaignAction::class)->execute('draft', 'Draft', EmailSource::contents([campaignEmail()]), ['lists' => ['readers']])->campaign;
        // Started before the defaults were kept: the config's.
        $older = Campaign::factory()->sending()->create(['key' => 'older', 'pace_defaults' => null]);

        expect($running->fresh()?->pace_defaults)->toEqual(['first_day' => 100, 'daily_growth' => 20, 'daily_cap' => null, 'per_minute' => 10, 'sending_hours' => null, 'timezone' => 'UTC']);
        $allowance = Allowance::for($running->fresh() ?? $running, now());

        storeSettings(['pace.first_day' => 3, 'pace.per_minute' => 2, 'pace.daily_cap' => 3, 'pace.sending_hours' => ['00:00', '00:01'], 'pace.timezone' => 'Asia/Tokyo']);

        expect(Pace::resolve($draft))->toBe(['first_day' => 3, 'daily_growth' => 20, 'daily_cap' => 3, 'per_minute' => 2, 'sending_hours' => ['00:00', '00:01'], 'timezone' => 'Asia/Tokyo'])
            ->and(Pace::resolve($running->fresh() ?? $running))->toBe(['first_day' => 100, 'daily_growth' => 20, 'daily_cap' => null, 'per_minute' => 7, 'sending_hours' => null, 'timezone' => 'UTC'])
            ->and(Pace::resolve($older))->toMatchArray(['first_day' => 100, 'per_minute' => 10, 'daily_cap' => null])
            ->and(Allowance::for($running->fresh() ?? $running, now()))->toBe($allowance)
            // The domain's cap is the running campaigns', none.
            ->and(Allowance::domainUsage('news.example.com', now())['cap'])->toBeNull();

        // The pump hands out what the running campaign's own pace allows.
        app(PumpCampaignsAction::class)->execute();

        expect(Queue::pushed(SendMessageJob::class))->toHaveCount(7);

        // A draft started now takes the defaults as they stand.
        $started = app(StartCampaignAction::class)->execute($draft->refresh(), max(1, CampaignAudience::for($draft)->recipients()->count()));

        expect($started->pace_defaults)->toEqual(['first_day' => 3, 'daily_growth' => 20, 'daily_cap' => 3, 'per_minute' => 2, 'sending_hours' => ['00:00', '00:01'], 'timezone' => 'Asia/Tokyo']);
    })->with('databases');

    it('sunsets people by the stored limits, in the counts and at the send', function (string $driver): void {
        useDatabase($driver);
        Queue::fake([SendMessageJob::class]);
        $campaign = sendingCampaign(['silent@example.org', 'fresh@example.org']);
        Subscriber::query()->where('email', 'silent@example.org')->update(['first_mailed_at' => now()->subMonths(7)]);

        expect(Subscriber::query()->mailable()->count())->toBe(2);

        storeSettings(['engagement.sunset_months' => 6]);

        expect(Subscriber::query()->mailable()->pluck('email')->all())->toBe(['fresh@example.org'])
            ->and(Engagement::settings()['sunset_months'])->toBe(6);

        app(PumpCampaignsAction::class)->execute();
        Queue::pushed(SendMessageJob::class)->each(fn (SendMessageJob $job) => app()->call([$job, 'handle']));

        expect(CampaignMessage::query()->where('campaign_id', $campaign->id)->orderBy('email')->pluck('status', 'email')->map->value->all())
            ->toBe(['fresh@example.org' => 'sent', 'silent@example.org' => 'skipped']);
    })->with('databases');

    it('mails alerts to the stored address, and holds a campaign to the stored stop-loss under its own', function (string $driver): void {
        useDatabase($driver);
        Mail::fake();
        config()->set('campaigns.alert_address', 'config@example.com');
        storeSettings(['alert_address' => 'Alerts@Example.com', 'stop_loss.early_hard_bounces' => 4, 'stop_loss.complaints' => 9]);
        Mail::fake();
        $own = Campaign::factory()->sending()->create(['thresholds' => ['complaints' => 1]]);

        CampaignPausedEvent::dispatch($own, 'The stop-loss paused it.', true);

        Mail::assertSent(CampaignAlertMail::class, fn (CampaignAlertMail $mail): bool => $mail->hasTo('alerts@example.com') && ! $mail->hasTo('config@example.com'));

        expect(StopLoss::thresholds())->toMatchArray(['early_hard_bounces' => 4, 'complaints' => 9, 'hard_bounce_rate' => 2.0])
            ->and(StopLoss::thresholds($own))->toMatchArray(['early_hard_bounces' => 4, 'complaints' => 1]);

        sends($own, 50);
        sends($own, 4, ['failed_at' => now(), 'failure_reason' => 'hard_bounce', 'status' => MessageStatus::Failed]);

        expect(StopLoss::campaignBreach($own))->toContain('the limit of 4 before 200 emails');
    })->with('databases');

    it('gives new campaigns, a template\'s tests and the double opt-in email the stored reply-to address', function (string $driver): void {
        useDatabase($driver);
        sendFromExample();
        config()->set('campaigns.driver', 'fake');
        config()->set('campaigns.mail.reply_to', 'config@example.com');
        $before = app(CreateCampaignAction::class)->execute('before', 'Before', EmailSource::contents([campaignEmail()]))->campaign;

        storeSettings(['mail.reply_to' => 'Replies@Example.com']);
        $after = app(CreateCampaignAction::class)->execute('after', 'After', EmailSource::contents([campaignEmail()]))->campaign;

        $subscription = Subscription::factory()
            ->for(Subscriber::factory()->create(['email' => 'reader@example.com']), 'subscriber')
            ->for(CampaignList::factory()->doubleOptIn()->create(), 'list')
            ->pending()
            ->create(['confirm_token_hash' => null]);
        app(SendConfirmationAction::class)->execute($subscription);

        expect($before->reply_to)->toBe('config@example.com')
            ->and($after->reply_to)->toBe('replies@example.com')
            ->and(Sender::replyTo())->toBe('replies@example.com')
            ->and(fakeDriver()->sent()[0]->replyTo)->toBe('replies@example.com');
    })->with('databases');
});

describe('before the migration ran', function (): void {
    /**
     * Takes away what the 1.0 migration makes, as in an app that updated
     * its code and hasn't migrated yet.
     */
    function unmigrated(): void
    {
        Schema::drop('campaign_stored_settings');
        Schema::dropColumns('campaigns', ['pace_defaults']);
        Settings::current()->forget();
    }

    it('answers the pages, one-click, the pixel, tracked links and the webhook route', function (string $driver): void {
        useDatabase($driver);
        Exceptions::fake();
        config()->set('campaigns.drivers.mailgun.webhook_signing_key', 'webhook-signing-key');
        Queue::fake();
        $campaign = Campaign::factory()->create(['status' => CampaignStatus::Sending]);
        $revision = Revision::factory()->of($campaign)->withContent('en', ['html' => '<a href="https://shop.test/offer">Offer</a>{{footer}}'])->create();
        $campaign->update(['frozen_revision_id' => $revision->id]);
        $link = CampaignLink::writeFor($revision)['https://shop.test/offer'];
        $token = Token::generate();
        $tracking = Token::generate();
        $message = CampaignMessage::factory()->for($campaign)->for(Subscriber::factory())->create([
            'status' => MessageStatus::Sent,
            'sent_at' => now()->subHour(),
            'token_hash' => Token::hash($token),
            'tracking_token_hash' => Token::hash($tracking),
        ]);
        unmigrated();

        $this->get("/campaigns/u/{$token}")->assertOk();
        $this->get("/campaigns/v/{$token}")->assertOk();
        $this->post("/campaigns/u/{$token}", ['List-Unsubscribe' => 'One-Click'])->assertOk();
        $this->get(Links::open($tracking))->assertOk();
        $this->get(Links::click($link, $tracking))->assertRedirect('https://shop.test/offer');
        $this->postJson(route('campaigns.webhooks', 'mailgun'), mailgunWebhook(mailgunEvent('delivered', ['user-variables' => ['campaign-message' => $message->uuid]])))->assertOk();

        expect($message->fresh()?->subscriber?->subscriptions()->count())->toBe(0);
    })->with('databases');

    it('sends no campaign email and loses none, and still sends the double opt-in email', function (string $driver): void {
        useDatabase($driver);
        Queue::fake([SendMessageJob::class]);
        $campaign = sendingCampaign(1);
        app(PumpCampaignsAction::class)->execute();
        [$job] = Queue::pushed(SendMessageJob::class)->values()->all();
        config()->set('campaigns.mail.reply_to', 'help@example.com');
        unmigrated();
        Exceptions::fake();

        expect(fn () => app()->call([$job, 'handle']))->toThrow(QueryException::class)
            ->and(fakeDriver()->sent())->toBe([])
            ->and(CampaignMessage::query()->where('campaign_id', $campaign->id)->sole()->status)->toBe(MessageStatus::Queued);

        $subscription = Subscription::factory()
            ->for(Subscriber::factory()->create(), 'subscriber')
            ->for(CampaignList::factory()->doubleOptIn()->create(), 'list')
            ->pending()
            ->create(['confirm_token_hash' => null]);

        expect(app(SendConfirmationAction::class)->execute($subscription))->toBeTrue()
            ->and(fakeDriver()->sent()[0]->replyTo)->toBe('help@example.com');

        Exceptions::assertReportedCount(1);
    })->with('databases');
});
