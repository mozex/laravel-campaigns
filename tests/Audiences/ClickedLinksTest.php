<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Mozex\Campaigns\Actions\CreateCampaignAction;
use Mozex\Campaigns\Actions\ForgetSubscriberAction;
use Mozex\Campaigns\Actions\FreezeReportAction;
use Mozex\Campaigns\Actions\OptOutAction;
use Mozex\Campaigns\Actions\PumpCampaignsAction;
use Mozex\Campaigns\Actions\SaveAudienceAction;
use Mozex\Campaigns\Actions\StartCampaignAction;
use Mozex\Campaigns\Audiences\AudienceDefinition;
use Mozex\Campaigns\Audiences\CampaignAudience;
use Mozex\Campaigns\Audiences\ClickedLinks;
use Mozex\Campaigns\Audiences\SubscriberFilters;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Content\EmailContent;
use Mozex\Campaigns\Content\EmailSource;
use Mozex\Campaigns\Enums\CampaignStatus;
use Mozex\Campaigns\Enums\FeedbackType;
use Mozex\Campaigns\Enums\MessageStatus;
use Mozex\Campaigns\Enums\Rights;
use Mozex\Campaigns\Jobs\ProcessFeedbackJob;
use Mozex\Campaigns\Jobs\SendMessageJob;
use Mozex\Campaigns\Mcp\Tools\GetCampaignReportTool;
use Mozex\Campaigns\Models\Campaign;
use Mozex\Campaigns\Models\CampaignLink;
use Mozex\Campaigns\Models\CampaignList;
use Mozex\Campaigns\Models\CampaignMessage;
use Mozex\Campaigns\Models\ProviderEvent;
use Mozex\Campaigns\Models\Revision;
use Mozex\Campaigns\Models\Subscriber;
use Mozex\Campaigns\Reports\CampaignReport;
use Mozex\Campaigns\Reports\ReportSummary;
use Mozex\Campaigns\Sending\OutgoingMessage;
use Mozex\Campaigns\Support\ConsentContext;

/**
 * A campaign sent to the named readers, each reading the language after the
 * colon (English without one).
 *
 * @param  list<EmailContent>  $contents
 * @param  list<string>  $readers
 * @param  array<string, mixed>  $settings
 */
function sentWithLinks(array $contents, array $readers, array $settings = []): Campaign
{
    Queue::fake([SendMessageJob::class, ProcessFeedbackJob::class]);
    sendFromExample();
    config()->set('app.url', 'https://example.com');
    $list = CampaignList::factory()->create(['key' => 'readers']);

    foreach ($readers as $reader) {
        [$name, $locale] = [...explode(':', $reader), 'en'];
        subscriberOn([$list], ['email' => "{$name}@example.org", 'locale' => $locale]);
    }

    $campaign = app(CreateCampaignAction::class)->execute('spring', 'Spring', EmailSource::contents($contents), ['lists' => ['readers'], ...$settings])->campaign;
    app(StartCampaignAction::class)->execute($campaign, count($readers));
    app(PumpCampaignsAction::class)->execute();
    Queue::pushed(SendMessageJob::class)->each(fn (SendMessageJob $job) => app()->call([$job, 'handle']));

    return $campaign->refresh();
}

/**
 * Opens the reader's tracked link to the address (as the email went out
 * with it), in a browser.
 */
function clickAs(string $reader, string $url): void
{
    $email = collect(fakeDriver()->sent())->firstOrFail(fn (OutgoingMessage $email): bool => $email->to === "{$reader}@example.org");
    $key = CampaignLink::query()->where('url', $url)->value('key');

    expect(preg_match('~https?://[^"]+(/campaigns/l/'.$key.'/[A-Za-z0-9]+)~', $email->html, $link))->toBe(1);
    test()->get($link[1], ['User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/141.0.0.0 Safari/537.36'])->assertRedirect($url);
}

/**
 * Applies the clicks recorded so far, as a worker does a minute later.
 */
