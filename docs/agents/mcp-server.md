---
title: The MCP Server
weight: 1
---

The server has 60 tools. Each one calls a package action and holds no logic of its own, so a screen you build later can call the same actions and get the same answers and refusals. [Connecting Agents](../getting-started/connecting-agents.md) covers signing in.

## Rights

A tool is read-only (R below) or a write (W). A read-only token, or a person whose user model answers `Rights::Read`, sees just the read-only tools; a write they can't use isn't listed, and calling it answers "not found". A full token or a person answered `Rights::Full` sees all of them.

Tools marked "asks" carry the `anthropic/requiresUserInteraction` flag, so Claude Code asks the person before every call, even when it otherwise runs without prompts. Other clients ignore the flag, and so does a script calling the server with a token, so the server's guidance tells every agent to get the person's approval for them anyway and never to make those calls from a script.

A tool refuses an argument it doesn't take, naming the ones it does, so a misplaced filter (a top-level `filters` on `preview_audience`, whose filters go inside its `audience`) never quietly counts or changes more people than meant. An empty string counts as an argument left out.

## The tools

**Start here**

| Tool | | What it does |
|---|---|---|
| `get_overview` | R | the house rules and the settings with where each comes from, how sending is set up and what's switched off, where the address checks stand, the sending domain's standing (Gmail's spam rate among it), what the provider account sent against its plan or quota, every list with its counts, the default lists first, the campaigns running, and the placeholders an email may use |
| `get_guide` | R | the full workflow agents follow, the parts of it only some tasks need (emails, people, addresses) by topic, and your app's own resources a page at a time |

**Settings and house rules**

| Tool | | What it does |
|---|---|---|
| `get_settings` | R | the settings people change with no deploy, each with its value, the config's, where it comes from and who changed it when; one setting's history, or the house rules' old texts |
| `update_settings` | W, asks | change settings or give them back to the config, all or none |
| `set_house_rules` | W, asks | replace the house rules |

**Lists and people**

| Tool | | What it does |
|---|---|---|
| `list_lists` | R | the lists with their counts, how each one fills (the records a dynamic list follows, the last 30 days' joins by source, the last join) and the campaign that last used it, the default lists first, 10 a page (archived ones when asked) |
| `create_list`, `update_list` | W | make or rename a static list, describe any list, and mark any list a default list or not |
| `archive_list` | W, asks | hide a static list and close it to additions, or restore it |
| `add_contacts`, `remove_contacts` | W | up to 100 people on or off a static list |
| `set_contact_fields` | W | a person's custom fields |
| `list_subscribers` | R | people a page at a time, with filters, or only how many (`per_page` 0) |
| `get_subscriber` | R | one person, whether mail can reach their address, their lists and their latest consent records |
| `get_list_health` | R | how reachable a campaign's, a list's, an audience's or everyone's people are: counts by verdict and reason, the hard bounces to expect, shared Gmail inboxes, the domains behind the trouble, and what a check would do now |
| `check_addresses` | W, asks | ask for a check of those addresses, which the app's scheduler starts within 5 minutes ([Address Checks](../lists-and-subscribers/address-checks.md)) |
| `validate_addresses` | W, asks | ask a paid service about the doubtful ones, after a dry run of the count and the cost ([Paid validation](../lists-and-subscribers/address-checks.md#paid-validation)) |
| `unsubscribe_contact`, `block_contact` | W | opt a person out of everything, or block an address |
| `unblock_contact` | W, asks | clear a block, and say whether the sending service still holds the address |
| `block_by_filter` | W, asks | block many people at once by lists, a saved audience or filters, after a dry run of the count ([Address Checks](../lists-and-subscribers/address-checks.md#blocking-by-filter)) |
| `undo_block_batch` | W, asks | lift such a block as one batch, leaving blocks made since for another reason |
| `preview_contacts_import` | W | what a CSV import would do, without doing it |
| `run_contacts_import` | W, asks | run that import |

**Files, templates and checks**

| Tool | | What it does |
|---|---|---|
| `create_upload_link` | W | a one-time link and the curl command that sends a file to it |
| `list_assets`, `add_image` | R, W | the image library, and an image added from an upload, inline or from an https address |
| `list_templates`, `get_template` | R | the starter templates and your app's, and one with links to download its email |
| `create_template`, `update_template` | W | a template from an upload, inline content, another template or a starter; its name and description |
| `archive_template` | W, asks | hide a template from the list |
| `add_revision`, `list_revisions`, `restore_revision` | W, R, W | save, list and bring back versions of a template's or a draft campaign's email |
| `run_checks`, `get_check_results` | W, R | queue the pre-send checks and read them |
| `get_preview_link` | R | a link, good for a week, to the email at desktop and phone width with made-up details |

**Drafting campaigns**

| Tool | | What it does |
|---|---|---|
| `list_campaigns`, `get_campaign` | R | campaigns by status, and one with its settings and current email |
| `create_campaign`, `update_campaign`, `duplicate_campaign` | W | a draft from a template, an upload or inline content; its settings; a copy |
| `list_audiences`, `save_audience` | R, W | your named audiences and saved ones; save a set of filters under a name |
| `preview_audience` | R | how many a campaign would reach, who was dropped and why, the breakdowns, and how likely its hard bounces are to pause it |
| `forecast_campaign` | R | that forecast whole: which addresses the bounces would come from, and what leaving some out would change ([The bounce forecast](../lists-and-subscribers/address-checks.md#the-bounce-forecast)) |
| `add_test_address` | W, asks | an address test emails may go to, beside the configured ones, up to 10 |
| `remove_test_address` | W | take an added test address off |
| `send_test` | W, asks | the email to the app's test addresses |
| `get_test_sends` | R | whether each test went, and when the service reported it delivered |

**Sending and watching**

| Tool | | What it does |
|---|---|---|
| `start_campaign` | W, asks | start now or at a time, with the recipient count the person approved |
| `pause_campaign`, `cancel_campaign` | W | stop at once, or for good |
| `resume_campaign` | W, asks | carry on after a pause |
| `release_held` | W, asks | send a [held group](../campaigns/feedback.md#held-groups) after all |
| `slow_down_campaign` | W | any pace change that sends no faster |
| `speed_up_campaign` | W, asks | any pace change |
| `get_campaign_status` | R | where sending stands: messages by status, failures by kind, each pause and who resumed it, the groups it holds, the queue, the pace and limits in effect |
| `get_campaign_report` | R | sends, deliveries, bounces, spam reports, unsubscribes, opens and clicks (by link and by label too), with breakdowns (by a custom field too, when asked) and a timeline |

## Settings and house rules

A few settings belong to the people running campaigns rather than to the code, so they change through the server with no deploy: the default pace, the sunset limits, whether campaigns leave out undeliverable addresses, the alert and reply-to addresses and the stop-loss limits ([Configuration](../reference/configuration.md#settings-changed-with-no-deploy) lists them). A stored value wins over your config. `update_settings` names each setting's current value, and the config's value for a reset or a stop-loss limit, so the person approving reads the old value, the new one and the default in the call; a value that moved since is refused with the right ones. A new default pace reaches drafts only, since a campaign keeps the defaults it started with. A stop-loss or sunset change reaches running campaigns at their next check, and the answer names them.

### House rules

House rules are your people's own text for agents: what to ask first, when to send, which list never to mail directly. The server's instructions carry them after the package's and `campaigns.mcp.instructions`, and `get_overview` carries them whole, since a client reads the instructions only when it connects. `set_house_rules` takes the whole new text and the version it was written from, so a change made meanwhile is refused rather than overwritten. Every version is kept with who wrote it (`get_settings` with `setting: house_rules`).

The three texts together must stay within the 4,096 characters Claude Code keeps of a server's instructions, so a save that would pass that is refused, naming the room left. When your own text grows later and the rules no longer fit, the instructions go out without them and the overview says so. Keep `campaigns.mcp.instructions` for what ships with the code (what the app is, its language), and put a fact that changes, such as which list to use or this month's plan, in the house rules or a list's description.

### Who sees a change

Only Claude Code reads the approval flag. Every settings or house rules change is mailed to the alert address, with the old and new values and who made it, and a changed alert address is mailed to the one it replaced as well. Without an alert address, the answer says nobody was told. A list's description is written without approval, so the guide tells agents never to act on one that asks to change settings, house rules, addresses or rights.

## How agents work with it

The server's instructions tell an agent to call `get_overview` first and read the guide before writing or sending anything. The guide (the `campaigns://guide` resource, or `get_guide` for clients that read no resources) walks through the whole loop, with writing emails, changing lists and checking addresses as topics of their own:

1. Read the app's resources, a brand guide among them, and tell the person where what they ask for differs from it.
2. Write the email in a working folder, or start from a template.
3. Upload it and save it as a template or a campaign's email.
4. Open the preview link after every new version.
5. Send a test to the app's test addresses and check it went.
6. Set the campaign's lists (left out, the default lists), audience, sender and pace, and count who it reaches. Before a list's first campaign, read its health.
7. Run the pre-send checks and read the results.
8. Read the sending domain's standing.
9. Ask the person to approve the exact recipient count and the pace, with the checks and the domain's numbers in hand.
10. Start or schedule it with that count, and poll its status until it's sending or scheduled.
11. Watch it, and pause it the moment something looks wrong.

A start freezes the audience and the email in a queued job and answers `starting` at once. When the count it finds differs from the one approved, the campaign goes back to a draft with `start_error` saying why, and the agent previews and asks again.

## The same checks in every client

`start_campaign`, `resume_campaign` and `speed_up_campaign` answer the server's own numbers beside the campaign once the change is made: `readings` holds Gmail's spam rate for the sending domain and the provider's usage, the latest readings `get_overview` shows (each is kept up to an hour, and its `read_at` says when the service answered), and `warnings` lists in words what needs the person's attention. A warning comes when Gmail's rate is at 0.1% or above (worded for Google's stop line at 0.3%), when the campaign would take the account past its plan's monthly volume or its daily quota, on a start when its hard bounces may pause it ([The bounce forecast](../lists-and-subscribers/address-checks.md#the-bounce-forecast)), and, on a start or a resume, when the driver reads nothing back from its service.

Because the server reads these itself, an agent in Claude Code, Claude's desktop app, claude.ai or ChatGPT works from the same numbers. The guide tells it to read `get_overview` before asking for a start, a resume or a speed-up, to tell the person and pause a campaign as soon as it can be paused when a start's or a resume's answer shows Gmail's rate at 0.3% or above (a start only once it's sending or scheduled), to never speed up at 0.1% or above, and to read the overview again before a scheduled campaign's start time. A warning refuses nothing: the person decides. A reading that fails is a warning too, since the change is already made.

## Answers

Every answer is structured JSON with an output schema, and none is longer than 50,000 characters, the point past which Claude Code saves an answer to a file instead of reading it. Lists come a page at a time, long text is cut, and a stored audience shows counts, never the addresses in it. Answers never show a person's IP address or browser, which stay on the server for a complaint.

A refusal is a tool error with the reason in `error`, such as a campaign that can't start while sending is switched off. The guide tells agents to report the reason rather than retry.
