<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Actions;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Mozex\Campaigns\Addresses\Address;
use Mozex\Campaigns\Addresses\ValidationAnswer;
use Mozex\Campaigns\Addresses\ValidationFailed;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Contracts\AddressValidator;
use Mozex\Campaigns\Enums\AddressValidation;
use Mozex\Campaigns\Enums\CampaignStatus;
use Mozex\Campaigns\Enums\ValidationFailure;
use Mozex\Campaigns\Models\Campaign;
use Mozex\Campaigns\Models\Subscriber;
use Mozex\Campaigns\Models\ValidationRun;
use Mozex\Campaigns\Sending\SendFailed;
use Mozex\Campaigns\Support\DatabaseErrors;
use PDOException;
use stdClass;
use Throwable;

/**
 * Asks the validation service about the people of the oldest open run, one
 * at a time in the order of their ids, for as long as it is given. The
 * schedule calls it each minute rather than a queued job: the campaigns
 * queue's workers send the mail, and a run stopped anywhere goes on at the
 * next.
 *
 * Every question may cost money, so each person is claimed first, as asked
 * and never answered, in the transaction that counts them against the
 * approved number: a process killed before the answer was written never asks
 * about them again. Only a service that took no question gives the claim
 * back. Who opted out, was blocked or changed their address since the run
 * was approved is passed over, and so is a row whose address a query
 * changed, which no check has read yet: its answer would be kept for the
 * address before it, and lost.
 */
class AskValidatorAction
{
    /**
     * People read at a time.
     */
    protected const CHUNK = 50;

    /**
     * Subscribers they are looked for among at a time: asked over the whole
     * table, MySQL works out who may be mailed for everyone first, which
     * takes seconds at each step.
     */
    protected const SPAN = 5000;

    /**
     * Questions in a row with no answer that end a run. Each ends the turn,
     * so a service that is down has that many minutes to come back, and one
     * that may have charged is never asked in a loop.
     */
    public const MOST_FAILURES = 10;

    /**
     * What a failure's own words are cut to.
     */
    protected const WHY_LENGTH = 400;

    /**
     * Tries at writing an answer that is paid for, past other writers' locks.
     */
    protected const WRITES = 5;

    /**
     * Returns the run it worked on and how many people it asked about, or
     * null when none is open or a campaign is starting, whose freeze holds
     * its recipients' rows until it ends.
     *
     * @return ?array{run: ValidationRun, asked: int}
     *
     * @throws CampaignsException for a database error, with no address in it
     */
    public function execute(AddressValidator $validator, float $seconds): ?array
    {
        $run = ValidationRun::query()->open()->orderBy('id')->first();

        if ($run === null || Campaign::query()->where('status', CampaignStatus::Starting)->exists()) {
            return null;
        }

        $before = $run->asked;

        try {
            $this->work($run, $validator, microtime(true) + $seconds);
        } catch (PDOException $exception) {
            // Two writers meeting is nobody's fault, and the next turn goes
            // on from here.
            if (! DatabaseErrors::isConcurrency($exception)) {
                throw DatabaseErrors::scrub('asking about addresses', $exception);
            }
        }

        $run->refresh();

        return ['run' => $run, 'asked' => max(0, $run->asked - $before)];
    }

    protected function work(ValidationRun $run, AddressValidator $validator, float $until): void
    {
        while (true) {
            $people = $run->asked < $run->people ? $this->next($run, $until) : [];

            if ($people === []) {
                $run->finish();
            }

            if ($people === null || $people === []) {
                return;
            }

            foreach ($people as $person) {
                // As many as were approved, however many more came since.
                if ($run->asked >= $run->people) {
                    break;
                }

                if (microtime(true) >= $until || ! $this->askAbout($run, $person, $validator)) {
                    return;
                }
            }
        }
    }

    /**
     * The next people to ask about, none once the run has read everyone, or
     * null when the turn ends first: its time is up, or they can't be read,
     * which ends the run, since a part of its audience is gone or the app's
     * own one breaks, as it would at every turn.
     *
     * @return ?list<stdClass>
     */
    protected function next(ValidationRun $run, float $until): ?array
    {
        try {
            while ($run->last_id < $run->max_id) {
                $to = min($run->max_id, (int) (Subscriber::query()->where('id', '>', $run->last_id)->orderBy('id')->offset(static::SPAN - 1)->limit(1)->value('id') ?? $run->max_id));
                $people = $this->among($run, $to);

                if ($people !== []) {
                    return $people;
                }

                // Nobody there, and nobody will be: kept, so no later turn
                // looks again.
                ValidationRun::query()->open()->whereKey($run->id)->where('last_id', '<', $to)->update(['last_id' => $to]);
                $run->last_id = $to;

                if (microtime(true) >= $until) {
                    return null;
                }
            }

            return [];
        } catch (CampaignsException $exception) {
            $this->stop($run, $exception->getMessage());
        } catch (Throwable $exception) {
            if ($exception instanceof PDOException) {
                if (DatabaseErrors::isConcurrency($exception)) {
                    throw $exception;
                }

                $exception = DatabaseErrors::scrub('reading whom to ask about', $exception);
            }

            $this->stop($run, 'The people it is about couldn\'t be read ('.class_basename($exception).').');
        }

        return null;
    }

    /**
     * The next people up to this id, only those whose address was read
     * before the approval: a later date means another address, which nobody
     * approved asking about, or other rules.
     *
     * @return list<stdClass>
     */
    protected function among(ValidationRun $run, int $to): array
    {
        /** @var list<stdClass> */
        return ValidationRun::askableIn($run->audience ?? throw CampaignsException::unknownValidationRun())
            ->where('id', '>', $run->last_id)
            ->where('id', '<=', $to)
            ->where('address_checked_at', '<=', $run->created_at)
            ->orderBy('id')
            ->limit(static::CHUNK)
            ->toBase()
            ->get(['id', 'email', 'address_checksum'])
            ->all();
    }

