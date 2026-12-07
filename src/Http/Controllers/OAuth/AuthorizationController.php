<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Http\Controllers\OAuth;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Crypt;
use Mozex\Campaigns\Campaigns;
use Mozex\Campaigns\Enums\Rights;
use Mozex\Campaigns\Http\Controllers\PageController;
use Mozex\Campaigns\Http\Middleware\OAuthEndpoint;
use Mozex\Campaigns\Http\Middleware\PageHeaders;
use Mozex\Campaigns\Mcp\Principal;
use Mozex\Campaigns\OAuth\AuthorizationRequest;
use Mozex\Campaigns\OAuth\Clients;
use Mozex\Campaigns\OAuth\Connections;
use Mozex\Campaigns\OAuth\OAuthException;
use Mozex\Campaigns\OAuth\People;
use Mozex\Campaigns\OAuth\Redirects;
use Mozex\Campaigns\OAuth\SignIn;
use Mozex\Campaigns\Support\Token;

/**
 * The consent page: a person signed in with their account of the app
 * approves a chat app's connection, or denies it. The package's one page
 * under the app's web middleware, since it needs the person's session and
 * a CSRF token.
 *
 * Nothing goes back to the client's redirect until the client and the
 * redirect are known to be each other's: before that, a refusal is a page.
 * A client metadata document is read only for a person signed in with
 * rights. The page is shown on every sign-in. Approving and denying post
 * the approval: what the page checked and who it was shown to, sealed with
 * the app's key, carrying a one-time id the session holds. The post uses
 * that, never fields of its own, so a used or old approval, an ended
 * session or another person signed in since gets a page saying to start
 * again, and no code.
 */
class AuthorizationController extends PageController
{
    /** Where the session keeps the ids of the approvals its pages showed. */
    public const PENDING = 'campaigns_oauth_pending';

    /** The most a session holds at once; the oldest goes first. */
    public const MAX_PENDING = 5;

    /** How long a shown page can still be approved. */
    public const PENDING_SECONDS = 1800;

