---
title: Commands
weight: 2
---

Every command that changes data you'd have to repair by hand is a dry run unless you pass `--force`, and prints what it would do first.

| Command | What it does |
|---|---|
| `campaigns:install [--path=]` | publishes a short config file and the migrations your app hasn't run or doesn't hold, beside the first one wherever you keep it (`--path` names the folder, from the app's root, for a first install), adds the package's settings to `.env.example` when it names none, and adds the package to an existing `boost.json` and runs `boost:update`. Run it again after each update |
| `campaigns:check [--network]` | checks what a campaign needs on the server it runs on: the driver and its mailer, the queue's connection, `retry_after` and Horizon's supervisors, `CAMPAIGNS_CACHE_STORE`, that the pump ran in the last 5 minutes, the migrations, and that a one-click unsubscribe, the MCP server and the sign-in's documents get the package's own answers through your app's middleware. It prints one line per check (`ok`, `warn`, `fail` or `skip`) and exits 1 only when something a campaign needs fails. `--network` also fetches those routes through `CAMPAIGNS_URL` from outside, naming a CDN's challenge or cached answer, lists the events your service doesn't post to the app's webhook address, and tries the resolver the address checks use on three names; those lines only warn |
| `campaigns:token create <name> [--read-only] [--variable=]` | makes a token for the MCP server and prints it once, with Claude Code's command adding the server to your own entry for the project; `--variable` prints that command reading the token from an environment variable of that name instead |
| `campaigns:token list` | the tokens, their rights and when each was last used |
| `campaigns:token revoke <name>` | deletes a token |
| `campaigns:connections [list]` | the chat apps people connected through the sign-in: the app, the person's id, when it connected and was last used |
| `campaigns:connections revoke <id>`, `revoke --user=<id>` | ends one connection, or every one of a person's; the chat app signs in again to come back |
| `campaigns:sync-list <list> [--id=] [--keep-orphans] [--force]` | brings a dynamic list in step with the records behind it, and records each record's last activity when the list source knows it; `--id` syncs one record. It forgets the people whose record is gone without a model event and drops their kept sign-ups, except with `--id` or `--keep-orphans`, which makes a forced run safe to schedule |
| `campaigns:import-provider-suppressions <domain> [--email=] [--force]` | turns the active driver's bounce and complaint lists (Mailgun's for the domain, or Amazon SES's one list for the account) into blocks, and its unsubscribe list into opt-outs for the sending domain; `--email` looks up one address, which an error tracker recording command lines keeps. Run for several domains, each counts the addresses an earlier one blocked as blocked already, which a dry run before that run couldn't. It refuses a driver that reads no lists |
| `campaigns:import <file> [--list=] [--create-list=] [--source=] [--notice=] [--row=] [--force]` | imports a CSV of contacts of any size from the server onto the static list `--list` names, or without `--list` only their opt-outs and blocks, and engagement and proof for subscribers that exist. `--create-list=<name>` creates that list when no list has the key, `--source` (`import` by default) and `--notice` go into each consent record, and `--row` imports one row by its number in the file ([Imports](../lists-and-subscribers/imports.md#importing-a-csv-on-the-server)) |
| `campaigns:check-addresses [--list=] [--id=] [--force]` | runs the [address checks](../lists-and-subscribers/address-checks.md): reads every subscriber's address and looks up whether its domain takes mail, for everyone, one list's subscribers or one person, and prints how many, never whom. Nobody is mailed or asked anything, and what it finds is written beside the address. Campaigns [leave out](../lists-and-subscribers/address-checks.md#who-campaigns-leave-out) the people it calls undeliverable. A domain counts as dead once two lookups at least 20 hours apart said so ([below](#checking-addresses)) |
| `campaigns:read-deliveries [domain] [--id=] [--force]` | proves subscribers' addresses by your app's other mail, read from the sending service's logs for each of `campaigns.addresses.evidence_domains`, or one of them; `--id` reads one subscriber and moves no bookmark ([below](#reading-your-apps-other-mail)) |
| `campaigns:check-addresses --requested` | reads the addresses no check has read yet, looking no domain up, once the check was run for everyone by hand, then runs the check an agent asked for through the MCP server, when one waits; it writes what it finds, with no `--force` |
| `campaigns:validate-addresses` | asks the [validation service](../lists-and-subscribers/address-checks.md#paid-validation) about the addresses a person approved, one at a time for up to 50 seconds, and prints how many. With nothing approved, or no service set, it does nothing |
| `campaigns:refresh-throwaway-domains [--force]` | fetches the current [list of domains](https://github.com/disposable-email-domains/disposable-email-domains) that hand out throwaway addresses into `campaigns.cache_store`. A list that names a big mailbox provider, or holds over 20% more or fewer domains than the one in use, is refused, and the one in use stays |
| `campaigns:webhooks [--create]` | shows which of the events the active driver's service needs post to your app's webhook address (Mailgun's, read with its reading key); `--create` adds the address to those missing it, beside the addresses they already have, with a key it asks for at a hidden prompt and never stores (Mailgun's: an Admin or Developer API key). It refuses a run with no terminal, and a driver that can't list its webhooks |
| `campaigns:pump` | starts scheduled campaigns and hands each sending campaign's next emails to the queue, and, whether sending is on or off, alerts when the campaigns queue's oldest job has waited past `alerts.queue_minutes` |
| `campaigns:reconcile` | puts back emails whose job was lost, replays the logs of each driver that reads them (Mailgun's) for events a webhook missed, and settles sends that ended unclear |
| `campaigns:prune` | deletes provider events older than `campaigns.event_retention_days` once their campaign's report is kept, spent webhook tokens, expired uploads, the sign-in's expired codes and tokens, connections ended or expired 30 days ago and chat apps registered but never connected within 30 days, the sign-up consents kept for records that are gone, the domains no subscriber's address is on any more, and an address check an agent asked for that no scheduler took in a day |

The package schedules some of these itself: the pump every minute, new addresses and a check an agent asked for every 5 minutes, the reconciler every 15 minutes, pruning, the address check and the deliveries read daily, the throwaway domains' list weekly, and with a validation service set, the paid validation every minute, each with an overlap lock in `campaigns.cache_store`. Set `campaigns.schedule` to `false` to [schedule them yourself](../getting-started/installation.md#run-the-scheduler).

The reconciler runs whether or not sending is switched on, since events keep coming after it's switched off. It exits non-zero when a step failed, such as a provider refusing the key that reads its logs. A driver whose logs its settings leave off (Mailgun without its reading key) is skipped without failing, and the command prints the setting that would turn them on.

## Checking addresses

The daily check does nothing until you've run it yourself for everyone, so you see its numbers before it keeps itself up:

```bash
php artisan campaigns:check --network          # can this server's resolver be trusted?
php artisan campaigns:check-addresses          # a dry run: looks everything up, writes nothing
php artisan campaigns:check-addresses --force  # the same, kept
```

Besides what it read and looked up, each run prints how many people each verdict holds before and after it, among those not opted out, blocked or sunset. A run for everyone does the same for each default list, with the people campaigns leave out because another address of their [Gmail inbox](../lists-and-subscribers/address-checks.md#one-gmail-inbox-one-email) opted out, was blocked or gets the email already, and the most people a second check could still make undeliverable: those on domains that have said once that they take no mail.

Run these on the server the scheduler runs on, since each server has its own resolver. The first run looks up every domain on your lists, one at a time with the server's own resolver: a list of 100,000 people may hold several thousand. It stops looking after `campaigns.addresses.minutes` (60) and says how many domains are left; run it again, or leave them to the daily run. A run you stop keeps what it wrote. One that makes more than 100 people undeliverable, and more than 1% of those you could mail, mails the alert address why; a dry run never does, nor one that was killed.

Before each batch of 200 domains it asks for the mail servers of `gmail.com` (`campaigns.addresses.canary`). When they don't come back, the resolver can't be trusted: no domain is judged, and the command exits 1.

An app that schedules the check itself passes `--scheduled` with `--force`, which keeps that rule about the first run, and runs `--requested` every few minutes, so a new address is read and a check an agent asked for starts soon. The daily run does both too.

## Reading your app's other mail

Your app's own mail (sign-in links, receipts, password resets) reaches far more people than campaigns do. With `campaigns.addresses.evidence_domains` naming the domains it goes out through, `campaigns:read-deliveries` reads that mail from the sending service's logs and proves every address it reached:

```bash
php artisan campaigns:read-deliveries            # a dry run: reads everything, writes nothing
php artisan campaigns:read-deliveries --force    # the same, kept
php artisan campaigns:read-deliveries mg.example.com --id=42 --force   # one domain, one subscriber
```

It needs a driver that reads its service's logs: Mailgun's, with its [reading key](../getting-started/mailgun.md#the-reading-key). A delivery moves the address's proof later, and a hard bounce records the address's latest bounce with its code. Soft bounces, the service's own suppressions and anything about the sender change nothing, the read never blocks an address (`campaigns:import-provider-suppressions` does that), and campaign and test emails sent through the same domain are left to the campaign's own events. A row kept only for an opt-out or block, a person who left, gets nothing.

The first run for a domain reaches as far back as the logs do (Mailgun keeps 5 days on most plans, `campaigns.drivers.mailgun.log_days`) and keeps a bookmark per driver and domain; the daily run reads each domain from its bookmark and leaves a domain nobody has read by hand alone. It prints, per domain, the period read, the deliveries and bounces, the addresses and the subscribers among them, and how many it proved for the first time. A run stops after 20 minutes and the next carries on. `--id` reads one subscriber's address over everything the logs keep and moves no bookmark.

## Trying a change on one record first

Run a sync, an import, an address check or a deliveries read the careful way: a dry run, then `--id`, `--row` or `--email` on one record, then the hardest case you have, then everything, reading the same numbers before and after. `--email` puts the address on the command line, where your shell's history and an error tracker that records commands (Flare does) keep it: redact it in the tracker ([Privacy and Security](./privacy-and-security.md#what-your-error-tracker-should-never-see)).
