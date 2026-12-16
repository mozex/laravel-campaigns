---
title: Feedback and the Stop-Loss
weight: 4
---

What happens to an email after the sending service takes it comes back as events: by webhook within seconds, and, for a driver that reads its service's logs, through the reconciler for anything a webhook missed. Each event is stored once, by the service's event id and the driver, and applied once. Mailgun's events come both ways (its logs with the [reading key](../getting-started/mailgun.md#the-reading-key)). Amazon SES's come only by webhook, since SES keeps no logs the package can read ([Amazon SES](../getting-started/ses.md) lists what each one does), and the [SMTP driver](../getting-started/smtp.md) gets none.

## What each event does

| Event | Effect |
|---|---|
| delivered | the email is delivered; the address's soft bounce count goes back to 0 |
| hard bounce | the address is blocked (`hard_bounce`) |
| soft bounce | counted; three in a row block the address |
| sender blocked | the receiving server refused the sender, nothing against the address |
| suppressed by the service | the service held the address from before and sent nothing: a bounce or complaint blocks it, an unsubscribe opts the person out |
| spam report | the address is blocked (`complaint`) and the person opted out of everything |
| an unsubscribe at the service (Mailgun's) | the person is opted out of everything |
| opened, clicked | the email's first open or click, and the person's engagement; these come from the package's own pixel and links, never the service |

Events arrive late and out of order, so every change moves forward only: a delivery never undoes a bounce, and an email already failed stays failed.

Opens and clicks count only a person's. Gmail's and Yahoo's image proxies load images only when someone opens the email, so they count; Apple's privacy prefetch and link scanners open everything, so they don't. An open within 5 seconds of delivery (of sending, when no delivery was reported) is a machine's, and so is a click within 10 seconds, or within 3 seconds of a click on another link in the same email; anything before the delivery is too. Clicks on the package's own pages (the unsubscribe link) are never engagement. [Opens and Clicks](./tracking.md) has the whole set of rules.

## Refused while sending

Some services refuse an email as it's handed over, as an SMTP server does with a 5xx reply to the recipient or to the email (a refused sender pauses the domain's campaigns instead). The email fails and is never sent again. When the refusal names a mailbox that doesn't exist (the enhanced status codes 5.1.1, 5.1.2, 5.1.3 and 5.1.10 of RFC 3463), it fails as `hard_bounce`: it counts as sent and bounced, the address is blocked, and the stop-loss counts it like any bounce. Any other refusal fails as `rejected` and leaves the address alone. When a campaign's last 10 sends were all refused that way, however slow its pace, it pauses: the content or the sender is what's being refused, and every next email would fail the same way.

## Drivers that read nothing back

A driver with neither webhooks nor logs, such as the [SMTP driver](../getting-started/smtp.md), or one whose settings leave both off (Mailgun without its webhook signing key and its reading key, Amazon SES without its webhook secret), never learns what happens to an email after its service takes it. No delivery, bounce or spam report reaches the package, and neither does an unsubscribe made at the service; the package's own unsubscribe page and the one-click header still work. So its emails end at `sent`, the stop-loss sees only refusals while sending, and the report divides opens and clicks by sent emails. `get_overview` says this, and so do `start_campaign` and `resume_campaign` in their `warnings`.

## The stop-loss

The package pauses a campaign on its own when its numbers say something is wrong, measured per send (an email the service took), from the campaign's own messages:

| Key | Default | Pauses at |
|---|---|---|
| `early_until` | 200 | the sends that count as early on |
| `early_hard_bounces` | 10 | this many hard bounces, early on |
| `early_hard_bounce_rate`, `early_min_sends` | 5.0, 50 | this percent of hard bounces, early on, once this many have gone |
| `hard_bounce_rate`, `hard_bounce_window` | 2.0, 500 | more than this percent of hard bounces among the latest sends, after that |
| `complaints_until`, `complaints` | 2500, 2 | this many spam reports before this many sends |
| `complaint_rate` | 0.08 | more than this percent of spam reports after that |
| `unsubscribe_rate`, `unsubscribe_min_sends` | 1.4, 500 | more than this percent of unsubscribes, once this many have gone |

`campaigns.stop_loss` sets the defaults, an agent can change them with `update_settings` with no deploy (a stored limit wins over the config, and every change is mailed to the alert address), and a campaign can set its own `thresholds` before it starts, which win for it. A changed default reaches running campaigns at their next check. A limit of 0 means "the first one".

The sending domain is measured too: its last 24 hours across all its campaigns are held to the default bounce and spam report limits, whatever a campaign sets, and crossing them pauses every sending and scheduled campaign on the domain. Late bounces count, so a campaign that finished can still pause the others.

