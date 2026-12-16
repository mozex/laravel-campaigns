---
title: Mailgun
weight: 2
---

The `mailgun` driver is the default (`CAMPAIGNS_DRIVER=mailgun`). It sends through the `campaigns` mailer on Mailgun's API and hears back through Mailgun's webhooks; both are required. With an account API key as well, it reads Mailgun's logs, suppression lists, daily counts and usage, an [optional extra](./optional-extras.md). Its settings live under `campaigns.drivers.mailgun`.

## The sending domain

Add your sending domain (`news.example.com`) in Mailgun and publish the records it lists (SPF, DKIM, MX and a tracking CNAME), as [Mailgun's guide to domains](https://documentation.mailgun.com/docs/mailgun/user-manual/domains/) describes. Pick the region with care: a domain stays in the US or EU region it was added to, and the mailer and the API host follow it. If the domain is already on your account and verified (the one your app sends from, say), there's nothing to add: leave its records as they are, a tracking CNAME your other mail uses included.

- **SPF and DKIM** sign and authorise the mail. Add a DMARC record of your own too ([Installation](./installation.md#choose-the-sending-domain)); Mailgun's list doesn't include one.
- **MX records** make Mailgun receive the mail sent to the domain. If another mail server already receives mail there, keep its records instead of Mailgun's. Replies go to `CAMPAIGNS_REPLY_TO`, wherever that is.
- **The tracking CNAME** isn't needed: the package tracks opens and clicks itself ([Opens and Clicks](../campaigns/tracking.md)) and turns Mailgun's tracking off on every message (`o:tracking-opens` and `o:tracking-clicks` set to `no`), whatever the domain's own tracking setting says.

Two things Mailgun's guide doesn't make plain:

- **Which domain signs**, for a sending domain that is a subdomain. When your root domain (`example.com`) is already on the same Mailgun account, Mailgun can set up a subdomain to sign with the root's DKIM key, and your newsletter's reputation then rides on your main domain's signature. Look at the DKIM record Mailgun gives you: its name should end in `._domainkey.` followed by your sending domain (`._domainkey.news.example.com`). If it ends in `._domainkey.example.com`, the subdomain isn't its own DKIM authority. Make it one: through a DKIM authority choice when you add the domain, if Mailgun's form offers one (through the API, `force_dkim_authority=true` with `dkim_key_size=2048` on `POST /v4/domains`), or afterwards through the API's [`dkim_authority`](https://documentation.mailgun.com/docs/mailgun/api-reference/send/mailgun/domain-keys/put-v3-domains--name--dkim-authority) setting (`self` set to true). Then publish the new record it gives.
- **When a key starts signing.** Mailgun checks a DKIM key's record in DNS before it signs with it, so a new or rotated key stays inactive until its record resolves. Publish the record first, then verify the domain or activate the key in Mailgun.

## The mailer

The driver sends through the `campaigns` mailer on Mailgun's API. While `config/mail.php` defines no mailer of that name, the package writes it from three settings:

```dotenv
CAMPAIGNS_MAILGUN_DOMAIN=news.example.com
CAMPAIGNS_MAILGUN_SECRET=your-sending-key
CAMPAIGNS_MAILGUN_ENDPOINT=api.mailgun.net
```

To write it yourself, add it to `config/mail.php`, which the package then leaves alone. It must use Mailgun's API (`'scheme' => 'api'`): the SMTP transport would put Mailgun's options into the email as headers.

```php
'mailers' => [
    // ...

    'campaigns' => [
        'transport' => 'mailgun',
        'scheme' => 'api',
        'domain' => env('CAMPAIGNS_MAILGUN_DOMAIN'),
        'secret' => env('CAMPAIGNS_MAILGUN_SECRET'),
        'endpoint' => env('CAMPAIGNS_MAILGUN_ENDPOINT', 'api.mailgun.net'),
    ],
],
```

`CAMPAIGNS_MAILGUN_DOMAIN` is the domain at Mailgun the mail goes through, and `CAMPAIGNS_DOMAIN` the one in the From address; the mailer the package writes takes `CAMPAIGNS_DOMAIN` when the first is unset. They're usually the same, but a From address on `example.com` can go through `mg.example.com`, and the driver then reads Mailgun's logs and suppressions for `mg.example.com`.

Set the secret. In a mailer you write, you may instead leave the `secret` key out altogether to share `services.mailgun`'s settings (below). A mailer whose `secret` is there but empty, such as an env value that isn't set, can't send: Laravel would swap its whole config for `services.mailgun`'s, usually your transactional domain and key, so the driver refuses it and every campaign on the domain pauses, naming the setting. The mailer the package writes always holds `secret`, empty while `CAMPAIGNS_MAILGUN_SECRET` is unset, so it's refused the same way.

Your app's own mailgun mailer can serve instead, named in `CAMPAIGNS_MAILER`, when it sends from the sending domain through Mailgun's API. Laravel uses Mailgun's HTTP transport unless a scheme says otherwise, and the driver refuses that: every campaign on the domain pauses, naming the setting, until it's changed. Put `'scheme' => 'api'` where the mailer's `secret` is: on the mailer when it has its own, otherwise in `services.mailgun`, which Laravel then reads whole. Your app's other mail on that mailer moves to the API too, and gets the package's timeouts when the mailer sets no `client` options.

`secret` is a sending key for that domain. The endpoint is `api.mailgun.net` for a domain in the US region and `api.eu.mailgun.net` for one in the EU ([Mailgun's regions](https://documentation.mailgun.com/docs/mailgun/api-reference/api-overview)). When the mailer leaves out `client` options, the driver gives it a 10-second idle timeout and 30 seconds in all, so a stuck request ends before the job sending it does.

## Webhooks

Webhooks are how bounces, spam reports and unsubscribes come back, so add them before your first campaign. Mailgun posts five events for the sending domain to your app:

```
https://your-app.example.com/campaigns/webhooks/mailgun
```

They're `delivered`, `permanent_fail`, `temporary_fail`, `complained` and `unsubscribed`. `accepted` may be added too; every other event of an email already proves Mailgun took it. Leave out `opened` and `clicked`: Mailgun tracks nothing the package sends, and the driver drops them.

The quicker way to add them is the command, run where `CAMPAIGNS_URL` (else `APP_URL`) is the address your app answers on:

```bash
php artisan campaigns:webhooks --create
```

It asks for an account API key with the Admin or Developer role at a hidden prompt, uses it for that run only and never stores it, and adds the address to each of the five events that lacks it, beside any address the event already posts to. Mailgun takes three addresses per event, so when an event missing yours already has three, the command changes nothing and names it. It refuses a run with no terminal to ask at: a key passed as an option or an env value would stay in your shell's history and in an error tracker that records command lines. Without `--create`, it shows which of the five post to your app, read with the [reading key](#the-reading-key).

With no Admin or Developer key at hand (the reading key's Support role can only read webhooks), add them in Mailgun's webhooks page for the sending domain, pointing the five events at the address above. If the domain already sends some of them to your app's own handler, add this URL beside it rather than replacing it. [Mailgun's webhook guide](https://documentation.mailgun.com/docs/mailgun/user-manual/webhooks/webhooks) has the steps. An agent with access to your Mailgun account, which has no terminal for the command's prompt, can add each with `POST /v3/domains/<domain>/webhooks` (`id` the event, `url` the address).

Either way, add them a few minutes before the email you first want them to report: Mailgun can take a moment to start calling a new webhook, and an event it never sent is lost unless the [reading key](#the-reading-key) replays it. Mailgun keeps posting to the address you give it, so if the app moves to another host, change each webhook's URL rather than rely on a redirect from the old one.

Then give the package the account's HTTP webhook signing key, from the API Security page of Mailgun's dashboard. It's neither the API key nor a sending key:

```dotenv
MAILGUN_WEBHOOK_SIGNING_KEY=your-webhook-signing-key
```

Every request is checked against that key, and the token Mailgun signs is recorded, so a replayed request is refused. The route runs outside your `web` middleware and has no throttle, since Mailgun retries for hours. While Mailgun is the active driver and the key isn't set, the route answers 500 so Mailgun retries once the key is there, reports nothing (anyone can post to it), and `get_overview` notes the missing key (as part of its "reads nothing back" warning when the reading key is missing too), adding that a post was refused in the last day when one was. After a switch to another driver, keep the key set for a few days: the route keeps taking Mailgun's late events about the mail it sent while the key is there. Once it's gone, the route answers 500 while the reading key is still set (Mailgun keeps retrying) and 404 once neither is.

One Mailgun account signs every domain's webhooks with the same key. If several of your apps share an account, a signed request leaked at one would verify at another; give each app a Mailgun subaccount to keep them apart.

## The reading key

An optional extra. The reconciler reads Mailgun's logs (events a webhook missed, sends that ended unclear), an unblock checks whether Mailgun still holds an address, the overview reads the domain's daily counts from the Metrics API, the suppressions import reads the bounce, complaint and unsubscribe lists, and [`campaigns:read-deliveries`](./optional-extras.md#proof-from-your-other-mail) reads the deliveries of your app's other mail. All of that needs an account API key, since a domain's sending key can only send:

```dotenv
CAMPAIGNS_MAILGUN_API_KEY=your-api-key
```

Where your plan offers [key roles](https://documentation.mailgun.com/docs/mailgun/user-manual/api-key-mgmt/rbac-mgmt), Support is the narrowest one that reads logs, metrics and suppressions (Analyst can't read suppressions); a plan without roles gives only full keys. The key reads through `CAMPAIGNS_MAILGUN_ENDPOINT`, else the campaigns mailer's `endpoint`, else Mailgun's US host. Set `CAMPAIGNS_MAILGUN_LOG_DAYS` to how many days your plan keeps logs: 5 by default, as Foundation keeps; Free and Basic keep 1 and Scale 30 ([Mailgun's plans](https://www.mailgun.com/pricing/)). Nothing older is looked for.

[Paid address validation](./optional-extras.md#paid-address-validation), which is off until you turn it on, uses this key too unless you give it one of its own.

Without the key, nothing fails: the driver reads no logs, suppression lists, counts or usage. Events a webhook missed aren't replayed, a send that ended unclear stays `unknown` (never sent again), an email a killed worker left `sending` becomes `unknown` after 15 minutes so its campaign can complete, `campaigns:import-provider-suppressions` and `unblock_contact`'s check say they need the key, and `get_overview` has one note naming it and what it would add. Set it later and the next `campaigns:reconcile` looks up the unclear sends its logs still reach.

## Your plan's monthly volume

An optional extra, read with the same key: how many emails the whole account has processed this month, the number Mailgun bills. That's every domain and app on the account, and the inbound mail your routes forward. Each Mailgun region reports only its own domains while one plan covers both, so the package reads `api.mailgun.net` and `api.eu.mailgun.net` and adds them up, whatever `CAMPAIGNS_MAILGUN_ENDPOINT` says. The month is the calendar month in UTC, which is when Mailgun's billing cycle starts again.

Tell the package how many emails your plan includes, and agents are warned when a campaign would take the account past it:

```dotenv
CAMPAIGNS_MAILGUN_MONTHLY_INCLUDED=50000
```

`get_overview` shows the count as `usage`, and `start_campaign`, `resume_campaign` and `speed_up_campaign` show it again in their answer. When this month's count plus the emails still to send, this campaign's and the app's other open campaigns', passes the plan, their `warnings` say by how many. Your other apps' campaigns on the same account aren't counted until they send. Mailgun bills those as overage rather than refusing them, so nothing is stopped. A region that can't be read leaves the other's count with a note saying so.

## Suppressions you already have

If the domain has sent before, Mailgun already holds addresses that bounced, complained or unsubscribed. With the reading key, bring them in as blocks and opt-outs before the first campaign:

```bash
php artisan campaigns:import-provider-suppressions news.example.com
php artisan campaigns:import-provider-suppressions news.example.com --force
```

The first run is a dry run that prints what would change. `--email=someone@example.com` looks up one address instead of reading the whole lists; an error tracker that records commands keeps that address with the command line, so redact it there ([Privacy and Security](../reference/privacy-and-security.md#what-your-error-tracker-should-never-see)). A bounce becomes a `hard_bounce` block, a spam report a `complaint` block with no opt-out (on purpose, as for an address the service held back while sending: the block already stops every campaign, and the list may come from another domain's mail), and the unsubscribe list an opt-out, read only for the sending domain itself. Addresses nobody has subscribed are kept with nothing but the address, so a later import can't mail them.

Run it for every domain on the account that has mailed the same people, your transactional domain included: a bounce there is a fact about the address, whichever domain found it. Their unsubscribe lists are left alone, since unsubscribing from receipts isn't unsubscribing from your newsletter. When your campaigns go out from that same domain, its unsubscribe list is the sending domain's and becomes opt-outs, so anyone who unsubscribed from any of its mail stays off your campaigns.

A run reads what Mailgun holds that day. Mail from your transactional domain goes on bouncing, and the webhooks on your sending domain never hear of it, so schedule the import for that domain to keep up:

```php
Schedule::command('campaigns:import-provider-suppressions', ['example.com', '--force'])->daily();
```

A run changes nothing for addresses that are blocked already. One you unblocked here is blocked again while Mailgun still lists it, so take it off Mailgun's list first.

Mailgun's lists also hold back the domain's later mail to those addresses. Sharing a domain with transactional mail means a campaign's bounce or spam report stops that person's receipts too, until you remove them at Mailgun.

The package never removes an address from Mailgun's lists. When someone is unblocked, the answer says whether Mailgun still holds them; removing them there is a change you make at Mailgun.
