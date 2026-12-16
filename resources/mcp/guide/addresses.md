# Address checks

A part of the guide for running this app's email campaigns: read it before the first campaign to any list, when a forecast has a warning, and before you ask for a check. The main guide's rules hold here too.

A check reads each address and looks up in DNS whether its domain takes mail. It mails nobody and asks no mail server about a person, so it finds the addresses that can't work, never whether a mailbox is still open: an old Gmail or Yahoo address nobody has mailed yet can pass every check and bounce. Say so when the person asks whether a list is clean.

## Verdicts

Every address has one, worked out from what the checks found each time it is read:

- `proven`: mail reached it lately (a campaign's or the app's own delivery, a person's open or click, a confirmed sign-up or address, or an import's delivery, open or click): 24 months on Gmail, 12 elsewhere. It outweighs a spelling rule, never a dead domain.
- `likely`: the app knows a real person is behind it, or a paid validation found the mailbox.
- `unknown`: checked, with nothing for or against it.
- `risky`: something about the address or its domain goes with bounces. Most risky addresses are still real people, so never treat one as a reason to remove or block someone.
- `undeliverable`: no mail can reach it. No mailbox can have the address, or its domain takes no mail. A domain counts only once two lookups at least 20 hours apart agreed, or when nobody can register it.
- `unchecked`: no check has read it.

`get_subscriber` shows the evidence in `address`: `proven_at` and `proven_by` (a campaign's `delivered`, `opened`, `clicked` or `confirmed`; the app's other mail, `app_mail`; the app's own records, `app_record`; an import's delivery, `import`, or open or click, `import_engaged`), the latest bounce about the mailbox (`failed_at`, `failure_status`), and `real_person_at`. `validation` there is what a paid service said of it, when one was asked.

Campaigns leave out the `undeliverable`, unless the app turned that off (`addresses.leave_out_undeliverable` in `get_settings`; change it only when the person asks). No other verdict stops anyone. `preview_audience` counts them in `dropped.undeliverable`.

To leave people out of one campaign by verdict or mailbox provider, as the person chooses, its audience's filters take `verdicts` and `providers`: `{"filters": {"verdicts": ["proven", "likely", "unknown"]}}`. They combine with AND, so they can leave out a verdict or a provider, never one verdict at one provider: for such a choice of a forecast's `advice`, preview the audience and give the person its count beside the advice's. `providers` is refused until the first check has read the addresses the app had before 1.1.

## One Gmail inbox

Gmail ignores the dots in a name and anything after a `+`, so `jane.doe@gmail.com` and `janedoe+shop@gmail.com` reach one person. A campaign mails one address of such an inbox, and none once any of them opted out or was blocked. `dropped.shared_inbox` counts the rest.

`get_subscriber` shows `inbox_stopped` for someone another address of their inbox stops: their own row has nothing against it, and they are still never mailed. Say so when the person asks why someone gets nothing. Only that person's own new consent lifts an opt-out, and only `unblock_contact` on the blocked address, or `undo_block_batch` for a block by filter, lifts a block.

## Reasons

`get_list_health` counts them in `by_reason`, and `get_subscriber` shows one person's in `address.reasons`. The app may add its own.

