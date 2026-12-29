---
title: Address Checks
weight: 5
---

Old lists and open sign-up forms collect addresses no email can reach: `jane@gmial.com`, a company that closed, a name Gmail would never give out. Every campaign that mails them collects the bounces, and the [stop-loss](../campaigns/feedback.md#the-stop-loss) pauses a campaign that collects too many. The address checks find these people before you send.

A check reads each address and looks up in DNS whether its domain takes mail. It sends nothing to anyone, and it asks no mail server whether a person exists: Yahoo's says yes to every address and bounces the email later, and a server that keeps asking ends up on blocklists. So a check can't tell you that a mailbox has been closed. An old Gmail address that nobody has mailed in years can pass every check and still bounce.

## The first run

Run it once yourself, on the server your scheduler runs on:

```bash
php artisan campaigns:check --network          # can this server's resolver be trusted?
php artisan campaigns:check-addresses          # a dry run: looks everything up, writes nothing
php artisan campaigns:check-addresses --force  # the same, kept
```

The dry run prints how many people each verdict would hold before and after, and for each default list how many it would call undeliverable and how many share a [Gmail inbox](#one-gmail-inbox-one-email). Those are the people your next campaign leaves out, so read the numbers before you run it with `--force`. From then on a new or changed address is read within 5 minutes, and the daily run looks up its domain along with the others due a look. [Commands](../reference/commands.md#checking-addresses) has the options and the time limits.

## Verdicts

Each address has a verdict, worked out from what the checks found whenever something asks for it:

| Verdict | What it means |
|---|---|
| `proven` | mail reached it lately: a delivery of a campaign or of your app's own mail, a person's open or click, a confirmed double opt-in, your app's own proof, or an imported delivery, open or click |
| `likely` | your app knows a real person is behind it, or a [paid validation](#paid-validation) found the mailbox |
| `unknown` | checked, with nothing for or against it |
| `risky` | something about the address or its domain often goes with bounces, though most such people are real |
| `undeliverable` | no mail can reach it: no mailbox can have the address, or its domain takes no mail |
| `unchecked` | no check has read it yet |

A wrong "undeliverable" would cost you a real reader, so only definite answers count. A lookup that times out never counts against a domain. A domain that says it takes no mail is `risky` at first, and its people become `undeliverable` only when a second lookup at least 20 hours later agrees. A domain that starts taking mail again is cleared at its next lookup.

## Proof that mail arrived

Every campaign email adds evidence. A delivery your sending service reports, an open or click by a person, and a confirmed double opt-in each prove the address on the subscriber's own row. Machines prove nothing: a scanner may be opening a returned copy of an email that bounced. The first check also reads the deliveries, opens and clicks already recorded for each address, so with a driver that reads deliveries back, a list that has been mailed starts out mostly proven. With one that reads nothing back (plain SMTP), only opens and clicks prove an address.

Your app adds evidence of its own in three ways:

- **Its other mail.** Sign-in links, receipts and password resets reach far more people than campaigns. Name the domains it goes out through in `CAMPAIGNS_EVIDENCE_DOMAINS` and `campaigns:read-deliveries` reads their deliveries from the sending service's logs every day, once you've run it yourself ([Commands](../reference/commands.md#reading-your-apps-other-mail)). It needs a driver that reads its logs: Mailgun's, with its reading key. Only a hard bounce counts against an address there, since a soft one may be the service refusing the sender.
- **Its records.** A list source that knows an address was confirmed, or that a real person is behind a record, says so ([What your app knows about an address](./dynamic-lists.md#what-your-app-knows-about-an-address)). The package's `AccountList` gives a confirmed account's confirmation date.
- **An import's** `last_delivered_at`, `last_opened_at` or `last_clicked_at`, when another service last delivered an email to the address or saw one opened or clicked ([Imports](./imports.md#when-the-old-service-last-reached-someone)). That service can't tell a scanner's open from a person's, so an imported open counts either way.

`get_subscriber`'s `proven_by` says which: `delivered`, `opened`, `clicked` or `confirmed` for campaign mail, and `app_mail`, `app_record`, `import` (a delivery) or `import_engaged` (an open or click) for the rest.

Proof lasts as long as the provider keeps a mailbox nobody signs in to: 24 months on Gmail, 12 elsewhere (`campaigns.addresses.proof_months`). It outweighs a spelling rule, so an old Gmail name shorter than today's minimum isn't undeliverable once mail reached it, but never a dead domain. A bounce or a full mailbox after the last proof makes the address `risky` until mail gets through again.

Mail also corrects the domains. A failure saying the recipient's domain takes no mail (no such domain, no mail server, Mailgun's "No MX") counts as the first of the two answers, never the second, so a lookup always confirms it. Mail that reaches a domain after it was found dead has it looked up again, and a domain where mail reached someone in the last 30 days stays `risky` rather than dead.

## Who campaigns leave out

Campaigns skip everyone `undeliverable`: mailing them could only bounce. No other verdict stops anyone, and before your first run nobody has one, so an app that only updated the package mails the same people as before. `preview_audience` counts them apart (`dropped.undeliverable`), and someone found undeliverable after a campaign started is skipped when their turn comes. When a domain takes mail again, its people are back in the next campaign after its next lookup.

To mail them anyway, set `addresses.leave_out_undeliverable` to `false` in your config, or have an agent do it with `update_settings`, with no deploy.

A run that makes more than 100 people undeliverable, and more than 1% of everyone you could mail, sends the alert address the count with the reasons. After the first run on an old list that's expected. From a daily run it may mean your server's resolver started answering wrongly, which `campaigns:check --network` shows.

### One Gmail inbox, one email

Gmail ignores the dots in a name and anything after a `+`, so `jane.doe@gmail.com` and `janedoe+shop@gmail.com` are one person with one inbox. Two rules follow, at gmail.com and googlemail.com only:

- A campaign that would reach several of those addresses mails one of them, the subscriber you've had the longest.
- An opt-out or a block on any of them stops them all. Mail to the other spelling would look to that person like an unsubscribe you ignored.

The person's own new consent lifts the opt-out from every address of the inbox, with a consent record on each: a ticked sign-up box, a confirmed double opt-in, or "Subscribe again" on an email's page. A sign-up whose address isn't confirmed yet lifts nothing until it is, since anyone can type another spelling of somebody's address. A block stays until you lift it. Someone another address opted out who then moves to an address outside that inbox stays opted out there.

`preview_audience` counts these people in `dropped.shared_inbox`, and `get_subscriber` says `inbox_stopped` for someone another address stops. There's no switch for either rule. Addresses you had before 1.1 join in once the first run has read them.

## Reasons

`get_list_health` counts people by what is against them, and `get_subscriber` lists one person's:

| Reason | Verdict | What was found |
|---|---|---|
| `malformed`, `ip_domain` | undeliverable | not an address mail can go to, or an IP address in place of a domain |
| `gmail_name` | undeliverable | a Gmail name Google gives nobody: it needs 6 to 30 letters and digits, dots not counted |
| `dead` | undeliverable | two lookups agreed that the domain takes no mail |
| `reserved` | undeliverable | a domain kept for tests and examples, such as `example.com` |
| `dead_once` | risky | a lookup or a bounce said the domain takes no mail, and a second lookup hasn't agreed yet |
| `a_only` | risky | the domain names no mail server, only an address mail may be tried at |
| `private_mx` | risky | its mail servers have private addresses only |
| `throwaway` | risky | it hands out disposable addresses, by the [list](https://github.com/disposable-email-domains/disposable-email-domains) the package keeps up to date or by the mail server it shares with domains on it |
| `parked` | risky | its mail goes to a service for domains that are for sale or unused |
| `typo` | with another | a domain in trouble one letter away from a big provider's, such as `gmal.com`, or from one of your own commonest domains that mail reached |
| `short_name` | risky | a Gmail name of exactly 6 characters |
| `provider_name` | risky | a name Yahoo's or AOL's sign-up form refuses today |
| `gibberish` | risky | a name that looks typed at random |
| `role`, `test_name` | risky | `info@`, `sales@` and the like, or `test@` |
| `failed` | risky | a bounce or a full mailbox since mail last reached it |
| `validation` | risky | a [paid validation](#paid-validation) said no mail reaches it, or that none should be sent |

A dead domain comes with why as well: `no_records` (no mail server and no address), `nxdomain` (no such domain), `null_mx` (it says itself that it takes no mail), `mx_nowhere` or `mx_loopback` (its mail servers lead nowhere).

`campaigns.addresses.checks` lists the rules for the address itself. Drop one, or add [a rule of your own](../reference/configuration.md#address-checks), such as your students' numbered addresses.

## The bounce forecast

A campaign can average few bounces and still pause on its third day, when its first few hundred emails go to the worst addresses on the list. So before a start, the package forecasts the whole campaign: `preview_audience` gives the short form and `forecast_campaign` all of it, for a draft or for lists and an audience you haven't saved yet.

Each recipient gets a chance of a hard bounce, from the provider their address names and its verdict, or from a reason that goes with more bounces, such as a name typed at random. The package puts the recipients in the order the campaign would mail them ([its send order](../campaigns/sending.md#the-send-order)), at its pace, and plays the sending up to a thousand times against the [stop-loss](../campaigns/feedback.md#the-stop-loss): the campaign's own limits, and its sending domain's over 24 hours. What comes back:

| Field | What it says |
|---|---|
| `expected_hard_bounces` | how many emails would bounce hard, with the range from `expected_low` to `expected_high` |
| `pause_chance` | how often, in percent, the bounces paused the campaign |
| `worst_window` | the stretch of emails with the most bounces expected against its limit, and the day the pace reaches it |
| `own_emails` | how many of your own campaign emails the rates rest on |
| `on_dead_domains` | recipients whose domain said once that it takes no mail, left out of the expected number because services disagree on whether that's a hard bounce |
| `waiting` | people the campaign's `hold_back` leaves for a later one; every other number is of the emails it sends |
| `fits_budget` | in the verified order, whether the worst stretch stays within the campaign's `risk_budget`; `null` in the engagement order |
| `warning` | what to tell the person deciding, from a 20% chance of a pause up, with the `hold_back` that would fit the budget when the verified order can't |

`forecast_campaign` adds the groups the bounces come from and, when the campaign may pause, the same forecast without the risky, the unchecked or another group, so you can see what leaving them out would buy.

The rates start as estimates, taken from campaigns to real lists (`campaigns.addresses.rates`):

| Mailbox provider | Not proven | Proven |
|---|---|---|
| Gmail | 2.8% | 0.1% |
| Yahoo and AOL | 11.7% | 0.1% |
| Outlook, Hotmail and iCloud | 8% | 0.1% |
| Everyone else, business domains included | 8% | 2% |

A `likely` address takes half the rate of one that isn't proven. That half sits between two results: people an app had already been emailing bounced far less often, and people no email had reached before bounced nearly as often as strangers. Proof is what lowers a forecast, so let the package know which mail already arrived, from your app or your old service ([Proof that mail arrived](#proof-that-mail-arrived)). Proof counts for less at a business domain, where a proven address is rated twenty times as high as one at Gmail. Five of the reasons have rates of their own: `gibberish` 42%, `a_only` 39%, `short_name` 11%, `role` 9% and `validation` 50%, the last a guess nobody has measured yet.

Each campaign you send replaces these estimates a little: once a day the package counts which emails were delivered and which bounced, by group, and lets those counts outweigh the estimate as they grow. A campaign's report then shows the hard bounces expected of each group beside the ones that came.

`pause_chance` is `null` when nobody can tell. That happens when only addresses no check has read would cause the pause, which is the whole list until your first run, and when your driver hears nothing back from its service. The forecast leaves out your other campaigns on the same domain, and it can't see a closed mailbox any better than a check can. It refuses nothing: `start_campaign` repeats the warning, and the decision stays with you.

## What agents see

`get_list_health` answers for a campaign, a list, an audience or everyone: the people by verdict and by reason, how many of them would bounce hard, the Gmail inboxes that several of your addresses reach, and the domains behind the trouble with what a misspelled one was probably meant to be. It names a domain only when at least 5 of those people are on it, since a family's domain names the family. The server's guide tells an agent to read it before proposing a first campaign to any list.

A suggestion stays a suggestion. Nothing in the package changes an address because it looks misspelled.

An agent can ask for a check with `check_addresses`, after you approve, for a list that just came in or for a campaign's audience. Your app's scheduler starts it within 5 minutes, and `get_list_health` shows in `last_request` when it ends. It never takes the place of your own first run: an agent's request looks nothing up before you approve, so only the command's dry run shows how many people sit on domains that take no mail.

## Refusing bad addresses at sign-up

A typo is easiest to fix while the person is still looking at the form. `Mozex\Campaigns\Rules\Deliverable` is a validation rule for the email field, beside Laravel's own:

```php
use Mozex\Campaigns\Rules\Deliverable;

$request->validate(['email' => ['required', 'string', 'max:254', 'email:filter_unicode', new Deliverable]]);
```

Turning a real person away costs you more than one bad address, so it refuses only what's reliable:

- an address no mailbox can have, by the same rules as the checks, your own included (`jo@gmail.com`: Gmail gives out no name that short), unless mail has reached it before;
- a domain kept for tests and examples;
- a throwaway domain on the package's list or in your `deny_domains`, unless your `allow_domains` has it;
- a domain that takes no mail and is one letter from a big provider's. The person reads "Did you mean jane@gmail.com?".

Warnings (`risky`) never refuse anyone. Whether a domain takes mail comes from what the last address check found. With [the HTTPS resolver](../getting-started/optional-extras.md#faster-domain-lookups), a misspelled domain no check has seen is looked up on the spot, within one second in all; with the server's own resolver, which has no time limit, it isn't looked up and the address passes. The address also passes when the lookup can't tell in time, or when anything breaks.

The messages are in the package's translations (`validation.php`, in English), which you can publish and translate. The rule can't tell whether a mailbox exists. Only an email can, so a [double opt-in](./subscriptions.md#double-opt-in) list is still the one real check.

## Paid validation

Some services know more about an address than DNS does, because they see its mail or ask its provider. Mailgun sells such a check at about $1.20 for 100 addresses ([its prices](https://www.mailgun.com/pricing/)). It's [off until you set it up](../getting-started/optional-extras.md#paid-address-validation), and it sends the addresses it asks about to that service.

An agent asks for it with `validate_addresses`, for a campaign, lists, an audience or everyone. The dry run says how many addresses it would ask about and what that costs; the run needs your approval and takes the count back, refused when it has changed. Only the `unknown` and the `risky` are asked about, and only where an answer could change the verdict. Someone whose domain is the problem, or who bounced since mail last reached them, isn't worth the money, and neither is someone [the free check](#the-first-run) hasn't read yet. No address is asked about twice: the answer stays with the subscriber until their address changes.

The schedule does the asking, one address at a time, every minute while a run is open, and it waits while a campaign is starting. People who opt out, are blocked or change their address meanwhile are passed over. What an answer does:

| Answer | The address becomes |
|---|---|
| `deliverable` | `likely`, whatever its spelling |
| `undeliverable`, `do_not_send` | `risky`, with the reason `validation` |
| `catch_all`, `unknown`, `no_answer` | nothing changes |

A paid answer never leaves anyone out of a campaign by itself: it's another company's word, and mail that arrives or bounces afterwards outweighs it. Expect `catch_all` or `unknown` for most Yahoo addresses, since Yahoo's servers take mail for every name.

When the service refuses your key or plan, or ten questions in a row bring no answer, the run stops, your error tracker hears of it and `get_overview` says why. Whoever it hadn't reached takes a new approval. `validate_addresses` with `cancel` and a run's id stops one by hand; what it already asked is paid for.

Your own code does the same through `ValidateAddressesAction` (`preview()`, `execute()`, `cancel()`), and another service joins as [a class of yours](../reference/configuration.md#a-validation-service-of-your-own).

## Blocking by filter

Campaigns skip the undeliverable by themselves. To stop other people too, say the risky addresses a wave of fake sign-ups left on one list, an agent filters by verdict and blocks them with `block_by_filter`, once you approve:

```json
{"lists": ["old-shop"], "audience": {"filters": {"verdicts": ["risky"]}}}
```

Its dry run, the default, counts the people it would block (those not blocked yet), with their verdicts and how many people outside it share a Gmail inbox with them: a block stops every address of the inbox. The run takes that count back and is refused when the number has changed, as a campaign's start is. It needs lists, a saved audience or filters, and it's refused when they name everyone not blocked yet.

The blocks are made on your campaigns queue, 500 people at a time, with the reason `bulk` and the batch's id. People already blocked keep their first reason, and nobody who subscribes after the approval is caught. A saved audience is copied when you approve, so editing it later changes nothing. Asking again for the same people before their batch ends (its job still waiting, or stopped) carries on with that batch rather than starting a second one: the dry run names it and counts what it has left, and people who joined since take a run of their own once it ends.

`undo_block_batch` lifts the batch: everyone it still blocks gets mail again, with their count of soft bounces as it was. Someone blocked since for another reason (a bounce, a complaint, a block by hand) stays blocked, even if the batch blocked them first, so an undo never sends mail to an address that failed. An undo started while the block still runs stops it, and sees every block it made. The batch id is in `block_by_filter`'s answer and in `get_subscriber`'s `blocked_batch`. Since `bulk` belongs to blocks made here, the contacts import refuses it as a reason.

Your own code does the same through `BlockByFilterAction` and `UndoBlockBatchAction`. Their consent records carry your context's `source` and who asked (its meta's `by`), not the rest of it, since the queued job carries no names.

## Seeing one person's facts

The facts sit on the subscriber (`address_state`, `address_reasons`, `domain`, `inbox`, and the evidence: `proven_at`, `proven_by`, `failed_at`, `failure_status`, `real_person_at`, and a paid validation's `validation`, `validation_reasons` and `validated_at`) and on `Mozex\Campaigns\Models\Domain`, one row per domain. They are about the address, so a new address starts without them. `get_subscriber` shows them to agents, with the address's own `bounce_chance`. `Mozex\Campaigns\Addresses\Verdicts` turns them into a verdict, for subscribers in hand or for a query:

```php
use Mozex\Campaigns\Addresses\Verdicts;
use Mozex\Campaigns\Enums\AddressVerdict;
use Mozex\Campaigns\Models\Subscriber;

Verdicts::of([$subscriber])[$subscriber->id]['verdict'];                       // AddressVerdict::Risky

Verdicts::where(Subscriber::query(), AddressVerdict::Undeliverable)->count();  // 41

Verdicts::whereAny(Subscriber::query(), [AddressVerdict::Risky, AddressVerdict::Unknown])->count();  // 1206
```
