---
title: Commands
weight: 2
---

Every command that changes data you'd have to repair by hand is a dry run unless you pass `--force`, and prints what it would do first.

| Command | What it does |
|---|---|
| `campaigns:install [--path=]` | publishes a short config file and the migrations your app hasn't run or doesn't hold, beside the first one wherever you keep it (`--path` names the folder, from the app's root, for a first install), adds the package's settings to `.env.example` when it names none, and adds the package to an existing `boost.json` and runs `boost:update`. Run it again after each update |
| `campaigns:token create <name> [--read-only] [--variable=]` | makes a token for the MCP server and prints it once, with Claude Code's command adding the server to your own entry for the project; `--variable` prints that command reading the token from an environment variable of that name instead |
| `campaigns:token list` | the tokens, their rights and when each was last used |
| `campaigns:token revoke <name>` | deletes a token |
| `campaigns:connections [list]` | the chat apps people connected through the sign-in: the app, the person's id, when it connected and was last used |
| `campaigns:connections revoke <id>`, `revoke --user=<id>` | ends one connection, or every one of a person's; the chat app signs in again to come back |
| `campaigns:sync-list <list> [--id=] [--keep-orphans] [--force]` | brings a dynamic list in step with the records behind it, and records each record's last activity when the list source knows it; `--id` syncs one record. It forgets the people whose record is gone without a model event and drops their kept sign-ups, except with `--id` or `--keep-orphans`, which makes a forced run safe to schedule |
| `campaigns:import-provider-suppressions <domain> [--email=] [--force]` | turns the active driver's bounce and complaint lists (Mailgun's for the domain, or Amazon SES's one list for the account) into blocks, and its unsubscribe list into opt-outs for the sending domain; `--email` looks up one address. It refuses a driver that reads no lists |
| `campaigns:pump` | starts scheduled campaigns and hands each sending campaign's next emails to the queue |
| `campaigns:reconcile` | puts back emails whose job was lost, replays the logs of each driver that reads them (Mailgun's) for events a webhook missed, and settles sends that ended unclear |
| `campaigns:prune` | deletes provider events older than `campaigns.event_retention_days` once their campaign's report is kept, spent webhook tokens, expired uploads, and the sign-in's expired codes and tokens, connections ended or expired 30 days ago and chat apps registered but never connected within 30 days, and the sign-up consents kept for records that are gone |

The package schedules the last three itself: the pump every minute, the reconciler every 15 minutes and pruning daily, each with an overlap lock in `campaigns.cache_store`. Set `campaigns.schedule` to `false` to schedule them yourself.

The reconciler runs whether or not sending is switched on, since events keep coming after it's switched off. It exits non-zero when a step failed, such as a provider refusing the key that reads its logs. A driver whose logs its settings leave off (Mailgun without its reading key) is skipped without failing, and the command prints the setting that would turn them on.

Run a sync or an import the careful way: a dry run, then `--id` or `--email` on one record, then the hardest case you have, then everything, reading the same numbers before and after.
