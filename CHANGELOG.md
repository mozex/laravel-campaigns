# Changelog

All notable changes to `laravel-campaigns` will be documented in this file.

## 1.2.2 - 2026-12-29

### What's Changed

* The bounce forecast rates an address that mail has already reached (`proven`) by its mailbox provider: 0.1% at Gmail, Outlook, Yahoo and iCloud, and 2% everywhere else, business domains included. It used to expect 0.5% from all of them. The new numbers come from campaigns to real lists, and your own campaigns' results still replace them as they add up.
* `campaigns.addresses.rates.proven` takes a number for each provider (`gmail`, `microsoft`, `yahoo`, `apple`, and `other` for the rest). One number for all of them still works.
* The starting estimate of a proven address is never higher than that of an unproven one at the same provider, even when your own campaigns have brought the unproven one down.
* The docs list every starting rate. They also say how to import someone whose mail failed after their last open or click: give a hard bounce as `blocked` with `hard_bounce`. For any other failure, leave `last_delivered_at`, `last_opened_at` and `last_clicked_at` empty and put the latest open or click in `last_active_at`.

### Upgrading

Run `composer update mozex/laravel-campaigns`. There's no migration.

A draft that goes mostly to proven business addresses may now be forecast to pause where it wasn't before. The forecast only warns. In campaigns you start after updating, a group of proven addresses is held after fewer hard bounces than before at the four big providers, and after more at other domains. Campaigns already started keep their estimates.

If your published `config/campaigns.php` has `'proven' => 0.5`, it keeps that number for every provider. To take the new rates, replace it with:

```php
'proven' => [
    'gmail' => 0.1,
    'microsoft' => 0.1,
    'yahoo' => 0.1,
    'apple' => 0.1,
    'other' => 2.0,
],

```
**Full Changelog**: https://github.com/mozex/laravel-campaigns/compare/1.2.1...1.2.2

## 1.2.1 - 2026-12-22

### What's Changed

* `campaigns:reconcile` no longer deadlocks with the send jobs on MySQL. While a campaign was sending, the database could stop either side: the reconciler, whose run then failed and was reported, or a send job. A send job stopped right after its email went out left that email `unknown` instead of `sent`. No email went out twice. The reconciler now finds those emails without locking them and changes them by id, and tries that again if it still meets a deadlock.
* `CensorSensitiveData` censors headers again with `spatie/flare-client-php` 3.7 (out since 21 December 2026), which records each header under a name of its own. With 3.7 and an earlier version of this package, those headers reached Flare unless your app's own `censor.headers` list named them. Flare 3.6 was never affected.
* If you run `ReconcileCampaignsAction` inside a database transaction of your own, a deadlock is now thrown to your code, so Laravel can retry the whole transaction. It used to be reported and passed over.
* The Boost skill says that a list source's proof of an address is read only by `campaigns:sync-list`, so schedule it daily; that published views and language files need comparing after an update; and which scheduled tasks outrun the 5-minute grace of `spatie/laravel-schedule-monitor`.

### Upgrading

Run `composer update mozex/laravel-campaigns`. There's no migration.

If you use `CensorSensitiveData` with `spatie/flare-client-php` 3.7 and take Amazon SES webhooks, the key in their `X-Campaigns-Webhook-Key` header may be in your Flare errors and traces, so change it after updating. Empty `CAMPAIGNS_SES_WEBHOOK_SECRET` first: while SES is your driver, EventBridge then keeps each event and tries again, for up to a day. Put the new value in your EventBridge connection, then in `CAMPAIGNS_SES_WEBHOOK_SECRET`. An event that arrives with a key that doesn't match is refused, and EventBridge doesn't send it again.

**Full Changelog**: https://github.com/mozex/laravel-campaigns/compare/1.2.0...1.2.1

## 1.2.0 - 2026-12-16

### What's Changed

* New campaigns go out in the `verified` order. People your mail has reached lately go first, then those your app knows are real people, and everyone else is spread evenly through the rest of the campaign once its first day is done. The stored setting `send_order.default`, or a draft's own `send_order`, set to `engagement` gives the earlier order, which campaigns made before this version keep. [The send order](https://github.com/mozex/laravel-campaigns/blob/1.2.0/docs/campaigns/sending.md#the-send-order) explains both.
* `hold_back` (off by default) limits how many expected hard bounces a campaign may carry from addresses nobody has proved. The rest of those people wait for a later campaign: `preview_audience` counts them in `waiting`, and `get_campaign_status` in `waiting_count`.
* `forecast_campaign` and `preview_audience` answer `fits_budget`, whether the expected bounces stay within `risk_budget` (half of what pauses a campaign). When a campaign may pause, the forecast names a `hold_back` that would fit, if one does.
* A group of addresses bouncing well above its estimate is held while the rest of the campaign keeps sending. The alert address is told, `CampaignGroupHeldEvent` fires, and `get_campaign_status` lists the group in `held_groups`. The new `release_held` tool sends the group's emails after all, once a person approves. `send_order.hold_groups` (on by default) turns holding off. It applies to campaigns started on this version, through a driver that reads bounces back.
* The `Mozex\Campaigns\Rules\Deliverable` validation rule refuses a sign-up address no mail can reach: one no mailbox can have, a throwaway or test domain, or a dead domain one letter from a big provider's, answered with "Did you mean jane@gmail.com?". An address passes whenever the rule can't tell.
* New and changed addresses are read within 5 minutes, with no DNS lookup, once you've run `campaigns:check-addresses --force` for everyone.
* Mailgun's paid address validation can be asked about `unknown` and `risky` addresses, off until you set `campaigns.addresses.validation.driver`. The new `validate_addresses` tool shows the number of addresses and the cost first, a person approves them, and no address is asked about twice. Another service joins by implementing `Contracts\AddressValidator`. `get_subscriber` shows the answer.
* A campaign's report counts `held` emails, and its tiers are the ones people were in when the campaign started.
* `campaigns:read-deliveries` counts forwards to a web address (a Mailgun route) on a row of their own, not as unreadable recipients.
* A bounce or spam report on an address a block by filter already stopped fires `SubscriberBlockedEvent`, so an app that stops its own mail on a complaint hears of it.
* A campaign whose start runs out of time says how large its audience was.
* The installation docs show how to keep the package's schedule under `spatie/laravel-schedule-monitor` without false alarms.

The server has 60 tools. Claude Code asks the person before `release_held` and `validate_addresses`.

### Upgrading