What paused a campaign counts again from that pause, so a campaign someone resumes after a look isn't paused again by the same numbers. The pause's reason names the numbers and the limit's key, and `CampaignPausedEvent` fires with `automatic` set. Each pause is kept through the campaign's completion, with its reason, whether the package made it and who resumed it, so `get_campaign_status` still shows why a campaign paused after it was resumed, and `pauses.automatic` in it and in the report counts the pauses the package made itself. A pause with no record (one made before the app ran `0.4`'s migration) reads as `pauses.unrecorded`: unknown, never as no pause. A campaign's first spam report, while it keeps sending, fires `CampaignFirstComplaintEvent`. The alert address hears about both.

### Held groups

One bad group of addresses shouldn't stop a campaign that is going well everywhere else. Each email belongs to the group its [bounce estimate](../lists-and-subscribers/address-checks.md#the-bounce-forecast) went by, such as `gmail:unknown` or `risky:gibberish`, and the campaign's start keeps each group's estimate and the top of its range. At every hard bounce, the bounced email's group is measured: once it has sent 50 emails and had 3 hard bounces, it is held when even the low end of its own bounce rate (99.9% sure) is above both the top of its estimate's range and half again the estimate. A group at 3% with its range up to 5% is held at 9 hard bounces in its first 60 emails, but not at 8.

Its emails still waiting become `held` (those already handed to the queue, about a minute's worth while the workers keep up, still go): the campaign keeps sending to everyone else, and the stop-loss above still pauses the whole campaign past its limits. `CampaignGroupHeldEvent` fires, the alert address is told, and `get_campaign_status` lists each held group with its numbers (`held_groups`). Only emails through a driver that reads bounces back count, so a campaign sent over [SMTP](../getting-started/smtp.md) never holds a group.

`release_held` puts a group's emails back after the person's approval, spread evenly through the emails the campaign still has to send. The group is then measured again from the release, so it is held again only for bounces after it. A campaign completes with its held emails unsent; a later campaign reaches those people with the `campaigns` filter's `not_received` outcome. `send_order.hold_groups` (on by default) turns it off for the campaigns created after the change, each of which keeps its copy in its `order_settings` (`update_campaign` changes a draft's); a campaign created before 1.2 follows the setting as it stands. A campaign started before 1.2 never holds a group, since its start kept no estimate.

## Gmail's spam rate

Gmail tells no sender who marked its mail as spam. It reports only a daily rate per domain, in [Google Postmaster Tools](https://postmaster.google.com), and Google asks bulk senders to keep it under 0.1% and never let it reach 0.3%. The package reads it for the sending domain, so an agent sees it in `get_overview`'s `domain.gmail` before it asks to start or speed up a campaign, and again in the `readings` that `start_campaign`, `resume_campaign` and `speed_up_campaign` answer, with the warning in their `warnings`.

To turn it on, an [optional extra](../getting-started/optional-extras.md):

1. [Register the sending domain](https://support.google.com/mail/answer/6227174) in Postmaster Tools and verify it with the DNS record Google gives you. Register the sending domain itself, such as `news.example.com`: the package asks Google about that exact domain.
2. In a Google Cloud project, turn on the Gmail Postmaster Tools API, create a service account with no roles, and download a JSON key for it.
3. In Postmaster Tools, add the service account's address (`...@<project>.iam.gserviceaccount.com`) as a user of the domain.
4. Put the key file in your env, base64-encoded (on macOS, `base64 -i service-account.json`):

```bash
base64 -w0 service-account.json
```

Or give its JSON on one line, in single quotes (`jq -c . service-account.json` prints it so). Double quotes would turn the key's `\n` into real line breaks, which JSON refuses.

```dotenv
CAMPAIGNS_POSTMASTER_CREDENTIALS=eyJ0eXBlIjoic2VydmljZV9hY2NvdW50Ii...
```

The package signs in with that key, asking only for the read-only `postmaster.traffic.readonly` scope, and reads two things: the last 14 days to yesterday (Gmail's numbers run about a day late) and Google's bulk-sender checks. `domain.gmail` shows:

| Field | What it holds |
|---|---|
| `spam_rate`, `spam_rate_date` | the latest day's known spam rate, in percent, and its date |
| `warning` | set when that rate is at or above 0.1%, and worded for Gmail's stop line at 0.3% or above |
| `days` | each of the 14 days with its spam rate and DKIM, SPF and DMARC success, in percent |
| `compliance` | Google's checks (SPF and DKIM, DMARC, encryption, one-click unsubscribe and the rest) for the registrable domain and the subdomain you send from |
| `read`, `note` | whether Google answered, and why not when it didn't |

Gmail reports a day only when the domain sent it enough mail. A day with no report, a day it fills with zeros (DKIM and SPF included) and a day without a spam rate show as `null`: unknown, never clean. A new or quiet domain often has no known day at all. The warning refuses nothing: whether to start, slow down or pause stays with the agent and the person it works for. The guide tells agents to pause a campaign as soon as they can when a start or a resume answers a rate at 0.3% or above (a start once it's sending or scheduled), and never to speed one up at 0.1% or above.

A reading is kept in `campaigns.cache_store` for an hour, so Google is asked at most once an hour; a failed one is tried again after 5 minutes. Each request gives up after 10 seconds. The key, the signed sign-in request and the access token never reach a log, an exception or an answer.

## The reconciler

Every 15 minutes, whether or not sending is switched on:

- emails whose job was lost go back to waiting;
- events stored but never applied are queued again;
- the logs of each driver that reads them (Mailgun's) are replayed per sending domain from half an hour behind (logs fill in out of order), storing every event no webhook brought except `accepted`, which the others prove;
- a send that ended unclear is looked up by its id. If the logs show it, it's marked sent; if they hold nothing an hour after it went, it fails as `not_accepted` and is never resent. Past what the logs reach, it stays `unknown`.

It reads the logs through the driver that sent each email, so a switch of drivers keeps settling the old one's. A driver without logs, or whose settings leave them off, is skipped without a problem reported: its unclear sends stay `unknown`, never resent, and an email its job left `sending` (a worker killed mid-send) becomes `unknown` after 15 minutes, so the campaign can complete. Mailgun's driver needs the [reading key](../getting-started/mailgun.md#the-reading-key).

## Reports

`get_campaign_report` works a campaign's report out when it's read: sends, deliveries, failures by kind, hard bounces, spam reports and unsubscribes (by how they came: a mail app's one-click, the page or the sending service), opens and clicks by people and by machines, the rates, the clicks on every link the email tracks in the languages it went out in, a link nobody clicked at 0 and the 20 the most people clicked shown (`links_total` counts them all), the same by list, language, engagement tier and mailbox provider, and a timeline by day. Rates of bounces, spam reports and unsubscribes are per send, as the stop-loss measures them; opens and clicks are per delivered email, or per sent email when the campaign went through a driver that reads nothing back (`rates.basis` says which).

`bounces_by_group` sets the hard bounces that came beside the ones [forecast](../lists-and-subscribers/address-checks.md#the-bounce-forecast) when the campaign started, for each group of addresses: unknown ones at Yahoo, say, or names that look typed at random. It counts only emails sent through a driver that reports bounces, and it's `null` for a campaign that started before version 1.1.

Each link has three counts. `people` is the number of emails with a person's click on it, and the links are ranked by it, so compare links by `people`. `human` and `machine` count every click, repeat clicks included. `human` also counts a mail app fetching a clicked link a second time: Gmail can do this from Google's network a couple of seconds after the click, with a browser's user agent, and then one Gmail reader's click shows as two `human` clicks and one person. The same goes for the campaign's `clicks`: its `people` are the emails clicked, its `human` and `machine` every click.

When the email [names its links](./tracking.md#naming-links), each link shows its `label`, and `labels` lists the 20 labels the most people clicked (`labels_total` counts them all), each with its `people`: the emails with a person's click on any link with that label, each counted once. To write to those people, [name the label in the next campaign's audience](./audiences.md#who-clicked-a-link). Someone your app has since deleted no longer counts for a link, since what they clicked goes with them. In a report kept before links had labels, `label` and `labels` are `null`.

### By custom field

Name one of your subscribers' custom fields in `custom_field`, and the report adds `by_custom_field`: a row with the same counts for each value people hold, such as each `plan`, so you can see which group opened and which complained.

- The 20 values the most emails went to are shown, each as it's stored (`true`, `"true"` and `1` are three values), with `values_total` for how many there are and `other_values` for the rest together.
- `without` counts the people who don't have the field, and `gone` the emails whose person has left since. With them, the rows add up to the campaign's messages.
- It's worked out each time it's read, from the values people hold now, for a campaign still sending, a finished one and one whose report is kept alike. A kept report's other numbers stopped moving, so a late open can show here and not there.
- A field with more than 10,000 values among the campaign's people (an order number, a date of birth) is refused.

Pruning deletes events older than `campaigns.event_retention_days` (180). A finished campaign's report is kept on the campaign first, so it survives its events, though its clickers can't be found by link any more; a campaign still sending or paused keeps its events until it's done.
