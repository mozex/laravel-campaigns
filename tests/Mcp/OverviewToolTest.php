<?php

declare(strict_types=1);

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Mozex\Campaigns\Actions\AddTestAddressAction;
use Mozex\Campaigns\Actions\SetHouseRulesAction;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Contracts\Drivers\ChecksSetup;
use Mozex\Campaigns\Contracts\Drivers\ReadsEvents;
use Mozex\Campaigns\Contracts\Drivers\ReadsSuppressions;
use Mozex\Campaigns\Contracts\Drivers\ReceivesWebhooks;
use Mozex\Campaigns\Enums\CampaignStatus;
use Mozex\Campaigns\Enums\Rights;
use Mozex\Campaigns\Enums\SubscriptionStatus;
use Mozex\Campaigns\Facades\Campaigns;
use Mozex\Campaigns\Http\Controllers\WebhookController;
use Mozex\Campaigns\Jobs\SendMessageJob;
use Mozex\Campaigns\Mcp\CampaignsServer;
use Mozex\Campaigns\Mcp\Tools\CampaignsTool;
use Mozex\Campaigns\Mcp\Tools\OverviewTool;
use Mozex\Campaigns\Models\AddressRun;
use Mozex\Campaigns\Models\ApiToken;
use Mozex\Campaigns\Models\Campaign;
use Mozex\Campaigns\Models\CampaignList;
use Mozex\Campaigns\Models\DeliveryRead;
use Mozex\Campaigns\Models\Domain;
use Mozex\Campaigns\Models\Subscriber;
use Mozex\Campaigns\Models\TestAddress;
use Mozex\Campaigns\Models\ValidationRun;
use Mozex\Campaigns\Reports\AddressChecks;
use Mozex\Campaigns\Reports\DomainSummary;
use Mozex\Campaigns\Reports\GmailReading;
use Mozex\Campaigns\Reports\Overview;
use Mozex\Campaigns\Reports\ProviderUsage;
use Mozex\Campaigns\Sending\DomainMetrics;
use Mozex\Campaigns\Sending\Drivers\DriverManager;
use Mozex\Campaigns\Sending\Drivers\FakeDriver;
use Mozex\Campaigns\Sending\Drivers\FakeSendOnlyDriver;
use Mozex\Campaigns\Sending\Drivers\FakeWebhookDriver;
use Mozex\Campaigns\Sending\Usage;
use Mozex\Campaigns\Support\Docs;
use Mozex\Campaigns\Support\Stubs;
use Mozex\Campaigns\Tests\Fixtures\ScriptedValidator;

