---
title: Dynamic Lists
weight: 1
---

A dynamic list follows one of your models: every record of it is on the list, kept in step as records are created, changed and deleted. Your user accounts are the usual one. Nobody is added to or taken off a dynamic list by hand; your records decide.

The other kind, a static list, holds contacts that aren't records of yours: newsletter sign-ups, an imported list. Agents make and manage those ([Subscriptions and Consent](./subscriptions.md)).

## A list source

Your user accounts need no class of your own: register the package's `Mozex\Campaigns\Lists\AccountList` (below). It lists the user model of your default guard, or of `CAMPAIGNS_ACCOUNTS_GUARD` (its provider must be Eloquent), joins an account once its address is confirmed when the model implements `MustVerifyEmail` and at once otherwise, keeps the address the person confirmed while a changed one waits for its confirmation (so an address typed by mistake never takes over their lists, or someone else's), and keeps its address, its name, a first name (the name's first word, left out when the whole name is the address's local part, as a sign-up that fills the name in from the address leaves it) and, when the model implements `HasLocalePreference`, its language in step. Extend it for a rule of your own:

```php
namespace App\Campaigns;

use Illuminate\Database\Eloquent\Model;

class AccountList extends \Mozex\Campaigns\Lists\AccountList
{
    public function isEligible(Model $record): bool
    {
        return parent::isEligible($record) && $record->banned_at === null;
    }
}
```

For another model, or details of your own, implement `Mozex\Campaigns\Contracts\ListSource`:

```php
namespace App\Campaigns;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Mozex\Campaigns\Contracts\ListSource;

class AccountList implements ListSource
{
    public function name(): string
    {
        return 'Accounts';
    }

    public function query(): Builder
    {
        return User::query();
    }

    /** @param  User  $record */
    public function isEligible(Model $record): bool
    {
        return $record->banned_at === null;
    }

    /** @param  User  $record */
    public function fields(Model $record): array
    {
        return [
            'email' => $record->email,
            'name' => $record->name,
            'locale' => $record->locale,
            'country' => $record->country_code,
        ];
    }
}
```

- `query()` returns every record for the sync command to walk, with whatever `fields()` and `isEligible()` read eager-loaded. Leave eligibility out of it: a record's own changes are checked with `isEligible()` alone. Select whole rows.
- `banned_at`, `locale` and `country_code` stand for columns of your own. On a model without them, `isEligible()` returns `true` and `fields()` leaves them out.
- `isEligible()` is your own rule, such as a ban. A record that stops being eligible leaves the list and comes back when it's eligible again. Neither is a consent change.
- `fields()` returns the subscriber's details: `email` (required), and any of `name`, `first_name`, `locale`, `timezone`, `country` and `custom_fields`. Only the keys you return are kept in step, so leave out what the record doesn't hold. `custom_fields` merges into what the subscriber already has.

Give the model the trait, and register the source under the list's key, the package's own or yours:

```php
use Mozex\Campaigns\Concerns\HasCampaignSubscriber;

class User extends Authenticatable
{
    use HasCampaignSubscriber;
}
```

```php
// config/campaigns.php
'list_sources' => [
    'accounts' => Mozex\Campaigns\Lists\AccountList::class,
],
```

The key is how campaigns and audiences name the list, so it takes lower-case letters, digits, dots, dashes and underscores. The list itself is created the first time it's needed, named by `name()`. Its people join on `soft_opt_in` (existing customers) unless you record their own choice.

Its description is your people's, not your code's: an agent with full rights writes it with `update_list` (at most 300 characters), and nothing the sync does touches it. Use it for what agents should know about the list, such as "every account; mail it only through a campaign the person approves".

## A default list