function applyClicks(): void
{
    test()->travel(ProcessFeedbackJob::ENGAGEMENT_DELAY + 10)->seconds();
    Queue::pushed(ProcessFeedbackJob::class)->each(fn (ProcessFeedbackJob $job) => app()->call([$job, 'handle']));
}

/**
 * The readers the filter finds by what they did with the campaign's links,
 * sorted.
 *
 * @param  list<string>  $links
 * @return list<string>
 */
function whoClicked(array $links, string $outcome = 'clicked', string $campaign = 'spring'): array
{
    return SubscriberFilters::fromArray(['campaigns' => [['campaign' => $campaign, 'outcome' => $outcome, 'links' => $links]]])
        ->apply(Subscriber::query())
        ->pluck('email')
        ->map(fn (string $email): string => (string) strstr($email, '@', true))
        ->sort()
        ->values()
        ->all();
}

/**
 * A campaign already sent, its email in English holding the HTML.
 *
 * @param  array<string, mixed>  $attributes
 */
function campaignWithHtml(string $html, array $attributes = []): Campaign
{
    $campaign = Campaign::factory()->create(['key' => 'spring', 'status' => CampaignStatus::Sending, ...$attributes]);
    $revision = Revision::factory()->of($campaign)->withContent('en', ['html' => $html])->create();
    $campaign->forceFill(['frozen_revision_id' => $revision->id])->save();

    return $campaign;
}

beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-03-03 12:00:00'));
});