it('reads every list\'s counts, the open campaigns and the placeholders with the app\'s values', function (string $driver): void {
    useDatabase($driver);
    $this->freezeSecond();

    config([
        'app.name' => 'Acme',
        'campaigns.postal_address' => '1 Main Street, Springfield',
        'campaigns.privacy_url' => 'https://acme.example/privacy',
        'campaigns.driver' => 'mailgun',
        'campaigns.drivers.mailgun.api_key' => 'key-123',
        'campaigns.test_addresses' => ['Owner@Acme.example'],
        'campaigns.checks.spam_score' => true,
    ]);
    sendFromExample();

    $readers = CampaignList::factory()->create(['key' => 'readers', 'name' => 'Readers']);
    $members = CampaignList::factory()->dynamic()->create(['key' => 'members', 'name' => 'Members', 'double_opt_in' => true]);

    subscriberOn([$readers, $members], ['last_opened_at' => now()->subDays(10)]);
    subscriberOn([$readers], ['last_clicked_at' => now()->subDays(200)]);
    subscriberOn([$readers], ['first_mailed_at' => now()->subDays(20)]);
    subscriberOn([$readers], ['last_opened_at' => now()->subDays(5), 'opted_out_at' => now()]);
    subscriberOn([$readers], ['first_mailed_at' => now()->subMonths(13)]);
    subscriberOn([$readers], status: SubscriptionStatus::Pending);
    subscriberOn([$readers, $members], status: SubscriptionStatus::Unsubscribed);

    $sending = Campaign::factory()->create(['key' => 'october', 'status' => CampaignStatus::Sending, 'recipient_count' => 4, 'started_at' => now()->subHour()]);
    $scheduled = Campaign::factory()->create(['key' => 'november', 'status' => CampaignStatus::Scheduled, 'recipient_count' => 3, 'scheduled_at' => now()->addDay()]);
    Campaign::factory()->create(['key' => 'draft', 'status' => CampaignStatus::Draft]);
    Campaign::factory()->create(['key' => 'done', 'status' => CampaignStatus::Completed]);

    Http::preventStrayRequests();
    Http::fake([
        // The domain's days on the mailer's host; the account's usage on
        // both regions' hosts.
        'https://api.mailgun.net/v1/analytics/metrics' => fn (ClientRequest $request): PromiseInterface => Http::response(['items' => $request['metrics'] === ['processed_count'] ? [mailgunMetricsDay(now(), ['processed_count' => 120])] : []]),
        'https://api.eu.mailgun.net/v1/analytics/metrics' => Http::response(['items' => [mailgunMetricsDay(now(), ['processed_count' => 3000])]]),
    ]);
    config()->set('campaigns.drivers.mailgun.monthly_included', '50000');
    // Every optional extra set up, so no note says one is missing.
    config()->set('campaigns.drivers.mailgun.webhook_signing_key', 'webhook-signing-key');
    config()->set('campaigns.alert_address', 'alerts@acme.example');
    config()->set('campaigns.engagement.sunset_emails', 3);
    config()->set('campaigns.mcp.guards', ['campaigns', 'api']);
    config()->set('campaigns.addresses.validation.driver', 'mailgun');
    $run = AddressRun::factory()->create(['domains_left' => 3, 'newly_undeliverable' => 2]);
    Domain::factory()->due()->create();
    Domain::factory()->create();

    // The app's other mail is read too, so no extra is left unset.
    config()->set('campaigns.addresses.evidence_domains', ['mg.example.com']);
    DeliveryRead::query()->create(['driver' => 'mailgun', 'domain' => 'mg.example.com', 'read_until' => now()]);

    $overview = mcpServer()->actingAs(ApiToken::factory()->readOnly()->create(), 'campaigns')
        ->tool(OverviewTool::class)
        ->assertOk()
        ->assertHasNoErrors();

    $content = structuredContent($overview);

    expect($content['domain']['name'])->toBe('news.example.com')
        ->and($content['domain']['provider']['from'])->toBe(now()->utc()->subDays(DomainSummary::DAYS - 1)->toDateString())
        ->and($content['domain']['provider']['to'])->toBe(now()->utc()->toDateString())
        ->and($content['domain']['provider']['days'])->toHaveCount(DomainSummary::DAYS)
        ->and($content['domain']['provider']['totals'])->toBe(['sent' => 0, 'forwarded' => 0, 'hard_bounces' => 0, 'complaints' => 0, 'unsubscribes' => 0]);

    Http::assertSent(fn (ClientRequest $request): bool => $request['resolution'] === 'day');

    expect($content['usage'])->toBe([
        'read' => true,
        'read_at' => now()->toIso8601String(),
        'period' => 'month',
        'from' => now()->utc()->startOfMonth()->toIso8601String(),
        'to' => now()->utc()->toIso8601String(),
        'sent' => 3120,
        'allowance' => 50000,
        'left' => 46880,
        'past_allowance' => 'billed',
        'per_second' => null,
        'note' => null,
    ]);

    expect($content['app'])->toBe('Acme')
        ->and($content['sending'])->toBe([
            'enabled' => true,
            'driver' => ['name' => 'mailgun', 'abilities' => ['webhooks', 'events', 'suppressions', 'metrics', 'usage', 'deliveries']],
            'mailer' => 'campaigns',
            'from_address' => 'news@news.example.com',
            'from_name' => 'Example News',
            'reply_to' => null,
            'domain' => 'news.example.com',
            'test_addresses' => ['owner@acme.example'],
            'spam_score_check' => true,
            'oldest_job_at' => null,
            'notes' => [],
        ])
        ->and($content['lists'])->toBe([
            [
                'key' => 'members',
                'name' => 'Members',
                'description' => null,
                'kind' => 'dynamic',
                'is_default' => false,
                'double_opt_in' => true,
                'pending' => 0,
                'subscribed' => 1,
                'unsubscribed' => 1,
                'mailable' => 1,
                'tiers' => ['engaged' => 1, 'active' => 0, 'silent' => 0],
            ],
            [
                'key' => 'readers',
                'name' => 'Readers',
                'description' => null,
                'kind' => 'static',
                'is_default' => false,
                'double_opt_in' => false,
                'pending' => 1,
                'subscribed' => 5,
                'unsubscribed' => 1,
                'mailable' => 3,
                'tiers' => ['engaged' => 2, 'active' => 1, 'silent' => 2],
            ],
        ])
        ->and($content['lists_total'])->toBe(2)
        ->and($content['engagement'])->toBe(['engaged_days' => 90, 'active_days' => 365, 'sunset_months' => 12, 'sunset_emails' => 3])
        ->and($content['addresses'])->toBe(['unchecked' => 7, 'domains_due' => 1, 'last_check' => [
            'status' => 'finished',
            'since' => $run->finished_at?->toIso8601String(),
            'scope' => 'everyone',
            'newly_undeliverable' => 2,
            'domains_left' => 3,
            'canary_failed' => false,
            'error' => null,
        ]])
        ->and(array_column($content['campaigns'], 'key'))->toBe(['november', 'october'])
        ->and($content['campaigns'][1])->toMatchArray([
            'uuid' => $sending->uuid,
            'status' => 'sending',
            'recipient_count' => 4,
            'started_at' => now()->subHour()->toIso8601String(),
        ])
        ->and($content['campaigns'][0]['scheduled_at'])->toBe($scheduled->scheduled_at?->toIso8601String())
        ->and($content['campaigns_total'])->toBe(2)
        ->and(array_column($content['placeholders'], 'value', 'name'))->toMatchArray([
            'first_name' => null,
            'postal_address' => '1 Main Street, Springfield',
            'privacy_url' => 'https://acme.example/privacy',
        ])
        ->and(array_keys(array_filter(array_column($content['placeholders'], 'in_subject', 'name'))))->toBe(['first_name', 'name', 'email']);
})->with('databases');

