---
title: Privacy and Security
weight: 6
---

## What's kept

- **Subscribers:** the address, and the name, language, timezone, country and custom fields your list sources or imports give. An address is stored lower-cased and compared byte for byte.
- **Consent records:** every subscribe, opt-out, block, unblock and confirmation, with its source, basis and the notice version the person saw. A change the person made themselves (a sign-up form, the unsubscribe page) also keeps their IP address and browser, for answering a complaint. A change an agent made never does: those would be the agent's machine.
- **Kept sign-ups:** when an account is created under your consent context but can't join its list yet (its address isn't confirmed), that context (its source, basis, notice version, meta, IP address and browser) is kept against the account and the list, with no address, until the account joins, when it becomes the join's consent record and goes. It goes too when the account is deleted for good, and `campaigns:prune` and `campaigns:sync-list` drop it for an account deleted without a model event (the sync, a soft-deleted one's too), so the IP address of someone who never confirmed leaves with their account.
- **Campaign messages:** one row per recipient with the address it went to, so a report and an old email's unsubscribe link keep working.
- **Provider events:** what the sending service reported (delivered, bounced, complained) and the opens and clicks the package's own pixel and links recorded, without the address, the IP or the browser: an open or a click keeps only whether a machine made it. A clicked link keeps no part that holds an address or a link token. Events go after `campaigns.event_retention_days` (180), once their campaign's report is kept.
- **Tracked links:** one row per address a campaign's links lead to, kept for good so an old email's links keep working. They hold the email's addresses as written, never a recipient's.
- **Address checks:** beside each subscriber, their address's domain and Gmail inbox, what was read in the address (a state and short reasons) and when, and the latest time mail reached it and what showed it, its latest bounce with that bounce's code, and when your app last showed a real person behind it, all cleared when the address changes. With a paid validation service set, what it answered about the address and when, which counts only while the person keeps that address; and one row per approval with who gave it, the count and the cost. Reading your app's other mail (`campaigns:read-deliveries`) keeps only those dates and a bounce's code on the subscribers it matched, and a bookmark per sending domain; nothing about anyone else on that mail; one row per domain on your lists with its mail servers' names and what was found about them; and one row per run with its counts. A run an agent asked for keeps whom it is about as a campaign keeps its audience (the ids of lists, people and your app's records, filters with their values, a named audience's parameters), never an address, until it ends, and so does an approved validation; `campaigns:prune` clears it from a check that was killed. It also deletes a domain once nobody's address is on it.
- **Pauses:** each time a campaign paused and resumed, with the name of the token or person who paused or resumed it through the MCP server, kept with the campaign.
- **Test addresses:** the ones an agent adds with `add_test_address`, each with the name of the token or person who added it, until someone removes it with `remove_test_address`.
- **Tokens:** MCP tokens and the tokens in an email's links are stored as SHA-256 hashes; the raw value exists only in the email or the command output that carries it.
- **Chat apps' connections:** for each chat app that signs people in, its name, the addresses it may return to and its metadata document's address; for each connection, the person's guard, user model class and id, when it connected and was last used, and when it ended. Its codes and tokens are stored as SHA-256 hashes, and no IP address or browser is kept. `campaigns:prune` deletes expired codes and tokens and, 30 days on, ended or expired connections.

## Forgetting someone

Deleting a record behind a dynamic list forgets its subscriber on its own. For anyone else (a deletion request from a newsletter subscriber, say), call the action:

```php
use Mozex\Campaigns\Actions\ForgetSubscriberAction;
use Mozex\Campaigns\Models\Subscriber;

if ($subscriber = Subscriber::findByEmail($email)) {
    app(ForgetSubscriberAction::class)->execute($subscriber);
}
```

Their lists, details, IP addresses, browsers and the addresses on their sent mail go, and mail still waiting is never sent. The consent records and the campaigns' numbers stay. A blocked or opted-out address keeps its row, stripped to the address and that state, with the consent records that prove it, so a later import of the same address can't mail it again. What showed mail reached it (`proven_at` and the rest) and what a paid validation said of it go too. Its sent mail no longer points at it; only its consent records name the email that led to the opt-out or block. Any other address is deleted.