it('finds by a label or an address the people the report counts, and no scanner', function (string $driver): void {
    useDatabase($driver);
    $long = 'https://shop.test/search?q='.str_repeat('long-', 60);
    $english = <<<HTML
        <!--[if mso]><v:roundrect href="https://example.com/speed" data-campaigns-label="speed"><center>Faster</center></v:roundrect><![endif]-->
        <a href="https://example.com/speed" data-campaigns-label="speed">Faster</a> <a href="https://example.com/speed">Faster still</a>
        <a href="https://shop.test/fast" data-campaigns-label="speed">Our guide</a>
        <a href="https://example.com/2024" data-campaigns-label="2024">2024</a>
        <a href="https://social.test/@brand">Follow us</a> <a href="{$long}">Search</a>{{footer}}
        HTML;
    $french = '<a href="https://example.com/fr/vitesse" data-campaigns-label="speed">Plus vite</a>{{footer}}';
    $campaign = sentWithLinks(
        [campaignEmail(html: $english), campaignEmail('fr', $french)],
        ['ann', 'ben', 'cat', 'dan', 'eve', 'fay:fr', 'gus', 'scanner'],
    );

    // The app's own links went out with the campaign's UTM tags.
    $tagged = fn (string $path): string => (string) CampaignLink::query()->where('url', 'like', "https://example.com/{$path}?utm_%")->value('url');
    $this->travel(5)->minutes();

    foreach ([['ann', $tagged('speed')], ['ben', 'https://shop.test/fast'], ['cat', $tagged('speed')], ['dan', $tagged('speed')], ['eve', $tagged('2024')], ['eve', 'https://social.test/@brand'], ['fay', $tagged('fr/vitesse')]] as [$reader, $url]) {
        clickAs($reader, $url);
        $this->travel(20)->seconds();
    }

    // Both of ben's speed links: one person, not two.
    clickAs('ben', $tagged('speed'));
    $this->travel(20)->seconds();
    clickAs('gus', $long);

    // A scanner opens every link at once, each in a browser's name.
    foreach ([$tagged('speed'), 'https://shop.test/fast', $tagged('2024')] as $url) {
        clickAs('scanner', $url);
    }

    // A click counts here once applied: until then it may be a scanner's.
    expect(whoClicked(['speed']))->toBe([])
        ->and(whoClicked(['speed'], 'not_clicked'))->toHaveCount(8);
    applyClicks();

    expect(CampaignReport::build($campaign)['labels'])->toBe([['label' => 'speed', 'people' => 5], ['label' => '2024', 'people' => 1]])
        ->and(whoClicked(['speed']))->toBe(['ann', 'ben', 'cat', 'dan', 'fay']);

    // One clicker leaves, what their click led to going with them, and
    // another unsubscribes from everything.
    app(ForgetSubscriberAction::class)->execute(Subscriber::findByEmail('dan@example.org'));
    app(OptOutAction::class)->execute(Subscriber::findByEmail('cat@example.org'), new ConsentContext(source: 'test'));

    $report = CampaignReport::build($campaign);
    $recipients = (new CampaignAudience([CampaignList::query()->value('id')], AudienceDefinition::fromArray(['filters' => ['campaigns' => [['campaign' => 'spring', 'outcome' => 'clicked', 'links' => ['speed']]]]])))
        ->recipients()->orderBy('email')->pluck('email')->all();

    expect($report['labels'])->toBe([['label' => 'speed', 'people' => 4], ['label' => '2024', 'people' => 1]])
        ->and($report['labels_total'])->toBe(2)
        ->and(whoClicked(['speed']))->toBe(['ann', 'ben', 'cat', 'fay'])
        ->and($recipients)->toBe(['ann@example.org', 'ben@example.org', 'fay@example.org'])
        ->and(whoClicked(['2024']))->toBe(['eve'])
        ->and(whoClicked(['2024', $long]))->toBe(['eve', 'gus'])
        ->and(whoClicked(['https://social.test/[address]']))->toBe(['eve'])
        ->and(whoClicked(['speed'], 'not_clicked'))->toBe(['eve', 'gus', 'scanner'])
        ->and(whoClicked(['2024'], 'not_clicked'))->toBe(['ann', 'ben', 'cat', 'fay', 'gus', 'scanner']);

    // Each link as the tool shows it, cut or not, finds the people counted
    // beside it; the click of the one who left names no link any more.
    $shown = structuredContent(agent(Rights::Read)->tool(GetCampaignReportTool::class, ['key' => 'spring'])->assertOk());
    $links = collect($shown['links'])->reject(fn (array $link): bool => $link['url'] === 'unknown');

    expect($links->pluck('label', 'url')->sortKeys()->all())->toBe(collect([
        $tagged('speed') => 'speed', 'https://shop.test/fast' => 'speed', $tagged('fr/vitesse') => 'speed', $tagged('2024') => '2024',
        'https://social.test/[address]' => null, substr($long, 0, ReportSummary::URL_LENGTH).'...' => null,
    ])->sortKeys()->all())->and($shown['labels'])->toBe($report['labels']);

    foreach ($links as $link) {
        expect(whoClicked([$link['url']]))->toHaveCount($link['people']);
    }
})->with('databases');

it('tells two addresses apart by case, and refuses two it can\'t tell apart', function (string $driver): void {
    useDatabase($driver);
    $campaign = campaignWithHtml('<a href="https://shop.test/Sale">A</a><a href="https://shop.test/sale">B</a><a href="https://social.test/@one">C</a><a href="https://social.test/@two">D</a><a href="https://shop.test/?for=owner@shop.test">E</a>{{footer}}');

    foreach (['upper' => 'https://shop.test/Sale', 'lower' => 'https://shop.test/sale', 'social' => 'https://social.test/[address]'] as $name => $url) {
        $message = CampaignMessage::factory()->for($campaign)->for(Subscriber::factory()->create(['email' => "{$name}@example.org"]))->create(['status' => MessageStatus::Delivered, 'clicked_at' => now()]);
        ProviderEvent::factory()->for($message, 'message')->create(['type' => FeedbackType::Clicked, 'payload' => ['url' => $url], 'processed_at' => now()]);
    }

    expect(whoClicked(['https://shop.test/Sale']))->toBe(['upper'])
        ->and(whoClicked(['https://shop.test/sale']))->toBe(['lower'])
        // The report's row, which counts both profiles' clicks together.
        ->and(whoClicked(['https://social.test/[address]']))->toBe(['social'])
        ->and(fn (): array => whoClicked(['https://social.test/@one']))
        ->toThrow(CampaignsException::class, 'keeps clicks on that link as "https://social.test/[address]", since a part of an address holding an @ and anything past 2,000 characters isn\'t stored; several of its links are kept as that one')
        ->and(fn (): array => whoClicked(['https://shop.test/?for=owner@shop.test']))
        ->toThrow(CampaignsException::class, 'keeps clicks on that link as "https://shop.test/?for=[address]", since a part of an address holding an @ and anything past 2,000 characters isn\'t stored; name it so')
        ->and(whoClicked(['https://shop.test/?for=[address]']))->toBe([])
        // One the email doesn't hold, though its clicks would be stored alike.
        ->and(fn (): array => whoClicked(['https://shop.test/?for=ada@example.org']))
        ->toThrow(CampaignsException::class, 'has no link to the address given; "https://shop.test/?for=[address]" is how it keeps clicks on another of its links');
})->with('databases');