it('stays under the answer limit with every column at its longest', function (string $character): void {
    // Measured as JSON: a quote takes two characters, a control character six.
    foreach (range(1, Overview::LIMIT + 1) as $n) {
        CampaignList::factory()->create(['key' => str_pad("list-{$n}-", 125, 'k'), 'name' => mb_substr(str_repeat($character, 255), 0, 255), 'description' => str_repeat($character, 5000)]);
        Campaign::factory()->create([
            'key' => str_pad("campaign-{$n}-", 125, 'k'),
            'name' => mb_substr(str_repeat($character, 255), 0, 255),
            'status' => CampaignStatus::Paused,
            'pause_reason' => str_repeat($character, 5000),
            'scheduled_at' => now(),
            'started_at' => now(),
            'paused_at' => now(),
            'recipient_count' => 1000000,
        ]);
    }

    // The domain's 30 days, every count at its longest.
    sendFromExample();
    config(['campaigns.domain_daily_caps' => ['news.example.com' => 100_000_000]]);

    // Every note at once beside the full readings: a driver at the longest
    // name whose settings leave its webhooks off (their posts refused), and
    // every optional extra unset.
    $name = str_repeat('d', 50);
    $driver = new class extends FakeDriver implements ChecksSetup
    {
        public function missingSetup(string $ability): ?string
        {
            return $ability === ReceivesWebhooks::class ? 'campaigns.drivers.'.str_repeat('d', 50).'.webhook_signing_key ('.str_repeat('D', 50).'_WEBHOOK_SIGNING_KEY) holds the key its service signs webhooks with' : null;
        }
    };
    Campaigns::extend($name, fn (): FakeDriver => $driver);
    config(['campaigns.driver' => $name, 'campaigns.enabled' => false, 'campaigns.test_addresses' => [], 'campaigns.alert_address' => null]);
    cache()->put(WebhookController::refusedMark($name), true, 86400);

    // A failover queue whose first connection can't say how long its jobs
    // wait, every name it notes at its longest.
    $queue = str_repeat($character, 60);
    config([
        'campaigns.queue.connection' => $queue,
        "queue.connections.{$queue}" => ['driver' => 'failover', 'connections' => ["{$queue}-first"]],
        "queue.connections.{$queue}-first" => ['driver' => str_repeat($character, 60)],
    ]);

    // The longest house rules a save allows, in quotes, the costliest
    // characters they may hold, and the reply-to address at its longest.
    app(SetHouseRulesAction::class)->execute(str_repeat('"', CampaignsServer::houseRulesRoom(1)), 0, str_repeat($character, 255));
    config()->set('campaigns.mail.reply_to', str_pad('r', 64, 'r').'@'.str_repeat('d', 63).'.'.str_repeat('d', 63).'.'.str_repeat('d', 57).'.com');

    // Every test address an agent may add, each at the longest an address
    // can be: they cost more than the note their absence gives.
    foreach (range(1, AddTestAddressAction::MAX) as $n) {
        TestAddress::factory()->create(['email' => str_pad("r{$n}-", 64, 'r').'@'.str_repeat('d', 63).'.'.str_repeat('d', 63).'.'.str_repeat('d', 57).'.com']);
    }

    foreach (range(0, DomainSummary::DAYS - 1) as $day) {
        $driver->count(now()->utc()->subDays($day)->toDateString(), array_fill_keys(DomainMetrics::COUNTS, 1_000_000_000));
    }

    // The account's usage, every count at its longest and its notes past
    // the cut.
    $driver->used(PHP_INT_MAX, PHP_INT_MAX, Usage::DAY, enforced: true, perSecond: 123456.789012345, notes: [str_repeat($character, 5000), str_repeat($character, 5000)]);

    // Gmail's 14 days, every rate with its most digits over the stop line,
    // and Google's checks at their longest for both domains.
    $days = [];

    foreach (range(1, GmailReading::DAYS) as $day) {
        $days[now()->utc()->subDays($day)->toDateString()] = array_fill_keys(array_keys(GmailReading::METRICS), 0.1234567);
    }

    $checks = [
        'domainId' => str_repeat('d', 253),
        'rowData' => array_map(fn (int $n): array => ['requirement' => str_pad("R{$n}_", 40, 'X'), 'status' => ['status' => str_repeat('N', 40)]], range(1, GmailReading::REQUIREMENTS + 5)),
        'oneClickUnsubscribeVerdict' => ['status' => ['status' => str_repeat('N', 40)], 'reason' => str_repeat('R', 40)],
        'honorUnsubscribeVerdict' => ['status' => ['status' => str_repeat('N', 40)], 'reason' => str_repeat('R', 40)],
        'deliverabilityStatusVerdict' => ['state' => ['status' => str_repeat('N', 40)], 'reason' => str_repeat('R', 40)],
    ];

    fakeGoogle(postmasterStats($days), ['complianceData' => $checks, 'subdomainComplianceData' => $checks]);

    // The last address check refused, its reason the longest shown.
    Domain::factory()->due()->create();
    AddressRun::factory()->create([
        'requested_at' => now(), 'scope' => AddressRun::AUDIENCE, 'canary_failed' => true,
        'newly_undeliverable' => 4_000_000_000, 'domains_left' => 4_000_000_000, 'error' => mb_substr(str_repeat($character, 500), 0, 500),
    ]);

    $content = structuredContent(mcpServer()->actingAs(ApiToken::factory()->readOnly()->create(), 'campaigns')
        ->tool(OverviewTool::class)
        ->assertOk()
        ->assertHasNoErrors());

    expect($content['sending']['notes'])->toHaveCount(9)
        ->and($content['sending']['notes'][5])->toContain('waits for a first run by a person')
        ->and($content['sending']['notes'][6])->toStartWith('Only campaign mail proves addresses')
        ->and(mb_strlen($content['addresses']['last_check']['error']))->toBe(AddressChecks::ERROR_LENGTH + 3)
        ->and($content['sending']['notes'][0])->toContain('reached its webhook route')
        ->and($content['sending']['notes'][7])->toContain('can\'t say how long its jobs wait')
        ->and($content['sending']['test_addresses'])->toHaveCount(AddTestAddressAction::MAX)
        ->and($content['domain']['provider']['days'])->toHaveCount(DomainSummary::DAYS)
        ->and($content['domain']['gmail']['warning'])->toContain('stop line')
        ->and($content['domain']['gmail']['compliance']['subdomain']['requirements'])->toHaveCount(GmailReading::REQUIREMENTS)
        ->and($content['usage']['sent'])->toBe(PHP_INT_MAX)
        ->and(mb_strlen($content['usage']['note']))->toBe(ProviderUsage::NOTE_LENGTH + 3)
        ->and($content['lists'])->toHaveCount(Overview::LIMIT)
        ->and($content['lists_total'])->toBe(Overview::LIMIT + 1)
        ->and($content['campaigns'])->toHaveCount(Overview::LIMIT)
        ->and($content['campaigns_total'])->toBe(Overview::LIMIT + 1)
        ->and(mb_strlen($content['campaigns'][0]['pause_reason']))->toBe(Overview::PAUSE_REASON_LENGTH + 3)
        ->and(mb_strlen((string) $content['house_rules']['text']))->toBe(CampaignsServer::houseRulesRoom(1))
        // Every list's description while they all fit, else none, with a
        // word: in quotes they don't.
        ->and(array_column($content['lists'], 'description'))->toHaveCount($character === '"' ? 0 : Overview::LIMIT)
        ->and($content['lists_note'])->toBe($character === '"' ? Overview::LISTS_NOTE : null);

    // The first check run since, the last one's resolver still not to be
    // trusted, and the last paid validation stopped for the longest reason.
    AddressRun::factory()->create();
    AddressRun::factory()->create(['requested_at' => now(), 'scope' => AddressRun::AUDIENCE, 'canary_failed' => true, 'error' => mb_substr(str_repeat($character, 500), 0, 500)]);
    ScriptedValidator::answers();
    ValidationRun::factory()->create(['finished_at' => now(), 'error' => mb_substr(str_repeat($character, 500), 0, 500)]);

    $content = structuredContent(mcpServer()->actingAs(ApiToken::factory()->readOnly()->create(), 'campaigns')
        ->tool(OverviewTool::class)
        ->assertOk()
        ->assertHasNoErrors());

    expect($content['sending']['notes'])->toHaveCount(10)
        ->and($content['sending']['notes'][7])->toStartWith('A paid validation of addresses stopped')
        ->and(mb_strlen((string) json_encode($content, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)))->toBeLessThanOrEqual(CampaignsTool::RESULT_LIMIT);
})->with('costly characters');

