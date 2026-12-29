---
title: Configuration
weight: 1
---

`php artisan campaigns:install` publishes a short `config/campaigns.php` holding the settings apps usually change. Every key below works without being in it: the package reads your file key by key over its own defaults, merging nested groups (`pace`, `stop_loss`, `mcp` and the rest) while a list you set stands as written, so a key a later version adds takes its default. To change one that isn't in your file, copy it in; the package's own `config/campaigns.php` (in `vendor/mozex/laravel-campaigns`) has every key with a comment saying what it does.

## Settings changed with no deploy

The keys a person changes while campaigns run can also be stored in the database through the campaigns server, and a stored value wins over your config and its env variable. They are the default pace (`pace.*`), the sunset limits (`engagement.sunset_months`, `engagement.sunset_emails`), `addresses.leave_out_undeliverable`, the send order (`send_order.*`), `alert_address`, `mail.reply_to` and the eleven `stop_loss` limits, each marked *stored* below. An agent reads them with `get_settings` and changes them with `update_settings`, which asks the person first and mails every change to the alert address. Every version is kept with who made it, and a reset gives a key back to your config.

`get_overview` shows each one's value and where it comes from (stored, your config, or the package's default), so a config edit that seems to change nothing is easy to explain. Everything else stays in the config: keys and secrets, the driver, the domain, the queue, the cache store, paths, guards and who may connect.

## Sending

