---
title: Connecting Agents
weight: 5
---

Agents reach the package through an MCP server it adds to your app, at `/mcp/campaigns` (`CAMPAIGNS_MCP_PATH` moves it; `CAMPAIGNS_MCP_ENABLED=false` switches it off). Any MCP client can use it. It answers only to a token the package issued or to a person your app signs in and allows: tokens work with no setup, and the package's own sign-in for chat apps turns on once your user model says who may use it (an [optional extra](./optional-extras.md)).

## Tokens

A token suits a client on a machine you trust that sends a fixed header, such as Claude Code, Cursor or Codex:

```bash
php artisan campaigns:token create laptop
php artisan campaigns:token create reporting --read-only
php artisan campaigns:token list
php artisan campaigns:token revoke laptop
```

The token is printed once and stored only as a hash. A `--read-only` token sees only the tools that change nothing; any other has full rights. Revoking deletes it, and its name is free again.

When the [sign-in](#signing-people-in-from-chat-apps) is on, Claude Code needs no token: each person with an account signs in as themselves, the better choice for them. For a machine with a token, `create` also prints the command that adds the server to Claude Code with the token in its header, in your own entry for the project (`--scope local`), never in the project's committed `.mcp.json`. It's named after your app (`acme-campaigns`):

```bash
claude mcp add --transport http --scope local acme-campaigns https://your-app.example.com/mcp/campaigns --header "Authorization: Bearer <token>"
```

With `--variable=ACME_CAMPAIGNS_TOKEN`, it prints a `claude mcp add-json` command whose entry reads the token from that environment variable (`"Bearer ${ACME_CAMPAIGNS_TOKEN}"`, which Claude Code fills in when it starts), to run in a POSIX shell (Git Bash or WSL on Windows), and the `export ACME_CAMPAIGNS_TOKEN=...` line for your shell profile, so the token stays out of Claude Code's settings.

Codex reads it from an environment variable, in `~/.codex/config.toml`:

```toml
[mcp_servers.campaigns]
url = "https://your-app.example.com/mcp/campaigns"
bearer_token_env_var = "CAMPAIGNS_TOKEN"
```

Any other client takes the same address and an `Authorization: Bearer <token>` header in its own MCP settings.

## Signing people in from chat apps

Chat apps such as claude.ai, Claude's desktop app and ChatGPT can't send a fixed header; they sign a person in through OAuth. The package has its own small OAuth server for this, serving only the campaigns server: no Passport, no keys, no tables of yours. A person signs in with their account of your app, approves the connection on a page the package shows, and from then on the chat app calls the server as that person, with the rights your user model gives them.

It turns on by itself when all of these hold:

- your user model implements `HasCampaignRights` (below);
- people sign in to your app through a session guard with an Eloquent user provider: the app's default guard, or the one `CAMPAIGNS_OAUTH_GUARD` names;
- `campaigns.mcp.guards` lists `campaigns`, as it does by default;
- the links' base (`CAMPAIGNS_URL`, else `APP_URL`) is an `https` address with no path.

`CAMPAIGNS_OAUTH=false` turns it off, and `CAMPAIGNS_OAUTH=true` asks for it, with `get_overview` naming whatever is missing. The setting is read when routes are registered, so run `php artisan route:cache` again after changing it on a server that caches routes.

The person signs in on your own login page: the route named `login`, or the route name or address in `CAMPAIGNS_OAUTH_LOGIN`. An app that signs people in only through a Filament panel sets the panel's, such as `CAMPAIGNS_OAUTH_LOGIN=filament.admin.auth.login`. While no login page resolves, the sign-in's addresses answer 404 and `get_overview` says so.

### Connecting a chat app

In each app, enter the server's address exactly as `get_overview` gives it, such as `https://your-app.example.com/mcp/campaigns`. Claude compares what was entered with the address the server announces, so a different spelling of the same address fails.

- **claude.ai and Claude's desktop app:** Settings, Connectors, Add custom connector, then Connect.
- **ChatGPT:** add it as a custom connector in developer mode. ChatGPT offers write tools to custom connectors on its Business and Enterprise plans; Pro reads only.
- **Claude Code:** `claude mcp add --transport http campaigns https://your-app.example.com/mcp/campaigns`, then `/mcp` to sign in. A project's committed `.mcp.json` can hold the same entry with no header, so everyone on the project signs in as themselves.

The chat app opens the approval page in a browser. If the person isn't signed in to your app, they go to your login page first and come back to it. The page names the app asking, where approving sends them back to, the account and its rights, and warns when the code goes to a program on the person's own computer. It's shown on every sign-in.

It's the package's one page that runs under your app's `web` middleware, since it needs the person's session, and it sets its own Content-Security-Policy. A policy your app adds to every answer from outside the route's middleware must let the page's form go on to the chat app's address (its `form-action`), or the browser stops the person on their way back.

### What a connection keeps

A connection lasts while the chat app keeps refreshing it: an access token lasts an hour and a refresh token 30 days, renewed on each use. Both are stored only as hashes. The person's rights are read again on every call, so taking them away stops the connection at once, and deleting the person ends their connections. Removing a connector in the chat app may not tell your server, so the connection stays usable until its refresh token goes 30 days unused. List and end connections on the server:

```bash
php artisan campaigns:connections
php artisan campaigns:connections revoke 12
php artisan campaigns:connections revoke --user=42
```

`campaigns:prune` clears old codes, tokens and connections, and chat apps registered but never connected.

### Your own OAuth server

An app that already runs an OAuth server and wants it to sign people in to the campaigns server too, such as Passport behind laravel/mcp's `Mcp::oauthRoutes()`, sets `CAMPAIGNS_OAUTH=false` and adds its guard after the package's in `config/campaigns.php`:

```php
'mcp' => [
    // ...
    'guards' => ['campaigns', 'api'],
],
```

The guards are tried in order. Passport's guard blanks the `Authorization` header when the bearer isn't one of its tokens, so the package puts the header back before each guard. Leave the package's sign-in on instead, and the server's 401 names the package's sign-in: a chat app connected through your own server signs in again at its next refresh.

### Who may do what

Signing in isn't enough: your user model decides what each person may do, by implementing `HasCampaignRights`:

```php
use Mozex\Campaigns\Contracts\HasCampaignRights;
use Mozex\Campaigns\Enums\Rights;

class User extends Authenticatable implements HasCampaignRights
{
    public function campaignRights(): ?Rights
    {
        return match (true) {
            $this->isBanned() => null,
            $this->isAdmin() => Rights::Full,
            $this->isStaff() => Rights::Read,
            default => null,
        };
    }
}
```

`Rights::Full` reaches every tool, `Rights::Read` only the ones that change nothing. Someone whose model answers `null`, or doesn't implement the contract, is refused with a 403 before any tool is listed. The method is read once a request. A request with no valid token or sign-in gets a 401 whose `WWW-Authenticate` header points at the sign-in's documents (the package's while its sign-in is on, else laravel/mcp's), which is how a client knows to start the sign-in.

The package asks Laravel's gate nothing, so a `Gate::before()` that lets your admins do anything, or a permissions package's super-admin role, opens nothing here unless your method says so. Calling `$this->can()` inside the method runs your gate as usual, those hooks included: that's your choice to make.

The server's route runs none of your app's `web` or `api` middleware, only what you list in `campaigns.mcp.middleware` (below), so the method is the place for your account checks, as the ban above. Under the package's sign-in, a ban stops the connection at the next call; under your own OAuth server, a chat app connected before the ban can keep refreshing its token.

Once someone signs in from a chat app, the guard that knew them (`campaigns` for the package's sign-in, `api` for Passport's) becomes the request's default guard, since the tools read the default. A permissions package that picks its guard from that default then looks for a permission of that guard. With spatie/laravel-permission, whose permissions usually belong to the `web` guard, name the guard in the check:

```php
public function campaignRights(): ?Rights
{
    return match (true) {
        $this->isBanned() => null,
        $this->can('manage campaigns', 'web') => Rights::Full,
        $this->can('read campaigns', 'web') => Rights::Read,
        default => null,
    };
}
```

Under a token, the request's user is the token (`Mozex\Campaigns\Models\ApiToken`), not one of your users. The package never asks your gate anything, and nothing of yours that an MCP call runs may ask it about the request's user either: your audiences, resources and the listeners on the package's events. A gate check about the request's user (`Gate::allows()`, `@can`) runs every gate callback against the token, and one written for your own user model throws there. spatie/laravel-permission's callback does, and so does Filament Shield's super-admin callback, since a gate's `before` and `after` callbacks run for every ability. `$request->user()->can()` throws too, since a token has no `can()`. To check a user you already hold, ask `Gate::forUser($user)`.

## What agents can do

Each tool is either read-only or a write, and the rights decide which an agent sees. Eleven writes carry Claude Code's approval flag, so Claude Code asks the person before every call even when it runs without prompts: starting, resuming and speeding up a campaign, sending a test email, adding a test address, archiving a list or a template, unblocking an address, running a contacts import, changing settings and setting the house rules. Pausing and cancelling never ask, so stopping is never held up; the server's guidance still tells agents to cancel only when the person decides, since a cancelled campaign can't be resumed. The flag is a request to the client, never a check the server makes: a script that calls the server with a token gets no prompt, so keep a full token in the clients that ask, and don't let an agent call the server from code of its own with one. [The MCP Server](../agents/mcp-server.md) lists every tool.

## Your own instructions

The server tells agents how to work with it in its instructions, about 1,950 characters, and a full guide they read on demand. Add your own text after the package's: what ships with your code and doesn't change between deploys, such as what the app is and the language its emails are in.

```php
'mcp' => [
    // ...
    'instructions' => 'Acme sells running shoes in France; write every email in French. Our brand guide is the "brand" resource.',
],
```

Both together must stay under 4,096 characters, which is what Claude Code keeps, so you have room for about 2,100. The server refuses to start past that, naming the setting.

Never put a list, a count or a plan here: when the lists change on the server, every session would be told the old fact until your next deploy. Rules your people change while running campaigns ("only start campaigns on weekdays", "never mail the members list directly") are the [house rules](../agents/mcp-server.md#house-rules), which an agent changes with `set_house_rules` after the person approves the text, and which the instructions carry after yours.

## Throttling

`campaigns.mcp.middleware` runs after sign-in. Its default, `['throttle:campaigns.mcp']`, allows each token and each person 120 calls a minute, keyed by their class and id: Laravel's own `throttle` keys a signed-in user by id alone, and token 1 would share a bucket with your user 1. Past the limit, a call gets a 429. To change the limit, define the limiter again in a service provider, which boots after the package's:

```php
RateLimiter::for('campaigns.mcp', fn (Request $request): Limit => Limit::perMinute(300)
    ->by('campaigns.mcp:'.$request->user()::class.':'.$request->user()->getAuthIdentifier()));
```

A `middleware` list in your published config stands as written, so set it to `[]` for no throttle, or list the default beside your own.

## Proxies, firewalls and request size

Agents call the MCP path from servers, not browsers, and upload files under it. [Installation](./installation.md#let-services-through-to-your-app) lists what a CDN, firewall or proxy in front of the app must let through, the OAuth paths included, and the request size uploads need.
