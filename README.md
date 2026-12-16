[![Laravel Campaigns](https://raw.githubusercontent.com/mozex/laravel-campaigns/main/art/banner.png)](https://mozex.dev/docs/laravel-campaigns)

# Laravel Campaigns

[![Latest Version on Packagist](https://img.shields.io/packagist/v/mozex/laravel-campaigns.svg?style=flat-square)](https://packagist.org/packages/mozex/laravel-campaigns)
[![GitHub Checks Workflow Status](https://img.shields.io/github/actions/workflow/status/mozex/laravel-campaigns/checks.yml?branch=main&label=checks&style=flat-square)](https://github.com/mozex/laravel-campaigns/actions/workflows/checks.yml)
[![Docs](https://img.shields.io/badge/docs-mozex.dev-10B981?style=flat-square)](https://mozex.dev/docs/laravel-campaigns/v1)
[![License](https://img.shields.io/github/license/mozex/laravel-campaigns.svg?style=flat-square)](https://packagist.org/packages/mozex/laravel-campaigns)
[![Total Downloads](https://img.shields.io/packagist/dt/mozex/laravel-campaigns.svg?style=flat-square)](https://packagist.org/packages/mozex/laravel-campaigns)

Laravel Campaigns runs your email marketing inside your own Laravel app, and AI agents operate it. The app keeps the lists, in step with your own users, records every subscribe and unsubscribe with its source and basis, and sends each campaign from its own queue, one email at a time, at the pace you set. Emails leave through a driver: Mailgun, Amazon SES and any SMTP server are built in, and another service needs a class of your own. The agents can be any AI app that speaks MCP (Claude Code, Claude's desktop app, ChatGPT, Cursor, Codex): they connect to the MCP server the package adds to your app, then draft, preview, test, start and watch campaigns without database access. Addresses that hard-bounce, report spam or unsubscribe stop getting mail on their own.

> **[Read the full documentation at mozex.dev](https://mozex.dev/docs/laravel-campaigns/v1)**: searchable docs, version requirements, detailed changelog, and more.

## Table of Contents

- [Introduction](https://mozex.dev/docs/laravel-campaigns/v1)
- Getting Started
  - [Installation](https://mozex.dev/docs/laravel-campaigns/v1/getting-started/installation)
  - [Mailgun](https://mozex.dev/docs/laravel-campaigns/v1/getting-started/mailgun)
  - [SMTP](https://mozex.dev/docs/laravel-campaigns/v1/getting-started/smtp)
  - [Amazon SES](https://mozex.dev/docs/laravel-campaigns/v1/getting-started/ses)
  - [Connecting Agents](https://mozex.dev/docs/laravel-campaigns/v1/getting-started/connecting-agents)
  - [Optional Extras](https://mozex.dev/docs/laravel-campaigns/v1/getting-started/optional-extras)
- Lists and Subscribers
  - [Dynamic Lists](https://mozex.dev/docs/laravel-campaigns/v1/lists-and-subscribers/dynamic-lists)
  - [Subscriptions and Consent](https://mozex.dev/docs/laravel-campaigns/v1/lists-and-subscribers/subscriptions)
  - [Imports](https://mozex.dev/docs/laravel-campaigns/v1/lists-and-subscribers/imports)
  - [Engagement and the Sunset](https://mozex.dev/docs/laravel-campaigns/v1/lists-and-subscribers/engagement)
  - [Address Checks](https://mozex.dev/docs/laravel-campaigns/v1/lists-and-subscribers/address-checks)
- Campaigns
  - [Emails and Templates](https://mozex.dev/docs/laravel-campaigns/v1/campaigns/emails)
  - [Audiences](https://mozex.dev/docs/laravel-campaigns/v1/campaigns/audiences)
  - [Sending and Pace](https://mozex.dev/docs/laravel-campaigns/v1/campaigns/sending)
  - [Feedback and the Stop-Loss](https://mozex.dev/docs/laravel-campaigns/v1/campaigns/feedback)
  - [Opens and Clicks](https://mozex.dev/docs/laravel-campaigns/v1/campaigns/tracking)
- Agents
  - [The MCP Server](https://mozex.dev/docs/laravel-campaigns/v1/agents/mcp-server)
  - [Giving Agents Your Data](https://mozex.dev/docs/laravel-campaigns/v1/agents/your-data)
- Reference
  - [Configuration](https://mozex.dev/docs/laravel-campaigns/v1/reference/configuration)
  - [Commands](https://mozex.dev/docs/laravel-campaigns/v1/reference/commands)
  - [Events](https://mozex.dev/docs/laravel-campaigns/v1/reference/events)
  - [Testing Your App](https://mozex.dev/docs/laravel-campaigns/v1/reference/testing)
  - [Drivers](https://mozex.dev/docs/laravel-campaigns/v1/reference/drivers)
  - [Privacy and Security](https://mozex.dev/docs/laravel-campaigns/v1/reference/privacy-and-security)
- [AI Integration](https://mozex.dev/docs/laravel-campaigns/v1/ai-integration)

## Support This Project

I maintain this package along with [several other open-source PHP packages](https://mozex.dev/docs) used by thousands of developers every day.

If my packages save you time or help your business, consider supporting my work. Your support lets me keep these packages updated, respond to issues quickly, and ship new features.

[![Sponsor on GitHub](https://img.shields.io/badge/Sponsor_on_GitHub-EA4AAA?style=for-the-badge&logo=githubsponsors&logoColor=white)](https://github.com/sponsors/mozex) [![Buy me a coffee](https://img.shields.io/badge/Buy_me_a_coffee-FFDD00?style=for-the-badge&logo=buymeacoffee&logoColor=black)](https://buymeacoffee.com/mozex)

Business sponsors get logo placement in package READMEs. [**See sponsorship tiers →**](https://github.com/sponsors/mozex)

## What You Get

**Agents do the work, you approve it.** An MCP server with 60 tools lets an agent write, upload, preview and test an email, count its audience, and start, pace, pause and report on a campaign. Read-only and full tokens, or the package's own sign-in for chat apps such as claude.ai and ChatGPT with the rights one method on your user model gives, decide who can do what, and the risky calls (starting, resuming or speeding up a campaign, releasing a held group, a test email, adding a test address, archiving a list or template, unblocking an address, blocking people by filter or undoing it, asking for an address check or a paid validation, running an import, changing settings or house rules) ask the person first in Claude Code.

**Fewer deploys.** The default pace, the sunset limits, whether to leave out undeliverable addresses, the alert and reply-to addresses and the stop-loss limits change through the server with no deploy, each version kept with who changed it and mailed to the alert address. So do your house rules, your people's own instructions to every agent session.

**Lists that are your users.** A dynamic list follows one of your models, so sign-ups, address changes, bans and deletions reach it as they happen. Static lists hold everyone else: newsletter sign-ups, imports from another service. Mark the lists your newsletters usually reach as default lists, and a campaign that names no lists goes to them, while a list made for one occasion gets only the campaigns that name it. Each list shows who joined it in the last 30 days and from where, and which campaign last used it.

**Consent you can prove.** Every subscribe, opt-out, block and confirmation is an append-only record with its source and basis. One unsubscribe stops all your marketing to that person, and only the person can undo it.

**Sending that warms up.** Each campaign starts small (100 emails on day one by default), grows each day, and goes out a few emails a minute from your own queue: the addresses mail has reached first, everyone else spread evenly once the first day is done, mailbox providers in proportion.

**Addresses checked before you send.** A daily check finds the addresses no mail can reach (a closed company's domain, `gmal.com`, a name Gmail gives nobody) without mailing anyone, and campaigns leave them out. Several spellings of one Gmail address get one email, and one unsubscribe stops them all.

**Feedback that acts.** Each driver reads back what its service reports, Mailgun through its webhooks and logs, Amazon SES through its events on EventBridge: a hard bounce or spam report blocks the address, an unsubscribe opts the person out. An SMTP server tells the sender only what it refuses on the spot, and the server says so to every agent. A stop-loss pauses a campaign, or a whole sending domain, past its bounce, complaint or unsubscribe limits, and emails you. A group of addresses bouncing well above its estimate, such as one mailbox provider's unchecked addresses, is held on its own while the rest keep sending.

**The same checks in every client.** The server reads how much of your provider's plan or quota the account has used, and, with a Google service account key, the sending domain's Gmail spam rate from Postmaster Tools. An agent sees both before it asks you to start a campaign, and again in the answer to every start, resume and speed-up, whichever AI app it runs in.

**Opens and clicks on every driver.** Your app serves each email's open pixel and the redirects behind its links, so tracking works the same whichever service sends. Apple's privacy prefetch, link scanners and anything that opens an email the second it arrives count as machines, never as a person reading. The report counts the people who clicked each link, so a link Gmail fetches again after a click still counts as one person. Name a link in the email (`data-campaigns-label="speed"`), and the people who clicked it can be the audience of your next campaign.

**The pages every email needs.** One-click unsubscribe for mail apps, an unsubscribe page, double opt-in confirmation and a web version, each link holding a token that's stored only as a hash.

**Your coding agent knows it too.** The package ships a [Laravel Boost](https://laravel.com/docs/boost) guideline and skill, so the agent that writes your app's code knows the rules for wiring in lists, sign-up forms, imports and audiences.

## Installation

> **Requires [PHP 8.2+](https://php.net/releases/)** - see [all version requirements](https://mozex.dev/docs/laravel-campaigns/v1/requirements)

```bash
composer require mozex/laravel-campaigns
```

Then run the install command. It publishes a short config file and the migrations, which you run with `php artisan migrate`, adds the package's settings to `.env.example`, and with Laravel Boost adds the package's guideline and skill. Run it again after updating to a version that adds a migration: it publishes only the new ones, beside the first wherever your app keeps it.

```bash
php artisan campaigns:install
```

## Quick Start

Send from a domain kept for marketing, such as `news.example.com`, set up at your provider with SPF, DKIM and a DMARC record. With Mailgun, the default driver, the package writes its `campaigns` mailer from three settings. Point the domain's webhooks in Mailgun at `https://your-app.example.com/campaigns/webhooks/mailgun` (`php artisan campaigns:webhooks --create` adds them, asking for an Admin or Developer API key at a hidden prompt), so bounces, spam reports and unsubscribes come back, and set the sender:

```dotenv
CAMPAIGNS_MAILGUN_DOMAIN=news.example.com
CAMPAIGNS_MAILGUN_SECRET=your-sending-key
CAMPAIGNS_MAILGUN_ENDPOINT=api.mailgun.net
MAILGUN_WEBHOOK_SIGNING_KEY=your-webhook-signing-key
CAMPAIGNS_FROM_ADDRESS=hello@news.example.com
CAMPAIGNS_FROM_NAME="Example"
CAMPAIGNS_POSTAL_ADDRESS="Example Ltd, 1 Main Street, Springfield"
CAMPAIGNS_PRIVACY_URL=https://example.com/privacy
CAMPAIGNS_TEST_ADDRESSES=you@example.com
```

Amazon SES and SMTP servers take other settings and bring feedback back their own way: see [Amazon SES](https://mozex.dev/docs/laravel-campaigns/v1/getting-started/ses) and [SMTP](https://mozex.dev/docs/laravel-campaigns/v1/getting-started/smtp).

Turn your user accounts into a list with the package's own list source, which joins each account once its address is confirmed (when the model implements `MustVerifyEmail`) and keeps its address and name in step:

```php
// config/campaigns.php
'list_sources' => ['accounts' => Mozex\Campaigns\Lists\AccountList::class],
```

A rule of your own, such as a ban, goes in a class extending it, and any other model takes a list source of its own ([Dynamic Lists](https://mozex.dev/docs/laravel-campaigns/v1/lists-and-subscribers/dynamic-lists)). Add `use Mozex\Campaigns\Concerns\HasCampaignSubscriber;` to the `User` model, then bring in the accounts you already have (a dry run first, then with `--force`) and make a token for your agent:

```bash
php artisan campaigns:sync-list accounts
php artisan campaigns:sync-list accounts --force
php artisan campaigns:token create laptop
```

The token command prints the `claude mcp add` line that adds the server to Claude Code with the token; other MCP clients take the same address and an `Authorization: Bearer` header. Run `php artisan storage:link` (email images go on the `public` disk by default, so `APP_URL` must be https), a worker for the `campaigns` queue and the scheduler, then set `CAMPAIGNS_ENABLED=true` and ask your agent to copy the starter template into one of your own and send you a test of it. Once the test arrives, `get_test_sends` shows `delivered_at` when Mailgun's delivery event has reached your app, which proves the webhooks work. After each deploy, `php artisan campaigns:check` on the server reads the mailer, queue, scheduler, cache store, migrations and routes, and exits non-zero when something a campaign needs is missing.

The [installation guide](https://mozex.dev/docs/laravel-campaigns/v1/getting-started/installation) walks through every required step in order, for any provider, host and CDN, and [Optional Extras](https://mozex.dev/docs/laravel-campaigns/v1/getting-started/optional-extras) covers what you can add after: Gmail's spam rate, your plan's volume, OAuth sign-in for chat apps and the rest.

## Resources

Visit the [documentation site](https://mozex.dev/docs/laravel-campaigns/v1) for searchable docs auto-updated from this repository.

- **[AI Integration](https://mozex.dev/docs/laravel-campaigns/v1/ai-integration)**: Use this package with AI coding assistants via Context7 and Laravel Boost
- **[Requirements](https://mozex.dev/docs/laravel-campaigns/v1/requirements)**: PHP, Laravel, and dependency versions
- **[Changelog](https://mozex.dev/docs/laravel-campaigns/v1/changelog)**: Release history with linked pull requests and diffs
- **[Contributing](https://mozex.dev/docs/laravel-campaigns/v1/contributing)**: Development setup, code quality, and PR guidelines
- **[Questions & Issues](https://mozex.dev/docs/laravel-campaigns/v1/questions-and-issues)**: Bug reports, feature requests, and help
- **[Security](mailto:hello@mozex.dev)**: Report vulnerabilities directly via email

## License

The MIT License (MIT). Please see [License File](LICENSE.md) for more information.
