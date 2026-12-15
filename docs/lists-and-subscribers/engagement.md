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

Tiers order a campaign's sends (engaged people first), filter audiences, and break down the overview's counts and every report. They're worked out when read, never stored, so a new open moves someone at once. `get_overview` shows the windows your app uses in `engagement`, with the sunset's two limits.

## Activity in your app

A person signing in to your app counts as activity on its own, when their model feeds a dynamic list: the package listens for Laravel's `Login` event, which a session guard's `login()` fires (Fortify, Breeze, Jetstream, Filament and Socialite all sign people in through it, a remember-me cookie included). Token guards and `Auth::once()` fire none, and an impersonation package that calls `Auth::login()` counts as the person's own sign-in. Set `campaigns.activity.sign_ins` to `false` to record sign-ins yourself, or none.

Anything else (an order, a lesson finished) you record with `Campaigns::recordActivity($user)` ([Dynamic Lists](./dynamic-lists.md#your-own-activity-as-engagement)). Activity from before the package was installed comes in once through the list's sync: a list source that implements `Mozex\Campaigns\Contracts\Lists\KnowsLastActivity` gives each record's last activity, and `campaigns:sync-list` records it.

## The sunset

Mailing people who never read hurts a domain's reputation: mailbox providers watch how many recipients ignore it. Campaigns stop mailing a silent address at whichever of two limits it reaches first:

| Setting | Default | An address is sunset once |
|---|---|---|
| `sunset_months` | `12` | it's been silent that long since the later of its last engagement and the first campaign email it got: your app's, or another service's when an import said when that was |
| `sunset_emails` | `null` | it has ignored that many campaign emails since its last engagement, or that many in all if it never engaged |

`null` turns either one off. Both live in `campaigns.engagement`, and an agent can change either with `update_settings` with no deploy; a stored value wins over the config ([Settings changed with no deploy](../reference/configuration.md#settings-changed-with-no-deploy)). A change reaches every count from then on, and the people still waiting in a running campaign: each is checked again before their email, and one skipped stays skipped even if the limit is loosened later. Both are counted up to last midnight in your app's timezone, so people cross them once a day, and a recipient count approved in the morning still holds in the afternoon.

Any engagement ends a sunset at once, `recordActivity()` included, and starts both counts again. So does the person's own choice: subscribing with the box ticked, confirming a double opt-in, or subscribing again from the unsubscribe page counts as activity, and a contact whose address one of your records takes over (a newsletter reader who registers) counts as active from the day the record was made. An address with no first email on record is never sunset, however old its imported engagement dates: your app hasn't mailed it yet, unless an import said when another service first did.

A sunset person stays on their lists. `preview_audience` counts them among those dropped and splits them by reason (`sunset_by`), a filter can find them, and `get_subscriber` shows one person's `sunset_reason` and `ignored_emails`.

### Counting ignored emails

Twelve months is a long time to keep mailing someone who never opens: at a campaign a week, that's 52 emails. Set `sunset_emails` and a silent person gets a fair number of tries instead:

```php
// config/campaigns.php
'engagement' => [
    'sunset_emails' => 3,
],
```

Three is a good number to start with. Only silent people are ever counted out, so a customer who was active within `active_days` keeps getting campaigns however many they leave unopened. The setting is also the way to bring in an old list you don't trust: everyone gets the same three chances, and your own results decide.

An email counts as ignored only when it could have shown a sign of reading:

- It arrived at least 7 days ago: delivered, or sent through a driver that reported no deliveries at the time, such as SMTP.
- Its opens were tracked. A campaign with `track_opens` off, and a person in a country in `no_open_tracking_countries`, never add to it.
- Nothing leaves its reading unknown. Apple Mail's privacy prefetch fetches the images for everyone who turned it on, Gmail sometimes does as an email arrives and then shows the person its own copy, and some webmail fetches them through its server under a crawler's name. A browser opening the email's web version or its unsubscribe page counts as unknown too.
- The campaign's open pixel loaded for somebody. If it never did, something in front of your app (a CDN's challenge, say) may be keeping every open out, so nobody is judged by that campaign.

Test emails, double opt-in emails and emails that failed, were skipped or ended unclear never count. Neither does anything sent before version 0.7, which didn't record what the rule needs, so after an update the count starts with your next campaign.

A person who reads with images off shows no open, and counts as ignoring until they click a link, open the web version or do something in your app. Sign-ins count on their own; record purchases and the like too, so a customer is never judged by their inbox alone.

## Imported engagement

An import can carry `last_opened_at`, `last_clicked_at` and `last_active_at` from another system, so moving from another email service doesn't make every reader look silent. Imported dates only ever move a person's engagement forward. An imported open or click also proves the address it came with for the [address checks](./imports.md#when-the-old-service-last-reached-someone).

It can also carry `first_mailed_at`, when the other service first mailed the address, so the sunset counts that service's history too: someone it mailed for a year without a sign of reading is sunset from your first campaign instead of a year later. That date only ever moves earlier ([Imports](./imports.md#when-the-old-service-first-mailed-someone)).
