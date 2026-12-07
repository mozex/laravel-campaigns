---
title: Engagement and the Sunset
weight: 4
---

Every subscriber has an engagement tier, worked out from the latest of their last human open, last click and last activity in your app (`Campaigns::recordActivity()`):

| Tier | When | Default |
|---|---|---|
| engaged | within `engaged_days` | 90 days |
| active | within `active_days` | 365 days |
| silent | anything older, or never | |

Tiers order a campaign's sends (engaged people first), filter audiences, and break down the overview's counts and every report. They're worked out when read, never stored, so a new open moves someone at once.

## Activity in your app

A person signing in to your app counts as activity on its own, when their model feeds a dynamic list: the package listens for Laravel's `Login` event, which a session guard's `login()` fires (Fortify, Breeze, Jetstream, Filament and Socialite all sign people in through it, a remember-me cookie included). Token guards and `Auth::once()` fire none, and an impersonation package that calls `Auth::login()` counts as the person's own sign-in. Set `campaigns.activity.sign_ins` to `false` to record sign-ins yourself, or none.

Anything else (an order, a lesson finished) you record with `Campaigns::recordActivity($user)` ([Dynamic Lists](./dynamic-lists.md#your-own-activity-as-engagement)). Activity from before the package was installed comes in once through the list's sync: a list source that implements `Mozex\Campaigns\Contracts\Lists\KnowsLastActivity` gives each record's last activity, and `campaigns:sync-list` records it.

## The sunset

Mailing people who never read hurts a domain's reputation: mailbox providers watch how many recipients ignore it. An address stays mailable until it's been silent for `sunset_months` (12 by default) since the later of its last engagement and the first campaign email it got: your app's, or another service's when an import said when that was. After that, campaigns skip it.

- Any engagement ends a sunset at once, `recordActivity()` included. So does the person's own choice: subscribing with the box ticked, confirming a double opt-in, or subscribing again from the unsubscribe page counts as activity.
- An address with no first email on record is never sunset, however old its imported engagement dates. That's an address your app hasn't mailed yet, unless an import said when another service first mailed it.
- `'sunset_months' => null` turns the sunset off.

A sunset person stays on their lists; `preview_audience` counts them among those dropped, and a filter can find them.

## Imported engagement

An import can carry `last_opened_at`, `last_clicked_at` and `last_active_at` from another system, so moving from another email service doesn't make every reader look silent. Imported dates only ever move a person's engagement forward.

It can also carry `first_mailed_at`, when the other service first mailed the address, so the sunset counts that service's history too: someone it mailed for a year without a sign of reading is sunset from your first campaign instead of a year later. That date only ever moves earlier ([Imports](./imports.md#when-the-old-service-first-mailed-someone)).
