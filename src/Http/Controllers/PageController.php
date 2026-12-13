<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Traits\Localizable;
use Mozex\Campaigns\Campaigns;
use Mozex\Campaigns\Models\CampaignMessage;
use Mozex\Campaigns\Models\TestSend;
use Mozex\Campaigns\Support\DatabaseErrors;
use Mozex\Campaigns\Support\HitClassifier;
use Mozex\Campaigns\Support\PageLocale;
use Mozex\Campaigns\Support\PageLook;
use Mozex\Campaigns\Support\Token;

/**
 * The package's pages, on its own layout. Those an email's links open run
 * outside the app's web middleware (no session, no CSRF token, nothing to
 * sign in to), since mail apps post to them with no cookies, and render in
 * the subscriber's language. The sign-in's consent page is the one under
 * web.
 */
abstract class PageController
{
    use Localizable;

    /**
     * @param  array<string, mixed>  $data
     * @param  list<?string>  $locales  The first the package's strings exist in wins, then campaigns.locale, else the app's (PageLocale::pick()).
     */
    protected function render(string $view, array $data, array $locales = [], int $status = 200): Response
    {
        $locale = PageLocale::pick(...$locales);

        return $this->withLocale($locale, fn (): Response => response()->view($view, [
            ...$data,
            'app' => app(Campaigns::class)->name(),
            'lang' => PageLocale::htmlLang($locale),
            'dir' => PageLocale::direction($locale),
            'look' => PageLook::current(),
        ], $status));
    }

    protected function invalid(): Response
    {
        return $this->render('campaigns::invalid', [], status: 404);
    }

    /**
     * Notes on a campaign's email that a browser opened one of its pages.
     * Nothing about the person changes, since link scanners open every link
     * too, but someone who reads with images off shows no open, so the email
     * no longer counts as ignored (Engagement::ignoredEmails()). An error is
     * reported, and the page still shown.
     */
    protected function looked(Request $request, CampaignMessage|TestSend $email): void
    {
        if ($email instanceof CampaignMessage && HitClassifier::machine($request->method(), $request->userAgent()) === null) {
            rescue(fn () => DatabaseErrors::scrubbed('a look at an email\'s page', fn () => $email->readingUnknown(now())));
        }
    }

    /**
     * The email a link's token came in: a campaign's message, else a test
     * email.
     */
    protected function email(string $token): CampaignMessage|TestSend|null
    {
        $hash = Token::hash($token);

        return CampaignMessage::query()->where('token_hash', $hash)->first()
            ?? TestSend::query()->where('token_hash', $hash)->first();
    }
}