    public function show(Request $request, Clients $clients): Response|RedirectResponse
    {
        try {
            $ask = AuthorizationRequest::fromQuery($request->query());
            $clients->precheck($ask->clientId(), $ask->redirect());
        } catch (OAuthException $exception) {
            return $this->refused($exception);
        }

        $person = SignIn::user();

        // The login page sends the person back here, on the links' base
        // rather than the host this request came in on.
        if ($person === null) {
            return redirect()->setIntendedUrl($ask->url())->to((string) SignIn::login());
        }

        $rights = People::rights($person);

        if ($rights === null) {
            return $this->noRights($person);
        }

        try {
            $client = $clients->resolve($ask->clientId(), $ask->redirect(), People::hash($person), (string) $request->ip());
        } catch (OAuthException $exception) {
            return $this->refused($exception);
        }

        if (($problem = $ask->problem()) !== null) {
            return redirect()->away($ask->answer(['error' => $problem[0], 'error_description' => $problem[1]]));
        }

        // The session holds only the approval's id, since a cookie session
        // holds 4 KB; the request and the person travel sealed in the form,
        // so nothing has to be shared between the app's servers but the
        // session they share already.
        $id = Token::generate();
        $pending = array_values(array_filter((array) $request->session()->get(static::PENDING, []), 'is_string'));
        $request->session()->put(static::PENDING, array_slice([...$pending, $id], -static::MAX_PENDING));
        $sealed = Crypt::encryptString(json_encode([
            'id' => $id,
            'expires' => now()->getTimestamp() + static::PENDING_SECONDS,
            'request' => $ask->toArray(),
            'person' => People::key($person),
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        $request->attributes->set(OAuthEndpoint::POLICY, static::policy($ask->redirect()));

        return $this->render('campaigns::authorize', [
            'client' => $client->name ?? __('campaigns::pages.authorize.unnamed'),
            'account' => static::account($person),
            'full' => $rights === Rights::Full,
            'returns' => static::host($ask->redirect()),
            'document' => $client->document_url === null ? null : static::host($client->document_url),
            'loopback' => Redirects::isLoopback($ask->redirect()),
            'action' => SignIn::endpoint('authorize'),
            'approval' => $sealed,
        ]);
    }

    public function decide(Request $request, Clients $clients, Connections $connections): Response|RedirectResponse
    {
        $entry = static::unseal($request->input('approval'));
        $id = is_array($entry) && is_string($entry['id'] ?? null) ? $entry['id'] : null;
        $pending = array_values(array_filter((array) $request->session()->get(static::PENDING, []), 'is_string'));

        // Only an approval this session was shown, only once, and only
        // within PENDING_SECONDS of the page.
        if ($id === null || ! in_array($id, $pending, true)) {
            $entry = null;
        } else {
            $request->session()->put(static::PENDING, array_values(array_diff($pending, [$id])));
        }

        if (! is_int($entry['expires'] ?? null) || $entry['expires'] < now()->getTimestamp()) {
            $entry = null;
        }

        $person = SignIn::user();

        if (! is_array($entry) || ! is_array($entry['request'] ?? null) || $person === null || People::key($person) !== ($entry['person'] ?? null)) {
            return $this->render('campaigns::invalid', [
                'heading' => __('campaigns::pages.authorize.stale.heading'),
                'body' => __('campaigns::pages.authorize.stale.body'),
            ], status: 400);
        }

        try {
            /** @var array<array-key, mixed> $values */
            $values = $entry['request'];
            $ask = AuthorizationRequest::fromQuery($values);
        } catch (OAuthException $exception) {
            return $this->refused($exception);
        }

        if ($request->input('decision') !== 'approve') {
            return redirect()->away($ask->answer(['error' => 'access_denied', 'error_description' => 'The person denied the connection.']));
        }

        if (People::rights($person) === null) {
            return $this->noRights($person);
        }

        try {
            $client = $clients->save($clients->resolve($ask->clientId(), $ask->redirect(), People::hash($person), (string) $request->ip()));
        } catch (OAuthException $exception) {
            return $this->refused($exception);
        }

        return redirect()->away($ask->answer(['code' => $connections->issueCode($client, $person, $ask)]));
    }

    /**
     * An approval the page sealed, or null for anything else: a value
     * missing, altered or sealed with another key.
     *
     * @return ?array<array-key, mixed>
     */
    protected static function unseal(mixed $sealed): ?array
    {
        if (! is_string($sealed) || $sealed === '') {
            return null;
        }

        try {
            $entry = json_decode(Crypt::decryptString($sealed), true, 8);
        } catch (DecryptException) {
            return null;
        }

        return is_array($entry) ? $entry : null;
    }

    /**
     * The page's policy: the package's pages' own, its forms allowed to post
     * here and to go on to the client's redirect (a browser checks a form's
     * redirect against form-action too).
     */
    public static function policy(string $redirect): string
    {
        $origins = array_unique(["'self'", Redirects::origin(SignIn::resource()), Redirects::origin($redirect)]);

        return str_replace("form-action 'self'", 'form-action '.implode(' ', $origins), PageHeaders::POLICY);
    }

    protected function refused(OAuthException $exception): Response
    {
        return $this->render('campaigns::invalid', [
            'heading' => __('campaigns::pages.authorize.refused.heading'),
            'body' => $exception->getMessage(),
        ], status: 400);
    }

    protected function noRights(Authenticatable $person): Response
    {
        return $this->render('campaigns::invalid', [
            'heading' => __('campaigns::pages.authorize.no_rights.heading'),
            'body' => __('campaigns::pages.authorize.no_rights.body', ['account' => static::account($person), 'app' => app(Campaigns::class)->name()]),
        ], status: 403);
    }

    /**
     * How the page names the person: their email, else their name, else
     * their identifier.
     */
    protected static function account(Authenticatable $person): string
    {
        $email = data_get($person, 'email');

        return is_string($email) && trim($email) !== '' ? trim($email) : (new Principal($person, null))->name();
    }

    /**
     * An address's host, with its port when it has one.
     */
    protected static function host(string $url): string
    {
        return substr(Redirects::origin($url), strlen((string) parse_url($url, PHP_URL_SCHEME)) + 3);
    }
}