    /**
     * Asks about one person. Returns whether to go on to the next.
     */
    protected function askAbout(ValidationRun $run, stdClass $person, AddressValidator $validator): bool
    {
        $at = now()->format('Y-m-d H:i:s');
        $claimed = $this->claim($run, $person, $at);
        $run->refresh();

        if ($claimed !== true) {
            return $claimed === false;
        }

        try {
            $answer = $validator->validate((string) $person->email);
        } catch (ValidationFailed $failed) {
            $this->unanswered($run, $person, $at, $failed);

            return false;
        } catch (Throwable $exception) {
            // An app's own class may throw anything, and its message may
            // hold the address.
            $this->unanswered($run, $person, $at, new ValidationFailed(ValidationFailure::Unclear, 'The validator failed ('.class_basename($exception).').'));

            return false;
        }

        $this->insist(function () use ($run, $person, $at, $answer): void {
            $this->claimOf($person, $at)->update([
                'validation' => $answer->result->value,
                'validation_reasons' => json_encode($answer->reasons),
                'validated_at' => now()->format('Y-m-d H:i:s'),
            ]);

            ValidationRun::query()->whereKey($run->id)->where('failures', '>', 0)->update(['failures' => 0]);
        });

        return true;
    }

    /**
     * Marks the person as asked and never answered, and counts them, in one
     * transaction: true once they are claimed, false for someone to pass
     * over, and null when the run ended meanwhile.
     */
    protected function claim(ValidationRun $run, stdClass $person, string $at): ?bool
    {
        return $run->getConnection()->transaction(function () use ($run, $person, $at): ?bool {
            $row = fn (): Builder => ValidationRun::query()->whereKey($run->id);

            // First, so a run cancelled a moment ago asks about nobody else.
            if ($row()->open()->whereColumn('asked', '<', 'people')->increment('asked', 1, ['last_id' => $person->id]) !== 1) {
                return null;
            }

            $claimed = Address::parse((string) $person->email)->checksum() === (int) $person->address_checksum && Subscriber::query()->toBase()
                ->where('id', $person->id)
                ->where('email', $person->email)
                ->where('address_checksum', $person->address_checksum)
                ->whereNull('opted_out_at')
                ->whereNull('blocked_at')
                ->where(fn (QueryBuilder $query): QueryBuilder => $query->whereNull('validation_checksum')->orWhere('validation_checksum', '!=', $person->address_checksum))
                ->update([
                    'validation' => AddressValidation::Unknown->value,
                    'validation_reasons' => json_encode([ValidationAnswer::NO_ANSWER]),
                    'validation_checksum' => $person->address_checksum,
                    'validated_at' => $at,
                ]) === 1;

            if (! $claimed) {
                $row()->decrement('asked');
            }

            return $claimed;
        });
    }

    /**
     * The person's row while it still holds this claim: not once they left,
     * or changed their address.
     */
    protected function claimOf(stdClass $person, string $at): QueryBuilder
    {
        return Subscriber::query()->toBase()
            ->where('id', $person->id)
            ->where('email', $person->email)
            ->where('validation', AddressValidation::Unknown->value)
            ->where('validation_checksum', $person->address_checksum)
            ->where('validated_at', $at);
    }

    /**
     * Keeps the claim of someone the service may have been asked about, and
     * gives it back where it took no question. Ends the run when the service
     * refuses the account, or after MOST_FAILURES of the others in a row.
     */
    protected function unanswered(ValidationRun $run, stdClass $person, string $at, ValidationFailed $failed): void
    {
        $this->insist(fn () => $run->getConnection()->transaction(function () use ($run, $person, $at, $failed): void {
            $row = ValidationRun::query()->whereKey($run->id);
            $row->clone()->increment('failures');

            if ($failed->failure !== ValidationFailure::Unclear) {
                $this->claimOf($person, $at)->update(Subscriber::UNVALIDATED);
                $row->clone()->decrement('asked', 1, ['last_id' => $person->id - 1]);
            }
        }));

        $run->refresh();
        // An app's own class words it, and may have quoted the service or
        // the address of the request, which holds the person's encoded.
        $email = (string) $person->email;
        $why = SendFailed::scrub(str_ireplace([$email, rawurlencode($email), urlencode($email)], '[address]', $failed->getMessage()), static::WHY_LENGTH);

        if ($failed->failure === ValidationFailure::Refused) {
            $this->stop($run, $why);
        } elseif ($run->failures >= static::MOST_FAILURES) {
            $this->stop($run, "{$run->failures} questions in a row brought no answer. The last one: {$why}");
        }
    }

    /**
     * Ends the run with why, for the tool's next answer and the app's error
     * tracker: nobody reads what a scheduled command prints.
     */
    protected function stop(ValidationRun $run, string $error): void
    {
        if ($run->finish($error)) {
            report(CampaignsException::validationStopped($error));
        }
    }

    /**
     * Writes what was paid for, again when another writer's lock got in the
     * way of it.
     *
     * @param  Closure(): mixed  $write
     */
    protected function insist(Closure $write): void
    {
        for ($try = 1; ; $try++) {
            try {
                $write();

                return;
            } catch (PDOException $exception) {
                if ($try >= static::WRITES || ! DatabaseErrors::isConcurrency($exception)) {
                    throw $exception;
                }

                usleep(200_000);
            }
        }
    }
}
