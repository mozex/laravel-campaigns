---
title: Commands
weight: 2
---

Every command that changes data you'd have to repair by hand is a dry run unless you pass `--force`, and prints what it would do first.

| Command | What it does |
|---|---|
| `campaigns:install [--path=]` | publishes a short config file and the migrations your app hasn't run or doesn't hold, beside the first one wherever you keep it (`--path` names the folder, from the app's root, for a first install), adds the package's settings to `.env.example` when it names none, and adds the package to an existing `boost.json` and runs `boost:update`. Run it again after each update |
| `campaigns:check [--network]` | checks what a campaign needs on the server it runs on: the driver and its mailer, the queue's connection, `retry_after` and Horizon's supervisors, `CAMPAIGNS_CACHE_STORE`, that the pump ran in the last 5 minutes, the migrations, and that a one-click unsubscribe, the MCP server and the sign-in's documents get the package's own answers through your app's middleware. It prints one line per check (`ok`, `warn`, `fail` or `skip`) and exits 1 only when something a campaign needs fails. `--network` also fetches those routes through `CAMPAIGNS_URL` from outside, naming a CDN's challenge or cached answer, and lists the events your service doesn't post to the app's webhook address; those lines only warn |
| `campaigns:token create <name> [--read-only] [--variable=]` | makes a token for the MCP server and prints it once, with Claude Code's command adding the server to your own entry for the project; `--variable` prints that command reading the token from an environment variable of that name instead |
| `campaigns:token list` | the tokens, their rights and when each was last used |
| `campaigns:token revoke <name>` | deletes a token |
| `campaigns:connections [list]` | the chat apps people connected through the sign-in: the app, the person's id, when it connected and was last used |
| `campaigns:connections revoke <id>`, `revoke --user=<id>` | ends one connection, or every one of a person's; the chat app signs in again to come back |
| `campaigns:sync-list <list> [--id=] [--keep-orphans] [--force]` | brings a dynamic list in step with the records behind it, and records each record's last activity when the list source knows it; `--id` syncs one record. It forgets the people whose record is gone without a model event and drops their kept sign-ups, except with `--id` or `--keep-orphans`, which makes a forced run safe to schedule |
| `campaigns:import-provider-suppressions <domain> [--email=] [--force]` | turns the active driver's bounce and complaint lists (Mailgun's for the domain, or Amazon SES's one list for the account) into blocks, and its unsubscribe list into opt-outs for the sending domain; `--email` looks up one address, which an error tracker recording command lines keeps. It refuses a driver that reads no lists |
| `campaigns:import <file> [--list=] [--create-list=] [--source=] [--notice=] [--row=] [--force]` | imports a CSV of contacts of any size from the server onto the static list `--list` names, or without `--list` only their opt-outs, blocks and engagement. `--create-list=<name>` creates that list when no list has the key, `--source` (`import` by default) and `--notice` go into each consent record, and `--row` imports one row by its number in the file ([Imports](../lists-and-subscribers/imports.md#importing-a-csv-on-the-server)) |
| `campaigns:webhooks [--create]` | shows which of the events the active driver's service needs post to your app's webhook address (Mailgun's, read with its reading key); `--create` adds the address to those missing it, beside the addresses they already have, with a key it asks for at a hidden prompt and never stores (Mailgun's: an Admin or Developer API key). It refuses a run with no terminal, and a driver that can't list its webhooks |
| `campaigns:pump` | starts scheduled campaigns and hands each sending campaign's next emails to the queue, and, whether sending is on or off, alerts when the campaigns queue's oldest job has waited past `alerts.queue_minutes` |
| `campaigns:reconcile` | puts back emails whose job was lost, replays the logs of each driver that reads them (Mailgun's) for events a webhook missed, and settles sends that ended unclear |
| `campaigns:prune` | deletes provider events older than `campaigns.event_retention_days` once their campaign's report is kept, spent webhook tokens, expired uploads, and the sign-in's expired codes and tokens, connections ended or expired 30 days ago and chat apps registered but never connected within 30 days, and the sign-up consents kept for records that are gone |

The package schedules the last three itself: the pump every minute, the reconciler every 15 minutes and pruning daily, each with an overlap lock in `campaigns.cache_store`. Set `campaigns.schedule` to `false` to schedule them yourself.

The reconciler runs whether or not sending is switched on, since events keep coming after it's switched off. It exits non-zero when a step failed, such as a provider refusing the key that reads its logs. A driver whose logs its settings leave off (Mailgun without its reading key) is skipped without failing, and the command prints the setting that would turn them on.

Run a sync or an import the careful way: a dry run, then `--id`, `--row` or `--email` on one record, then the hardest case you have, then everything, reading the same numbers before and after. `--email` puts the address on the command line, where your shell's history and an error tracker that records commands (Flare does) keep it: redact it in the tracker ([Privacy and Security](./privacy-and-security.md#what-your-error-tracker-should-never-see)).
