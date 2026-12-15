<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Checks;

use DOMElement;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Mozex\Campaigns\Audiences\CampaignAudience;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Content\ContentRules;
use Mozex\Campaigns\Content\Html;
use Mozex\Campaigns\Content\LinkSources;
use Mozex\Campaigns\Content\Locales;
use Mozex\Campaigns\Content\Personalization;
use Mozex\Campaigns\Content\Placeholders;
use Mozex\Campaigns\Content\RenderedEmail;
use Mozex\Campaigns\Content\Renderer;
use Mozex\Campaigns\Content\Tracking;
use Mozex\Campaigns\Enums\CheckStatus;
use Mozex\Campaigns\Fetching\Fetcher;
use Mozex\Campaigns\Models\Campaign;
use Mozex\Campaigns\Models\Revision;
use Mozex\Campaigns\Models\RevisionContent;
use Mozex\Campaigns\Models\TestSend;
use Mozex\Campaigns\Sending\OutgoingMessage;
use Mozex\Campaigns\Support\DatabaseErrors;
use Mozex\Campaigns\Support\Links;
use Mozex\Campaigns\Support\Sender;
use PDOException;
use Throwable;

/**
 * What is checked on an email before it is sent, each locale filled in
 * with sample values: every target language present; an unsubscribe link
 * in the HTML and the text; a link to the privacy policy; the HTML's size
 * with its tracked links and open pixel; images without alt text or not
 * on https; every link and image fetched from the server through the
 * public-address guard, and a label on a link whose clicks aren't tracked;
 * for a campaign, whether its recipients' hard bounces may pause it; and,
 * where switched on, a spam score from Postmark's free SpamAssassin
 * checker. The results report; none of them blocks a send.
 */
class PreSendChecks
{
    /**
     * Every check a run writes, by its name in the results.
     */
    public const CHECKS = ['locales', 'unsubscribe', 'privacy_link', 'size', 'images', 'links', 'list_health', 'spam_score'];

    public const MAX_LINKS = 100;

    /** How long all the link checks together may take. */
    public const LINK_SECONDS = 120;

    /**
     * How long the whole run may take, the spam scores included, under
     * RunChecksJob's timeout.
     */
    public const RUN_SECONDS = 240;

    /** SpamAssassin's own line: a score at or over it is spam. */
    public const SPAM_THRESHOLD = 5.0;

    public const SPAM_CHECKER = 'https://spamcheck.postmarkapp.com/filter';

    protected const SPAM_TIMEOUT = 30;

    public function __construct(
        protected Renderer $renderer,
        protected Fetcher $fetcher,
    ) {}

    /**
     * @param  ?list<string>  $locales  the languages the recipients speak, when known
     * @param  bool  $clickTracking  whether the links will be wrapped for click tracking (a campaign's setting; on for a template)
     * @return list<array<string, mixed>> one result per check (and per locale where it applies)
     */
    public function run(Revision $revision, ?array $locales = null, bool $clickTracking = true): array
    {
        $started = microtime(true);
        $contents = $revision->contents()->orderBy('id')->get();
        $rendered = [];
        $results = [$this->locales($contents->pluck('locale')->all(), $locales)];

        foreach ($contents as $content) {
            /** @var RevisionContent $content */
            $email = $this->renderer->render($content, Personalization::sample($content->locale));
            $rendered[$content->locale] = $email;

            $results[] = $this->unsubscribe($content);
            $results[] = $this->privacyLink($content);
            $results[] = $this->size($content, $email, $clickTracking);
            $results[] = $this->images($content->locale, $email);
        }

        $results[] = $this->links($rendered, $this->untrackedLabels($contents->all(), $clickTracking), $started + static::LINK_SECONDS);

        $campaign = $this->campaignOf($revision);

        if ($campaign !== null) {
            $results[] = $this->listHealth($campaign, $started + static::RUN_SECONDS);
        }

        foreach ($rendered as $locale => $email) {
            $results[] = $this->spamScore($revision, (string) $locale, $email, $started + static::RUN_SECONDS);
        }

        return $results;
    }