Run `composer update mozex/laravel-campaigns`, then `php artisan campaigns:install` and `php artisan migrate` in the same deploy, while no campaign is `starting`. The migration adds columns to `campaigns`, `campaign_messages` and `campaign_subscribers`, an index on `campaign_messages`, and one table. A campaign that is sending carries on in its own order.

Check these:

- A campaign's `recipient_count` is the emails it sends. With a `hold_back`, the count you approve at the start is everyone, the people held back included.
- `SubscriberBlockedEvent` can fire twice for one address: for the block by filter, then for the bounce or spam report that replaces it.
- `MessageStatus` has a new case, `Held`: a `match` on the status without a default arm needs it.
- If your app schedules the package's commands itself, `campaigns:check-addresses --requested` is also what reads new addresses, and `campaigns:validate-addresses` joins the schedule only when you set a validation service.
- For subclasses: `FreezeCampaignAction`'s protected `freeze()` and `messages()` and `Forecaster`'s constructor take new parameters, `EnforceStopLossAction` and `PumpCampaignsAction` take `HoldGroupsAction` in their constructors, and `Verdicts::ADDRESS_COLUMNS` is now `Verdicts::addressColumns()`.
- `config/campaigns.php` has new `send_order`, `addresses.validation` and `addresses.rates.reasons.validation` keys. A published file gets them from the package's own, key by key.

**Full Changelog**: https://github.com/mozex/laravel-campaigns/compare/1.1.1...1.2.0

## 1.1.1 - 2026-12-15

### What's Changed

* An import's `last_opened_at` and `last_clicked_at` prove the address they came with, as its `last_delivered_at` already did, so the address checks read it as `proven` within `campaigns.addresses.proof_months`. The latest of the three dates becomes the proof, and `get_subscriber`'s `proven_by` reads `import_engaged` for an open or click. Only the import's own dates count, written on the subscriber holding that exact address and only ever moving later; dates a subscriber already holds prove nothing, since they follow the person across an address change. [Imports](https://github.com/mozex/laravel-campaigns/blob/1.1.1/docs/lists-and-subscribers/imports.md#when-the-old-service-last-reached-someone) has the rules.
* `campaigns:import`'s `updated` line reads "Details, engagement or proof updated": a row whose only change is its proof counts there.

### Upgrading

Run `composer update mozex/laravel-campaigns`; there's no migration. To prove the addresses your old service saw opened or clicked, export them as a CSV with `email`, `last_opened_at` and `last_clicked_at`, and run `php artisan campaigns:import <file>` without `--list`: a dry run, then `--row=1 --force`, then `--force`. It proves the subscribers you already have and adds nobody.

**Full Changelog**: https://github.com/mozex/laravel-campaigns/compare/1.1.0...1.1.1

## 1.1.0 - 2026-12-15

### What's Changed

