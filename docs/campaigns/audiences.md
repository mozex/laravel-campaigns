---
title: Audiences
weight: 2
---

A campaign goes to everyone subscribed on its target lists, once each, narrowed by anything else its audience names. Every part narrows; none widens.

## The parts

| Part | Narrows to |
|---|---|
| `lists` (a campaign setting) | people subscribed on any of these lists |
| `audience` | a [named audience](../agents/your-data.md#named-audiences) of your app's, with its parameters |
| `saved_audience` | a saved set of filters, by key |
| `filters` | the built-in filters below |
| `subscribers`, `emails` | these people, by subscriber id or by address |
| `records` | these app records, by the key of the dynamic list whose source holds them |

Each part names at most 10,000 people or records. Addresses become subscriber ids when the audience is set, so a stored audience holds no addresses, only how many matched nobody. A list of people that names nobody reaches nobody, never everyone.

## Default lists

A campaign created without `lists` goes to the default lists: the ones marked `is_default`, which `list_lists` and `get_overview` show first. A list that isn't marked gets only the campaigns that name it, so a list made for one occasion never receives the regular newsletter by accident.

The defaults are read when the campaign is created and become its own lists. Marking or unmarking a list later changes no campaign that already exists, and `duplicate_campaign` copies the original's lists. So the count the person approves at the start is the count that's frozen. Naming lists replaces the defaults: to send to the defaults and one more list, name all of them. With no list marked, a campaign created without lists has none, and its preview and start are refused until it names some.

An agent with full rights marks the static list it makes with `create_list`, and marks or unmarks any list, a dynamic one included, with `update_list` (`is_default`). Your code does it with `UpdateListAction` ([Dynamic Lists](../lists-and-subscribers/dynamic-lists.md#a-default-list)). Archiving a list takes its mark away, and restoring it doesn't bring the mark back.

## Filters

| Filter | What it matches |
|---|---|
| `lists`, `list_status` | people on these lists, `subscribed` unless another status is asked for |
| `locales`, `countries` | by language or country |
| `tiers` | by engagement tier: `engaged`, `active`, `silent` |
| `opted_out`, `blocked`, `sunset` | by those states, to count or find them |
| `verdicts` | by the [verdict](../lists-and-subscribers/address-checks.md#verdicts) on the address: `proven`, `likely`, `unknown`, `risky`, `undeliverable`, `unchecked` |
| `providers` | by mailbox provider, read from the address's domain name as `preview_audience` counts them: `gmail`, `microsoft`, `yahoo`, `apple`, `other` |
| `custom_fields` | by a custom field's value, `null` matching people without the field |
| `dates` | `created`, `last_opened`, `last_clicked`, `last_active`, `first_mailed` (your app's first campaign email, or another service's when an import gave it), `opted_out` or `blocked`, after or before a time |
| `campaigns` | what someone did with an earlier campaign: `received`, `not_received`, `opened`, `not_opened`, `clicked`, `not_clicked`, the last two for [certain links](#who-clicked-a-link) when you name them. `not_received` also leaves out someone whose Gmail inbox got the campaign through another of its addresses |

No filter matches by what a value isn't (every country but one, say, or a custom field other than a value). For that, use a [named audience](../agents/your-data.md#named-audiences), whose query is yours. An unknown filter, list or campaign is refused rather than matching nobody, so a typo never quietly empties a campaign. Each filter takes at most 100 values, and a blank date is refused rather than read as now. `providers` reads the domain kept beside each address, which addresses you had before 1.1 get from the [first address check](../lists-and-subscribers/address-checks.md#the-first-run): until then it's refused, naming the command.

A saved audience is read when the campaign starts, so replacing it changes every campaign that names it and hasn't started yet.

### Who clicked a link

When an email links to several things, the people who clicked one of them are often the ones to write to next. Name the links beside the outcome:

```json
{"filters": {"campaigns": [{"campaign": "march-news", "outcome": "clicked", "links": ["speed"]}]}}
```

Each entry of `links` is a [label](./tracking.md#naming-links) the email gives its links, or a link's address as the campaign's report shows it (one cut to end in `...` works while only one link starts that way). `clicked` finds people who clicked any of them. `not_clicked` finds people who received the email and clicked none of them, whatever else they clicked.

Only people's clicks count, the way [the report counts them](./feedback.md#reports), and a click counts from about a minute after it's made, once it has been checked for a scanner. The report's numbers include people who have since opted out or been blocked, so ask `preview_audience` how many a follow-up would reach. The group keeps growing while people still click: count it right before you ask for the approval.

The filter refuses, with the reason, whatever it can't answer for sure:

- a link or a label the campaign's email doesn't track (the error names the ones it does);
- an address written with a part stored clicks leave out (one holding an `@`, or past 2,000 characters): name it as the report shows it, `[address]` included;
- a campaign that hasn't started, or that ran with `track_clicks` off;
- a finished campaign whose clicks are being deleted. Clicks are kept for `campaigns.event_retention_days` (180), after which `clicked` still works for the whole email.

A saved audience that names links is read again at each start, so it stops working at that age too. A click isn't a consent: a follow-up goes only to people subscribed on its lists, as any campaign does.

## Who is never mailed

Whatever an audience says, a campaign never mails someone opted out, blocked, or past the [sunset](../lists-and-subscribers/engagement.md), nor an address [no mail can reach](../lists-and-subscribers/address-checks.md#who-campaigns-leave-out), and only `subscribed` list subscriptions count, so a pending double opt-in gets nothing. An opt-out or block also covers every other spelling of the same Gmail inbox. All of that is checked at the freeze and again when each email's turn comes. A campaign that reaches two spellings of [one Gmail inbox](../lists-and-subscribers/address-checks.md#one-gmail-inbox-one-email) mails one.

## Previewing

`preview_audience` counts who a campaign would reach before anything is saved or started: the recipients, who was dropped and why (blocked, then opted out, sunset, undeliverable, and left out for their Gmail inbox, each person once, so the reasons add up), how many of the sunset are there for time and how many for emails they ignored (`sunset_by`), and the breakdown by list, language, engagement tier, mailbox provider and the [verdict](../lists-and-subscribers/address-checks.md#verdicts) on their addresses. Its `forecast` says how many of the emails would bounce hard and how likely that is to pause the campaign ([The bounce forecast](../lists-and-subscribers/address-checks.md#the-bounce-forecast)); a campaign that has started has none. The preview, the start's count and the freeze run one query, so the number the person approves is the number frozen.
