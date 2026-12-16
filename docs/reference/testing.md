---
title: Testing Your App
weight: 4
---

## The fake driver

Under your test runner (`APP_ENV=testing`), the package uses the `fake` driver and clears every driver credential that reads a service back (Mailgun's webhook signing key and reading key, SES's webhook secret) and Gmail's Postmaster credentials, whatever your environment holds, so no test can send or read a real account. The campaigns mailer is still the one production gets. A test that sets one of them with `config()` keeps it, and `CAMPAIGNS_TESTING_DEFAULTS=false` leaves your settings as they are.

The fake driver keeps every message it's given and sends nothing, the double opt-in confirmation included. In production it refuses every send, so a campaign left on it pauses instead of being marked sent. Get it from the driver manager, which keeps the one it built, to read and script it:

```php
use Mozex\Campaigns\Enums\SendFailure;
use Mozex\Campaigns\Sending\Drivers\DriverManager;
use Mozex\Campaigns\Sending\Drivers\FakeDriver;
use Mozex\Campaigns\Sending\SendFailed;

/** @var FakeDriver $driver */
$driver = app(DriverManager::class)->get('fake');

$driver->sent();                          // every OutgoingMessage sent: to, subject, html, text...
$driver->failNext(new SendFailed(SendFailure::NotAccepted, 'Rate limited', 429));
$driver->count('2026-01-15', ['sent' => 1200, 'hard_bounces' => 3]);  // the domain's counts that day
$driver->used(49_000, allowance: 50_000); // the account's usage this month
$driver->failReads();                     // every read of logs, suppression lists, metrics or usage throws
$driver->readsWork();                     // until this
$driver->keepLogsFor(30);
```

`log()` and `suppress()` fill its logs and suppression lists, for code that reconciles or imports them, `deliver($domain, new Delivery(...))` (`Mozex\Campaigns\Sending\Delivery`) the logs of the app's other mail that `campaigns:read-deliveries` reads, and `webhook()` gives the next request to `/campaigns/webhooks/fake` the events it carries (a request made without it is refused). Until `used()` is called, the account has sent nothing this month and has no allowance. For a rolling quota, pass `period: Usage::DAY, enforced: true` (`Mozex\Campaigns\Sending\Usage`). The package keeps a usage reading in `campaigns.cache_store` for an hour, so clear that cache before changing it within a test.

The fake has every ability a driver can have. To see what your code does with a driver that has fewer, put `FakeSendOnlyDriver` (it only sends) or `FakeWebhookDriver` (webhooks and suppression lists, no logs or counts) in its place; both take the same calls:

```php
use Mozex\Campaigns\Sending\Drivers\FakeSendOnlyDriver;

app(DriverManager::class)->swap('fake', new FakeSendOnlyDriver);
```

## The sign-in for chat apps

The sign-in's routes exist only while the links' base is an `https` address, and that's read as your app boots. With an `http` `APP_URL` in your test environment, its addresses answer 404 or 405 and setting `app.url` inside a test comes too late, so a test of your approval page or your rights method proves nothing. Give the base in `phpunit.xml`:

```xml
<env name="CAMPAIGNS_URL" value="https://example.test"/>
```

## Queues and time

Sending runs through queued jobs. Fake only the send job, so a campaign you start still freezes its audience:

```php
Queue::fake([\Mozex\Campaigns\Jobs\SendMessageJob::class]);
```

The pace, the sending hours and the stop-loss read the clock through `now()`, so `$this->travelTo()` moves them. Travel to UTC instants: a time given in another zone can land on a different day than you meant.

## Hosts

The pre-send checks and image fetches resolve host names before connecting. Bind the static resolver so a test never makes a real DNS lookup:

```php
use Mozex\Campaigns\Fetching\HostResolver;
use Mozex\Campaigns\Fetching\StaticHostResolver;

$this->app->instance(HostResolver::class, new StaticHostResolver(['example.com' => ['93.184.215.14']]));
```

The [address checks](./configuration.md#address-checks) look domains up through a resolver of their own, which no sign-up or send does, so only a test that runs `campaigns:check-addresses` needs it fixed. Give it each domain's mail servers and their addresses, `[]` for none and `null` for a lookup that couldn't tell, which a name you leave out answers too. The canary has to answer, or no domain is judged:

```php
use Mozex\Campaigns\Addresses\Dns\Resolver;
use Mozex\Campaigns\Addresses\Dns\StaticResolver;

$this->app->instance(Resolver::class, new StaticResolver(
    mx: ['gmail.com' => 'gmail-smtp-in.l.google.com', 'company.example.edu' => 'mx.example.edu', 'gone.example.edu' => []],
    addresses: ['mx.example.edu' => '93.184.215.14', 'gone.example.edu' => []],
));
```

Under the test runner no paid validation service is set either, whatever your `.env` holds, so a test never spends money. To test code around one, name a class of your own in `campaigns.addresses.validation.driver`. The [sign-up rule](../lists-and-subscribers/address-checks.md#refusing-bad-addresses-at-sign-up) looks nothing up through the static resolver, and it refuses reserved domains such as `example.com`, so give a form test an address on another one.

## Factories

Every model has a factory in `Mozex\Campaigns\Database\Factories`, autoloaded with the package, so your tests can make subscribers, lists and campaigns directly: `Subscriber::factory()->create()`.

## Consent in tests

Records your tests create under a list source sync onto their dynamic list as they would in production, as made by staff unless you wrap them in `withCampaignConsent()`. Listeners on the package's events are run after the commit and their failures reported, not thrown, so assert after the action rather than inside a listener.