it('says what is switched off or missing, and what a driver without each ability can\'t do', function (): void {
    app(DriverManager::class)->swap('fake', new FakeSendOnlyDriver);
    config([
        'campaigns.enabled' => false,
        'campaigns.test_addresses' => [],
        'campaigns.mail.from' => ['address' => null, 'name' => null],
        'campaigns.mail.domain' => null,
        'mail.from.address' => null,
    ]);

    $overview = mcpServer()->actingAs(ApiToken::factory()->readOnly()->create(), 'campaigns')
        ->tool(OverviewTool::class)
        ->assertOk();

    $sending = structuredContent($overview)['sending'];

    // No usage is read, never a count of 0.
    expect(structuredContent($overview)['usage'])->toMatchArray(['read' => false, 'period' => null, 'sent' => null, 'allowance' => null, 'left' => null])
        ->and(structuredContent($overview)['usage']['note'])->toBe('The campaigns driver "fake" reads no usage, so what the account sent against its plan or quota isn\'t known here.');

    expect($sending['enabled'])->toBeFalse()
        ->and($sending['driver'])->toBe(['name' => 'fake', 'abilities' => []])
        ->and($sending['domain'])->toBeNull()
        ->and($sending['notes'])->toHaveCount(10)
        ->and($sending['notes'][0])->toStartWith('No sending domain is configured')
        // One warning for neither webhooks nor logs.
        ->and($sending['notes'][1])->toStartWith('The campaigns driver "fake" reads nothing back from its service (no webhooks, no logs), so')
        ->and($sending['notes'][1])->toContain('the stop-loss sees only what is refused while sending, only a refusal naming a bad mailbox blocks an address')
        ->and($sending['notes'][2])->toStartWith('The campaigns driver "fake" reads no suppression lists')
        ->and($sending['notes'][3])->toStartWith('Sending is switched off')
        ->and($sending['notes'][4])->toStartWith('No test addresses are set')
        // The optional extras left off, each with what it adds and its page.
        ->and($sending['notes'][5])->toStartWith('No alert address is set')
        ->and($sending['notes'][5])->toEndWith('https://mozex.dev/docs/laravel-campaigns/v1/reference/events.')
        ->and($sending['notes'][6])->toStartWith('The spam score check is off')
        ->and($sending['notes'][6])->toEndWith('https://mozex.dev/docs/laravel-campaigns/v1/campaigns/emails.')
        ->and($sending['notes'][7])->toBe('Nobody is dropped for the emails they ignore (engagement.sunset_emails isn\'t set): with it, 3 say, a silent person who ignored that many campaign emails is no longer mailed, well before sunset_months. update_settings sets it. See '.Docs::url(Docs::ENGAGEMENT).'.')
        ->and($sending['notes'][8])->toBe('The daily address check waits for a first run by a person on the server: php artisan campaigns:check-addresses, a dry run, then again with --force once its numbers look right. It finds the addresses no mail can reach. See '.Docs::url(Docs::ADDRESSES).'.')
        ->and($sending['notes'][9])->toBe('Chat apps (claude.ai, Claude\'s apps, ChatGPT, Claude Code) can\'t sign in here: the user model doesn\'t implement HasCampaignRights, which says who may use the campaigns server, so only the package\'s tokens sign in. See https://mozex.dev/docs/laravel-campaigns/v1/getting-started/connecting-agents.');

    // Webhooks without logs: each missing ability on its own.
    app(DriverManager::class)->swap('fake', new FakeWebhookDriver);
    $webhooksOnly = structuredContent(agent(Rights::Read)->tool(OverviewTool::class)->assertOk())['sending']['notes'];

    expect($webhooksOnly[1])->toStartWith('The campaigns driver "fake" reads no logs')
        ->and(implode(' ', $webhooksOnly))->not->toContain('reads nothing back');

    // A driver with every ability but counts, and one that can't be built.
    sendFromExample();
    config(['campaigns.test_addresses' => ['owner@example.com'], 'campaigns.enabled' => true]);
    app(DriverManager::class)->swap('fake', new class extends FakeSendOnlyDriver implements ReadsEvents, ReadsSuppressions, ReceivesWebhooks {});
    $noCounts = structuredContent(agent(Rights::Read)->tool(OverviewTool::class)->assertOk());
    config(['campaigns.driver' => 'postmark']);
    $unknown = structuredContent(agent(Rights::Read)->tool(OverviewTool::class)->assertOk());

    expect($noCounts['sending']['driver']['abilities'])->toBe(['webhooks', 'events', 'suppressions'])
        ->and($noCounts['domain']['provider'])->toBeNull()
        ->and($noCounts['sending']['notes'])->toContain('The campaigns driver "fake" counts nothing by day, so domain.provider is null.')
        ->and($unknown['sending']['driver'])->toBe(['name' => 'postmark', 'abilities' => []])
        ->and($unknown['domain']['provider'])->toBeNull()
        ->and($unknown['sending']['notes'])->toHaveCount(6)
        ->and($unknown['sending']['notes'][0])->toStartWith('No campaigns driver is called "postmark"')
        ->and($unknown['usage']['read'])->toBeFalse()
        ->and($unknown['usage']['note'])->toStartWith('No campaigns driver is called "postmark"');
});