it('refuses a link it can\'t tell, naming the ones the campaign has', function (string $link, string $message): void {
    $start = 'https://shop.test/'.str_repeat('a', 250);
    campaignWithHtml('<a href="https://shop.test/speed" data-campaigns-label="speed">A</a><a href="'.$start.'1">B</a><a href="'.$start.'2">C</a>'
        .'<a href="https://shop.test/quiet" data-campaigns-label="quiet" data-campaigns-no-track>D</a>{{footer}}');

    expect(fn (): array => whoClicked([$link]))->toThrow(CampaignsException::class, $message);
})->with([
    'a label it doesn\'t have' => ['sped', 'The filter "campaigns" can\'t be used: the campaign "spring" has no tracked link with the label or address "sped"; its labels are speed, and its links https://shop.test/speed, https://shop.test/aaa'],
    'an address it doesn\'t have' => ['https://shop.test/spee', 'has no tracked link with the label or address "https://shop.test/spee"'],
    'a label on links nobody tracks' => ['quiet', 'has the label "quiet" only on links whose clicks aren\'t tracked'],
    'an address nobody tracks' => ['https://shop.test/quiet', 'has no tracked link'],
    'an email address' => ['ada@example.org', 'the label or address "[address]"; its labels'],
    'an email address to write to' => ['mailto:ada%40example.org', 'the label or address "mailto:[address]"; its labels'],
    'a cut address two links start with' => ['https://shop.test/'.str_repeat('a', 182).'...', 'has 2 links that start with "https://shop.test/aaa'],
    'a cut address no link starts with' => ['https://shop.test/b...', 'has no tracked link'],
]);

it('reads a cut address as the one link that starts so', function (): void {
    // Past 2,000 characters a click is stored cut, so the two last links'
    // clicks are one row.
    $past = 'https://shop.test/?q='.str_repeat('x', 2000);
    campaignWithHtml('<a href="https://shop.test/speed">A</a><a href="https://shop.test/wait...">B</a><a href="https://shop.test/wait-for-it">C</a><a href="'.$past.'1">D</a><a href="'.$past.'2">E</a>{{footer}}');
    $of = fn (string $name): array => ClickedLinks::of(Campaign::forKey('spring'))->addresses([$name]);

    expect($of('https://shop.test/sp...'))->toBe(['https://shop.test/speed'])
        // An address that ends in dots of its own.
        ->and($of('https://shop.test/wait...'))->toBe(['https://shop.test/wait...'])
        ->and($of('https://shop.test/wait-...'))->toBe(['https://shop.test/wait-for-it'])
        ->and($of('https://shop.test/?q=xxx...'))->toBe([substr($past, 0, 1997).'...'])
        ->and($of(substr($past, 0, 1997).'...'))->toBe([substr($past, 0, 1997).'...'])
        ->and(fn (): array => $of($past.'1'))->toThrow(CampaignsException::class, 'several of its links are kept as that one');
});

