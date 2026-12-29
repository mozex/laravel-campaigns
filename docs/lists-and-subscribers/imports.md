---
title: Imports
weight: 3
---

Moving from another email service means bringing its contacts, opt-outs, blocks and engagement along. Export them as a CSV and `campaigns:import` brings in a list of any size on the server. For a source that isn't a CSV, `ImportContactsAction` takes rows you read yourself. Both go through that action, as agents' CSV imports and the provider suppressions import do.

## Importing a CSV on the server

```bash
php artisan campaigns:import storage/app/old-service.csv --list=newsletter --create-list="Newsletter" --source=old-service
```

The file's first line names its columns: `email` (required), `name`, `first_name`, `locale`, `timezone`, `country`, `last_opened_at`, `last_clicked_at`, `last_active_at`, `first_mailed_at`, `last_delivered_at`, `opted_out` (`yes`, `no`, `true`, `false`, `1` or `0`), `blocked` (`hard_bounce`, `complaint` or another block reason, `bulk` aside), `custom_fields.<name>` for a custom field and `meta.<name>` for a value kept on the consent records. Values are separated by commas, semicolons or tabs, and the file is UTF-8. It's the same format agents upload, without their 2,000-row limit: the command reads the file one row at a time.

- Without `--force` it's a dry run: each row is imported and rolled back, so the counts are the real run's.
- The whole file is checked before anything is written. A header it can't read, text that isn't UTF-8, or a row with more values than the header has columns refuses the file, naming rows by number.
- `--list` is the key of the static list the contacts join. A dynamic or archived list is refused. Leave it out to record only opt-outs and blocks, and engagement and [proof](#when-the-old-service-last-reached-someone) for subscribers that already exist.
- `--create-list=<name>` creates the list when no list has that key: a static list with single opt-in and `consent` as its default basis, made before the first row. The dry run tells you it would, and counts as if the list were there. When the list exists, the contacts join it and the command says so, so the same command line works for every run below.
- `--source` names the import in each consent record (`import` by default), and `--notice` records the version of the notice the contacts were shown. The basis is always `imported`.
- `--row=<n>` imports one row alone, as if it were the file's only row. Row 1 is the first after the header, and its problem keeps its number in the file.

Run it in four steps: a dry run, then `--row` with `--force` on one ordinary row, then `--row` on the hardest row you have (an opted-out contact, or one with custom fields), then the whole file with `--force`. Each run prints the counts and the problems, named by row number and never by address.

The rows themselves are never held, but the run keeps about 120 bytes for each distinct address, to count a repeated address once, and the text of every problem. PHP's common `memory_limit` of 128 MB holds a file of a few hundred thousand addresses; for millions, raise it for the run (`php -d memory_limit=-1 artisan campaigns:import ...`) or split the file.

A run that stops at a database error names the row and exits non-zero. On a forced run the rows before it stay imported, and running the same command again picks up the rest: the rows already imported count as already on the list.

## Importing from code

For a source that isn't a CSV, such as another service's API or a database you're moving off, read its rows yourself and pass them to the action:

```php
use Illuminate\Support\Carbon;
use Mozex\Campaigns\Actions\ImportContactsAction;
use Mozex\Campaigns\Enums\BlockReason;
use Mozex\Campaigns\Enums\ConsentBasis;
use Mozex\Campaigns\Imports\ImportedContact;
use Mozex\Campaigns\Models\CampaignList;
use Mozex\Campaigns\Support\ConsentContext;

$contacts = (function () use ($export) {
    foreach ($export->rows() as $row) {
        yield new ImportedContact(
            email: $row['email'],
            name: $row['name'],
            lastOpenedAt: $row['last_open'] ? Carbon::parse($row['last_open']) : null,
            optOut: $row['status'] === 'unsubscribed',
            block: $row['status'] === 'bounced' ? BlockReason::HardBounce : null,
            meta: ['original_list' => $row['list']],
        );
    }
})();

$result = app(ImportContactsAction::class)->execute(
    contacts: $contacts,
    list: CampaignList::forKey('newsletter'),
    context: new ConsentContext('old-service-import', ConsentBasis::Imported, meta: ['by' => 'ops']),
    dryRun: ! $this->option('force'),
    only: $this->option('email'),
);

$this->line(json_encode($result->toArray(), JSON_PRETTY_PRINT));
```

- `contacts` is read one row at a time, so a generator or a lazy collection streams a source of any size. A row can be an `ImportedContact` or an array keyed by `ImportedContact::FIELDS`.
- `list` is the static list they join, or `null` to bring in only opt-outs, blocks, engagement and proof. A dynamic list is refused: your records decide who's on it.
- `context` names the import (its `source`) and its basis, `imported` unless you give another. Its `meta` is kept on every consent record and wins over a row's own, so a row can't rewrite who made the change.
- `dryRun` is the real import inside rolled-back transactions, so its counts are the real run's.
- `only` imports one address, to try the run on one contact first.
- `firstRow` is the number of the first row you pass, for a later part of a file, so problems keep the file's row numbers.

The result counts each change (`created`, `updated`, `joined`, `already_on_list`, `blocked`, `opted_out`, `already_suppressed`, `kept_suppressed`, `not_found`) and lists problems by row number, never by address, since an agent's chat may show them. `never_mailed` counts the imported addresses that end opted out or blocked, those that already were included. `suppressions_lost` counts the rows whose opt-out or block couldn't be recorded because their address, or their `opted_out` or `blocked` value, can't be read: fix those rows and import them again.

Addresses are trimmed and lower-cased as your subscribers' are, and an import also takes them out of one surrounding pair of angle brackets (`<ana@example.com>`), as some exports write them. An export that lists an address more than once counts it once: its first row imports it, and a later row only adds an opt-out or block the first lacked. To match an export's values against your subscribers in your own code, `ImportContactsAction::address()` returns the address an import would store, or `null` for one that can't be mailed; for a sign-up's input, `Mozex\Campaigns\Support\EmailAddress::normalize()` does the same without taking brackets off.

## Moving from another service

Run the import in this order:

1. Sync your dynamic lists (`php artisan campaigns:sync-list <key>`), so every record of yours already has a subscriber. A run with `list: null` only adds to subscribers that exist: a row that carries only engagement for an address nobody has is `not_found`, and its dates are dropped.
2. Run once with `list: null` (`campaigns:import` without `--list`) for the addresses that belong to your records, and for every opt-out and block the old service holds, whoever they belong to.
3. Run once for each static list, with the contacts that aren't records of yours. Create the list first (`--create-list`, `create_list` or `CreateListAction`): `CampaignList::forKey()` throws for a list that doesn't exist (`CampaignList::firstWhere('key', 'newsletter')` answers `null`). An empty list does no harm, and you can archive one you end up not needing.

Don't wrap an import or its dry run in a transaction of your own. Each row then runs as a savepoint inside yours, so nothing commits until your transaction does, and every row's locks stay held until then.

Import at fixed points, never on a schedule. Each run applies again every opt-out and block the old service still lists, without comparing dates: an address you've unblocked since is blocked again, and someone who left the old service and has since subscribed here is opted out again. So import once before your first campaign, and once more after the old service's last email, when its unsubscribe links have had their time (the US CAN-SPAM Act asks that they keep working for 30 days after sending). Then take the old service's link and tracking domains down, since an unsubscribe made through them after that last import never reaches your app.

### When the old service first mailed someone

Give `firstMailedAt` (`first_mailed_at` in a row or a CSV) when the export says when the old service first mailed an address, or when it added the contact and started mailing it. The [sunset](./engagement.md#the-sunset) by time then counts that history: someone the old service mailed for longer than `sunset_months` with no open, click or activity since is sunset from your first campaign. Without it, the sunset's clock starts at your app's own first email. An imported date only ever moves it earlier.

A contact on a static list who's sunset this way gets no more campaigns, so they can't open one to come back: only `Campaigns::recordActivity()`, the person's own sign-up or double opt-in confirmation, or a later import with a newer engagement date brings them back. Your own records come back the next time the app records their activity.

### When the old service last reached someone

Give `lastDeliveredAt` (`last_delivered_at`) when the export says when the old service last delivered to an address. It proves the address takes mail, as a campaign's delivery does, for the [address checks](./address-checks.md#proof-that-mail-arrived). An open or click date (`last_opened_at`, `last_clicked_at`) proves it too: the old service's mail reached that address, whoever opened it. The latest of the three dates becomes the proof, and `get_subscriber` names it `import` for a delivery and `import_engaged` for an open or click.

An export often says when mail to someone last failed, too. If that came after the latest of these dates, the address would read as proven when it's likely to bounce. Give a hard bounce as `blocked` with `hard_bounce`. For any other failure, leave the three dates empty and put the latest open or click in `last_active_at`, which keeps the person's engagement and proves nothing.

Proof only ever moves later, never lands on a row kept only for its opt-out or block, and is never the first email's date. It's about the address the row names: a run without a list proves the subscribers that already have that address and makes no row for proof alone. Dates the subscriber already holds prove nothing, since engagement moves with a person to a new address. Proof is written once the `1.1` migration has run, and left out before.

The old service can't tell a mail scanner's open from a person's, so an imported open counts either way. The package's own tracking can, and a machine's open or click on a campaign email proves nothing.

## What an import never does

An import never undoes what your app knows:

- It never clears an opt-out or a block, and never changes a list subscription that exists. Only the person can opt back in.
- It gives a subscriber linked to one of your records no details: the list source owns them, and its next sync would put them back. Other subscribers get only the details and custom fields they lack.
- Engagement dates and proof only move forward, and `first_mailed_at` only earlier.
- An address kept only so it's never mailed (blocked or opted out, on no list) gains nothing but the import's own block or opt-out.

Each row is its own transaction, unless you run the import inside one of yours (see above). A row that fails is a problem in the result, and the rest go on. A row whose opt-out or block can be read still keeps it when another of its values fails (a date in a format nobody can read, say): the address is recorded with that alone, with no details and on no list. Values are checked before anything is written (an engagement date before 1970 or in the future, text that isn't UTF-8), because a database error's message would carry the row's address.

## From agents

Agents add up to 100 contacts with `add_contacts`, naming the basis, and up to 2,000 from a CSV through an upload link, with `preview_contacts_import` first and `run_contacts_import` once the person has seen the preview's numbers. For a larger list, split it into files of 2,000, each previewed and run on its own, or run `campaigns:import` on the server.