it('says what keeps the address checks from running, one thing at a time', function (): void {
    sendFromExample();
    config()->set('campaigns.alert_address', 'alerts@example.com');
    $read = fn (): array => structuredContent(agent(Rights::Read)->tool(OverviewTool::class)->assertOk()->assertHasNoErrors());
    $notes = fn (array $overview): array => array_values(array_filter($overview['sending']['notes'], fn (string $note): bool => str_contains($note, 'address check')));

    expect($notes($read()))->toHaveCount(1)->{0}->toContain('waits for a first run by a person');

    // A run an agent asked for isn't that run.
    $asked = AddressRun::factory()->create(['requested_at' => now()]);
    expect($notes($read())[0])->toContain('waits for a first run by a person');

    AddressRun::factory()->create();
    expect($notes($read()))->toBe([]);

    AddressRun::factory()->create(['canary_failed' => true, 'by_hand' => false]);
    expect($notes($read()))->toHaveCount(1)->{0}->toContain('stopped looking domains up');

    Schema::table('campaign_subscribers', fn (Blueprint $table) => $table->dropColumn('address_checked_at'));
    app(Stubs::class)->forget();
    $overview = $read();

    expect($overview['addresses'])->toBeNull()
        ->and($notes($overview))->toHaveCount(1)->{0}->toContain('need the 1.1 migration');
});