| Key | Env | Default | What it does |
|---|---|---|---|
| `enabled` | `CAMPAIGNS_ENABLED` | `false` | the master switch: nothing is sent while it's off |
| `url` | `CAMPAIGNS_URL` | `APP_URL` | the base of every link in an email |
| `name` | `CAMPAIGNS_NAME` | `APP_NAME` | what the pages and emails call your app |
| `mail.mailer` | `CAMPAIGNS_MAILER` | `campaigns` | the mailer a driver sends through; for Mailgun and SES the package writes it from the driver's settings while `config/mail.php` defines no mailer of that name |
| `mail.from.address`, `mail.from.name` | `CAMPAIGNS_FROM_ADDRESS`, `CAMPAIGNS_FROM_NAME` | the mailer's own sender | who campaigns come from |
| `mail.reply_to` | `CAMPAIGNS_REPLY_TO` | none | where replies to new campaigns go (*stored*) |
| `mail.domain` | `CAMPAIGNS_DOMAIN` | the sender's domain | the sending domain a From address must be on |
| `driver` | `CAMPAIGNS_DRIVER` | `mailgun` | the driver that sends: `mailgun`, `ses`, `smtp`, `fake` or one you register ([Drivers](./drivers.md)) |
| `drivers.<name>` | | | each driver's own settings, handed to a registered driver's creator |
| `drivers.mailgun.domain` | `CAMPAIGNS_MAILGUN_DOMAIN` | `mail.domain` | the domain at Mailgun the mailer the package writes sends through |
| `drivers.mailgun.secret` | `CAMPAIGNS_MAILGUN_SECRET` | none | that domain's sending key, for the mailer the package writes |
| `drivers.mailgun.webhook_signing_key` | `MAILGUN_WEBHOOK_SIGNING_KEY` | none | verifies Mailgun's webhooks, whichever driver sends |
| `drivers.mailgun.api_key` | `CAMPAIGNS_MAILGUN_API_KEY` | none | reads Mailgun's logs, metrics, usage and suppression lists, and the deliveries of your app's other mail |
| `drivers.mailgun.endpoint` | `CAMPAIGNS_MAILGUN_ENDPOINT` | a mailer of your own's endpoint, else `api.mailgun.net` | the region's API host, for sending through the mailer the package writes and for every read |
| `drivers.mailgun.log_days` | `CAMPAIGNS_MAILGUN_LOG_DAYS` | `5` | how many days back Mailgun keeps logs on your plan |
| `drivers.mailgun.monthly_included` | `CAMPAIGNS_MAILGUN_MONTHLY_INCLUDED` | none | the emails your Mailgun plan includes each month; set, the start, resume and speed-up answers warn when a campaign would pass it |
| `drivers.ses.key`, `secret`, `region` | `CAMPAIGNS_SES_KEY`, `CAMPAIGNS_SES_SECRET`, `CAMPAIGNS_SES_REGION` | `services.ses`'s | the credentials and region of the mailer the package writes |
| `drivers.ses.configuration_set` | `CAMPAIGNS_SES_CONFIGURATION_SET` | none | the configuration set of the mailer the package writes, whose event destination sends SES's events back |
| `drivers.ses.webhook_secret` | `CAMPAIGNS_SES_WEBHOOK_SECRET` | none | the value Amazon SES's EventBridge connection sends in the `X-Campaigns-Webhook-Key` header, whichever driver sends |
| `drivers.ses.vdm` | `CAMPAIGNS_SES_VDM` | `false` | whether Virtual Deliverability Manager is on, which SES's daily counts need |
| `no_open_tracking_countries` | | `['FR']` | where opens are never tracked |
| `postal_address` | `CAMPAIGNS_POSTAL_ADDRESS` | none | shown in the footer |
| `privacy_url` | `CAMPAIGNS_PRIVACY_URL` | none | linked in the footer |
| `alert_address` | `CAMPAIGNS_ALERT_ADDRESS` | none | gets the alert mail (*stored*) |
| `alerts.queue_minutes` | | `15` | how long the campaigns queue's oldest job may wait before the alert address is mailed about it; `null` turns that alert off |
| `pages.logo`, `pages.stylesheet`, `pages.accent`, `pages.home_url` | `CAMPAIGNS_PAGES_LOGO`, `CAMPAIGNS_PAGES_STYLESHEET`, `CAMPAIGNS_PAGES_ACCENT`, `CAMPAIGNS_PAGES_HOME_URL` | none | your app's look on the package's pages ([The pages](../lists-and-subscribers/subscriptions.md#the-pages)) |
| `test_addresses` | `CAMPAIGNS_TEST_ADDRESSES` | none | addresses test emails may go to, comma-separated; an agent can add up to 10 more with `add_test_address` |
| `locale` | `CAMPAIGNS_LOCALE` | `app.locale` | the language every email must have, and the one the pages use for someone whose language the package has no strings in |
| `utm.source`, `utm.medium`, `utm.hosts` | | `newsletter`, `email`, your app's hosts | the UTM tags added to links to your own sites when a campaign starts |

## Files and checks

| Key | Env | Default | What it does |
|---|---|---|---|
| `assets.disk`, `assets.path` | `CAMPAIGNS_ASSETS_DISK` | `public`, `campaigns/assets` | where email images are stored: a public disk with https addresses that never change |
| `assets.max_size` | | 5 MB | the largest image |
| `uploads.disk`, `uploads.path` | `CAMPAIGNS_UPLOADS_DISK` | `local`, `campaigns/uploads` | a private disk where uploads wait for the tool that uses them |
| `uploads.max_size` | | 25 MB | the largest upload, held to PHP's `post_max_size` too |
| `checks.spam_score` | | `false` | sends the rendered email to Postmark's free SpamAssassin checker as one of the pre-send checks |
| `postmaster.credentials` | `CAMPAIGNS_POSTMASTER_CREDENTIALS` | none | a Google service account's JSON key file, base64-encoded or as JSON on one line, that reads the sending domain's [Gmail spam rate](../campaigns/feedback.md#gmails-spam-rate) from Postmaster Tools |

## Lists, audiences and agents

| Key | Default | What it does |
|---|---|---|
| `list_sources` | `[]` | your dynamic lists, `key => ListSource class` |
| `accounts.guard` (`CAMPAIGNS_ACCOUNTS_GUARD`) | the app's default guard | the guard whose user model the package's `AccountList` reads |
| `audiences` | `[]` | your named audiences, `name => Audience class` |
| `resources` | `[]` | data agents may read, `name => AgentResource class` |
| `mcp.enabled` (`CAMPAIGNS_MCP_ENABLED`) | `true` | the MCP server |
| `mcp.path` (`CAMPAIGNS_MCP_PATH`) | `mcp/campaigns` | where it answers |
| `mcp.guards` | `['campaigns']` | the guards it signs callers in with, in order (a list or a comma-separated string) |
| `mcp.middleware` | `['throttle:campaigns.mcp']` | middleware after sign-in; the default allows each token and person 120 calls a minute ([Throttling](../getting-started/connecting-agents.md#throttling)) |
| `mcp.instructions` | `null` | your own text for agents, added after the package's: what doesn't change between deploys, such as what the app is and its language; rules that do change are the [house rules](../agents/mcp-server.md#house-rules) |
| `oauth.enabled` (`CAMPAIGNS_OAUTH`) | `null` | the [sign-in for chat apps](../getting-started/connecting-agents.md#signing-people-in-from-chat-apps): `null` turns it on by itself where it can run, `true` asks for it, `false` turns it off |
| `oauth.guard` (`CAMPAIGNS_OAUTH_GUARD`) | the app's default guard | the session guard people sign in to the approval page with |
| `oauth.login` (`CAMPAIGNS_OAUTH_LOGIN`) | the route named `login` | your login page, as a route name or an address |
| `activity.sign_ins` | `true` | a person signing in to your app counts as activity, when their model feeds a dynamic list ([Engagement](../lists-and-subscribers/engagement.md)) |
| `engagement.engaged_days`, `active_days` | `90`, `365` | how recently someone must have opened, clicked or been active to count as engaged or active |
| `engagement.sunset_months` | `12` | how long an address may stay silent before it's no longer mailed; `null` never stops one (*stored*) |
| `engagement.sunset_emails` | `null` | how many campaign emails a silent person may ignore before they're no longer mailed, whichever of the two comes first; a whole number above 0 ([3 is a good start](../lists-and-subscribers/engagement.md#counting-ignored-emails)) (*stored*) |

## Address checks

[Address Checks](../lists-and-subscribers/address-checks.md) says what the checks find and what it means. These settings, all under `addresses`, shape them:

| Key | Default | What it does |
|---|---|---|
| `addresses.leave_out_undeliverable` | `true` | campaigns skip the people [no mail can reach](../lists-and-subscribers/address-checks.md#who-campaigns-leave-out); `false` mails them like the rest (*stored*) |
| `addresses.checks` | `syntax`, `gmail_name`, `provider_name`, `gibberish`, `role`, `test_name` | the rules an address's own text is read with, `name => class`. Add your own, a class implementing `Mozex\Campaigns\Contracts\AddressCheck`, under a name of its own, or set one to `null` to drop it; either has every address read again |
| `addresses.resolver` (`CAMPAIGNS_ADDRESSES_RESOLVER`) | `system` | what looks domains up: `system`, the server's own resolver, one name at a time, or `https`, the public resolvers below, 20 at a time |
| `addresses.https_resolvers` | Cloudflare's, then Google's | the resolvers `https` asks, the next one where the first couldn't tell. They see your lists' domains, never an address |
| `addresses.canary` | `gmail.com` | a domain that always has mail servers; while the resolver can't find them, no domain is judged |
| `addresses.fresh_days` | `mail` 30, `a_only`, `dead` and `reserved` 7, `dead_once` 1, `unknown` `[1, 2, 4, 7]` | how many days an answer holds before the domain is looked up again, by what it said; for a lookup that couldn't tell, longer each time in a row. A day here is 20 hours, so yesterday's check is due by today's run |
| `addresses.minutes` | `60` | how long one run may look domains up; the rest waits for the next |
| `addresses.allow_domains`, `deny_domains` | `[]` | domains never called throwaway, and ones always called it, each with the domains below it; a domain on both is allowed |
| `addresses.proof_months` | `gmail` 24, `microsoft`, `yahoo`, `apple` and `other` 12 | how many months mail that reached an address proves it, by the mailbox provider its domain's name says: providers close mailboxes nobody signs in to |
| `addresses.rates` | a starting set | the percentages of emails the [bounce forecast](../lists-and-subscribers/address-checks.md#the-bounce-forecast) expects to bounce hard, until your own results outweigh them: `providers` by the mailbox provider an address names (`other` for the rest), `proven` in the same way for an address mail has reached lately, or one number for every provider (it starts no higher than an address there without proof is rated), `undeliverable` in place of the provider's, `likely_share` (the percentage of the provider's rate for an address with a real person behind it), and `reasons` for risky addresses. Add your own checks' reasons, or set one to `null` to drop it |
| `addresses.evidence_domains` (`CAMPAIGNS_EVIDENCE_DOMAINS`, comma-separated) | `[]` | the domains your app's other mail goes out through, as your sending service knows them (`mg.example.com`), which `campaigns:read-deliveries` reads to prove addresses |
| `addresses.validation.driver` (`CAMPAIGNS_VALIDATION_DRIVER`) | `null` | the paid [validation service](../lists-and-subscribers/address-checks.md#paid-validation) `validate_addresses` may ask: `mailgun`, or [a class of yours](#a-validation-service-of-your-own) |
| `addresses.validation.key` (`CAMPAIGNS_VALIDATION_KEY`) | `null` | its key; without one, Mailgun's goes by `drivers.mailgun.api_key` |
| `addresses.validation.provider_lookup` | `true` | whether Mailgun may ask the mailbox's own provider when it has no data on it |
| `addresses.validation.price_per_100` | `1.20` | what 100 addresses cost on your plan, for the estimate a dry run shows; `null` shows none |

What a check answers is a finding, `AddressFinding::pass()`, `warn('reason')`, `fail('reason')` or `unknown()`:

```php
use Mozex\Campaigns\Addresses\Address;
use Mozex\Campaigns\Addresses\AddressFinding;
use Mozex\Campaigns\Contracts\AddressCheck;

class StudentNumber implements AddressCheck
{
    public function check(Address $address): AddressFinding
    {
        if ($address->domain !== 'students.example.edu') {
            return AddressFinding::pass();
        }

        return preg_match('/^s\d{7}$/', $address->local) === 1
            ? AddressFinding::pass()
            : AddressFinding::fail('student_number');
    }
}
```

It's asked once for each address and its answer kept, so it has to answer from the address alone. Use `fail` only where no mailbox can have the address. The reason is a key of lower-case letters, digits and underscores, at most 32 characters, and never a part of the address. When you change what your check answers, rename its entry in `addresses.checks` so every address is read again.

### A validation service of your own

A class implementing `Mozex\Campaigns\Contracts\AddressValidator`, named in `addresses.validation.driver`, asks another service than Mailgun:

```php
use Illuminate\Support\Facades\Http;
use Mozex\Campaigns\Addresses\ValidationAnswer;
use Mozex\Campaigns\Addresses\ValidationFailed;
use Mozex\Campaigns\Contracts\AddressValidator;
use Mozex\Campaigns\Enums\AddressValidation;
use Mozex\Campaigns\Enums\ValidationFailure;

class ExampleValidator implements AddressValidator
{
    public function missingSetup(): ?string
    {
        return config('services.example.key') ? null : 'services.example.key holds an API key';
    }

    public function validate(string $email): ValidationAnswer
    {
        $response = Http::withToken(config('services.example.key'))
            ->timeout(30)
            ->post('https://api.example.com/verify', ['email' => $email]);

        return match (true) {
            $response->status() === 429 => throw new ValidationFailed(ValidationFailure::Later, 'The service is busy.'),
            $response->unauthorized() => throw new ValidationFailed(ValidationFailure::Refused, 'The service refuses the key.'),
            $response->json('status') === 'valid' => new ValidationAnswer(AddressValidation::Deliverable),
            $response->json('status') === 'invalid' => new ValidationAnswer(AddressValidation::Undeliverable, ['no_mailbox']),
            default => new ValidationAnswer(AddressValidation::Unknown),
        };
    }
}
```

Each question may cost you money, so the kind of failure matters. `Later` says the service took no question, and the address is asked about again. `Refused` stops the run. `Unclear`, which anything else you throw counts as, marks the address as asked with no answer, and it's never asked about again. Keep the address out of the message: it's shown to agents and reported. Reasons are short keys, as a check's are, and anything else is dropped. Add a rule for the service's host to your error tracker's redaction, since the request carries an address.

## Running

| Key | Env | Default | What it does |
|---|---|---|---|
| `queue.connection`, `queue.name` | `CAMPAIGNS_QUEUE_CONNECTION`, `CAMPAIGNS_QUEUE` | the default connection, `campaigns` | where the jobs run |
| `queue.horizon` | | `true` | with Horizon, adds a supervisor for the queue while none of yours works it ([Run a queue worker](../getting-started/installation.md#run-a-queue-worker)) |
| `cache_store` | `CAMPAIGNS_CACHE_STORE` | the default store | the scheduled commands' locks, a few marks, the latest Gmail and provider usage readings and the fetched list of throwaway domains; use a store your deploys don't flush |
| `schedule` | | `true` | whether the package schedules its commands |
| `event_retention_days` | | `180` | how long provider events are kept, the clicks an audience of [who clicked a link](../campaigns/audiences.md#who-clicked-a-link) reads among them |
| `testing_defaults` | `CAMPAIGNS_TESTING_DEFAULTS` | `true` | under your test runner, the fake driver and no credential that reads a real account ([Testing Your App](./testing.md)) |

## Pace and limits

`pace` is what a campaign falls back to for any value it leaves unset: `first_day` (100 emails on day one), `daily_growth` (20% more each day), `daily_cap` (none), `per_minute` (10), `sending_hours` (none, or a window such as `['09:00', '18:00']`) and `timezone` (`UTC`). Each is *stored*, and a campaign keeps the defaults it started with, so a new default reaches only drafts. `domain_daily_caps` caps a sending domain across all its campaigns, `['news.example.com' => 5000]`. [Sending and Pace](../campaigns/sending.md) explains how they combine.

`send_order` sets the order campaigns made from then on take, each key *stored*: `default` (`CAMPAIGNS_SEND_ORDER`, `verified` or `engagement`), `risk_budget` (`0.5`, a share above 0 up to 1), `hold_back` (`null`, or expected hard bounces from 0 to 1,000,000) and `hold_groups` (`true`, whether a running campaign [holds a group](../campaigns/feedback.md#held-groups) bouncing well above its estimate). A campaign copies them when it's made and keeps its copy; a draft's own change through `update_campaign`. [The send order](../campaigns/sending.md#the-send-order) says what each does.

`stop_loss` sets when a campaign pauses itself, each limit *stored*. [Feedback and the Stop-Loss](../campaigns/feedback.md) lists each key and its default.