* `campaigns:check-addresses` reads every subscriber's address and looks up each domain in DNS through your server's own resolver. It never mails anyone or asks a mail server about a person. Each person then has a verdict on their address: `proven`, `likely`, `unknown`, `risky`, `undeliverable` or `unchecked`. [Address Checks](https://github.com/mozex/laravel-campaigns/blob/1.1.0/docs/lists-and-subscribers/address-checks.md) explains each one.
* Campaigns leave out the `undeliverable` once a check has run. The stored setting `addresses.leave_out_undeliverable` (on by default) turns that off with no deploy, and `preview_audience` counts them in `dropped.undeliverable`.
* Addresses Gmail delivers to one inbox (dots and `+tags` at gmail.com and googlemail.com) get one email per campaign, through the subscriber you've had longest. An opt-out or a block on any of them stops them all, until the person's own new consent lifts the opt-out (a ticked sign-up box only once its account can join). There's no switch. `preview_audience` counts them in `dropped.shared_inbox`, a list's `mailable` counts an inbox once, answers about a person give `inbox_stopped`, the unsubscribe page and confirmation emails read the whole inbox, and an address change takes such an opt-out along.
* Mail proves addresses: deliveries, a person's opens and clicks, and confirmed sign-ups, with the first check reading your past campaigns. `campaigns:read-deliveries` reads the deliveries of your app's other mail at the provider for the domains in `campaigns.addresses.evidence_domains`. List sources can tell the package about proof and real people (`KnowsAddressEvidence`, `KnowsRealPeople`), `AccountList` proves confirmed accounts and takes your own proof through `otherProofAt()`, and an import takes `last_delivered_at`.
* New tools: `get_list_health` (people by verdict and reason, shared inboxes, the domains behind the trouble and what a check would do now), `check_addresses` (asks for a check, which your scheduler starts within 5 minutes), `forecast_campaign`, `block_by_filter` and `undo_block_batch`. The server has 58 tools, and Claude Code asks the person before `check_addresses`, `block_by_filter` and `undo_block_batch`.
* Bounce forecasts: `forecast_campaign` and `preview_audience`'s `forecast` say how many emails would bounce hard and how likely that is to pause the campaign. `preview_audience` adds `by_verdict`, `get_list_health` `expected_hard_bounces`, `get_subscriber` the address's `bounce_chance`, the report `bounces_by_group`, and a start's warnings name bounces that may pause it. A new `list_health` pre-send check reports the same. Every forecast reads "can't tell" until your first check. The rates are in `campaigns.addresses.rates`.
* The audience filters take `verdicts` and `providers`, and `not_received` leaves out someone whose Gmail inbox got the campaign through another of its addresses.
* `block_by_filter` blocks many people at once by lists, a saved audience or filters, after a dry run of the count, as one batch on your campaigns queue with the reason `bulk`. `undo_block_batch` lifts the batch, and leaves blocked anyone blocked since for another reason, such as a bounce.
* A check that makes more than 100 people and more than 1% of those you could mail undeliverable mails the alert address the count with its reasons (`AddressesUndeliverableEvent`). Alert emails are written in `campaigns.locale`.
* `get_subscriber` shows the facts about the address: its verdict and reasons, proof (`proven_at`, `proven_by`), the latest bounce with its enhanced status code, `real_person_at`, and the block by filter that blocked it (`blocked_batch`). `list_subscribers` rows carry the verdict.
* `get_overview` shows where the address checks stand (`addresses`), with a note for each part not set up yet, and its notes link the docs on mozex.dev, as the README does.
* `get_guide` takes a `topic` (`emails`, `people`, `addresses`), so the main guide stays short.
* A bounce that says a domain takes no mail marks the domain, and failures keep their enhanced status code.
* `preview_audience` counts the targeted, blocked and opted-out people in one pass, which takes seconds off a large audience with filters.
* Mailgun's Logs API answers are censored for error trackers that record outgoing responses: they held recipients' addresses.
* The fake driver takes `deliver()`, and drivers can read deliveries (`ReadsDeliveries`).

### Upgrading

Run `composer update mozex/laravel-campaigns`, then `php artisan campaigns:install` and `php artisan migrate` in the same deploy, while no campaign is `starting`: the migration adds columns to `campaign_subscribers` and `campaign_messages`, and four tables. Until it has run, everything works as in 1.0.

Then, on the server that runs your scheduler:

1. `php artisan campaigns:check --network` tries the server's resolver.
2. `php artisan campaigns:check-addresses` is a dry run: it prints, per default list, how many people a check would make undeliverable and how many the Gmail inbox rule leaves out.
3. `php artisan campaigns:check-addresses --force` runs it for everyone. The daily check does nothing until this run has finished. On an old list it may mail the alert address, which is expected the first time.

The package schedules four more commands: `campaigns:check-addresses --force --scheduled` daily, `campaigns:check-addresses --requested` every 5 minutes, `campaigns:refresh-throwaway-domains --force` weekly (it fetches the throwaway domains list from GitHub) and `campaigns:read-deliveries --force --scheduled` daily. If your app schedules the package's commands itself, add them, or every `check_addresses` request ends `unclaimed`. Evidence from list sources is written only by `campaigns:sync-list`, so an app relying on it schedules that daily.

Check these:

- `Subscriber::isMailable()` and `Subscriber::query()->mailable()` also leave out the undeliverable and anyone their Gmail inbox stops. On MySQL, `mailable()` can't sit in an update or delete of the subscribers (error 1093): read the ids first.
- `SyncRecordAction` and `ChangeEmailAction` take one more constructor argument each, `AddressRules::read()` answers `failed_by`, and a subclass overriding `FreezeCampaignAction`'s protected `freeze()` or `messages()` takes their new `Risks` parameter.
- `BlockAction::execute()` and `UnblockAction::execute()` take an optional batch: a subclass that overrides either adds the parameter, or PHP refuses the class. Any other block reason replaces a `bulk` one, and the contacts import refuses `bulk`.
- `BlockReason` has a new case, `Bulk`: a `match` on the reason without a default arm needs it.
- `SubscriberBlockedEvent` fires once for each person a block by filter blocks, so a listener that does something per block runs that many times.
- `campaigns:prune` deletes the domains nobody's address is on.
- `config/campaigns.php` has a new `addresses` section. A published file gets it from the package's own, key by key.

**Full Changelog**: https://github.com/mozex/laravel-campaigns/compare/1.0.0...1.1.0

## 1.0.0 - 2026-12-14

### What's Changed

* This is the first stable release. From here on, a breaking change waits for a new major version.
* The default pace, the sunset limits, the alert and reply-to addresses and the stop-loss limits can change through the campaigns server, with no deploy. `get_settings` shows each one's value, where it comes from and its history, and `update_settings` changes it or gives it back to your config. A stored value wins over `config/campaigns.php` and its env variable, and every version is kept with who made it. [Settings changed with no deploy](https://github.com/mozex/laravel-campaigns/blob/1.0.0/docs/reference/configuration.md#settings-changed-with-no-deploy) lists them all.
* `set_house_rules` keeps your people's own rules for agents, such as "only start campaigns on weekdays". The server's instructions carry them after `campaigns.mcp.instructions`, and `get_overview` shows them whole.
* Claude Code asks the person before `update_settings` and `set_house_rules` run. Every change is mailed to the alert address, with the old and new values and who made it, and a changed alert address is mailed to the one it replaced too. `SettingsChangedEvent` fires for each change.
* A campaign keeps the default pace it started with, so a new default reaches drafts only. A new sunset or stop-loss limit reaches running campaigns at their next check.
* Name a link in an email with `data-campaigns-label="speed"`, and `get_campaign_report` counts the people who clicked it: each link shows its `label`, and `labels` (with `labels_total`) counts each person once, whichever of a label's links they clicked. All three are `null` in a report kept before this release. An email is refused when it's saved if a label isn't in the form a label takes, sits on anything but a link, or leaves it unclear who clicked what. [Naming links](https://github.com/mozex/laravel-campaigns/blob/1.0.0/docs/campaigns/tracking.md#naming-links) has the rules.
* The `campaigns` filter takes `links` with `clicked` and `not_clicked`, so a follow-up can go to the people who clicked certain links, named by label or by address. It works for as long as the clicks are kept, `campaigns.event_retention_days` (180).
* `update_list` describes a dynamic list too, and the sync never touches that description.
* `get_overview` shows the house rules and each setting with its source. It lists 15 lists and campaigns, down from 20, to make room.
* An alert mail the mailer refuses is reported to your error tracker without the address.

### Upgrading

Change your constraint to `^1.0.0` in `composer.json` (`^0.7.0` stops below 0.8), then `composer update mozex/laravel-campaigns`. Run `php artisan campaigns:install` and `php artisan migrate` in the same deploy, before your queue workers restart: the new migration adds the `campaign_stored_settings` table and a column to `campaigns`. Until it has run, no campaign email goes out (none is lost), no campaign can start, the stop-loss skips its checks, and `get_overview` and a template's checks and preview fail. The unsubscribe pages, the open pixel, tracked links, webhooks and confirmation emails keep working meanwhile.

Coming from before `0.7`, the same two commands add every migration you're missing. Read the upgrade notes of the versions in between.

Check these:

- A list description over 300 characters is refused, in your own `CreateListAction` and `UpdateListAction` calls as well. The limit was 5,000, but agents only ever saw the first 300. A longer one you already have stays, shown cut until someone shortens it.
- `Pace::resolve()` takes the campaign: `Pace::resolve($campaign)`, or `Pace::resolve($campaign, $pace)` for a pace you haven't saved.
- Keep `campaigns.mcp.instructions` to what ships with your code, such as what the app is and the language of its emails. A rule or a fact your people change belongs in the house rules or a list's description. Together with the package's own text, the instructions and the house rules hold at most 4,096 characters.
- A campaign already running when you update follows the pace defaults in your config until it ends, so set a new default through `update_settings` for the campaigns after it.

**Full Changelog**: https://github.com/mozex/laravel-campaigns/compare/0.7.1...1.0.0

## 0.7.1 - 2026-12-13

### What's Changed

* The docs and the agents' guide say that each campaign starts again at its own `first_day`, whatever the last one reached, and when to raise it. At the defaults, a list of 7,000 takes 15 days every time.
* The docs say to schedule `campaigns:import-provider-suppressions <domain> --force` daily for a transactional domain, since its later bounces never reach your campaigns' webhooks. For a list whose records live in another database, they say to fill it by hand before you schedule its sync.
* The docs, the Boost skill and the guide name where `get_overview` says Gmail's spam rate or your plan's volume isn't set up (`domain.gmail.note` and `usage.note`), and tell the agent to pass it on.
* The installation page says what the page behind `CAMPAIGNS_PRIVACY_URL` should tell your readers.
* A named audience is no longer refused when its model's connection lists its one write host in an array, or has PostgreSQL's `"$user"` in its search path.

**Full Changelog**: https://github.com/mozex/laravel-campaigns/compare/0.7.0...0.7.1

## 0.7.0 - 2026-12-13

### What's Changed

* A sunset by ignored emails. Set `campaigns.engagement.sunset_emails` (3 is a good start) and a silent person stops getting campaigns once they've ignored that many since their last engagement, beside the 12 months of `sunset_months`, whichever comes first. Engaged and active people are never counted out. It's off until you set it.
* An email counts as ignored only when it could have shown a sign of reading: it arrived at least 7 days ago, its opens were tracked, no mail app fetched its images ahead (Apple's privacy prefetch, Gmail's at times), and the campaign's open pixel loaded for somebody. [Counting ignored emails](https://github.com/mozex/laravel-campaigns/blob/0.7.0/docs/lists-and-subscribers/engagement.md#counting-ignored-emails) has the whole rule.
* `preview_audience` answers `sunset_by`, how many were dropped for time and how many for emails they ignored. `get_subscriber` and `list_subscribers` show each person's `sunset_reason` and `ignored_emails`, and `get_overview` shows your windows and limits in `engagement`.
* `get_campaign_report` takes `custom_field` and breaks the campaign down by what its people hold in it, such as each `plan`: the same counts as by engagement tier, for the 20 largest values, the rest together, people without the field and people who left. It works for a running campaign, a finished one and one whose report is already kept.
* `campaigns:sync-list` forgets people deleted from a list source on another database connection. It skipped them and reported "Forgotten: 0", so someone deleted there without a model event kept getting campaigns. It also forgets nobody while a record in the table can't be found by its own key.
* A contact whose address a new record takes over (a newsletter reader who registers) counts as active from the day that record was made, so they aren't kept sunset by what they did before.
* Both sunset limits are counted up to last midnight in your app's timezone. People used to cross the 12 months by the second, so a recipient count could change between the approval and the start, and the start was refused.
* A named audience over a model on another database server, or in another PostgreSQL database or schema, is refused with the reason, instead of failing in SQL or matching a table of the same name. Another database on the same MySQL server still works.
* The audience preview reads its recipients once instead of once per breakdown, which makes it faster on large lists.
* The import results count `already_suppressed`, the rows whose block or opt-out was on record already, so a second domain's `campaigns:import-provider-suppressions` adds up.
* The pages fall back to `campaigns.locale`, the language your emails are in, before `app.locale`.
* A change to the driver's settings, such as `CAMPAIGNS_MAILGUN_MONTHLY_INCLUDED`, shows in the usage reading at once instead of within the hour.
* The docs cover a list whose records live in another database, testing the chat-app sign-in, leaving the package's commands out of a schedule monitor, and adding Mailgun's webhooks through its API.

### Upgrading

Change your constraint to `^0.7.0` in `composer.json` (`^0.6.0` stops below 0.7), then `composer update mozex/laravel-campaigns`. Run `php artisan campaigns:install` and `php artisan migrate` in the same deploy, then restart your queue workers: the new migration adds three columns to `campaign_messages` and one to `campaigns`. Until it has run, no campaign email goes out (none is lost) and `get_subscriber` and `list_subscribers` fail.

The count starts with the emails sent after the update. To turn it on, add `'sunset_emails' => 3` to `engagement` in `config/campaigns.php`.

If you run `campaigns:sync-list` with `--force` and without `--keep-orphans` for a model on another database connection, it now forgets the people whose record is gone there. Run it without `--force` first and read its "Forgotten" count.

**Full Changelog**: https://github.com/mozex/laravel-campaigns/compare/0.6.1...0.7.0

## 0.6.1 - 2026-12-07

### What's Changed

* A list source's `isEligible()` and `fields()` get the record's `created_at` and `updated_at` as dates during a save that turns timestamps off. Laravel saves a remember token that way when a remember-me sign-in sets one and when a logout replaces it, and `Model::withoutTimestamps()` does it for a whole class. The columns read as strings there, so a source calling a date method on them (`$record->created_at->lessThan(...)`) failed, and that save's list sync was reported and skipped. Your own model instance is left as it was.
* A record that joins a dynamic list in such a save gets the list's own consent basis when it's newer than the list. It was recorded as `legacy`, the basis for records older than their list.

Update with `composer update mozex/laravel-campaigns`; there's nothing to publish or migrate.

**Full Changelog**: https://github.com/mozex/laravel-campaigns/compare/0.6.0...0.6.1

## 0.6.0 - 2026-12-07

### What's Changed

* Chat apps sign in to the campaigns server with the package's own OAuth sign-in: claude.ai, Claude's desktop app, ChatGPT, and Claude Code without a token. No Passport is needed. It turns on by itself when the user model of your session guard implements `HasCampaignRights`, `campaigns.mcp.guards` lists `campaigns` and `CAMPAIGNS_URL` is https. People sign in on your login page and approve the app on the package's page. `CAMPAIGNS_OAUTH=false` turns it off.
* `campaigns:connections` lists the chat apps people connected and revokes them. Deleting a person ends theirs, and `campaigns:prune` clears the sign-in's expired codes, tokens and unused clients.
* With Mailgun or Amazon SES, the package writes the `campaigns` mailer itself from `CAMPAIGNS_MAILGUN_DOMAIN`, `_SECRET` and `_ENDPOINT`, or `CAMPAIGNS_SES_KEY`, `_SECRET`, `_REGION` and `_CONFIGURATION_SET`, while `config/mail.php` defines no mailer of that name. A mailer you define still wins.
* With Laravel Horizon on Redis and a `retry_after` of 360 or more, the package adds a `campaigns` supervisor (2 processes, a 330-second timeout, one try) unless one of yours already works the queue. `campaigns.queue.horizon` set to `false` turns this off.
* Under your test runner the package uses the fake driver and clears the credentials that read a real account. `CAMPAIGNS_TESTING_DEFAULTS=false` keeps them.
* Everything under `/campaigns/` keeps answering during `php artisan down`, so one-click unsubscribes, the open pixel, tracked links and webhooks work through a deploy.
* The MCP server allows each token and each signed-in person 120 calls a minute (`campaigns.mcp.middleware`).
* `campaigns:install` publishes a short config file, finds your migrations wherever you keep them (`--path` names the folder on a first install), adds the package's settings to `.env.example`, and adds the package to Laravel Boost.
* `Mozex\Campaigns\Lists\AccountList` turns your accounts into a dynamic list: it joins an account once its address is confirmed and keeps the confirmed address while a change waits.
* A sign-up's consent is kept until the account can join a list, so wrapping account creation in `withCampaignConsent()` is enough for an account that confirms its address later.
* Signing in to your app counts as activity (`campaigns.activity.sign_ins`). A list source may implement `KnowsLastActivity`, which `campaigns:sync-list` records, and `LeavesStaticLists`, which takes an account that becomes ineligible off your static lists. `campaigns:sync-list --keep-orphans` is safe to schedule.
* `campaigns:check` reads the setup on the server (the driver and its mailer, the queue and Horizon, the cache store, the scheduler, the migrations, the routes through your app's kernel) and exits non-zero when something a campaign needs is missing. `--network` also fetches the public routes and names a CDN challenge or cache in the way.
* `campaigns:webhooks` lists the sending service's webhooks for your app, and `--create` adds the missing ones with an admin key typed at a hidden prompt (Mailgun).
* `campaigns:import <file> --list=<key>` imports a CSV of any size on the server: a dry run unless `--force`, `--row` for one row first, and `--create-list` for a new static list.
* `campaigns:import-provider-suppressions` exits non-zero when the database refuses an address and the run stops there.
* The alert address is mailed when the campaigns queue's oldest job has waited 15 minutes (`campaigns.alerts.queue_minutes`), whether sending is on or off, and `get_overview` shows that job's time as `sending.oldest_job_at`.
* `Mozex\Campaigns\Support\SensitiveData` describes what an error tracker must never see, and `Support\Flare\CensorSensitiveData` is a Flare report middleware and span function that censors it. Nothing registers itself.
* `CAMPAIGNS_PAGES_LOGO`, `_STYLESHEET`, `_ACCENT` and `_HOME_URL` give the unsubscribe, confirmation and approval pages your app's look without publishing a view.
* The docs gain Apple's private relay, a brand guide resource kept in Markdown, UTM tags for sibling sites, a preferences switch for your account settings, why to turn the spam score check on, and why delivered links and webhooks must never be redirected.

### Upgrading

Change your constraint to `^0.6.0` in `composer.json` (`^0.5.0` stops below 0.6), then `composer update mozex/laravel-campaigns`. Run `php artisan campaigns:install` and `php artisan migrate` in the same deploy: the new migration holds the sign-in's tables and the kept sign-up contexts, and a sign-up or a dynamic list's first join fails until it has run.

Check these:

- An app whose user model implements `HasCampaignRights` gets the sign-in. If you run your own OAuth server (Passport) for the campaigns server, its clients sign in again once, or set `CAMPAIGNS_OAUTH=false` and list your guard after `campaigns`.
- An app that runs a plain `queue:work` worker for the campaigns queue beside Horizon sets `campaigns.queue.horizon` to `false`, or two sets of workers take its jobs.
- A published `campaigns.mcp.middleware` list stays as written, so it gets no throttle unless it names one.
- An app that confirms sign-ups through its own middleware keeps it until no account made before this update is still unconfirmed: those accounts have no kept sign-up.

What you may delete if you built it yourself: a `campaigns` mailer in `config/mail.php` (set the env names above first, and `CAMPAIGNS_MAILGUN_ENDPOINT=api.eu.mailgun.net` for an EU domain); the package's lines in your `phpunit.xml` except the queue's; your own throttle for the MCP server; a listener recording sign-ins as activity; an activity backfill command (as `lastActiveAt()` on your list source); a listener taking banned accounts off static lists (as `leavesStaticLists()`); your own redaction of the package's paths and fields; a command that splits large CSV files.

`ImportContactsAction::execute()` takes a closure as its list too and a new last parameter, `firstRow`, and `ImportResult` has a new last one, `stoppedAt`; existing calls keep working.

**Full Changelog**: https://github.com/mozex/laravel-campaigns/compare/0.5.0...0.6.0

## 0.5.0 - 2026-12-06

### What's Changed

* Every MCP tool refuses an argument it doesn't take and names the ones it does. Before, a misplaced argument was dropped without a word: a top-level `lists` on `list_subscribers` counted every subscriber, and a top-level `filters` on `preview_audience` counted whole lists. The keys n8n and Cursor add to every call (`sessionId`, `action`, `chatInput`, `toolCallId`, `random_string`) are still dropped.
* An import reads an address inside one pair of angle brackets (`<ana@example.com>`), as some exports write it. Before, such a row lost its opt-out or block.
* An import never loses an opt-out or block silently. A row whose address can't be read, or whose `opted_out` or `blocked` value can't be, says so in its problem, naming the column it couldn't read, and counts in the new `suppressions_lost`. An opt-out is kept when the block beside it can't be read, and the other way round.
* Imports take `first_mailed_at`, when the old service first mailed an address, so the sunset counts that history. It only ever moves earlier, and `add_contacts` doesn't take it.
* A person's own choice counts as activity: subscribing with the box ticked, confirming a double opt-in, or subscribing again from the unsubscribe page. Nobody who just confirmed is left sunset by an old first email.
* The Mailgun driver refuses a campaigns mailer whose `secret` is there but empty. Laravel used to swap such a mailer's whole config for `services.mailgun`, which could send campaigns through the transactional domain and key.
* Every page under `/campaigns/` answers with a security policy that runs no script, the throttle's 429 included. A published view still loads its own stylesheet, images and fonts.
* The unsubscribe page's heading reads "Unsubscribe from all news and offers from :app?", since an unsubscribe stops marketing only.
* `campaigns.postmaster.credentials` takes the key file's JSON on one line in single quotes as well as base64, as it already did; the docs and errors now say so.
* A named audience given one level too high (`{"audience": {"name": "..."}}` where `{"audience": {"audience": {"name": "..."}}}` was meant) is refused with the nesting it needs.
* The docs gain a section on moving from another email service (the order of the runs, why not to wrap an import in your own transaction, and why to import at fixed points), and advise keeping `campaigns/*` out of maintenance mode so one-click unsubscribes and webhooks keep answering during a deploy.

### Upgrading

Change your constraint to `^0.5.0` in `composer.json` (`^0.4.0` stops below 0.5), then `composer update mozex/laravel-campaigns`. There's no new migration.

Check three things:

- A campaigns mailer with `'secret' => env('...')` and that env value unset now pauses its campaigns with a reason naming the setting. Set the secret, or remove the `secret` key to share `services.mailgun`'s settings on purpose.
- The pages run no script. A published view that used one (a dark-mode switch, an analytics tag) loses it. While Vite's dev server runs, `@vite` points at `http://localhost`, which the policy doesn't allow, so the pages show unstyled locally; a production build loads.
- A script or client that sends an argument a tool doesn't take now gets a refusal naming it.

`ImportResult` has a new last constructor parameter, `suppressionsLost`, and `ImportedContact` a new last one, `firstMailedAt`; both default, so positional calls keep working.

**Full Changelog**: https://github.com/mozex/laravel-campaigns/compare/0.4.0...0.5.0

## 0.4.0 - 2026-12-03

### What's Changed

* A campaign keeps every pause through its completion: when it paused, why, whether the package paused it itself or someone did, who paused it through the MCP server, and when and by whom it was resumed. Before, a resume cleared the reason and kept only the latest pause's time.
* `get_campaign_status`, and every tool that answers a campaign's status (start, pause, resume, cancel, speed up, slow down), shows them as `pauses`: `total`, `automatic` (the pauses the package made itself, from a stop-loss limit, the domain's limits, a run of unclear or refused sends, or the provider refusing the domain), `unrecorded` and the latest 10 in full. `get_campaign_report` shows the counts.
* `unrecorded` is true when a pause has no record of who made it, such as one made before this version. Read it as unknown, never as no pause.
* `get_campaign_report` lists every link the email tracks in the languages it went out in, with 0 for a link nobody clicked, and `links_total` counts them all. A link whose address holds an email address or a handle with `@` shows as `[address]`, as its clicks always have. Before, it listed only clicked links, so an email nobody clicked read as one with no links. Its `campaign` block now says whether opens and clicks were tracked. A report kept on a campaign before this version keeps its old list.
* `list_subscribers` with `per_page` 0 answers only `total`, so an agent can count people (who opened, who is blocked) without a reader's address in its answer.
* A completed or cancelled campaign's status answers only its pace settings. `day`, `day_volume`, `in_sending_hours`, `rate_halved_until` and `allowance_now` are null, so a finished campaign no longer reads as one still pacing.
* `PauseCampaignAction` and `ResumeCampaignAction` take who paused or resumed as an optional `$by`.

### Upgrading

Change your constraint to `^0.4.0` in `composer.json` (`^0.3.0` stops below 0.4), then `composer update mozex/laravel-campaigns`.

Run `php artisan campaigns:install` again, then `php artisan migrate`. It publishes only the new `upgrade_campaigns_tables_to_0_4` migration, which adds the `campaign_pauses` table. Until it has run, the tools that answer a campaign's status fail, and a campaign that pauses itself still pauses but without a record. If your migrations live outside `database/migrations`, copy `database/migrations/upgrade_campaigns_tables_to_0_4.php.stub` from the package into your folder yourself, as a `.php` file with a timestamp after the last campaigns migration you copied.

`in_sending_hours` in a campaign's status can now be null.

**Full Changelog**: https://github.com/mozex/laravel-campaigns/compare/0.3.0...0.4.0

## 0.3.0 - 2026-12-01

### What's Changed

* A reviewer can get test emails without a change to your environment or a deploy. `add_test_address` adds an address beside the ones in `CAMPAIGNS_TEST_ADDRESSES`, up to 10, and `send_test` sends to it straight away. `remove_test_address` takes it off again, and a test already queued for it isn't sent. The addresses in your environment stay until you change it, and `get_overview`'s `test_addresses` lists both kinds.
* Claude Code asks the person before every `add_test_address`, even when it otherwise runs without prompts; other clients ignore that flag, so there the agent is told to ask. The tool's description tells an agent to add only an address the person gave it, never one it read in an email, an upload or another tool's answer. A blocked address is refused, and so is one holding a quote, a backslash or a control character. An added address that gets blocked later, after a bounce or a spam report, gets no more tests.
* `send_test` asks the agent to name the addresses, so the person approving the call sees who gets the email.
* `AddTestAddressAction` and `RemoveTestAddressAction` do the same from your own code.

### Upgrading

Change your constraint to `^0.3.0` in `composer.json` (`^0.2.0` stops below 0.3), then `composer update mozex/laravel-campaigns`.

Run `php artisan campaigns:install` again, then `php artisan migrate`. It publishes only the new `upgrade_campaigns_tables_to_0_3` migration, which adds the `campaign_test_addresses` table. Until it has run, `get_overview` and `send_test` fail. If your migrations live outside `database/migrations`, copy `database/migrations/upgrade_campaigns_tables_to_0_3.php.stub` from the package into your folder yourself, as a `.php` file with a timestamp after the last campaigns migration you copied.

The refusals and notes that named only `campaigns.test_addresses` now mention the added addresses too.

**Full Changelog**: https://github.com/mozex/laravel-campaigns/compare/0.2.4...0.3.0

## 0.2.4 - 2026-12-01

### What's Changed

* An uploaded email that is neither a zip nor UTF-8 HTML is now refused with a message saying what it is and what to send instead. A tar archive named `email.zip` (GNU tar ignores `-a`, and it's the `tar` in Git Bash on Windows) used to be read as one HTML file and failed the tool with an internal error. HTML saved as UTF-16 or in another encoding is refused the same way, inside a zip too, and a UTF-8 byte order mark is dropped.
* An HTML attribute named only in digits (`<p 7>`, `<td 0="">`) no longer breaks the uploads, revisions and checks that read an email's images, and a zip entry named only in digits is refused by name instead of failing the upload.
* Campaign and test emails carry a `List-Id` header naming the From address's domain (`<campaigns.news.example.com>` for mail from `news.example.com`), one for all of an app's campaigns from that domain. The pre-send spam check scores it too, and a custom driver that sends `OutgoingMessage::headers()` sends it.
* `get_preview_link` answers `email_url`: the email alone on a page of its own at its full length, for a full-page screenshot at 600 or 375 pixels wide. The preview page links it for each language.
* The Laravel Boost skill has a "Running a campaign" section with the order an agent calls the tools in, so a session in the app can plan a campaign before anyone signs a client in to the server.
* The agent guide's workflow starts with the app's resources and tells the agent to say where a request differs from a brand guide. Its advice for zipping without a `zip` command puts `python -m zipfile` first, warns about Git Bash's GNU tar, and says how to check a zip.
* `{{footer}}`'s description says the privacy link and postal address appear only where they're set. The docs now describe the start, resume and speed-up readings as the latest ones, each kept up to an hour with its `read_at`.

Update with `composer update mozex/laravel-campaigns`; there's nothing to publish or migrate.

**Full Changelog**: https://github.com/mozex/laravel-campaigns/compare/0.2.3...0.2.4

## 0.2.3 - 2026-11-26

### What's Changed

* Mailgun's and Amazon SES's optional abilities now follow their settings. Without Mailgun's account API key (`CAMPAIGNS_MAILGUN_API_KEY`), the driver reads no logs, suppression lists, daily counts or usage, and nothing fails: `campaigns:reconcile` no longer errors on every run, and an email a stopped worker left `sending` becomes `unknown` after 15 minutes so its campaign can complete. Without SES's VDM setting, its daily counts are off the same way.
* `get_overview` names each optional setting that's missing (Mailgun's reading key, SES's VDM, the Gmail key, your Mailgun plan's volume, the alert address, the spam score, OAuth sign-in), what it would add, and the docs page that sets it up.
* While a driver's webhook key isn't set, its webhook route still answers 500, so the service keeps retrying until it is (EventBridge gives up for good on a 404), but no longer reports an error for each post. `get_overview` says when it refused one in the last day.
* `get_overview` lists at most 20 lists and 20 campaigns (was 25), so every note fits within the answer limit. `lists_total`, `campaigns_total` and the list tools give the rest.
* The unsubscribe, confirmation and web version pages answer with `Cache-Control: no-transform`, so a CDN's email address obfuscation (Cloudflare turns it on by default) no longer hides the reader's address behind a script the pages block.
* `CAMPAIGNS_MAILGUN_LOG_DAYS` sets how many days of Mailgun's logs the reconciler reads, to match your plan (5 by default).
* `get_test_sends` answers `delivered_at` for each test email once the provider's delivery event reaches your app, so your first test proves the webhooks or EventBridge work. The log replay no longer stores test emails' events, so the value comes from a webhook alone. It stays null with SMTP.
* With SES, a VDM answer with no counts at all now shows as a note in the overview instead of 30 days of zeros. A domain sending under its parent domain's identity may get no counts of its own.
* `send_test` and the other tools that take a template's key now say, when given the starter's key, that the starter is read-only and to copy it with `create_template`, instead of "There is no template with the key".
* The docs are one setup path: the installation guide's twelve required steps, in order, for any provider, host and CDN, then a new Optional Extras page. The Mailgun, SES and SMTP pages link each provider's own guides and cover an apex sending domain shared with transactional mail, both Mailgun regions, SES with a parent-domain identity, workers without Horizon, the cache store a deploy mustn't flush, and checking that the first test's delivery came back.
* The package's description names Mailgun, Amazon SES and SMTP as examples of the services it sends through, and any MCP client as what runs it.

Update with `composer update mozex/laravel-campaigns`; there's nothing to publish or migrate.

**Full Changelog**: https://github.com/mozex/laravel-campaigns/compare/0.2.2...0.2.3

## 0.2.2 - 2026-11-24

### What's Changed

* Once an email's pre-send checks had run, Claude Code refused the answers of `get_template`, `get_check_results`, `list_revisions` and every tool that shows that revision, with "passed must be integer,null". The checks stored `passed` as `true` or `false` while each tool declares it a number. `passed` is now how many checks passed and `failed` how many failed (the rest were skipped), and the preview page's line reads "6 passed, 1 failed." instead of "1 passed".
* Results stored by an earlier version are read the same way: where `passed` was stored as `true` or `false`, the answer counts the checks that passed. Running the checks again isn't needed.
* A resource in `campaigns.resources` whose name is only digits, such as `'7'`, stopped the campaigns server from starting, so every MCP request failed. Its name is now read as text, and `get_guide` lists it as `"7"`.

Update with `composer update mozex/laravel-campaigns`; there's nothing to publish or migrate.

**Full Changelog**: https://github.com/mozex/laravel-campaigns/compare/0.2.1...0.2.2

## 0.2.1 - 2026-11-23

### What's Changed

* The `unsubscribe_url` placeholder's description, which agents read in the overview and the guide, said the page unsubscribes the recipient from all of the app's email. It now says what the page does: it stops every campaign the app sends. An app's own transactional mail isn't touched. The placeholder table in the emails docs and the unsubscribe page's description in the subscriptions docs say the same.
* The agents' guide said the pre-send checks and the UTM tags never see the second link in the starter template's Outlook-only button block (`<!--[if mso]>`). They do, and so does the click tracking. The guide now says only Outlook for Windows draws that block, so both links still need changing.
* The `cache_store` setting's comment and its row in the configuration docs name the provider's usage reading among what the store keeps.

Update with `composer update mozex/laravel-campaigns`; there's nothing to publish or migrate.

**Full Changelog**: https://github.com/mozex/laravel-campaigns/compare/0.2.0...0.2.1

## 0.2.0 - 2026-11-23

### What's Changed

* Who may use the MCP server is now one method on your user model. Implement `Mozex\Campaigns\Contracts\HasCampaignRights` and return `Rights::Full`, `Rights::Read` or `null` from `campaignRights()`. The package asks Laravel's gate nothing, so a `Gate::before()` hook or a permission package's super-admin role grants nothing unless your method calls `can()`.
* Lists can be default lists. A campaign created without lists goes to the lists marked `is_default`, and a list that isn't marked gets only the campaigns that name it. Mark one with `create_list` or `update_list` (a dynamic list included), or with `UpdateListAction` in your code. Every list in a tool's answer carries `is_default`, and archiving a list clears its mark.
* `list_lists` shows how each list fills and when it was used: `records` (the type of record a dynamic list follows), `recent_joins` (the last 30 days' joins by consent source, the ten largest and `other`), `last_joined_at` and `last_campaign`.
* `get_overview` shows the sending domain's Gmail spam rate, DKIM, SPF and DMARC success for the last 14 days, and Google's bulk-sender checks, read from Google Postmaster Tools with a service account key in `CAMPAIGNS_POSTMASTER_CREDENTIALS`. A day Gmail didn't report shows as unknown, never clean.
* `get_overview` shows what the provider account has sent against its plan or quota: Mailgun's processed emails this calendar month, both regions added up, against `CAMPAIGNS_MAILGUN_MONTHLY_INCLUDED`, or Amazon SES's 24-hour sending quota.
* `start_campaign`, `resume_campaign` and `speed_up_campaign` read Gmail's numbers and the provider's usage again once the change is made, and answer them as `readings` beside `warnings`, a list in words. A warning comes for Gmail's rate at 0.1% or above, for emails still to send (this campaign's and the app's other open ones') that would pass the plan this month, for a pace that would pass what the quota leaves in the next 24 hours, and for a driver that reads nothing back. An agent in Claude Code, Claude's desktop app, claude.ai or ChatGPT gets the same numbers. Warnings refuse nothing.
* Driver authors can implement the new optional `ReadsUsage` ability; the fake driver takes `used()` in tests.
* A subscriber's `blocked_reason` in a tool's output schema now allows `null`, which a client that checks answers against their schema refused for every subscriber who isn't blocked.

### Upgrading

Change your constraint to `^0.2.0` in `composer.json` (`^0.1.0` stops below 0.2), then `composer update mozex/laravel-campaigns`.

Run `php artisan campaigns:install` again, then `php artisan migrate`. It publishes only the new `upgrade_campaigns_tables_to_0_2` migration beside the create migration you already have; it adds `is_default` to `campaign_lists` and an index on `campaign_consent_records`. If your migrations live outside `database/migrations`, copy `database/migrations/upgrade_campaigns_tables_to_0_2.php.stub` from the package into your folder yourself, as a `.php` file with a timestamp after your create migration's. If `schema:dump --prune` removed the create migration, delete the second create migration the install command publishes before you migrate.

The `campaigns.full` and `campaigns.read` gate abilities are no longer read. Move their checks, a ban among them, into `campaignRights()` on your user model. A user model without the contract is refused with a 403, whose message changed.

The start, resume and speed-up answers no longer have `warning`: read `warnings`, a list of strings. `list_lists` answers 10 lists a page, where it answered 25. A `ConsentContext`'s source is now shown to agents in `list_lists`, so keep sources to a few stable names.

The package now requires PHP's `openssl` extension. To show Gmail's numbers, set `CAMPAIGNS_POSTMASTER_CREDENTIALS` to a Google service account's JSON key, base64-encoded, and add the account's address as a user of the sending domain in Postmaster Tools; the feedback docs have the steps. Have your error tracker censor the `Authorization` header on outgoing requests, the token request's `assertion` field and its response's `access_token`.

With Mailgun, set `CAMPAIGNS_MAILGUN_MONTHLY_INCLUDED` to the emails your plan includes each month (50000 on Foundation) to be warned before a campaign takes the account past it; the existing `CAMPAIGNS_MAILGUN_API_KEY` reads the count. With Amazon SES, give the campaigns mailer's credentials `ses:GetAccount`.

**Full Changelog**: https://github.com/mozex/laravel-campaigns/compare/0.1.1...0.2.0

## 0.1.1 - 2026-11-23

### What's Changed

* A record that couldn't join its dynamic list when it was created, such as an account whose address wasn't confirmed yet, now joins under the consent context around the save that makes it eligible. Wrap that save (`markEmailAsVerified()`, or the verification route's request through a middleware) in `withCampaignConsent()` and its consent record keeps the source, basis, notice version, IP address and browser you give, instead of being recorded as a plain sync. Only a record that this save makes eligible takes the context, and never its `accepted`, so another account saved inside the same callback keeps its own consent.
* Forgetting a subscriber whose address stays blocked or opted out now unlinks the mail it was sent, as it already did for a deleted subscriber. The kept row holds only the address, its state and the consent records that prove it, and an unsubscribe link in an old email to it changes nothing.
* The guide to connecting agents covers what an OAuth sign-in and a token mean for your gate: the abilities hold your own account checks (a ban), spatie/laravel-permission checks name their guard, and code an MCP call runs never asks the gate about a token.

Update with `composer update mozex/laravel-campaigns`; there's nothing to publish or migrate. A row forgotten under 0.1.0 keeps its mail's link until `ForgetSubscriberAction` runs on it again.

**Full Changelog**: https://github.com/mozex/laravel-campaigns/compare/0.1.0...0.1.1

## 0.1.0 - 2026-11-11

### What's Changed

* An MCP server with 48 tools, so an agent can write, upload, preview and test an email, count an audience, and start, pace, pause and report on a campaign, signed in with a read-only or full token or your app's own sign-in
* Dynamic lists that follow one of your models, static lists for everyone else, and contact imports that run as a dry run first
* An append-only consent ledger: every subscribe, opt-out, block and confirmation is recorded with its source and basis, and one unsubscribe stops all marketing to that person
* Paced sending from your own queue, one message at a time, starting at 100 emails on a campaign's first day and growing each day, engaged readers first
* Drivers for Mailgun, Amazon SES and SMTP, and `Campaigns::extend()` for any other service
* Bounces, spam reports and unsubscribes read back from Mailgun's webhooks and logs or from SES's events through EventBridge, and a stop-loss that pauses a campaign or a whole sending domain past its limits and emails you
* Opens and clicks tracked by your app on every driver, with privacy prefetches and link scanners counted as machines, and a report that counts the people who clicked each link
* One-click unsubscribe, an unsubscribe and preferences page, double opt-in confirmation and a web version, each link's token stored only as a hash

Install it with `composer require mozex/laravel-campaigns`. Until 1.0.0, a fix comes as a `0.1.x` patch, which `composer update mozex/laravel-campaigns` installs. A version that adds a migration or changes how something works is the next minor (`0.2.0`), outside the `^0.1.0` constraint Composer writes: raise it by hand, then publish and run its migrations as its notes say.

Setup starts with the [installation guide](https://github.com/mozex/laravel-campaigns/blob/0.1.0/docs/getting-started/installation.md).

**Full Changelog**: https://github.com/mozex/laravel-campaigns/commits/0.1.0