it('shows the sending domain\'s standing: its last 24 hours, its daily cap and the provider\'s counts', function (string $driver): void {
    useDatabase($driver);
    $this->freezeSecond();
    Queue::fake([SendMessageJob::class]);
    config(['campaigns.domain_daily_caps' => ['news.example.com' => 500]]);
    $campaign = sendingCampaign(1);

    sends($campaign, 98);
    sends($campaign, 2, hardBounce());
    sends($campaign, 1, ['complained_at' => now()]);
    sends($campaign, 3, ['claimed_at' => now()->subHour()]);
    // Older than a day: neither in the last 24 hours nor the cap's.
    sends($campaign, 50, ['claimed_at' => now()->subDays(2)], now()->subDays(2));
    Subscriber::factory()->create(['confirmation_sent_at' => now()->subHour()]);

    fakeDriver()
        ->count(now()->utc()->toDateString(), ['sent' => 104, 'hard_bounces' => 2, 'complaints' => 1])
        ->count(now()->utc()->subDays(DomainSummary::DAYS)->toDateString(), ['sent' => 9999]);

    $domain = structuredContent(agent(Rights::Read)->tool(OverviewTool::class)->assertOk())['domain'];

    expect($domain['name'])->toBe('news.example.com')
        ->and($domain['last_24_hours'])->toEqual([
            'sends' => 104,
            'hard_bounces' => 2,
            'complaints' => 1,
            'unsubscribes' => 0,
            'hard_bounce_rate' => 1.923,
            'complaint_rate' => 0.962,
            'unsubscribe_rate' => 0,
        ])
        ->and($domain['daily_cap'])->toBe(['cap' => 500, 'claimed' => 3, 'confirmations' => 1, 'left' => 496])
        ->and($domain['provider']['days'])->toHaveCount(DomainSummary::DAYS)
        ->and($domain['provider']['days'][DomainSummary::DAYS - 1])->toBe(['date' => now()->utc()->toDateString(), 'sent' => 104, 'forwarded' => 0, 'hard_bounces' => 2, 'complaints' => 1, 'unsubscribes' => 0])
        // The day before the 30 isn't counted.
        ->and($domain['provider']['totals']['sent'])->toBe(104);

    fakeDriver()->failReads(CampaignsException::providerUnreadable('Mailgun answered 503 when its logs, suppressions or metrics were read.'));
    $overview = structuredContent(agent(Rights::Read)->tool(OverviewTool::class)->assertOk());

    expect($overview['domain']['provider'])->toBeNull()
        ->and($overview['domain']['last_24_hours']['sends'])->toBe(104)
        ->and(array_slice($overview['sending']['notes'], -1))->toBe(['The provider\'s numbers for news.example.com couldn\'t be read: Mailgun answered 503 when its logs, suppressions or metrics were read.']);

    // With no exception given, as the docs show it, reads fail too, until
    // they're made to work again.
    fakeDriver()->failReads();
    $failing = structuredContent(agent(Rights::Read)->tool(OverviewTool::class)->assertOk());
    fakeDriver()->readsWork();

    expect($failing['domain']['provider'])->toBeNull()
        ->and(structuredContent(agent(Rights::Read)->tool(OverviewTool::class)->assertOk())['domain']['provider'])->not->toBeNull();
})->with('databases');

