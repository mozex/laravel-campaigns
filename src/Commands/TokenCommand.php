<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Mozex\Campaigns\Actions\CreateApiTokenAction;
use Mozex\Campaigns\Actions\RevokeApiTokenAction;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Enums\Rights;
use Mozex\Campaigns\Models\ApiToken;
use Mozex\Campaigns\Support\Links;

/**
 * Tokens for the MCP server, made, listed and revoked on the server itself,
 * so a token never travels through a chat: it is printed once, here.
 */
class TokenCommand extends Command
{
    protected $signature = 'campaigns:token
        {action : create, list or revoke}
        {name? : The token\'s name, one per machine (create and revoke)}
        {--read-only : Make a token that can only read (create)}
        {--variable= : Print the Claude Code entry reading the token from this environment variable (create)}';

    protected $description = 'Create, list or revoke the tokens agents sign in to the MCP server with';

    public function handle(CreateApiTokenAction $create, RevokeApiTokenAction $revoke): int
    {
        return match ($this->argument('action')) {
            'create' => $this->create($create),
            'list' => $this->list(),
            'revoke' => $this->revoke($revoke),
            default => $this->refuse('The action is create, list or revoke.'),
        };
    }

    protected function create(CreateApiTokenAction $create): int
    {
        $name = $this->name();

        if ($name === null) {
            return $this->refuse('Give the token a name, such as the machine it will live on.');
        }

        if ($this->variable() === null) {
            return $this->refuse('The variable\'s name takes letters, digits and underscores, starting with a letter or underscore.');
        }

        $rights = $this->option('read-only') ? Rights::Read : Rights::Full;

        try {
            [, $token] = $create->execute($name, $rights);
        } catch (CampaignsException $exception) {
            return $this->refuse($exception->getMessage());
        }

        $this->info("Created the token \"{$name}\" with {$rights->value} rights. It is shown only this once:");
        $this->line($token);

        $server = Links::mcpServer();

        if ($server === null) {
            $this->line('The MCP server is switched off (campaigns.mcp.enabled).');

            return self::SUCCESS;
        }

        $this->line("Send it to {$server} as \"Authorization: Bearer <token>\".");
        $this->claudeCode($server, $token);

        return self::SUCCESS;
    }

    /**
     * Claude Code's command adding the server with the token in its header,
     * in the person's own local entry for this project: the committed
     * .mcp.json stays without a header, for the sign-in. The token's form
     * works in any shell. With --variable, the entry reads the token from
     * that environment variable (Claude Code expands it when it starts), as
     * JSON a POSIX shell's single quotes keep whole, and the variable's
     * export line is printed.
     */
    protected function claudeCode(string $server, string $token): void
    {
        $variable = (string) $this->variable();
        $name = Str::slug((string) config('app.name'));
        $name = ($name === '' ? '' : $name.'-').'campaigns';

        $this->newLine();

        if ($variable === '') {
            $this->line('For Claude Code, run in your project:');
            $this->line("claude mcp add --transport http --scope local {$name} {$server} --header \"Authorization: Bearer {$token}\"");

            return;
        }

        $entry = json_encode([
            'type' => 'http',
            'url' => $server,
            'headers' => ['Authorization' => 'Bearer ${'.$variable.'}'],
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        $this->line('For Claude Code, run in your project from a POSIX shell (Git Bash or WSL on Windows):');
        $this->line("claude mcp add-json {$name} '{$entry}' --scope local");
        $this->line('and set the variable where Claude Code starts, such as in your shell profile:');
        $this->line("export {$variable}={$token}");
    }

    protected function list(): int
    {
        $tokens = ApiToken::query()->orderBy('name')->get();

        if ($tokens->isEmpty()) {
            $this->info('There are no tokens.');

            return self::SUCCESS;
        }

        $this->table(['Name', 'Rights', 'Last used', 'Created'], $tokens->map(fn (ApiToken $token): array => [
            $token->name,
            $token->rights->value,
            $token->last_used_at?->toDateTimeString() ?? 'never',
            $token->created_at?->toDateTimeString() ?? '',
        ])->all());

        return self::SUCCESS;
    }

    protected function revoke(RevokeApiTokenAction $revoke): int
    {
        $name = $this->name();

        if ($name === null) {
            return $this->refuse('Name the token to revoke.');
        }

        if (! $revoke->execute($name)) {
            return $this->refuse("No token is named \"{$name}\".");
        }

        $this->info("Revoked the token \"{$name}\".");

        return self::SUCCESS;
    }

    /**
     * The --variable name, '' when not given, null when it can't be one.
     */
    protected function variable(): ?string
    {
        $variable = $this->option('variable');
        $variable = is_string($variable) ? trim($variable) : '';

        return $variable === '' || preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $variable) === 1 ? $variable : null;
    }

    protected function name(): ?string
    {
        $name = trim((string) $this->argument('name'));

        return $name === '' ? null : $name;
    }

    protected function refuse(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
    }
}