When most campaigns should reach your accounts, make the list a default list: a campaign created without lists of its own then goes to it ([Default lists](../campaigns/audiences.md#default-lists)). An agent with full rights does it with `update_list` and `is_default: true`. From your own code, in a seeder or a deploy command:

```php
use Mozex\Campaigns\Actions\UpdateListAction;
use Mozex\Campaigns\Facades\Campaigns;

app(UpdateListAction::class)->execute(Campaigns::list('accounts'), ['is_default' => true]);
```

`Campaigns::list()` creates the list if no record has needed it yet. Your records keep the list filled; marking it changes who new campaigns go to, never who is on it.

## Bring in the records you have

The trait syncs records from now on. Records that already exist come in once, by hand:

```bash
php artisan campaigns:sync-list accounts
php artisan campaigns:sync-list accounts --id=42 --force
php artisan campaigns:sync-list accounts --force
```

Without `--force` it's a dry run: the real run inside a rolled-back transaction, one record at a time, so its counts are what `--force` would do. Records created before the list existed join on the `legacy` basis, since nobody recorded their consent at the time. Run it again any time to repair what a failure left out.

## Recording a sign-up's choice

When your sign-up form asks about marketing email, create the account under the person's choice:

```php
use App\Models\User;
use Mozex\Campaigns\Enums\ConsentBasis;
use Mozex\Campaigns\Support\ConsentContext;

$user = User::withCampaignConsent(
    ConsentContext::fromRequest($request, 'registration', ConsentBasis::Consent, accepted: $request->boolean('newsletter')),
    fn (): User => User::create($attributes),
);
```

A ticked box (`accepted: true`) joins them with their consent recorded, their IP address and browser kept with it. An unticked one (`accepted: false`) records that they declined and opts them out of all marketing. When the form shows a note instead of a box, leave `accepted` out: the record joins on the basis you give, with the notice version and the request kept, and an earlier opt-out of the address stays.

A record that can't join its list when it's created, such as an account whose address isn't confirmed yet, gets no subscriber then, since the address may not be the person's: nothing is linked, moved or deleted on its behalf. A ticked or unticked box is the exception, recorded at once so a later sync never subscribes someone who said no. (A ticked one clears an opt-out of another spelling of the same [Gmail inbox](./address-checks.md#one-gmail-inbox-one-email) only when the account joins, once the address is proved.) Without a box, the package keeps the context you created the account under (its source, basis, notice version, meta and request) against the account and the list, with no address. When the account becomes eligible, however that happens (a confirmation link, a social sign-in, staff confirming it, a sync), it joins under the kept context, the consent record's meta saying when it signed up (`signed_up_at`), and the kept context goes. So wrapping account creation in `withCampaignConsent()` is all a sign-up needs.

A context you set around the save that makes the record eligible wins over the kept one, such as the notice the account was shown with the request that confirmed the address:

```php
User::withCampaignConsent(
    ConsentContext::fromRequest(
        $request,
        'email-confirmation',
        $user->signup_notice === null ? ConsentBasis::Legacy : ConsentBasis::SoftOptIn,
        noticeVersion: $user->signup_notice,
    ),
    fn (): bool => $user->markEmailAsVerified(),
);
```

Here `signup_notice` stands for the version of the sign-up note your app kept for the account; one made before your notice mentioned marketing has none and joins as `legacy`. Only a record that becomes eligible in that save takes the context, and never its `accepted`, so another account saved inside the callback keeps its own consent: record a box ticked on that page with `SubscribeAction` after the save. A list source whose `isEligible()` reads other tables can't show what the save changed, so its record joins as a sync.

An app that ran its verification route inside such a context through a middleware of its own, before the package kept contexts (`0.6`), keeps that middleware until no account made before the update is still unconfirmed: those accounts have nothing kept, and would join from source `sync` with no notice.

A record created without a context joins on the list's default basis from source `staff`, and one made eligible outside a context, with nothing kept, from source `sync`. An account created under a context with no address it can join with yet (none, or one another record holds) keeps its context the same way, for when it has one. The kept context goes with the account when it's deleted for good (a soft delete keeps it, since the account can come back).

## What happens as records change

- **Created:** the record's subscriber is made (or linked, when the address is already known) and joins the list. A record that isn't eligible yet gets its subscriber once it is, unless its sign-up recorded a choice.
- **Updated:** its details follow `fields()`. A changed address moves the person: their consent history, sent mail and lists, static ones included, go with them, while a block stays with the old address, since a bounce is a fact about an address, not a person.
- **No longer eligible:** off the list, back once eligible again. Only the dynamic lists follow it: a static list the same person joined (a newsletter form, an import) keeps them, since it's yours. To take a banned account off those too, have the list source implement `Mozex\Campaigns\Contracts\Lists\LeavesStaticLists`: when a save makes a record ineligible and its `leavesStaticLists()` returns `true`, the person leaves every static list, each with a consent record from source `ineligible`. There's no way back but a new sign-up, so return `false` for records that should keep them, such as an account whose address bounced. `OptOutAction` stops all marketing instead.
- **Deleted:** the person is forgotten ([Privacy and Security](../reference/privacy-and-security.md#forgetting-someone)). An address that was blocked or opted out keeps its row, stripped to the address, with the consent records that prove it, so an import can't bring it back.

The trait hears only Eloquent's model events. A delete that fires none (`User::where(...)->delete()`, a database cascade, a mass prune) leaves the subscriber linked to a record that's gone, still mailable. `campaigns:sync-list` finds those after its walk and forgets them, and drops what was kept for their sign-ups. The daily `campaigns:prune` drops those kept sign-ups too, though not a soft-deleted account's, which can come back. Forgetting can't be undone, so after such a delete run it without `--force` first and read its "Forgotten" count before running it with `--force`. It looks each record up by key on the model's own connection, and forgets nobody while the model's table holds no rows at all, as it would mid-restore, or while a record it holds can't be found by its key. With `--keep-orphans` it forgets nobody at all, which makes a forced run of the whole list, repairing records changed without model events (a query-builder update), safe to schedule; never schedule one without it.

A list source of your own that lets a record join only once its address is confirmed must also stop when the record moves to a new address that isn't confirmed yet (the package's `AccountList` does). The package never moves a record that can't join onto an address another subscriber holds. An app that writes the new address at once and clears its confirmation (Fortify's profile update does) makes the record ineligible, so it leaves the dynamic list, but the person's static lists follow the address change and mail the unconfirmed address. Keep the new address in a column of its own (`pending_email`) and write `email` only once it's confirmed. `LeavesStaticLists` is no way around it: it takes the person off their static lists for good.

The sync never breaks your own save. A failure is reported to your error tracker and rolled back to its own savepoint, so a sign-up can't fail because of its marketing list, and `campaigns:sync-list` repairs it later. The one exception is a deadlock or lock timeout inside your transaction: the database has already ended the transaction then, so it's thrown.

One subscriber belongs to one record. A record whose address another record already holds, or that has no valid address, isn't on the list until it has an address of its own.

## Records in another database

A list can follow a model on another connection, such as a shop's or a CRM's database on another server. Joining, leaving, details, address changes, activity and the sync work as they do for your own tables, with two differences:

- A [named audience](../agents/your-data.md#named-audiences) can't query a model on another server, or in another PostgreSQL database or schema, since a campaign's audience is one query beside the package's tables; one that tries is refused. Two connections to one server must name it alike, with the same host, port and socket, or it counts as another. Another database on the same MySQL or MariaDB server works for conditions on the model's own columns, but a `has()` or `whereHas()` inside looks for its table in the package's database. Either way, you can return what you'd pick people by (their last order's date, their plan) from `fields()` in `custom_fields`, and choose with the `custom_fields` filter.
- What changes there without your app (the shop's own code, an import) fires no model event in it, so schedule `campaigns:sync-list <list> --force --keep-orphans` to pick the changes up. Fill the list by hand before that line goes live, or its first run fills it before anyone has read a dry run. Run it by hand, without `--keep-orphans`, to forget people deleted there, its dry run's "Forgotten" count first. That run leaves anyone changed in the last 10 minutes for a later one, since their account's own transaction may still be open in the other database.

## Your own activity as engagement

Sign-ins, purchases and the like show a person is still around even when they don't open email, and count toward the person's [engagement tier](./engagement.md). Sign-ins count on their own ([Activity in your app](./engagement.md#activity-in-your-app)); record anything else:

```php
use Mozex\Campaigns\Facades\Campaigns;

Campaigns::recordActivity($user);
```

Activity from before you installed the package comes in with the list's sync: implement `Mozex\Campaigns\Contracts\Lists\KnowsLastActivity` on the list source, its `lastActiveAt($record)` giving when the person was last active (load it in `query()`, such as with `withMax('logins', 'created_at')`), and `campaigns:sync-list` records it for each record, the dry run included in its rollback. A model's own saves never read it.

## What your app knows about an address

Your app often knows an address works before any campaign reaches it: the person confirmed it, used a password reset sent to it, or signed in with Google. The [address checks](./address-checks.md) count that as proof, so a confirmed address is never left out for its spelling. Two more contracts on the list source give it, and `campaigns:sync-list` records both for each record, only ever moving a date later:

```php
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Mozex\Campaigns\Contracts\Lists\KnowsAddressEvidence;
use Mozex\Campaigns\Contracts\Lists\KnowsRealPeople;

class CustomerList implements KnowsAddressEvidence, KnowsRealPeople /* , ListSource */
{
    // When the app last had proof the address fields() gives takes mail.
    public function addressProvenAt(Model $record): ?CarbonInterface
    {
        return $record->hasVerifiedEmail() ? $record->email_verified_at : null;
    }

    // When the app last saw a real person behind the record.
    public function realPersonAt(Model $record): ?CarbonInterface
    {
        return $record->orders_max_created_at;
    }
}
```

Proof is about the address `fields()` gives, so return `null` while a changed address waits for its confirmation: a reset sent to the new address proves nothing about the old one the list keeps. A real person behind an unproven address makes its verdict `likely`. Load what they read in `query()`, as for the last activity. The package's `AccountList` already gives a confirmed `MustVerifyEmail` account's `email_verified_at`; extend it and override `otherProofAt()` to add a later proof, such as the last password reset used. Only the sync reads these, so schedule `campaigns:sync-list <key> --force --keep-orphans` daily if you rely on them.