it('shows Gmail\'s spam rate, authentication and checks for the sending domain', function (): void {
    $this->travelTo(now()->parse('2026-11-23 15:00:00Z'));
    sendFromExample();
    fakeGoogle(postmasterStats(['2026-11-21' => ['spam_rate' => 0.0012, 'dkim_success_rate' => 1.0, 'spf_success_rate' => 1.0, 'dmarc_success_rate' => 0.98]]));

    $gmail = structuredContent(agent(Rights::Read)->tool(OverviewTool::class)->assertOk()->assertHasNoErrors())['domain']['gmail'];

    expect($gmail)->toMatchArray([
        'read' => true,
        'read_at' => '2026-11-23T15:00:00+00:00',
        'spam_rate' => 0.12,
        'spam_rate_date' => '2026-11-21',
        'warning' => 'Gmail\'s spam rate for news.example.com was 0.12% on 2026-11-21, at or above the 0.1% Google asks bulk senders to stay under.',
        'note' => null,
        'from' => '2026-11-09',
        'to' => '2026-11-22',
    ])
        ->and($gmail['days'])->toHaveCount(GmailReading::DAYS)
        ->and($gmail['days'][12])->toEqual(['date' => '2026-11-21', 'spam_rate' => 0.12, 'dkim_success_rate' => 100, 'spf_success_rate' => 100, 'dmarc_success_rate' => 98])
        ->and($gmail['compliance']['subdomain']['requirements']['USER_REPORTED_SPAM_RATE'])->toBe('NEEDS_WORK')
        ->and($gmail['compliance']['registrable_domain']['deliverability'])->toBe(['status' => 'COMPLIANT', 'reason' => 'USER_FEEDBACK_LOW']);

    Http::assertSentCount(3);
});

it('says Gmail isn\'t read without a key, and shows a requirement-less check as an object', function (): void {
    sendFromExample();
    Http::preventStrayRequests();

    $gmail = structuredContent(agent(Rights::Read)->tool(OverviewTool::class)->assertOk()->assertHasNoErrors())['domain']['gmail'];

    expect($gmail['read'])->toBeFalse()
        ->and($gmail['note'])->toContain('CAMPAIGNS_POSTMASTER_CREDENTIALS');

    Http::assertNothingSent();

    fakeGoogle(compliance: ['complianceData' => ['domainId' => 'example.com', 'rowData' => []]]);

    expect(structuredContent(agent(Rights::Read)->tool(OverviewTool::class)->assertOk()->assertHasNoErrors())['domain']['gmail']['compliance'])
        ->toBe(['registrable_domain' => ['domain' => 'example.com', 'requirements' => [], 'one_click_unsubscribe' => null, 'honor_unsubscribe' => null, 'deliverability' => null], 'subdomain' => null])
        // Kept as a JSON object, as the schema says, though empty.
        ->and(json_encode(GmailReading::for('news.example.com')['compliance']))->toContain('"requirements":{}');
});