- The address itself, undeliverable: `malformed`, `ip_domain` (a bare IP address for a domain), `gmail_name` (a name Gmail gives nobody).
- The address itself, risky: `short_name` (a 6-character Gmail name), `provider_name` (a name Yahoo's or AOL's sign-up form refuses today), `gibberish` (typed at random, by the look of it), `role` (`info@`, `sales@`), `test_name` (`test@`), `failed` (a bounce since mail last reached it), `validation` (a paid service said no mail reaches it, or none should be sent).
- Its domain, undeliverable: `dead` or `reserved` (kept for tests and examples), with why: `no_records` or `nxdomain` (it doesn't exist, or has no mail server), `null_mx` (it says itself that it takes no mail), `mx_nowhere` and `mx_loopback` (its mail servers lead nowhere).
- Its domain, risky: `dead_once` (a lookup or a bounce said it takes no mail, and a second lookup hasn't agreed yet), `a_only` (no mail server named, only an address mail may be tried at), `private_mx`, `throwaway` (it hands out disposable addresses), `parked` (for sale or unused), `typo` (a domain in trouble that is one letter from a big provider's, or from one of the app's own commonest domains that mail reached).

## A list's health

`get_list_health` takes a campaign, or lists and an audience as `preview_audience` does, or nothing for everyone. Read it before proposing a first campaign to a list, and tell the person how many people are undeliverable, risky and unchecked.

- Every number but `targeted` counts the people not opted out, blocked or sunset.
- `shared_inboxes` are the Gmail inboxes that several of the addresses reach, each mailed once.
- `domains` names only domains that at least 5 of these people are on, with `typo_of` for what a misspelled one probably meant. Never change an address on that guess: only the person can correct theirs.
- `expected_hard_bounces` is how many would bounce hard if each were mailed once, without the undeliverable while campaigns leave them out.
- `due` is what a check would do now. Its `undeliverable` and `unconfirmed` together are the most of these people that check can make undeliverable, and so leave out of campaigns. A domain found to take no mail takes everyone on it, on your other lists too.

## The bounce forecast

`preview_audience` answers a `forecast` for a draft campaign or lists not saved on one, and `forecast_campaign` the whole of it. It gives each recipient a chance of a hard bounce, puts them in the order they would be mailed, and works out how likely the campaign is to pause itself. `get_subscriber` shows one address's `bounce_chance`.

- Give the person `expected_hard_bounces` with its range, and `pause_chance`. Say they are estimates: while `own_emails` is small, the rates are the package's starting ones, not this app's.
- `pause_chance` null means nobody can tell, and `warning` says why. When people are `unchecked`, ask for a check first, then read the forecast again. With many `domains_due`, do the same.
- `worst_window` is where the trouble sits: which emails in the send order, on which day, and how many bounces pause it there.
- A campaign's `send_order` is `verified` (the default for new ones: the proven, then the likely, the rest spread evenly after the first day) or `engagement`. In the verified order `fits_budget` says whether its worst stretch stays within its `risk_budget`; when it doesn't, `warning` names a `hold_back`: offer it to the person (`update_campaign`'s `order_settings`). It leaves the riskiest for a later campaign and blocks nobody; `waiting` counts them.
- `on_dead_domains` are people whose domain said once that it takes no mail. A second check at least 20 hours later clears them or makes them undeliverable.
- `groups` are the recipients by what their rate goes by: a provider with a verdict, or a reason such as `gibberish`.
- `advice` comes only while the campaign may pause: what the same campaign would risk without the risky, the unchecked, or the unknown at one provider (and the undeliverable, where campaigns mail them). Put the choices to the person with their numbers. Never block or remove people to lower the chance: a filter leaves them out of this campaign.
- It counts no other campaign on the same domain, and it can't see a closed mailbox.

The report's `bounces_by_group` shows afterwards what was expected of each group beside what came.

## Blocking many at once

`block_by_filter` blocks the people on lists or in an audience as one batch, only when the person asks for it (fake sign-ups, a bought list), never to lower a forecast. Its dry run, the default, counts the people it would block with their verdicts, and `shared_inbox`: those outside it whose Gmail inbox it stops too. Tell the person both, then run it with `dry_run` false and `people` set to that count. It blocks on the queue; asked for again before its batch ends, it carries on with that batch, whose dry run names it and counts what it has left.

`undo_block_batch` lifts a batch: its id is in that answer and in `get_subscriber`'s `blocked_batch`. Its dry run shows how far the batch got and how many it still blocks. Someone blocked since for another reason stays blocked.

## Asking for a check

The app reads new and changed addresses within 5 minutes and looks up the domains due every day, once a person has run `campaigns:check-addresses` on the server, first as a dry run and then with `--force`. Until then `get_overview`'s notes say so: ask them to run it, since only its dry run shows how many people sit on domains that take no mail.

`check_addresses` asks for one now, after the person's approval (clients that support it ask them; otherwise ask yourself). Use it for a list that just came in, or before a campaign to people whose domains are due. Name the same people you read `get_list_health` for, and give the person its `due`.

- It answers at once. The app's scheduler starts the check within 5 minutes, and it may take up to an hour on many domains.
- `last_request` in `get_list_health` shows where it stands; `last_check` there and in `get_overview` is the latest of all, the daily one included. `unclaimed` means the app's scheduler isn't running, which the person must fix. `failed` says why. After `stopped`, ask for it again.
- `canary_failed` means the server's DNS can't be trusted, so it judged no further domain: the person runs `campaigns:check --network` on the server.
- A domain that said once that it takes no mail needs a second check at least 20 hours later before anyone on it is undeliverable.

## A paid validation

`validate_addresses` asks a paid service (the app's choice, off until it sets one; `get_overview`'s notes say so) about the `unknown` and `risky` addresses an answer could settle. It costs money and gives that service the addresses, so never propose it as a routine step: use it when the person asks, or offer it once for an old list whose forecast stays bad after the free check.

- Run `check_addresses` first. `unchecked` in the dry run counts the people it will have to wait for.
- The dry run, the default, gives `people` and the estimated `cost`. Tell the person both and that the addresses go to the service, then run it with `dry_run` false and `people` set to that number. `cost` null means the app set no price: say so.
- The app's scheduler asks, one address at a time, so a thousand can take an hour or more. `last_run` in a dry run shows `asked` of `people`; `cancel` with its `id` stops it. One run is open at a time.
- `deliverable` makes an address `likely`, `undeliverable` and `do_not_send` make it `risky`, and the rest change nothing (Yahoo's addresses mostly come back `catch_all` or `unknown`). Nobody is left out of campaigns for it: read the forecast again, and use a `verdicts` filter if the person wants the risky left out.
- No address is asked about twice. `stopped` says why in `error`: a refused key or plan is the person's to fix, and the rest then takes a new run and a new approval.
