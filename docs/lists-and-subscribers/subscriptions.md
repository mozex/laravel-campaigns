---
title: Subscriptions and Consent
weight: 2
---

## Subscribers, lists and the ledger

A subscriber is one email address, linked to one of your records when a dynamic list knows it. A subscription puts a subscriber on a list, as `subscribed`, `pending` (waiting for a double opt-in) or, on a dynamic list, `unsubscribed` while their record can't be on it.

Two facts sit on the subscriber, not on any list:

- **Opted out** (`opted_out_at`): the person asked for no marketing. One unsubscribe stops every campaign, whatever lists they're on, and every other spelling of [their Gmail inbox](./address-checks.md#one-gmail-inbox-one-email); their subscriptions stay, for targeting and history.
- **Blocked** (`blocked_at`, with a reason: `hard_bounce`, `complaint`, `soft_bounces`, `manual`, `imported`, or `bulk` for a [block by filter](./address-checks.md#blocking-by-filter)): the address mustn't be mailed. A block is about the address, so it stays when the person moves to a new one. It stops the other spellings of a Gmail inbox too.

Every change is a row in the consent ledger (`ConsentRecord`): what changed, on which list, its source, its legal basis, the notice version the person saw, and, when the person acted themselves, their IP address and browser. Records are never edited and survive the subscriber being deleted, so you can answer a complaint about any email you ever sent.

## The actions

Change subscribers only through the actions in `Mozex\Campaigns\Actions`. Each one writes its ledger record, and each is a conditional update, so two requests racing never record one change twice.

| Action | Does |
|---|---|
| `SubscribeAction` | puts a subscriber on a list, `pending` on a double opt-in list; an existing subscription is left as it is |
| `DeclineAction` | records an unticked sign-up box: on the list, but opted out |
| `ConfirmSubscriptionAction` | confirms a pending double opt-in |
| `RemoveFromListAction` | takes someone off a static list |
| `OptOutAction`, `OptInAction` | opts the person out of everything, or back in, every address of their Gmail inbox with them |
| `BlockAction`, `UnblockAction` | blocks or unblocks the address; a block also takes a `BlockReason`: `execute($subscriber, BlockReason::Complaint, $context)` |
| `ChangeEmailAction` | moves the person to a new address |
| `SetCustomFieldsAction` | sets a subscriber's custom fields, `null` removing one (no ledger record: fields aren't consent) |
| `ForgetSubscriberAction` | forgets the person ([Privacy and Security](../reference/privacy-and-security.md#forgetting-someone)) |
| `SendConfirmationAction` | queues a pending double opt-in's confirmation email |

Each takes a `Mozex\Campaigns\Support\ConsentContext` saying who changed what and why:

```php
use Mozex\Campaigns\Enums\ConsentBasis;
use Mozex\Campaigns\Support\ConsentContext;

ConsentContext::fromRequest($request, 'newsletter-form', ConsentBasis::Consent, noticeVersion: '2026-01', accepted: true);
new ConsentContext('staff', meta: ['by' => $admin->name]);
```

The source is a short label of where the change came from, at most 125 characters. Agents see it: `list_lists` counts each list's joins of the last 30 days by source, so keep it to a few stable names (`registration`, `newsletter-form`, `checkout`) rather than one per page or per person.

`accepted` is what the person chose when they chose: `true` when they asked for email, `false` when they left the box unticked, `null` when the app or an agent acted for them. **Only `true` clears an opt-out**, or a confirmed double opt-in: a sync, an import or an agent never brings back someone who left.

The legal bases are `consent` (they asked), `soft_opt_in` (an existing customer, where the law allows marketing to them), `imported` (from another system) and `legacy` (on a list before consent was recorded).

Where the law has a soft opt-in (the UK's PECR, for one), it usually asks that you took the person's details during a sale or talks about one, that you email them about similar products, and that they could refuse when you took the details and can in every email. Other countries' laws differ or have no such rule, so check the one that applies to you.

## A newsletter form

A static list holds contacts that aren't records of yours. Agents create them with `create_list`, or your code can with `CreateListAction` (`key`, `name`, `description` of at most 300 characters, the whole of what agents are shown, `doubleOptIn`, `basis`, `isDefault`). Your form keeps the list filled, one sign-up at a time, so no agent has to add anyone. Make it a default list (`isDefault: true` here, or `UpdateListAction` with `['is_default' => true]` later) when every newsletter should reach it, since a campaign created without lists goes to the [default lists](../campaigns/audiences.md#default-lists). A sign-up form puts the visitor on the list:

```php
use Mozex\Campaigns\Actions\SendConfirmationAction;
use Mozex\Campaigns\Actions\SubscribeAction;
use Mozex\Campaigns\Enums\ConsentBasis;
use Mozex\Campaigns\Models\CampaignList;
use Mozex\Campaigns\Models\Subscriber;
use Mozex\Campaigns\Support\ConsentContext;

// filter_unicode checks the address the way the package does, so every
// address that passes can be mailed.
$request->validate(['email' => ['required', 'string', 'max:254', 'email:filter_unicode']]);

$subscription = app(SubscribeAction::class)->execute(
    Subscriber::forEmail($request->input('email')),
    CampaignList::forKey('newsletter'),
    ConsentContext::fromRequest($request, 'newsletter-form', ConsentBasis::Consent, noticeVersion: '2026-01', accepted: true),
);

app(SendConfirmationAction::class)->execute($subscription);
```

- Add `new Deliverable` to the rules to [refuse addresses no mail can reach](./address-checks.md#refusing-bad-addresses-at-sign-up) and offer the person the correction of a misspelled Gmail or Outlook domain.
- `Subscriber::forEmail()` cleans the address and returns its subscriber, making one if the address is new. Two sign-ups racing get the same row.
- Someone already on the list stays as they are. Because the person asked (`accepted: true`), an earlier opt-out is cleared; a block never is.
- On a list without double opt-in they're subscribed at once and `SendConfirmationAction` does nothing. On a double opt-in list it mails the confirmation link.

## A preferences switch

The package's own page lets anyone a campaign reached unsubscribe or come back. A marketing email switch on your account settings page is yours to build, over the same two actions:

```php
use Mozex\Campaigns\Actions\OptInAction;
use Mozex\Campaigns\Actions\OptOutAction;
use Mozex\Campaigns\Enums\ConsentBasis;
use Mozex\Campaigns\Support\ConsentContext;

$subscriber = $request->user()->campaignSubscriber;
$wanted = $request->boolean('marketing_email');

$context = ConsentContext::fromRequest($request, 'account-settings', ConsentBasis::Consent, noticeVersion: '2026-01', accepted: $wanted);

$wanted
    ? app(OptInAction::class)->execute($subscriber, $context)
    : app(OptOutAction::class)->execute($subscriber, $context);
```

- Show the switch on when `$subscriber->opted_out_at` is `null`.
- Show it only to an account with a subscriber, which a list source makes once the account can join (a confirmed address, for most apps). An unconfirmed account's address may not be its own, so it gets no switch.
- A blocked address (`blocked_at`) stays blocked whatever the switch says, so show it off and explain why rather than letting it flip.
- Turning it off stops every campaign, as an unsubscribe does. Turning it on clears that opt-out, since the person asked.
- Two accounts on one Gmail inbox (`jane.doe@gmail.com` and `janedoe+work@gmail.com`) share their fate: switching either off stops mail to both, and switching either on starts it again. `$subscriber->isMailable()` says whether anything goes out at all.

## Double opt-in

On a list made with `doubleOptIn: true`, a new subscriber waits as `pending` and gets nothing until they confirm. `SendConfirmationAction` queues the email with their confirmation link:

- an address gets at most one confirmation email a day, whichever list asks, and an address blocked under any spelling of its Gmail inbox none;
- an opted-out person still gets it, since confirming is their way back in;
- nothing goes out while sending is switched off, so call it again for sign-ups made then;
- each email carries a new link, and the earlier one stops working;
- when the person's address changes while they wait, the link already sent stops working, since it proved the old address, not the new one: send a new confirmation to the new address.

Opening the link shows a page with a button; only pressing it confirms, since link scanners open every link in an email. Contacts an agent adds to a double opt-in list wait as `pending`, and no tool sends them the email: an agent's list of addresses never mails people who didn't ask.

## The pages

Every email's links open pages the package serves, outside your `web` middleware:

| Page | Address |
|---|---|
| Unsubscribe and preferences | `/campaigns/u/{token}` |
| Double opt-in confirmation | `/campaigns/c/{token}` |
| Web version | `/campaigns/v/{token}` |

The unsubscribe page shows the person's state: subscribed people can unsubscribe from every campaign the app sends, opted-out people can subscribe again (from the address they still hold, never a blocked one), and a blocked or forgotten address has nothing to do. Someone who unsubscribed through another spelling of their Gmail address sees that here too, with the way back. Mail apps' one-click unsubscribe (the `List-Unsubscribe` header, RFC 8058) posts to the same address and gets a plain 200. Campaign and test emails also carry a `List-Id` (RFC 2919) of `campaigns.` and the From address's domain (`<campaigns.news.example.com>`), one for all of an app's campaigns from that domain, since an unsubscribe stops them all.

A link shows the address its email went to, never the person's current one, so whoever reads an old address can't learn the new one.

Four settings give the pages your app's look without publishing anything:

```dotenv
CAMPAIGNS_PAGES_LOGO=https://cdn.example.com/logo.png
CAMPAIGNS_PAGES_STYLESHEET=https://cdn.example.com/campaign-pages.css
CAMPAIGNS_PAGES_ACCENT="#4f46e5"
CAMPAIGNS_PAGES_HOME_URL=https://example.com
```

The logo takes the place of your app's name at the top, linked to the home page when one is set, and the accent colours the buttons, with dark or white text by how light it is. The stylesheet loads after the pages' own styles, so its rules win. The logo and stylesheet must be https addresses or paths on your app starting with `/`, the accent `#rgb` or `#rrggbb`, and the home link http or https; a value that isn't is left out, and `campaigns:check` names it. The same look reaches the sign-in's approval page.

The pages speak the subscriber's language when the package has strings for it, then `campaigns.locale`, the language every email is in, and otherwise your app's. Publish the views and strings to restyle them further and add languages; the strings cover the pages, the double opt-in confirmation email and the footer `{{footer}}` puts in an email:

```bash
php artisan vendor:publish --tag=campaigns-views
php artisan vendor:publish --tag=campaigns-translations
```

The views share one layout, the [sign-in's approval page](../getting-started/connecting-agents.md#signing-people-in-from-chat-apps) included. If you publish the layout and drop the package's styles from it, publish `authorize` too or style its buttons, which are plain otherwise.

`campaigns.name` (default `APP_NAME`) is what they call your app.

Every answer from the package's routes carries a security policy that blocks scripts. A published view can still load its own stylesheet, images and fonts from your app or any https address, but no script runs there, an analytics tag included, so the token in the page's address never reaches one. While Vite's dev server runs on plain http (its default, `http://localhost:5173`), the policy doesn't allow it, so the pages show unstyled locally. Served over https, as Herd or Valet do with a certificate, the stylesheet loads and only Vite's hot-reload script is blocked. A production build always loads.