## What your error tracker should never see

Error trackers record request paths, bodies, headers, outgoing requests and command lines. Some of the package's carry secrets or personal data, so redact these in yours. With Flare, the package's own middleware does it ([below](#flare)); for any other tracker, `SensitiveData` describes each entry and censors it ([Other trackers](#other-trackers)).

| Where | Why |
|---|---|
| paths under `/campaigns/u/`, `/campaigns/c/` and `/campaigns/v/` | each holds a link token that unsubscribes, confirms or shows one person's email |
| paths under `/campaigns/o/` and `/campaigns/l/` | each holds the token that records one person's opens and clicks |
| the `signature` query of `/campaigns/preview/...` and of the links under the MCP path (`/mcp/campaigns/uploads/...`, `/mcp/campaigns/downloads/...`) | the signature is the link's only authorization |
| the body of `PUT /mcp/campaigns/uploads/...` | an unsent email or a list of contacts |
| the body of `POST /campaigns/webhooks/<driver>` (Mailgun's `event-data` and `signature` fields, Amazon SES's `detail`, all of it for a driver of your own unless you [describe it](#a-driver-of-your-own)) | the recipient's address and IP |
| the `X-Campaigns-Webhook-Key` header of `POST /campaigns/webhooks/ses` | the secret that proves an event is Amazon SES's |
| the arguments of MCP tool calls (`POST /mcp/campaigns`) | addresses an agent adds, blocks or looks up |
| outgoing requests to `api.*.mailgun.net/v3/<domain>/bounces`, `/complaints` and `/unsubscribes`, path and query | one address's lookup puts the address in the path, and the lists' next pages carry one in the query |
| the `filter` field of outgoing requests to `api.*.mailgun.net/v1/analytics/logs`, and their answers' `items` field | `campaigns:read-deliveries --id` filters by one address, and every answer names each email's recipient |
| the body of outgoing requests to `api.*.mailgun.net/v4/address/validate`, and of their answers | the one address a paid validation asks about |
| outgoing requests to `email.<region>.amazonaws.com/v2/email/suppression/addresses/...`, path and query | Amazon SES's lookup of one address puts the address in the path |
| the body of `POST /mcp/campaigns/oauth/token` and of its answer, and of `POST /mcp/campaigns/oauth/revoke` | a sign-in's code and verifier, and the connection's access and refresh tokens |
| the `approval` field of `POST /mcp/campaigns/oauth/authorize` | a person's approval of a chat app, good once |
| the `Location` header of the answer to `POST /mcp/campaigns/oauth/authorize` | the chat app's address with the authorization code, which buys the connection's tokens |
| the command line of `campaigns:import-provider-suppressions --email=...` | the address it looks up, which a tracker that records a command's arguments keeps |
| the `Authorization` header | an MCP token or an OAuth bearer, and on outgoing requests to `gmailpostmastertools.googleapis.com`, the access token that reads Gmail's spam rate |
| the body of outgoing requests to `oauth2.googleapis.com/token` (its `assertion` field), and its response's `access_token` field | a sign-in signed with the Google service account's key, and the token it buys, each good for an hour |
| the `name` query of outgoing requests to `cloudflare-dns.com` and `dns.google` (or the resolvers you list in `addresses.https_resolvers`), and their answers | the domain the address checks look up, made only with `addresses.resolver` set to `https`: a family's or a one-person company's domain names its person |

The package keeps addresses out of its own exception messages and reports, and never chains an HTTP client's exception whose message quotes a request URL. A database error is passed on with its SQLSTATE and without the SQL, whose values hold addresses and visitors' IP addresses. A deadlock while a list syncs or an import runs inside your own transaction reaches your app as a `DeadlockException` of its own with code 40001 and nothing chained, so Laravel still retries the transaction.

### Flare

Flare's own censor list matches a body field's name at any depth, so listing `code` or `token` there would blank your app's own forms too, and it can't reach a token inside an address at all. The package ships a Flare middleware that censors by the request's path instead. Nothing turns it on by itself: add it to `config/flare.php`, and turn off query bindings and stack frame arguments while you're there, since both can carry an address the package passed to a query or a method:

```php
// config/flare.php
use Mozex\Campaigns\Support\Flare\CensorSensitiveData;
use Spatie\FlareClient\Enums\CollectType;
use Spatie\FlareClient\Enums\FlareEntityType;
use Spatie\LaravelFlare\FlareConfig;

'collects' => FlareConfig::defaultCollects(
    ignore: [CollectType::StackFrameArguments],
    extra: [
        CollectType::Queries->value => ['include_bindings' => false],
        CollectType::ServerInfo->value => ['php' => [FlareEntityType::Errors]],
        CollectType::FlareMiddleware->value => [
            'flare_middleware' => [CensorSensitiveData::class => []],
        ],
    ],
),
```

Keep `CensorSensitiveData` last in `flare_middleware`: it censors what the middleware before it added. `defaultCollects()` runs `flare_middleware` after Flare's own request and command middleware, so the snippet above already has the right order.

The `ServerInfo` line keeps PHP's process details, the whole command line among them, on error reports only. Flare adds them to every trace after every hook has run, so nothing can censor them there. On an error report, the middleware replaces the command line with a censored copy.

Sampled traces add a span for every request, outgoing call and command, and the answer's headers, where the sign-in's code travels in `Location`. The tracer censors each span as it ends through one function, set in a service provider's `boot()`:

```php
use Mozex\Campaigns\Support\Flare\CensorSensitiveData;
use Spatie\FlareClient\Tracer;

$this->app->make(Tracer::class)->configureSpansUsing(CensorSensitiveData::span(...));
```

The tracer keeps one span function. If your app already sets one, call `CensorSensitiveData::span($span)` from inside it.

Log entries are the one thing neither hook reaches. Flare adds the request's address, or the whole command line, to each entry its `flare` log channel sends, after any hook has run. If that channel is in your log stack, an entry written while a page link or the suppressions command runs carries the token or the address, so leave the channel out where that matters.

### Other trackers

`Mozex\Campaigns\Support\SensitiveData` describes every entry in the table and censors it, for wiring into any tracker:

| Method | Gives back |
|---|---|
| `url($url)` | an address or path with its token and its secret query values censored |
| `query($url, $query)` | a query string kept apart from its address, censored for that address |
| `headers($url, $headers, response: false)` | the request's headers, or with `response: true` the answer's, censored for that address |
| `body($url, $body, response: false)` | the request's body, or the answer's, with that address's fields censored |
| `parameters($routeName, $parameters)` | a matched route's parameters, the page token censored |
| `commandLine($argv)` | a list of arguments or one string, with `--email`'s value censored |
| `routes()`, `requests()`, `outgoing()`, `commands()` | the route names, the rules behind the methods above, and the commands with their options |

Censored values read `[censored]`. Each method returns its input unchanged when nothing in it belongs to the package, and never throws. For Sentry, scrub the event's request in `before_send`:

```php
// config/sentry.php
'before_send' => [App\Support\ScrubCampaigns::class, 'beforeSend'],
```

```php
namespace App\Support;

use Mozex\Campaigns\Support\SensitiveData;
use Sentry\Event;

class ScrubCampaigns
{
    public static function beforeSend(Event $event): ?Event
    {
        $request = $event->getRequest();
        $url = $request['url'] ?? null;

        if (! is_string($url)) {
            return $event;
        }

        $request['url'] = SensitiveData::url($url);

        if (is_string($request['query_string'] ?? null)) {
            $request['query_string'] = SensitiveData::query($url, $request['query_string']);
        }

        if (is_array($request['headers'] ?? null)) {
            $request['headers'] = SensitiveData::headers($url, $request['headers']);
        }

        if (array_key_exists('data', $request)) {
            $request['data'] = SensitiveData::body($url, $request['data']);
        }

        return $event->setRequest($request);
    }
}
```

Pass the addresses your tracker keeps for outgoing requests (breadcrumbs, spans) through `SensitiveData::url()` and its record of a command's arguments through `SensitiveData::commandLine()` the same way.

### A driver of your own

A [driver you register](./drivers.md) gets its webhook's whole body censored until you describe it. Describe what its webhooks and its API calls carry in a service provider's `boot()`, beside `Campaigns::extend()`:

```php
use Mozex\Campaigns\Support\SensitiveData;

SensitiveData::driver('postmark', [
    'webhook' => ['body' => ['Recipient', 'Metadata.person'], 'headers' => ['Authorization']],
    'outgoing' => [
        ['host' => '#^api\.postmarkapp\.com$#i', 'path' => '#^/bounces#', 'query' => ['emailFilter'], 'headers' => ['X-Postmark-Server-Token']],
    ],
]);
```

Body fields are dotted paths from the body's root, or `*` for all of it. Each outgoing rule names its host by a regex and, if you like, its path; a named group `secret` in the path is censored where it matches. A name no driver can have, or a host or path that isn't a valid regex, throws when you register it.

## Pages that render agents' HTML

An email an agent uploads is shown on your app's own domain in three places, each locked down so nothing in it can run:

- **The web version** (`/campaigns/v/...`) answers with a `sandbox` Content-Security-Policy: no scripts, no same-origin access, no forms.
- **The preview page** shows the email inside `<iframe sandbox srcdoc>` frames under a policy that allows no script, filled only with made-up details, never a real subscriber's. With `email=1`, the same signed link answers the email alone as a page of its own under that policy, whose `sandbox` gives it no scripts and no same-origin access, as the web version has.
- **Downloads** are always attachments (`Content-Disposition: attachment`, `nosniff`), never pages.

SVG images are refused, since an SVG can carry script, and an image's type comes from its bytes, never its name.

## Requests the server makes

The pre-send checks fetch every link in an email, and an agent can add an image from an address. Every such request goes through one guard: each hop, redirects included, must name a host whose every address is public, the connection is pinned to the address that was checked, and no proxy is used. An address that points into your own network, such as `127.0.0.1` or a cloud metadata service, is refused, and the refusal never names the private address. A host name written in another script (`bücher.example`) is fetched only when PHP has the `intl` extension, which turns it into the form DNS reads; without it, such an address is refused until it is written in its `xn--` form.

The Gmail reading calls only Google's own two hosts, `oauth2.googleapis.com` and `gmailpostmastertools.googleapis.com`, whatever the key file names, and follows no redirect.

The address checks look up the domains on your lists, never an address, through your server's own resolver. With `addresses.resolver` set to `https` they ask the public resolvers you list instead, Cloudflare's and Google's by default, which then see those domains. Neither way contacts a subscriber's mail server. Once a week the package fetches the list of throwaway domains from GitHub, which sends nothing about your lists. `campaigns:read-deliveries` asks your sending service for the logs of the evidence domains' mail, which it already holds, and with `--id` names one subscriber's address in the request.

One thing does send addresses to another company, and it's off until you set it up: a [paid validation](../lists-and-subscribers/address-checks.md#paid-validation) sends Mailgun, or the service you chose, each address you approved, one request each. Mailgun may then ask the mailbox's provider about it unless `addresses.validation.provider_lookup` is `false`. The sign-up rule looks a misspelled domain up through the public resolvers, never the address, and only with `addresses.resolver` set to `https`.

## Pages and links

- Opening a link changes nothing about the person; only a button press (a POST) does, since link scanners open every link in an email. That holds for the double opt-in confirmation too. A browser opening the web version or the unsubscribe page is noted on that email alone, so it [isn't counted as ignored](../lists-and-subscribers/engagement.md#counting-ignored-emails).
- The one-click unsubscribe (RFC 8058) answers a plain 200 to a POST with no cookies and no CSRF token, as mail apps send it. The pages set no cookie and use no session.
- The approval page for chat apps is the one exception: it runs under your app's `web` middleware, with its session and CSRF check, since the person approves as themselves. Approving uses what the page checked and showed, sealed into the page with your app's key for half an hour, never fields the form could change; the session holds only the approval's one-time id.
- The pages are throttled per visitor through your app's `throttle` middleware, and their buttons per link, since mail apps post many people's one-clicks from a few servers.