it('asks Mailgun nothing for the domain\'s numbers without the key that reads them, and says so', function (): void {
    Http::preventStrayRequests();
    sendFromExample();
    config(['campaigns.driver' => 'mailgun', 'campaigns.drivers.mailgun.api_key' => null]);

    $content = structuredContent(agent(Rights::Read)->tool(OverviewTool::class)->assertOk());

    expect($content['domain']['provider'])->toBeNull()
        ->and($content['domain']['last_24_hours']['sends'])->toBe(0)
        ->and($content['sending']['notes'][0])->toStartWith('The campaigns driver "mailgun" reads nothing back from its service (no webhooks, no logs) until')
        ->and($content['sending']['notes'][0])->toContain('CAMPAIGNS_MAILGUN_API_KEY')
        ->and($content['sending']['notes'][1])->toStartWith('The campaigns driver "mailgun" doesn\'t use its suppression lists, its daily counts and its usage until');

    Http::assertNothingSent();
});

it('shows a count the provider doesn\'t keep as null, never 0', function (): void {
    sendFromExample();
    fakeDriver()->count(now()->utc()->toDateString(), ['sent' => 7, 'forwarded' => null, 'unsubscribes' => null]);

    $provider = structuredContent(agent(Rights::Read)->tool(OverviewTool::class)->assertOk())['domain']['provider'];

    expect($provider['days'][DomainSummary::DAYS - 1])->toBe(['date' => now()->utc()->toDateString(), 'sent' => 7, 'forwarded' => null, 'hard_bounces' => 0, 'complaints' => 0, 'unsubscribes' => null])
        ->and($provider['totals'])->toBe(['sent' => 7, 'forwarded' => 0, 'hard_bounces' => 0, 'complaints' => 0, 'unsubscribes' => 0]);
});

it('says what the deliveries read would add, why it can\'t run, or that it waits for a first run by hand', function (): void {
    $notes = fn (): array => array_values(array_filter(
        structuredContent(agent(Rights::Read)->tool(OverviewTool::class)->assertOk())['sending']['notes'],
        fn (string $note): bool => str_contains($note, 'campaigns:read-deliveries') || str_contains($note, 'evidence_domains'),
    ));

    $unset = $notes();

    config()->set('campaigns.addresses.evidence_domains', ['mg.example.com', 'mail.example.com']);
    $waiting = $notes();

    DeliveryRead::query()->create(['driver' => 'fake', 'domain' => 'mg.example.com', 'read_until' => now()]);
    DeliveryRead::query()->create(['driver' => 'fake', 'domain' => 'mail.example.com', 'read_until' => now()]);
    $started = $notes();

    app(DriverManager::class)->swap('fake', new FakeSendOnlyDriver);
    $cannot = $notes();

    // Another driver still reads them while this one sends.
    config()->set('campaigns.drivers.mailgun.api_key', 'key-reader');
    $another = $notes();
    config()->set('campaigns.drivers.mailgun.api_key', null);

    config()->set('campaigns.addresses.evidence_domains', []);

    expect($unset)->toBe(['Only campaign mail proves addresses: campaigns.addresses.evidence_domains (CAMPAIGNS_EVIDENCE_DOMAINS) names none of the domains the app\'s other mail goes out through. With them, campaigns:read-deliveries proves every address a sign-in link or receipt reached, so fewer people read as unknown. See '.Docs::url(Docs::EXTRAS).'.'])
        ->and($waiting)->toHaveCount(1)
        ->and($waiting[0])->toStartWith('The daily deliveries read waits for a first run by a person on the server for 2 of the evidence domains')
        ->and($started)->toBe([])
        ->and($another)->toHaveCount(1)
        ->and($another[0])->toStartWith('The daily deliveries read waits for a first run by a person on the server for 2 of the evidence domains')
        ->and($cannot)->toBe(['The campaigns driver "fake" can\'t read the app\'s other mail from its service\'s logs, so campaigns.addresses.evidence_domains proves no address. See '.Docs::url(Docs::EXTRAS).'.'])
        // A driver that could never read it: nothing to add.
        ->and($notes())->toBe([]);
});
