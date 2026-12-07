<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Listeners;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\Eloquent\Model;
use Mozex\Campaigns\Models\OAuthConnection;
use Mozex\Campaigns\OAuth\Connections;
use Throwable;

/**
 * Ends the chat-app connections of a person the app deletes, listened for
 * on the sign-in guard's user model by event name, so the model isn't
 * booted for it. It never breaks the app's delete: the work runs in its own
 * savepoint and a failure is reported, except a deadlock inside the app's
 * transaction, which has already ended that transaction.
 */
class RevokeDeletedPersonConnections
{
    public function __construct(protected Connections $connections) {}

    public function handle(Model $person): void
    {
        // The identifier connections store (People::key()), which a model
        // may take from a column other than its key.
        $key = $person instanceof Authenticatable ? $person->getAuthIdentifier() : $person->getKey();

        if (! is_scalar($key)) {
            return;
        }

        $connection = (new OAuthConnection)->getConnection();
        $insideTransaction = $connection->transactionLevel() > 0;

        try {
            $connection->transaction(fn (): int => $this->connections->revokeFor($person::class, (string) $key));
        } catch (DeadlockException $exception) {
            if ($insideTransaction) {
                throw $exception;
            }

            report($exception);
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
