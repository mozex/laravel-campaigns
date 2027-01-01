---
title: Sending and Pace
weight: 3
---

A campaign never goes out in one burst. A pump hands its emails to your queue a few at a time, at a pace that starts small and grows each day, so mailbox providers get to know your sending domain before the volume arrives.

## Starting

`start_campaign` takes the recipient count the person approved. It claims the draft and queues a job that freezes the campaign in one transaction: the email (with its UTM tags) and one message row per recipient, in send order. If the count it finds differs from the one approved (someone unsubscribed in between), it rolls back and returns the campaign to a draft with `start_error` saying why, so nothing goes out on a number nobody agreed to.

The freeze has 300 seconds. It writes roughly 3,000 recipients a second on MySQL and somewhat fewer on PostgreSQL, so an audience of about 700,000 or more may not fit: split it across campaigns by list or by a filter.

A campaign given a time (`at`, with its UTC offset, at most a year ahead) is frozen at once and waits as `scheduled`; the pump starts it when its time comes. A time up to 15 minutes in the past starts it now; one further back is refused, since a mistyped year would otherwise send at once.

People who unsubscribe, are blocked, reach the sunset or turn out to have an [undeliverable address](../lists-and-subscribers/address-checks.md#who-campaigns-leave-out) after the freeze are still skipped when their turn comes: every send checks the person again.

## The send order

Each campaign keeps the order it was created with, `send_order` in its settings. New campaigns take `send_order.default`, which is `verified`.

**Verified.** The people mail has reached lately go first (proven), then those your app knows a real person is behind (likely), each group engaged readers first. Everyone else, the addresses nobody has proved yet, is spread evenly through the campaign once its first day is done, so the first day warms the domain up on good mail and no stretch of emails bunches the riskiest addresses. Mailbox providers are spread in proportion to their numbers rather than in strict turns, so the small ones aren't used up early, and a business domain hosted by Google or Microsoft counts as that provider (its mail servers say so after an [address check](../lists-and-subscribers/address-checks.md)).

People added together don't go out together. Inside each group they're spread by when they were added, so if 200 contacts you imported last week turn out to be half dead, their bounces fall across the campaign instead of in its last few hundred emails.

The spread is by expected hard bounces: someone at 12% takes four times the room of someone at 3%. `risk_budget` (0.5) is the share of what pauses a stretch of emails those bounces may reach. The order never moves anyone for it; the [forecast](../lists-and-subscribers/address-checks.md#the-bounce-forecast) answers `fits_budget` and, when the campaign may pause, names a `hold_back` that would fit.

**Holding back.** `hold_back` is how many expected hard bounces of the people neither proven nor likely a campaign may carry. The freeze takes them lowest chance first up to that number, and the rest wait for a later campaign; nobody is told. The approved count is everyone before the cut, the campaign's `recipient_count` is the emails it sends, and `waiting_count` is the people it held back. It's off by default. Set before your first address check, it holds back nearly everyone, since nobody is proven yet.

**Held groups.** While a campaign sends, in either order, a group of addresses bouncing well above its estimate waits until someone releases it ([Held groups](./feedback.md#held-groups)). `hold_groups` in its `order_settings` turns that off for one campaign.

**Engagement.** The order every campaign had before 1.2: engaged, active, then silent, the mailbox providers taking turns by the address's own name within each. Inside a provider's turn people go in the order they were added, so a bad import still bounces in one stretch. A campaign made before 1.2 keeps it, and any campaign can choose it with `send_order: engagement`.

`get_campaign_status` says in one line which order a campaign uses and how many it held back.

## The pace

| Setting | Default | Meaning |
|---|---|---|
| `first_day` | 100 | emails on the first day |
| `daily_growth` | 20 | percent more each day than the day before |
| `daily_cap` | none | the most in a day, whatever the growth |
| `per_minute` | 10 | the most the pump hands to the queue in a minute |
| `sending_hours` | none | a daily window, such as `['09:00', '18:00']` |
| `timezone` | `UTC` | the window's timezone |

A campaign stores only what it was given; the rest follows the default pace: `campaigns.pace`, or the values an agent stored over it with `update_settings` ([Settings changed with no deploy](../reference/configuration.md#settings-changed-with-no-deploy)). A campaign keeps the defaults it started or was scheduled with, so a new default reaches drafts only and never speeds up or slows down a campaign already running; `speed_up_campaign` and `slow_down_campaign` change that one. Day n is the nth 24 hours from the campaign's start, or from a resume after a pause of more than a day.

The pace belongs to the campaign, so the next one starts at `first_day` again, however many emails a day the last one reached: at the defaults, a list of 7,000 takes 15 days every time. That suits a new sending domain. Once a few campaigns have gone out with few bounces and spam reports, give the next one a `first_day` near what the domain has been sending in a day, or raise the default `first_day` with `update_settings`.

Every minute, the pump works out what each sending campaign may hand out now, the least of:

- `per_minute` less what it handed out this calendar minute (halved for ten minutes after the service took nothing, such as a rate limit);
- the day's volume less what it sent that day;
- its sending domain's daily cap less the domain's last 24 hours, across every campaign on it and the double opt-in emails.

Outside its sending hours, it may hand out nothing. A domain's cap is its entry in `campaigns.domain_daily_caps`, else the smallest `daily_cap` among its sending campaigns, else none.

## While it runs

- **Pausing** stops handing out emails at once; queued ones wait. It works whatever else is going on, sending switched off included.
- **Resuming** carries on where it stopped. A campaign paused before its scheduled time waits for that time again.
- **Slowing down** takes any change that sends no faster. **Speeding up** takes any change. Both change only the values given.
- **Cancelling** stops a campaign for good. Its unsent emails stay as they were, so its numbers show how far it got.

Starting, resuming, speeding up and test emails are refused while sending is switched off; pausing, slowing down and cancelling never are, since stopping must never wait.

A campaign completes once nothing is left to send. Its sent emails can still change afterwards: late bounces, opens and the reconciler keep its report moving.

## The queue

Each email is one job on the `campaigns` queue. The job takes its email only if its claim is fresh (15 minutes) and the campaign is still sending, then checks the person again and sends. When the service's answer is unclear (a timeout after the request went out, a 504), the email is marked unknown and never sent again; when the driver reads its service's logs, the reconciler finds out from them whether it went. Each unclear send halves the campaign's rate for ten minutes, and ten within five minutes pause it, so a lost connection never spends the audience on emails that may not have gone.

If the campaign's queued emails wait more than five minutes, the queue has stalled (no worker is taking them): the campaign hands out nothing more until they go, `CampaignQueueStalledEvent` fires each minute, and the alert address hears about it.

If the service refuses the domain itself (a revoked key, a disabled domain, a refused sender), the email goes back to waiting and every campaign on the domain pauses until someone resumes it.

A service can also refuse one email for good as it's sent, as an SMTP server does with a 5xx reply. That email fails and is never sent again: as a hard bounce that blocks the address when the refusal names a mailbox that doesn't exist, else as `rejected`, and 10 `rejected` sends in a row pause the campaign ([Feedback](./feedback.md#refused-while-sending)).
