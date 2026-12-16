---
title: Optional Extras
weight: 6
---

Everything here is off until you set it up, and skipping any of it breaks nothing: no scheduled command, report or alert fails for want of it. While one is missing, `get_overview` usually says what it would add and where its page is, so an agent can tell you what you're going without: in `sending.notes`, or for a missing reading in its own note, `domain.gmail.note` for Gmail's spam rate and `usage.note` for your plan's volume.

| Extra | What it adds | Without it |
|---|---|---|
| [Mailgun's reading key](#mailguns-reading-key) | missed events replayed from Mailgun's logs, unclear sends looked up, the suppressions import, the domain's daily counts, the account's usage | events a webhook missed stay missed, an unclear send stays `unknown`, no counts or usage |
| [Your Mailgun plan's volume](#your-mailgun-plans-volume) | a warning when a campaign would take the account past its monthly emails | the usage shows, with no warning |
| [Amazon SES's daily counts](#amazon-sess-daily-counts) | SES's own sends, bounces and complaints by day in the overview | the overview shows the app's own numbers only |
| [Gmail's spam rate](#gmails-spam-rate) | the sending domain's Gmail spam rate and Google's sender checks, before and after every start | Gmail's spam reports stay unseen, since Gmail sends them to nobody |
| [The alert address](#the-alert-address) | an email when a campaign pauses itself, holds a group of addresses, gets its first spam report, or its queue stalls | nobody is told; agents still see each in the campaign's status |
| [A sunset by ignored emails](#a-sunset-by-ignored-emails) | people who never read stop getting campaigns after a few, instead of after a year | only the 12 months stop them |
| [Proof from your other mail](#proof-from-your-other-mail) | addresses your app's sign-in links and receipts reached count as proven | only campaign mail proves an address |
| [Faster domain lookups](#faster-domain-lookups) | the address checks' first run on a large list takes minutes instead of an hour | the server's own resolver answers one name at a time |
| [Paid address validation](#paid-address-validation) | a service such as Mailgun's says which of your doubtful addresses have a mailbox, for a price you approve each time | only DNS and your own mail tell good addresses from bad |
| [The spam score check](#the-spam-score-check) | a SpamAssassin score among the pre-send checks | the other checks still run |
| [Sign-in for chat apps](#sign-in-for-chat-apps) | claude.ai, ChatGPT, Claude's desktop app and Claude Code connect as a signed-in person | only clients that send a token's header connect |

## Mailgun's reading key

A domain's sending key can only send. An account API key lets the driver also read Mailgun's logs, suppression lists, daily counts and usage: `CAMPAIGNS_MAILGUN_API_KEY`. [Mailgun](./mailgun.md#the-reading-key) says which role to give it and what each read does.

## Your Mailgun plan's volume

With the reading key in place, `CAMPAIGNS_MAILGUN_MONTHLY_INCLUDED` tells the package how many emails your plan includes each month. Start, resume and speed-up answers then warn when a campaign would pass it ([Mailgun](./mailgun.md#your-plans-monthly-volume)). Mailgun bills what passes it rather than refusing it, so the warning stops nothing.

## Amazon SES's daily counts

SES gives daily counts per domain only through Virtual Deliverability Manager. Turn it on in SES and set `CAMPAIGNS_SES_VDM=true` ([Amazon SES](./ses.md#suppressions-and-daily-counts), which also says why the sending domain should be an identity of its own for them). SES's sending quota shows in the overview either way.

## Gmail's spam rate

Gmail tells no sender who marked its mail as spam, so no driver hears about those reports. It publishes only a daily rate per domain in Google Postmaster Tools, and asks bulk senders to keep it under 0.1% and never let it reach 0.3%. With a Google service account key in `CAMPAIGNS_POSTMASTER_CREDENTIALS`, the server reads that rate for the sending domain and shows it in `get_overview` and in every start, resume and speed-up answer, so an agent in any client sees it before it asks you to send more. When the sending domain also carries your other mail, the rate and Google's checks cover all of it. [Gmail's spam rate](../campaigns/feedback.md#gmails-spam-rate) has the four setup steps and what the reading shows.

## The alert address

```dotenv
CAMPAIGNS_ALERT_ADDRESS=ops@example.com
```

The package mails it when the stop-loss pauses a campaign or a whole sending domain, when a campaign [holds a group](../campaigns/feedback.md#held-groups) of addresses or gets its first spam report, and when a campaign's queue stalls or the campaigns queue's oldest job has waited more than 15 minutes (at most once every six hours), through your app's default mailer rather than the campaigns mailer, since the sending domain may be what just failed. It also gets every change an agent makes to the settings or the house rules, so a change nobody approved is seen. When your default mailer goes through the same domain or provider account, a failure there stops the alert too: listen to the events instead and send a message to a chat channel. [Events](../reference/events.md#the-alert-mail) has the details and the events behind it.

An agent can set or change it with `update_settings` instead of the env value, and a stored address wins ([Settings changed with no deploy](../reference/configuration.md#settings-changed-with-no-deploy)). It can't be cleared that way, which would silence the alerts.

## A sunset by ignored emails

```php
// config/campaigns.php
'engagement' => [
    'sunset_emails' => 3,
],
```

A silent person, someone with no open, click or activity in your app for a year, then stops getting campaigns once they've ignored three. It's off by default because turning it on takes people out of your next campaign: run `preview_audience` before and after to see how many. An agent can also set it with `update_settings`, with no deploy. [Engagement and the Sunset](../lists-and-subscribers/engagement.md#counting-ignored-emails) says what counts as ignored.

## Proof from your other mail

Your app's own mail reaches people campaigns haven't yet. Set `CAMPAIGNS_EVIDENCE_DOMAINS` to the domains it goes out through, as your sending service knows them (`mg.example.com`, comma-separated), then on the server run `php artisan campaigns:read-deliveries`, a dry run, and again with `--force` once its numbers look right. From then on it reads each domain daily and [proves the addresses](../lists-and-subscribers/address-checks.md#proof-that-mail-arrived) that mail reached. It needs a driver that reads its service's logs, Mailgun's with its [reading key](#mailguns-reading-key); Amazon SES and SMTP keep no logs it can read. If the app's other mail goes through another region or account than the campaigns, the campaigns' key can't read it.

## Faster domain lookups

```dotenv
CAMPAIGNS_ADDRESSES_RESOLVER=https
```

The [address checks](../lists-and-subscribers/address-checks.md) look up every domain on your lists through your server's own resolver, one at a time, so nobody else learns which domains those are. A failing domain can take seconds, and a list with thousands of them may need more than one run of `campaigns:check-addresses`. With `https`, the package asks Cloudflare's public resolver instead, 20 names at a time, and Google's where Cloudflare's couldn't tell. They see the domains, never an address. A family's or a one-person company's domain does name its person, so weigh that for your list. Name resolvers of your own in `campaigns.addresses.https_resolvers`. `get_overview` has no note about this one, since the checks work without it.

## Paid address validation

```dotenv
CAMPAIGNS_VALIDATION_DRIVER=mailgun
```

An agent can then ask Mailgun about the addresses the free checks couldn't settle, with `validate_addresses`, which shows you the number and the cost and waits for your yes every time ([Paid validation](../lists-and-subscribers/address-checks.md#paid-validation)). It's worth it for an old list you're about to mail for the first time. Once a campaign has gone out, its deliveries prove the addresses for free.

It goes by [Mailgun's reading key](#mailguns-reading-key), or a key of its own in `CAMPAIGNS_VALIDATION_KEY`: an account API key, since a domain's sending key can only send. Your Mailgun plan has to include validations or offer them as an add-on. Set `campaigns.addresses.validation.price_per_100` to what your plan charges, so the estimate is yours. Mailgun bills extra validations with the next month's invoice and has no switch to stop them ([its billing](https://help.mailgun.com/hc/en-us/articles/6749887012891-What-happens-if-I-perform-more-validations-than-my-monthly-plan-provides)), so the approval is your limit.

The addresses leave your server for another company, so check what your privacy policy says first. With `provider_lookup` set to `false`, Mailgun answers from its own data alone and asks no mailbox provider, and more addresses come back `unknown`.

Run `php artisan config:clear` (or deploy) after setting it: the schedule gains `campaigns:validate-addresses`, which does the asking.

## The spam score check

```php
// config/campaigns.php
'checks' => [
    'spam_score' => true,
],
```

The pre-send checks then send each rendered email to Postmark's free SpamAssassin checker and report its score ([Emails and Templates](../campaigns/emails.md#pre-send-checks)). It's off by default because the email leaves your server for a third party, sample details in place of a real person's.

Turn it on unless your emails must stay unseen until they're sent. Many mail servers run SpamAssassin, which calls an email spam at a score of 5 by default, and the report names each rule the email trips: little text around a large image, a subject in capitals, HTML a filter reads as broken. A preview shows none of that, and an agent can fix it before the first person gets the email.

## Sign-in for chat apps

A token suits a client that sends a fixed header, such as Claude Code, Cursor or Codex. Chat apps such as claude.ai and ChatGPT sign a person in with OAuth instead, and the package has its own sign-in for them. It turns on by itself once your user model implements `HasCampaignRights`, people sign in to your app through a session guard, and your app is on `https`; the person signs in on your login page (the `login` route, or `CAMPAIGNS_OAUTH_LOGIN`). `CAMPAIGNS_OAUTH=false` turns it off for an app that keeps its own OAuth server. [Connecting Agents](./connecting-agents.md#signing-people-in-from-chat-apps) walks through it.

## Your own data and rules

Beyond setup, the package takes what your app knows:

- [named audiences and resources](../agents/your-data.md), so agents can pick people by your own records and read your products or brand guide;
- [your own activity](../lists-and-subscribers/dynamic-lists.md#your-own-activity-as-engagement), such as purchases (sign-ins count on their own), so a reader who never opens email still counts as engaged;
- [your own instructions](./connecting-agents.md#your-own-instructions) for agents, the [house rules](../agents/mcp-server.md#house-rules) your people keep through the server, and a [throttle](./connecting-agents.md#throttling) of your own on the MCP server in place of the default 120 calls a minute;
- [listeners](../reference/events.md) on its events, to tell your CRM about an unsubscribe or your chat about a pause.