    /**
     * @param  list<string>  $held
     * @param  ?list<string>  $targets
     * @return array<string, mixed>
     */
    protected function locales(array $held, ?array $targets): array
    {
        sort($held);
        $holds = 'It holds '.implode(', ', $held).'.';

        if ($targets === null) {
            return $this->result('locales', null, CheckStatus::Passed, "{$holds} No audience was given to compare with.");
        }

        $normalized = array_map(static::language(...), $held);
        $missing = array_values(array_unique(array_filter($targets, fn (string $target): bool => ! in_array(static::language($target), $normalized, true))));

        if ($missing === []) {
            return $this->result('locales', null, CheckStatus::Passed, "{$holds} Every language the recipients speak has its own version.");
        }

        return $this->result('locales', null, CheckStatus::Failed, "{$holds} There is no version in ".implode(', ', $missing).': those recipients get the '.Locales::default().' version.', [
            'missing' => $missing,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function unsubscribe(RevisionContent $content): array
    {
        $missing = [];

        foreach (['HTML' => $content->html, 'plain text' => $content->text] as $part => $value) {
            if (array_intersect(Placeholders::names($value), Placeholders::UNSUBSCRIBE) === []) {
                $missing[] = $part;
            }
        }

        return $missing === []
            ? $this->result('unsubscribe', $content->locale, CheckStatus::Passed, 'The HTML and the plain text each carry an unsubscribe link.')
            : $this->result('unsubscribe', $content->locale, CheckStatus::Failed, 'The '.implode(' and the ', $missing).' carry no unsubscribe link: add {{unsubscribe_url}} or {{footer}}.');
    }

    /**
     * @return array<string, mixed>
     */
    protected function privacyLink(RevisionContent $content): array
    {
        $url = config('campaigns.privacy_url');

        if (! is_string($url) || trim($url) === '') {
            return $this->result('privacy_link', $content->locale, CheckStatus::Failed, 'campaigns.privacy_url is not set, so the email links no privacy policy: mailbox providers and sending services ask for that link in every email.');
        }

        $names = Placeholders::names($content->html);

        if (in_array('footer', $names, true) || in_array('privacy_url', $names, true) || str_contains($content->html, trim($url))) {
            return $this->result('privacy_link', $content->locale, CheckStatus::Passed, 'The HTML links the privacy policy.');
        }

        return $this->result('privacy_link', $content->locale, CheckStatus::Failed, 'The HTML doesn\'t link the privacy policy: add {{footer}} or {{privacy_url}}.');
    }

    /**
     * @return array<string, mixed>
     */
    protected function size(RevisionContent $content, RenderedEmail $email, bool $clickTracking): array
    {
        $locale = $content->locale;
        // The pixel counted whatever the campaign says: a recipient in most
        // countries gets it.
        $total = Tracking::trackedLength($content->html, $email->html, opens: true, clicks: $clickTracking);
        $size = round($total / 1024).' KB with its open pixel'.($clickTracking ? ' and tracked links' : '');

        return $total > ContentRules::MAX_HTML_BYTES
            ? $this->result('size', $locale, CheckStatus::Failed, "The HTML is about {$size}, over the 90 KB limit: Gmail clips an email past 102 KB.", ['bytes' => $total])
            : $this->result('size', $locale, CheckStatus::Passed, "The HTML is about {$size}, within the 90 KB limit.", ['bytes' => $total]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function images(string $locale, RenderedEmail $email): array
    {
        $items = [];

        foreach (Html::parse($email->html)->getElementsByTagName('img') as $image) {
            /** @var DOMElement $image */
            // An empty alt marks a decorative image, which screen readers
            // skip; only a missing one is a problem.
            if (! $image->hasAttribute('alt')) {
                $items[] = ['url' => $image->getAttribute('src'), 'problem' => 'has no alt text'];
            }
        }

        foreach (array_unique(Html::imageUrls($email->html)) as $url) {
            if (! str_starts_with(strtolower($url), 'https://')) {
                $items[] = ['url' => $url, 'problem' => 'is not on https'];
            }
        }

        return $items === []
            ? $this->result('images', $locale, CheckStatus::Passed, 'Every image has alt text and is on https.')
            : $this->result('images', $locale, CheckStatus::Failed, count($items).' image problem'.(count($items) === 1 ? '' : 's').'.', ['items' => $items]);
    }

    /**
     * Every link and image, each address fetched once whatever number of
     * locales hold it, with a GET stopped once its headers arrive: what a
     * browser asks for, without reading the page (some servers refuse
     * HEAD). The package's own pages are left out, since a sample's links
     * lead nowhere. The labels that find nobody are listed first, ahead of
     * what may be pages of broken links.
     *
     * @param  array<string, RenderedEmail>  $rendered
     * @param  list<array{url: string, problem: string, locales: list<string>}>  $untracked  the labelled links whose clicks aren't tracked
     * @return array<string, mixed>
     */
    protected function links(array $rendered, array $untracked, float $deadline): array
    {
        $addresses = [];

        foreach ($rendered as $locale => $email) {
            foreach ([...$this->anchors($email->html), ...Html::imageUrls($email->html)] as $url) {
                if (preg_match('#^https?://#i', $url) === 1 && ! Links::isPackagePage($url)) {
                    $addresses[$url][] = (string) $locale;
                }
            }
        }

        $items = [];
        $checked = 0;

        foreach ($addresses as $url => $locales) {
            $url = (string) $url;
            $locales = array_values(array_unique($locales));

            if ($checked === static::MAX_LINKS || microtime(true) >= $deadline) {
                $items[] = ['url' => $url, 'problem' => 'not checked: the checks stop after '.static::MAX_LINKS.' addresses or '.static::LINK_SECONDS.' seconds', 'locales' => $locales];

                continue;
            }

            $checked++;
            $problem = $this->linkProblem($url, $deadline);

            if (str_starts_with(strtolower($url), 'http://')) {
                $problem = $problem === null ? 'uses http:, not https:' : "uses http:, not https:, and {$problem}";
            }

            if ($problem !== null) {
                $items[] = ['url' => $url, 'problem' => $problem, 'locales' => $locales];
            }
        }

        $plural = count($addresses) === 1 ? '' : 's';
        $count = count($addresses)." link{$plural} and image{$plural}";

        $message = $items === [] ? "All {$count} answered." : count($items)." of the {$count} have a problem.";

        if ($untracked !== []) {
            $message .= ' '.(count($untracked) === 1 ? 'A labelled link isn\'t' : count($untracked).' labelled links aren\'t')
                .' tracked, so the report and an audience of who clicked leave '.(count($untracked) === 1 ? 'it' : 'them').' out.';
        }

        $items = [...$untracked, ...$items];

        return $items === []
            ? $this->result('links', null, CheckStatus::Passed, $message, ['checked' => $checked])
            : $this->result('links', null, CheckStatus::Failed, $message, ['checked' => $checked, 'items' => $items]);
    }

    /**
     * The links that carry a label although their clicks aren't tracked, so
     * it names people nobody can find. Read from the HTML as written: once
     * filled in, a link that held a placeholder looks like one that is
     * tracked.
     *
     * @param  array<array-key, RevisionContent>  $contents
     * @return list<array{url: string, problem: string, locales: list<string>}>
     */
    protected function untrackedLabels(array $contents, bool $clickTracking): array
    {
        $items = [];

        foreach ($contents as $content) {
            foreach (LinkSources::in($content->html) as $link) {
                $reason = $link->hasLabel() ? ($clickTracking ? Tracking::untracked($link) : 'the campaign tracks no clicks') : null;

                if ($reason === null) {
                    continue;
                }

                $problem = "labelled \"{$link->label}\", but its clicks aren't tracked: {$reason}";
                $key = $problem.' '.$link->url;
                $items[$key] ??= ['url' => $link->url, 'problem' => $problem, 'locales' => []];

                if (! in_array($content->locale, $items[$key]['locales'], true)) {
                    $items[$key]['locales'][] = $content->locale;
                }
            }
        }

        return array_values($items);
    }

    protected function linkProblem(string $url, float $deadline): ?string
    {
        try {
            $response = $this->fetcher->fetch($url, 0, httpsOnly: false, headersOnly: true, deadline: $deadline);
        } catch (CampaignsException $exception) {
            return $exception->getMessage();
        }

        return $response->successful() ? null : "answered {$response->status}";
    }

    /**
     * Whether the hard bounces expected of the campaign's recipients may
     * pause it: passed and failed only where that can be told.
     *
     * @return array<string, mixed>
     */
    protected function listHealth(Campaign $campaign, float $deadline): array
    {
        $skipped = fn (string $message): array => $this->result('list_health', null, CheckStatus::Skipped, $message);

        if (! $campaign->target_lists) {
            return $skipped('It has no lists yet, so nobody to judge.');
        }

        $audience = CampaignAudience::for($campaign);

        if ($audience->hasStarted()) {
            return $skipped('It has started: its report shows the hard bounces expected beside those that came.');
        }

        try {
            $forecast = $audience->forecaster(max(1, (int) ($deadline - microtime(true))))?->forecast();
        } catch (CampaignsException $exception) {
            return $skipped($exception->getMessage());
        } catch (Throwable $exception) {
            // The query holds the domains it asked about.
            report($exception instanceof PDOException ? DatabaseErrors::scrub('forecasting a campaign\'s hard bounces', $exception) : $exception);

            return $skipped('Its recipients couldn\'t be read.');
        }

        if ($forecast === null) {
            return $skipped('Not judged: the time for checking ran out.');
        }

        $bounces = number_format($forecast->expected, 1).' of its '.number_format($forecast->recipients).' emails are expected to bounce hard';

        return match (true) {
            $forecast->pauseChance === null => $skipped($forecast->warning ?? "{$bounces}, but whether that would pause it can't be told: the app's driver hears of few bounces after an email is sent."),
            $forecast->mayPause() => $this->result('list_health', null, CheckStatus::Failed, $forecast->warning ?? "{$bounces}."),
            default => $this->result('list_health', null, CheckStatus::Passed, "{$bounces}, with a chance of about {$forecast->pauseChance}% that they pause it."),
        };
    }

    /**
     * @return array<string, mixed>
     */
    protected function spamScore(Revision $revision, string $locale, RenderedEmail $email, float $deadline): array
    {
        if (! config('campaigns.checks.spam_score')) {
            return $this->result('spam_score', $locale, CheckStatus::Skipped, 'Switched off (campaigns.checks.spam_score).');
        }

        $timeout = (int) min(static::SPAM_TIMEOUT, floor($deadline - microtime(true)));

        if ($timeout < 1) {
            return $this->result('spam_score', $locale, CheckStatus::Skipped, 'Not scored: the time for checking ran out.');
        }

        try {
            $raw = $this->message($revision, $email, Personalization::sample($locale));
        } catch (CampaignsException|InvalidArgumentException $exception) {
            return $this->result('spam_score', $locale, CheckStatus::Skipped, 'No message could be built to score: '.$exception->getMessage());
        }

        try {
            $response = Http::timeout($timeout)
                ->acceptJson()
                ->post(static::SPAM_CHECKER, ['email' => $raw, 'options' => 'long']);
        } catch (HttpClientException|TransferException) {
            return $this->result('spam_score', $locale, CheckStatus::Skipped, 'Postmark\'s spam checker didn\'t answer.');
        }

        $score = $response->json('score');

        if (! $response->successful() || $response->json('success') !== true || ! is_numeric($score)) {
            return $this->result('spam_score', $locale, CheckStatus::Skipped, "Postmark's spam checker gave no score (HTTP {$response->status()}).");
        }

        $score = (float) $score;
        $rules = [];

        foreach ((array) $response->json('rules') as $rule) {
            if (is_array($rule) && is_numeric($rule['score'] ?? null) && (float) $rule['score'] !== 0.0) {
                $rules[] = ['score' => (float) $rule['score'], 'description' => mb_substr((string) ($rule['description'] ?? ''), 0, 200)];
            }
        }

        $message = "SpamAssassin scores it {$score}; ".static::SPAM_THRESHOLD.' or more is spam.';

        return $this->result('spam_score', $locale, $score < static::SPAM_THRESHOLD ? CheckStatus::Passed : CheckStatus::Failed, $message, [
            'score' => $score,
            'rules' => $rules,
        ]);
    }

    /**
     * The message as a mailbox would get it, built as a send builds it
     * (OutgoingMessage::toEmail()): a campaign's sender, else the app's,
     * with the headers a send carries, addressed to a placeholder recipient,
     * never a subscriber.
     *
     * @throws CampaignsException|InvalidArgumentException
     */
    protected function message(Revision $revision, RenderedEmail $email, Personalization $person): string
    {
        $campaign = $this->campaignOf($revision);
        $fromEmail = $campaign === null ? (Sender::address() ?? throw CampaignsException::noSendingDomain()) : $campaign->from_email;

        return (new OutgoingMessage(
            uuid: $revision->uuid,
            to: $person->email,
            fromEmail: $fromEmail,
            fromName: $campaign === null ? Sender::name() : $campaign->from_name,
            replyTo: $campaign === null ? Sender::replyTo() : $campaign->reply_to,
            subject: $email->subject,
            html: $email->html,
            text: $email->text,
            unsubscribeUrl: $person->unsubscribeUrl,
            tag: $campaign === null ? TestSend::TAG : $campaign->tag,
            trackOpens: false,
            trackClicks: false,
            listId: OutgoingMessage::listIdFor($fromEmail),
        ))->toEmail()->toString();
    }

    /**
     * The campaign the email is written for, or null for a template's.
     */
    protected function campaignOf(Revision $revision): ?Campaign
    {
        return $revision->revisable_type === (new Campaign)->getMorphClass()
            ? Campaign::query()->find($revision->revisable_id)
            : null;
    }

    /**
     * The http and https addresses the HTML's links point at, as
     * LinkSources reads them (Outlook's VML buttons included), which is
     * what UTM tagging and click tracking read too.
     *
     * @return list<string>
     */
    protected function anchors(string $html): array
    {
        $hrefs = [];

        foreach (LinkSources::in($html) as $link) {
            if (preg_match('#^https?://#i', $link->url) === 1) {
                $hrefs[] = $link->url;
            }
        }

        return $hrefs;
    }

    /**
     * @param  array<string, mixed>  $details
     * @return array<string, mixed>
     */
    protected function result(string $check, ?string $locale, CheckStatus $status, string $message, array $details = []): array
    {
        return [
            'check' => $check,
            'locale' => $locale,
            'status' => $status->value,
            'message' => $message,
            ...$details,
        ];
    }

    protected static function language(string $locale): string
    {
        return strtolower(str_replace('-', '_', $locale));
    }
}
