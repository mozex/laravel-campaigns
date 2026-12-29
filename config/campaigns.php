<?php

declare(strict_types=1);

use Mozex\Campaigns\Addresses\Checks\Gibberish;
use Mozex\Campaigns\Addresses\Checks\GmailName;
use Mozex\Campaigns\Addresses\Checks\ProviderName;
use Mozex\Campaigns\Addresses\Checks\RoleName;
use Mozex\Campaigns\Addresses\Checks\Syntax;
use Mozex\Campaigns\Addresses\Checks\TestName;

return [
    /*
     * The master switch for sending. While it is false nothing is claimed or
     * sent, campaigns can't start and no double opt-in email goes out;
     * subscriptions, the unsubscribe and confirmation pages and the consent
     * records keep working, since they only record what people chose.
     * Default: false.
     */
    'enabled' => (bool) env('CAMPAIGNS_ENABLED', false),

    /*
     * The base URL of every link the package puts in an email: unsubscribe,
     * preferences, confirmation and the web version. Mail already delivered
     * keeps pointing at this host, so it must keep answering these links
     * without a redirect for as long as that mail exists. Default: APP_URL.
     */
    'url' => env('CAMPAIGNS_URL'),

    /*
     * What the unsubscribe and confirmation pages and emails call the app, as
     * in "Unsubscribe from all <name> emails?". Default: APP_NAME.
     */
    'name' => env('CAMPAIGNS_NAME'),

    /*
     * The mailer campaigns and the package's own emails go through, and the
     * sender campaigns start with. Use a mailer on your marketing domain, so
     * its reputation stays apart from your account emails. A null address
     * takes the mailer's own sender. A campaign's From address must be on
     * the marketing domain: "domain", else the sender's domain. Replies go
     * to "reply_to", an inbox someone reads (it may be on another domain).
     * Default mailer: "campaigns". While config/mail.php defines no mailer
     * of that name, the package writes one for the Mailgun and SES drivers
     * from their settings below (Mailgun's API on its domain, sending key
     * and region; SES's ses-v2 transport with 'retries' => 0, its keys,
     * region and configuration set, the keys and region else services.ses's).
     * For SMTP, define it yourself with the smtp
     * transport, and a mailer you define always wins. A driver gives a
     * mailer with no time limits of its own limits shorter than the job
     * that sends, so a stuck request ends before the job does.
     */
    'mail' => [
        'mailer' => env('CAMPAIGNS_MAILER', 'campaigns'),
        'from' => [
            'address' => env('CAMPAIGNS_FROM_ADDRESS'),
            'name' => env('CAMPAIGNS_FROM_NAME'),
        ],
        'reply_to' => env('CAMPAIGNS_REPLY_TO'),
        'domain' => env('CAMPAIGNS_DOMAIN'),
    ],

    /*
     * The driver that sends campaign email, and the package's own emails:
     * "mailgun", "smtp" (any SMTP server, a relay or a local mail catcher; it
     * reads nothing back, so no bounce or spam report reaches the package),
     * "ses" (Amazon SES, which needs the aws/aws-sdk-php package),
     * "fake" (keeps what it is given and sends nothing, for tests and local
     * runs; refused in production), or the name of one you register with
     * Campaigns::extend() in a service provider. Switching
     * drivers keeps the old one's webhooks answering while its block below
     * still holds their credential, so late events about the mail it sent
     * still land.
     * Default: mailgun.
     */
    'driver' => env('CAMPAIGNS_DRIVER', 'mailgun'),

    /*
     * Each driver's own settings, beyond the campaigns mailer. A driver you
     * register gets its block here (campaigns.drivers.<name>) as its
     * creator's first argument.
     *
     * Mailgun's campaigns mailer sends through domain (default: the sending
     * domain, mail.domain) with secret, a sending key for that domain, in
     * the region endpoint names. They're read only for the mailer the
     * package writes: a campaigns mailer of your own keeps its settings.
     *
     * Mailgun's webhooks post to /campaigns/webhooks/mailgun and are verified
     * with the account's HTTP webhook signing key (Settings, API Security in
     * Mailgun), which is neither the API key nor a domain sending key; until
     * it is set, the route answers 500 and Mailgun retries.
     * api_key reads Mailgun's logs, suppression lists, daily counts and
     * usage, which the reconciler, the suppressions import, an unblock's
     * check and the overview use: an account API key, since a domain sending
     * key can only send. Where your plan offers roles, the Support role is
     * the narrowest that reads them. Without it, those reads are off and fail
     * nothing; the overview says what they would add. endpoint is the
     * region's API host, such as api.eu.mailgun.net (default: a campaigns
     * mailer of your own's endpoint, else api.mailgun.net). log_days is how many days
     * back your plan keeps logs (default 5): nothing older is looked for.
     * monthly_included is how many emails your plan includes each month
     * (as your plan states): the start, resume and speed-up answers warn
     * when a campaign would take the account past it, which Mailgun bills
     * as overage. The account's count is read from both regions, since one
     * plan covers them. Default: not set, so nothing warns.
     *
     * The smtp driver has no settings of its own: the server, its port and
     * the login are the campaigns mailer's (the smtp transport).
     *
     * Amazon SES's campaigns mailer uses key, secret and region (each left
     * unset takes services.ses's) and the configuration set whose event
     * destination sends SES's events back; like Mailgun's, they're read only
     * for the mailer the package writes.
     *
     * Amazon SES's events reach /campaigns/webhooks/ses through an
     * EventBridge API destination whose connection sends webhook_secret in
     * the X-Campaigns-Webhook-Key header: a long random value you make. vdm
     * says whether Virtual Deliverability Manager is on for the account,
     * which SES's daily counts need.
     */
    'drivers' => [
        'mailgun' => [
            'domain' => env('CAMPAIGNS_MAILGUN_DOMAIN'),
            'secret' => env('CAMPAIGNS_MAILGUN_SECRET'),
            'webhook_signing_key' => env('MAILGUN_WEBHOOK_SIGNING_KEY'),
            'api_key' => env('CAMPAIGNS_MAILGUN_API_KEY'),
            'endpoint' => env('CAMPAIGNS_MAILGUN_ENDPOINT'),
            'log_days' => (int) (env('CAMPAIGNS_MAILGUN_LOG_DAYS') ?: 5),
            'monthly_included' => env('CAMPAIGNS_MAILGUN_MONTHLY_INCLUDED'),
        ],
        'smtp' => [],
        'ses' => [
            'key' => env('CAMPAIGNS_SES_KEY'),
            'secret' => env('CAMPAIGNS_SES_SECRET'),
            'region' => env('CAMPAIGNS_SES_REGION'),
            'configuration_set' => env('CAMPAIGNS_SES_CONFIGURATION_SET'),
            'webhook_secret' => env('CAMPAIGNS_SES_WEBHOOK_SECRET'),
            'vdm' => env('CAMPAIGNS_SES_VDM', false),
        ],
        'fake' => [],
    ],

    /*
     * Countries whose subscribers' opens are never tracked, whatever a
     * campaign says, as two-letter codes: France's data protection authority
     * requires consent for a tracking pixel. Clicks are still tracked.
     * Default: ['FR'].
     */
    'no_open_tracking_countries' => ['FR'],

    /*
     * Shown by the {{footer}} and {{postal_address}} placeholders. Some laws
     * (CAN-SPAM in the US among them) require a postal address in every
     * marketing email. Default: none.
     */
    'postal_address' => env('CAMPAIGNS_POSTAL_ADDRESS'),

    /*
     * Your privacy policy, linked by {{footer}} and {{privacy_url}}. Mailbox
     * providers and sending services ask for a link to it in every email.
     * Default: none.
     */
    'privacy_url' => env('CAMPAIGNS_PRIVACY_URL'),

    /*
     * Who is told, through the app's default mailer, when a campaign pauses
     * itself, holds a group of addresses bouncing well above its estimate,
     * gets its first spam report, or has emails waiting on a queue
     * no worker takes (at most once every six hours), when an address check
     * finds many people no mail can reach, and of every change to the
     * settings or the house rules through the campaigns server. It is one of
     * the settings that can be stored there (update_settings), over this
     * value; so are mail.reply_to, the pace, the sunset limits, the
     * stop-loss, addresses.leave_out_undeliverable and send_order. Default:
     * nobody.
     */
    'alert_address' => env('CAMPAIGNS_ALERT_ADDRESS'),

    /*
     * When the alert address is mailed about the campaigns queue itself:
     * once its oldest waiting job has waited this many minutes, read by the
     * pump every minute whether sending is on or off, so a stopped worker
     * holding confirmations, feedback and starts is noticed. Null turns it
     * off. A queue that can't say how long its jobs wait (SQS, beanstalkd)
     * is never alerted about. Default: 15.
     */
    'alerts' => [
        'queue_minutes' => 15,
    ],

    /*
     * The app's look on the package's pages (unsubscribe, confirmation, the
     * sign-in's approval page): a logo shown in place of the app's name, a
     * stylesheet of the app's own loaded after the pages' styles, an accent
     * colour for the buttons, and a link on the logo or name to the app's
     * home page. The logo and stylesheet must be https addresses or paths on
     * the app starting with "/" (the pages' policy loads nothing else), the
     * accent "#rgb" or "#rrggbb", the home
     * link http or https; a value that isn't is left out, and
     * campaigns:check names it. Published views win over all four.
     * Default: none.
     */
    'pages' => [
        'logo' => env('CAMPAIGNS_PAGES_LOGO'),
        'stylesheet' => env('CAMPAIGNS_PAGES_STYLESHEET'),
        'accent' => env('CAMPAIGNS_PAGES_ACCENT'),
        'home_url' => env('CAMPAIGNS_PAGES_HOME_URL'),
    ],

    /*
     * The addresses a test email may go to, comma-separated in the
     * environment. An agent can add up to 10 more while the app runs (Claude
     * Code asks the person first; other clients rely on the agent asking)
     * and take them off again;
     * these stay until the environment changes. Default: none, so no test
     * email goes out until you list or add one.
     */
    'test_addresses' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('CAMPAIGNS_TEST_ADDRESSES', '')),
    ))),

    /*
     * The language an email's main content is written in. Every revision of
     * a template or campaign email holds it, and a recipient whose language
     * a revision lacks gets it. Default: the app's configured locale
     * (app.locale), read when the app starts, never a visitor's.
     */
    'locale' => env('CAMPAIGNS_LOCALE'),

    /*
     * Where the images emails load are stored: a disk whose files anyone can
     * read and whose url() gives https addresses that never change, since
     * delivered mail keeps loading them. An image may be at most max_size
     * bytes (default 5 MB) and is a JPEG, PNG, GIF or WebP file.
     */
    'assets' => [
        'disk' => env('CAMPAIGNS_ASSETS_DISK', 'public'),
        'path' => 'campaigns/assets',
        'max_size' => 5 * 1024 * 1024,
    ],

    /*
     * Where files sent through an upload link wait until a tool uses them:
     * a private disk, since an upload may hold an unsent email or a list of
     * contacts. A file may be at most max_size bytes (default 25 MB), an
     * image at most assets.max_size, and neither more than PHP's
     * post_max_size, which Laravel holds every request's body to: raise
     * post_max_size to max_size, and keep both under what your web server
     * and proxy accept in one request.
     */
    'uploads' => [
        'disk' => env('CAMPAIGNS_UPLOADS_DISK', 'local'),
        'path' => 'campaigns/uploads',
        'max_size' => 25 * 1024 * 1024,
    ],

    /*
     * The checks run on an email before it is sent. "spam_score" sends the
     * rendered email, with a placeholder recipient, to Postmark's free
     * SpamAssassin checker. Default: off.
     */
    'checks' => [
        'spam_score' => false,
    ],

    /*
     * Gmail's numbers for the sending domain, from Google Postmaster Tools:
     * the user-reported spam rate, DKIM, SPF and DMARC success over the last
     * 14 days and Google's bulk-sender checks, shown in get_overview.
     * "credentials" is a Google service account's JSON key file,
     * base64-encoded, or its JSON on one line in single quotes (double
     * quotes turn the key's \n into line breaks, which JSON refuses): turn
     * on the Gmail Postmaster Tools API in the key's Google Cloud project and add
     * the account's address as a user of the sending domain in Postmaster
     * Tools. The package asks only for the read-only
     * postmaster.traffic.readonly scope. A reading is kept in cache_store
     * for an hour, a failed one for 5 minutes. Default: not read.
     */
    'postmaster' => [
        'credentials' => env('CAMPAIGNS_POSTMASTER_CREDENTIALS'),
    ],

    /*
     * The UTM tags added to a campaign's links to your own sites when it
     * starts (a campaign may change or switch them off): utm_source and
     * utm_medium from here, utm_campaign the campaign's key. A link that
     * already carries a utm_ parameter keeps its own. "hosts" are your sites:
     * a link to one of them or a subdomain of it is tagged. Default hosts:
     * those of APP_URL and the links' base URL, without a leading "www.".
     * A site beside the app's host (example.com or shop.example.com for an
     * app on app.example.com) isn't covered: list every site here, the
     * app's own host included, since the list replaces the default.
     */
    'utm' => [
        'source' => 'newsletter',
        'medium' => 'email',
        'hosts' => [],
    ],

    /*
     * The dynamic lists fed from the app's own records, keyed by the list's
     * key: ['accounts' => App\Campaigns\AccountList::class]. Each class
     * implements Mozex\Campaigns\Contracts\ListSource, and its model uses the
     * Mozex\Campaigns\Concerns\HasCampaignSubscriber trait. Run
     * `php artisan campaigns:sync-list <key>` once to bring in the records
     * that already exist.
     */
    'list_sources' => [],

    /*
     * The guard whose user model the package's own accounts list source
     * (Mozex\Campaigns\Lists\AccountList) reads. Default: the app's default
     * guard, read when the app starts.
     */
    'accounts' => [
        'guard' => env('CAMPAIGNS_ACCOUNTS_GUARD'),
    ],

    /*
     * Named audiences an agent can pick for a campaign, keyed by name:
     * ['buyers' => App\Campaigns\BuyersAudience::class]. Each class
     * implements Mozex\Campaigns\Contracts\Audience: its parameters, their
     * validation rules and a query on your own records (or on subscribers).
     */
    'audiences' => [],

    /*
     * Read-only data agents may read to choose an audience or write an
     * email, such as your products, keyed by name:
     * ['courses' => App\Campaigns\CourseResource::class]. Each class
     * implements Mozex\Campaigns\Contracts\AgentResource.
     */
    'resources' => [],

    /*
     * The MCP server agents run campaigns through, at "path" on this app.
     * It answers only to a principal of one of "guards", tried in order:
     * "campaigns" is the package's own tokens
     * (`php artisan campaigns:token create <name>`), which carry read or
     * full rights, and the people who sign in from a chat app (see "oauth"
     * below). An app with its own OAuth server lists its guard after it
     * (such as Passport's "api"). Implement
     * Mozex\Campaigns\Contracts\HasCampaignRights on your user model to say
     * who may; anyone it gives no rights is refused (403). The package asks
     * Laravel's gate nothing. "middleware" runs after sign-in; the default
     * throttles each token and person to 120 calls a minute (the
     * campaigns.mcp limiter, which you may redefine in a service provider).
     * "instructions" is your own text for agents, added after the package's
     * (both together stay under 4,096 characters, which is what Claude Code
     * keeps): what ships with the code, such as what the app is and its
     * language, never a list, a count or a plan, which go stale between
     * deploys. Rules your people change are the house rules, kept through
     * the server (set_house_rules) and sent after this text. Default path:
     * mcp/campaigns.
     */
    'mcp' => [
        'enabled' => (bool) env('CAMPAIGNS_MCP_ENABLED', true),
        'path' => env('CAMPAIGNS_MCP_PATH', 'mcp/campaigns'),
        'guards' => ['campaigns'],
        'middleware' => ['throttle:campaigns.mcp'],
        'instructions' => null,
    ],

    /*
     * The sign-in chat apps (claude.ai, Claude's desktop app, ChatGPT) use
     * for the MCP server: a person signs in with their account of this app
     * and approves the connection, and the account's campaignRights() decide
     * what it may do. "enabled" null turns it on by itself when the MCP
     * server is on, "guard" is session-based with an Eloquent provider whose
     * model implements HasCampaignRights, campaigns.mcp.guards lists
     * "campaigns", and the links' base (campaigns.url, else APP_URL) is https
     * with no path; true asks for it, and the overview names whatever is
     * missing; false turns it off (an app keeping its own OAuth server for
     * this). "guard" is the
     * guard people are signed in with (default: the app's default guard);
     * "login" is the route name or address of the app's login page (default:
     * the route named "login"). Read when routes are registered, so a cached
     * route list keeps the state it was cached with.
     */
    'oauth' => [
        'enabled' => env('CAMPAIGNS_OAUTH'),
        'guard' => env('CAMPAIGNS_OAUTH_GUARD'),
        'login' => env('CAMPAIGNS_OAUTH_LOGIN'),
    ],

    /*
     * What counts as activity in your app besides what you record with
     * Campaigns::recordActivity(): "sign_ins", a person signing in through
     * a session guard (Laravel's Login event) when their model feeds a
     * dynamic list. Default: true.
     */
    'activity' => [
        'sign_ins' => true,
    ],

    /*
     * How recently someone must have opened or clicked an email, or done
     * something in your app (Campaigns::recordActivity()), to count as
     * engaged or active; anyone else is silent. A silent address is no
     * longer mailed once either of these is reached, and null never stops
     * one: sunset_months since the later of its last engagement and its
     * first campaign email, or sunset_emails campaign emails ignored since
     * its last engagement (3 is a good number; a whole number above 0). An
     * email counts as ignored a week after it arrived, and only when its
     * opens were tracked and no mail app fetched its images ahead.
     */
    'engagement' => [
        'engaged_days' => 90,
        'active_days' => 365,
        'sunset_months' => 12,
        'sunset_emails' => null,
    ],

    /*
     * The order a campaign's emails go in, copied into each campaign when
     * it is made (update_campaign changes a draft's own). "default" is
     * "verified": the people mail has reached lately first, then those a
     * real person is known to be behind, with everyone else spread evenly
     * through the rest of the campaign once its first day is done, so a
     * domain warms up on good mail and no stretch of emails bunches the
     * riskiest addresses. "engagement" is every campaign's order before 1.2:
     * the engaged first, then the active, then the silent.
     *
     * "risk_budget" is the share of what pauses a stretch of emails (the
     * stop-loss's limits) its expected hard bounces may reach; the forecast
     * says when the verified order can't keep to it. "hold_back" is how many
     * expected hard bounces of the people neither proven nor likely a
     * campaign may carry, the lowest chances first; the others wait for a
     * later campaign. null holds nobody back. "hold_groups" holds, while a
     * campaign runs, the rest of a group of addresses (a mailbox provider
     * with what is known of the addresses, or a reason against them) that
     * bounces well above its estimate, until someone releases it; the
     * alert address is told. In both orders.
     *
     * A person can change each of them while the app runs (update_settings),
     * which then wins over these values for campaigns made from then on.
     */
    'send_order' => [
        'default' => env('CAMPAIGNS_SEND_ORDER', 'verified'),
        'risk_budget' => 0.5,
        'hold_back' => null,
        'hold_groups' => true,
    ],

    /*
     * The checks on subscribers' addresses, which campaigns:check-addresses
     * runs (daily, once you have run it yourself, and within 5 minutes when
     * an agent asks for one): whether the address can exist, and whether its
     * domain takes mail. No sign-up, send or request waits for them.
     *
     * "leave_out_undeliverable" leaves the people no mail can reach out of
     * every campaign; nobody is left out before the first check. A person
     * can change it while the app runs (update_settings), which then wins
     * over this value. Default: true.
     *
     * "checks" are the rules an address's own text is read with, by name.
     * Add one of yours (a class implementing
     * Mozex\Campaigns\Contracts\AddressCheck) under a name of its own, and
     * set one of these to null to drop it; either has every address read
     * again.
     *
     * "resolver" looks the domains up: "system", this server's own, so
     * nobody else learns which domains are on your lists, or "https", the
     * public resolvers in "https_resolvers" asked in turn, which is much
     * faster on a large list and shows them the domains, never an address.
     * Before each batch the resolver is asked for the mail servers of
     * "canary", a domain that always has some: when it doesn't get them, no
     * domain is judged.
     *
     * "fresh_days" is how long an answer holds, in days, by what it said; a
     * domain no lookup could tell about waits longer each time. "minutes"
     * is how long one run may look domains up: what is left waits for the
     * next. "allow_domains" are never called throwaway, "deny_domains"
     * always are; each covers the domains below it.
     *
     * "proof_months" is how long mail that reached an address (a delivery,
     * an open, a click, a confirmed sign-up) proves it, by the mailbox
     * provider its domain's name says: providers close mailboxes nobody
     * signs in to, Google after two years, the others after one.
     *
     * "evidence_domains" are the domains your app's other mail (sign-in
     * links, receipts, password resets) goes out through, as your sending
     * service knows them (CAMPAIGNS_EVIDENCE_DOMAINS, comma-separated):
     * campaigns:read-deliveries reads that mail's deliveries from the
     * service's logs (daily, once you have run it yourself for each) and
     * proves the addresses it reached. Empty, only campaign mail does.
     *
     * "rates" are the percentages of emails the bounce forecast expects to
     * bounce hard, until your own campaigns' results outweigh them. They
     * are estimates to start from, not promises. "providers" is the rate by
     * the mailbox provider an address's name says ("other" for any not
     * named); "proven" replaces it for an address mail has reached lately,
     * by provider in the same way or as one number for all of them, and
     * starts no higher than an address there without proof is rated.
     * "likely_share" is the percentage of the provider's rate for one the
     * app knows a real person is behind, and "undeliverable" is for an
     * address no mailbox can have. "reasons" are for a risky address, by
     * what is against it, where that goes with more bounces than its
     * provider; add your own checks' reasons here, or set one to null to
     * drop it.
     *
     * "validation" asks a paid service about single addresses, only those
     * unknown or risky and only when a person approves the number and the
     * cost of a run (validate_addresses): it sends the address to that
     * service. "driver" is the service: "mailgun", or a class of yours
     * implementing Mozex\Campaigns\Contracts\AddressValidator; null asks
     * nobody. "key" is a key of its own, else the Mailgun driver's
     * "api_key" does. With "provider_lookup" Mailgun may ask the mailbox's
     * own provider when it has no data on it; without, such an address
     * comes back unknown. "price_per_100" is what your plan charges for 100
     * addresses, for the estimate a run shows first.
     */
    'addresses' => [
        'leave_out_undeliverable' => true,
        'checks' => [
            'syntax' => Syntax::class,
            'gmail_name' => GmailName::class,
            'provider_name' => ProviderName::class,
            'gibberish' => Gibberish::class,
            'role' => RoleName::class,
            'test_name' => TestName::class,
        ],
        'resolver' => env('CAMPAIGNS_ADDRESSES_RESOLVER', 'system'),
        'https_resolvers' => [
            'https://cloudflare-dns.com/dns-query',
            'https://dns.google/resolve',
        ],
        'canary' => 'gmail.com',
        'fresh_days' => [
            'mail' => 30,
            'a_only' => 7,
            'dead' => 7,
            'dead_once' => 1,
            'reserved' => 7,
            'unknown' => [1, 2, 4, 7],
        ],
        'minutes' => 60,
        'allow_domains' => [],
        'deny_domains' => [],
        'proof_months' => [
            'gmail' => 24,
            'microsoft' => 12,
            'yahoo' => 12,
            'apple' => 12,
            'other' => 12,
        ],
        'evidence_domains' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('CAMPAIGNS_EVIDENCE_DOMAINS', '')),
        ))),
        'rates' => [
            'providers' => [
                'gmail' => 2.8,
                'yahoo' => 11.7,
                'other' => 8.0,
            ],
            'proven' => [
                'gmail' => 0.1,
                'microsoft' => 0.1,
                'yahoo' => 0.1,
                'apple' => 0.1,
                'other' => 2.0,
            ],
            'likely_share' => 50,
            'undeliverable' => 100,
            'reasons' => [
                'a_only' => 39,
                'gibberish' => 42,
                'role' => 9,
                'short_name' => 11,
                'validation' => 50,
            ],
        ],
        'validation' => [
            'driver' => env('CAMPAIGNS_VALIDATION_DRIVER'),
            'key' => env('CAMPAIGNS_VALIDATION_KEY'),
            'provider_lookup' => true,
            'price_per_100' => 1.20,
        ],
    ],

    /*
     * Where the send jobs and webhook processing run. A null connection uses
     * the app's default queue connection. Give this queue its own worker
     * (one or two processes), with a job timeout below the worker's and the
     * worker's below the connection's retry_after (360 seconds or more).
     * With Laravel Horizon on a Redis connection whose retry_after is 360 or
     * more, the package adds that worker itself while none of your
     * supervisors works the queue: a "campaigns" supervisor (2 processes,
     * a 330-second timeout, one try) and a 360-second long-wait threshold.
     * "horizon" false turns that off. Default: true.
     */
    'queue' => [
        'connection' => env('CAMPAIGNS_QUEUE_CONNECTION'),
        'name' => env('CAMPAIGNS_QUEUE', 'campaigns'),
        'horizon' => true,
    ],

    /*
     * The cache store that holds the scheduled commands' overlap locks, the
     * one waiting stop-loss check per campaign, when the pump last ran, and
     * the marks that limit a misconfigured webhook's or an unreadable
     * provider's error report to one an hour and the stalled-queue alert to
     * one every six hours, and the latest Gmail and provider usage
     * readings. Point it at a store your deploys don't flush, so a release
     * can't free a lock a running pump still holds. Null uses the app's
     * default store.
     */
    'cache_store' => env('CAMPAIGNS_CACHE_STORE'),

    /*
     * Under your test runner (APP_ENV=testing), the driver is the fake and
     * no driver credential that reads a service back, nor Gmail's, is set,
     * whatever the environment holds, so no test sends or reads a real
     * account; a test that sets one with config() still gets it. False
     * leaves the settings as they are. Default: true.
     */
    'testing_defaults' => (bool) env('CAMPAIGNS_TESTING_DEFAULTS', true),

    /*
     * Whether the package registers its scheduled commands: the pump every
     * minute, an address check an agent asked for every 5 minutes,
     * reconciliation every 15 minutes, pruning, the address check and the
     * read of your other mail's deliveries daily, and the list of throwaway
     * domains weekly. Turn it off to schedule them yourself. Default: true.
     */
    'schedule' => true,

    /*
     * How many days the provider's events are kept (who opened, clicked or
     * bounced, without addresses). A finished campaign's report is frozen
     * before its events go, though an audience of who clicked one of its
     * links can't be found after that; a campaign still sending or paused
     * keeps them until it completes or is cancelled. Default: 180.
     */
    'event_retention_days' => 180,

    /*
     * The pace a campaign falls back to for any value it leaves unset. Each
     * campaign sets its own pace when it starts and can change it while it
     * runs. first_day is the number of emails on the first day, and each
     * later day sends daily_growth percent more than the day before, up to
     * daily_cap (null: no cap beyond the growth). per_minute is the most the
     * pump hands to the queue in one minute. sending_hours limits sending to
     * a daily window in the campaign's timezone, such as ['09:00', '18:00'];
     * null sends at any hour.
     */
    'pace' => [
        'first_day' => 100,
        'daily_growth' => 20,
        'daily_cap' => null,
        'per_minute' => 10,
        'sending_hours' => null,
        'timezone' => 'UTC',
    ],

    /*
     * The most emails each sending domain may send in a day across all its
     * campaigns, keyed by domain: ['news.example.com' => 5000]. A domain
     * that isn't listed is capped by the smallest daily cap among its
     * running campaigns.
     */
    'domain_daily_caps' => [],

    /*
     * When a campaign pauses itself. Rates are percentages of the emails it
     * has sent. Before early_until sends, it pauses at early_hard_bounces
     * hard bounces, or at early_hard_bounce_rate once it has sent
     * early_min_sends; after that, when hard bounces pass hard_bounce_rate of
     * its last hard_bounce_window sends. Before complaints_until sends it
     * pauses at `complaints` spam reports, and after that above
     * complaint_rate. It also pauses when unsubscribes pass unsubscribe_rate
     * once it has sent unsubscribe_min_sends. The same bounce and complaint
     * measures over a sending domain's last 24 hours pause every campaign on
     * that domain. A campaign may override any of these for itself; the
     * domain keeps these. What paused a campaign or a domain counts again
     * from that pause, so a campaign resumed after a look is not paused again
     * by the same numbers.
     */
    'stop_loss' => [
        'early_until' => 200,
        'early_hard_bounces' => 10,
        'early_hard_bounce_rate' => 5.0,
        'early_min_sends' => 50,
        'hard_bounce_rate' => 2.0,
        'hard_bounce_window' => 500,
        'complaints_until' => 2500,
        'complaints' => 2,
        'complaint_rate' => 0.08,
        'unsubscribe_rate' => 1.4,
        'unsubscribe_min_sends' => 500,
    ],
];