it('names a long link in a form it then takes, though another starts the same', function (): void {
    $start = 'https://shop.test/?'.str_repeat('part-', 50);
    campaignWithHtml('<a href="'.$start.'&amp;u=@brand&amp;to=one">A</a><a href="'.$start.'&amp;u=@brand&amp;to=two">B</a>{{footer}}');
    $links = ClickedLinks::of(Campaign::forKey('spring'));
    $kept = $start.'&u=[address]&to=one';

    expect(fn (): array => $links->addresses([$start.'&u=@brand&to=one']))->toThrow(CampaignsException::class, "keeps clicks on that link as \"{$kept}\"")
        ->and($links->addresses([$kept]))->toBe([$kept]);
});

it('refuses the links of a campaign whose clicks say nothing', function (Closure $campaign, string $message): void {
    $campaign();

    expect(fn (): array => whoClicked(['speed']))->toThrow(CampaignsException::class, $message)
        // Without links, its clicks are still the messages' own.
        ->and(SubscriberFilters::fromArray(['campaigns' => [['campaign' => 'spring', 'outcome' => 'clicked']]])->apply(Subscriber::query())->count())->toBe(0);
})->with([
    'one not started' => [fn (): Campaign => Campaign::factory()->create(['key' => 'spring']), 'the campaign "spring" hasn\'t started'],
    'one that tracked no clicks' => [fn (): Campaign => campaignWithHtml('<a href="https://shop.test/" data-campaigns-label="speed">A</a>{{footer}}', ['track_clicks' => false]), 'didn\'t track clicks (track_clicks was off)'],
    'one whose report is kept, its clicks being pruned' => [function (): void {
        config()->set('campaigns.event_retention_days', 90);
        app(FreezeReportAction::class)->execute(campaignWithHtml('<a href="https://shop.test/" data-campaigns-label="speed">A</a>{{footer}}', ['status' => CampaignStatus::Completed]));
    }, 'clicks are kept for 90 days (campaigns.event_retention_days)'],
]);

it('saves the links as given, and refuses a saved audience whose campaign lost its clicks when it is used', function (): void {
    $campaign = campaignWithHtml('<a href="https://shop.test/" data-campaigns-label="speed">A</a>{{footer}}', ['status' => CampaignStatus::Completed]);
    $filters = ['campaigns' => [['campaign' => 'spring', 'outcome' => 'clicked', 'links' => ['speed', 'https://shop.test/']]]];
    $list = CampaignList::factory()->create();

    $saved = app(SaveAudienceAction::class)->execute('speed', 'Asked for speed', $filters);
    expect($saved->fresh()->filters)->toEqual($filters)
        ->and(fn () => app(SaveAudienceAction::class)->execute('typo', 'A typo', ['campaigns' => [['campaign' => 'spring', 'outcome' => 'clicked', 'links' => ['sped']]]]))
        ->toThrow(CampaignsException::class, 'the label or address "sped"');

    $audience = new CampaignAudience([$list->id], AudienceDefinition::fromArray(['saved_audience' => 'speed']));
    expect($audience->recipients()->count())->toBe(0);

    app(FreezeReportAction::class)->execute($campaign);
    expect(fn (): int => $audience->recipients()->count())->toThrow(CampaignsException::class, 'too old to find people by the link they clicked');
});

it('compares clicks with a limited number of addresses', function (): void {
    $links = implode('', array_map(fn (int $n): string => "<a href=\"https://a.test/{$n}\" data-campaigns-label=\"all\">x</a>", range(1, 1001)));
    campaignWithHtml($links.'{{footer}}');
    $times = fn (int $count): array => SubscriberFilters::fromArray(['campaigns' => array_fill(0, $count, ['campaign' => 'spring', 'outcome' => 'clicked', 'links' => ['all']])])
        ->apply(Subscriber::query())->pluck('id')->all();

    expect($times(4))->toBe([])
        ->and(fn (): array => $times(5))->toThrow(CampaignsException::class, 'its links stand for more than 5,000 addresses; name fewer');
});
