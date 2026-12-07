<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Mozex\Campaigns\Enums\OAuthTokenKind;
use Mozex\Campaigns\Models\OAuthConnection;
use Mozex\Campaigns\OAuth\Connections;

/**
 * The chat apps people connected through the sign-in, listed and revoked on
 * the server, as tokens are. Revoking ends the connection's tokens at once;
 * the app signs in again to come back.
 */
class ConnectionsCommand extends Command
{
    protected $signature = 'campaigns:connections
        {action=list : list or revoke}
        {id? : The connection to revoke, by the id the list shows}
        {--user= : Revoke every connection of the person with this id (revoke)}';

    protected $description = 'List or revoke the chat apps people connected to the MCP server through its sign-in';

    public function handle(Connections $connections): int
    {
        return match ($this->argument('action')) {
            'list' => $this->list(),
            'revoke' => $this->revoke($connections),
            default => $this->refuse('The action is list or revoke.'),
        };
    }

    protected function list(): int
    {
        $rows = $this->live()->with('client')->orderBy('id')->get();

        if ($rows->isEmpty()) {
            $this->info('No chat app is connected.');

            return self::SUCCESS;
        }

        $this->table(['Id', 'App', 'Person', 'Connected', 'Last used'], $rows->map(fn (OAuthConnection $connection): array => [
            $connection->id,
            $connection->client->name ?? $connection->client->clientId(),
            class_basename($connection->user_type).' '.$connection->user_id,
            $connection->created_at?->toDateTimeString() ?? '',
            $connection->last_used_at?->toDateTimeString() ?? 'never',
        ])->all());

        return self::SUCCESS;
    }

    protected function revoke(Connections $connections): int
    {
        $user = trim((string) $this->option('user'));
        $id = trim((string) $this->argument('id'));

        if ($user !== '') {
            $ids = $this->live()->where('user_id', $user)->pluck('id');
            $revoked = $ids->filter(fn (int $connection): bool => $connections->revoke($connection))->count();

            $this->info("Revoked {$revoked} ".($revoked === 1 ? 'connection' : 'connections')." of the person with the id {$user}.");

            return self::SUCCESS;
        }

        if (! ctype_digit($id)) {
            return $this->refuse('Give the id of the connection to revoke, or --user with a person\'s id.');
        }

        if (! $this->live()->whereKey((int) $id)->exists() || ! $connections->revoke((int) $id)) {
            return $this->refuse("No connection with the id {$id} is active.");
        }

        $this->info("Revoked the connection {$id}.");

        return self::SUCCESS;
    }

    /**
     * The live connections: neither revoked nor run out (a connection whose
     * refresh token expired is over, though its row waits for
     * campaigns:prune).
     *
     * @return Builder<OAuthConnection>
     */
    protected function live(): Builder
    {
        return OAuthConnection::query()
            ->whereNull('revoked_at')
            ->whereHas('tokens', fn (Builder $tokens): Builder => $tokens
                ->where('kind', OAuthTokenKind::Refresh)
                ->whereNull('consumed_at')
                ->where('expires_at', '>', now()));
    }

    protected function refuse(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
    }
}
