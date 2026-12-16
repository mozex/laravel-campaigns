<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Actions;

use Illuminate\Database\Eloquent\Builder;
use Mozex\Campaigns\Addresses\AddressScope;
use Mozex\Campaigns\Addresses\ValidationAnswer;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Contracts\AddressValidator;
use Mozex\Campaigns\Enums\AddressState;
use Mozex\Campaigns\Enums\AddressValidation;
use Mozex\Campaigns\Models\Subscriber;
use Mozex\Campaigns\Models\ValidationRun;
use Mozex\Campaigns\Sending\Drivers\DriverManager;
use Mozex\Campaigns\Support\Stubs;
use Throwable;

/**
 * Approves asking a paid validation service about people's addresses
 * (campaigns.addresses.validation), by lists, a saved audience or filters:
 * only the unknown and the risky, only where an answer can move the verdict,
 * and nobody asked about before. It asks nothing itself: the schedule's
 * AskValidatorAction does, from the row this writes.
 *
 * The count and what it costs are approved first, and the run is refused
 * when it reads another number, as a campaign's start is. One run is open at
 * a time, so no two approvals count the same people.
 */
class ValidateAddressesAction
{
    public function __construct(protected DriverManager $drivers) {}

    /**
     * What a run over the people would ask, and what earlier ones were
     * answered: how many people and at what estimated cost, them by verdict,
     * how many no check has read (who aren't asked about yet), and the
     * answers kept for the people in the scope.
     *
     * @return array{people: int, by_verdict: array{unknown: int, risky: int}, cost: ?float, unchecked: int, answers: array<string, int>}
     *
     * @throws CampaignsException when nobody can be asked, or a part of the scope can't be read
     */
    public function preview(AddressScope $scope): array
    {
        $this->ready();
        $stored = $scope->copy();
        $counts = static::count($stored);

        return [
            'people' => array_sum($counts),
            'by_verdict' => $counts,
            'cost' => static::cost(array_sum($counts)),
            'unchecked' => AddressScope::copied($stored)->whereNull('opted_out_at')->whereNull('blocked_at')->whereNull('address_checked_at')->count(),
            'answers' => static::answers($stored),
        ];
    }

    /**
     * Writes the approval down once the people are the number approved.
     *
     * @param  ?string  $by  who approved it
     *
     * @throws CampaignsException when nobody can be asked or is left to ask about, the count differs, or a run is still open
     */
    public function execute(AddressScope $scope, int $approved, ?string $by = null): ValidationRun
    {
        $this->ready();

        $open = ValidationRun::query()->open()->first();

        if ($open !== null) {
            throw CampaignsException::validationRunning($open->id, $open->asked, $open->people);
        }

        $stored = $scope->copy();
        // Before the count, so whoever joins in between is left out of both.
        $max = (int) Subscriber::query()->max('id');
        $people = array_sum(static::count($stored, $max));

        if ($people === 0) {
            throw CampaignsException::nobodyToValidate();
        }

        if ($people !== $approved) {
            throw CampaignsException::validationCountChanged($approved, $people);
        }

        return ValidationRun::query()->create([
            'by' => $by === null ? null : mb_substr($by, 0, 125),
            'audience' => $stored,
            'people' => $people,
            'cost' => static::cost($people),
            'max_id' => $max,
        ])->refresh();
    }

    /**
     * Stops a run from asking about anyone further; what it asked is paid
     * for and kept. Returns whether it was still open.
     */
    public function cancel(ValidationRun $run): bool
    {
        $cancelled = ValidationRun::query()->open()->whereKey($run->id)->update(['cancelled_at' => now(), 'audience' => null, 'updated_at' => now()]) === 1;
        $run->refresh();

        return $cancelled;
    }

    /**
     * What asking about so many people costs, by
     * campaigns.addresses.validation.price_per_100, or null without one.
     */
    public static function cost(int $people): ?float
    {
        $price = config('campaigns.addresses.validation.price_per_100');

        return is_numeric($price) && $price >= 0 ? round($people / 100 * (float) $price, 2) : null;
    }

    /**
     * The service, ready to be asked.
     *
     * @throws CampaignsException when none is set, it lacks a setting, or the app hasn't migrated
     */
    protected function ready(): AddressValidator
    {
        $validator = $this->drivers->validator() ?? throw CampaignsException::validationOff();

        try {
            $missing = $validator->missingSetup();
        } catch (Throwable $exception) {
            throw CampaignsException::validatorFailed($exception);
        }

        return match (true) {
            $missing !== null => throw CampaignsException::validationNotSetUp($missing),
            ! Stubs::ran('1.2', (new Subscriber)->getConnection()) => throw CampaignsException::validationNeedsMigration(),
            default => $validator,
        };
    }

    /**
     * The people to ask about, by verdict, in one query, since working out
     * who may be mailed takes most of it.
     *
     * @param  array{lists: list<int>, audience: ?array<string, mixed>, saved_filters?: ?array<string, mixed>}  $stored
     * @return array{unknown: int, risky: int}
     */
    protected static function count(array $stored, ?int $max = null): array
    {
        $query = ValidationRun::askableIn($stored);
        $query->when($max !== null, fn (Builder $query): Builder => $query->where($query->qualifyColumn('id'), '<=', $max));
        $state = $query->getQuery()->getGrammar()->wrap($query->qualifyColumn('address_state'));

        // Whatever makes an askable person risky is in how their address is
        // spelled (Verdicts::whereAskable()).
        $totals = $query->toBase()->selectRaw(
            "count(*) as people, coalesce(sum(case when {$state} in (?, ?) then 1 else 0 end), 0) as risky",
            [AddressState::Warn->value, AddressState::Fail->value],
        )->first();

        $risky = (int) ($totals->risky ?? 0);

        return ['unknown' => (int) ($totals->people ?? 0) - $risky, 'risky' => $risky];
    }

    /**
     * The answers kept for the addresses the people have now, those that
     * never came counted apart.
     *
     * @param  array{lists: list<int>, audience: ?array<string, mixed>, saved_filters?: ?array<string, mixed>}  $stored
     * @return array<string, int>
     */
    protected static function answers(array $stored): array
    {
        $answers = [...array_fill_keys(array_column(AddressValidation::cases(), 'value'), 0), ValidationAnswer::NO_ANSWER => 0];
        $query = AddressScope::copied($stored);

        $kept = fn (): Builder => (clone $query)->whereNotNull('validation')->whereColumn($query->qualifyColumn('validation_checksum'), $query->qualifyColumn('address_checksum'));

        foreach ($kept()->toBase()->groupBy('validation')->selectRaw('validation, count(*) as people')->get() as $row) {
            $answers[(string) $row->validation] = (int) $row->people;
        }

        $unanswered = $answers[AddressValidation::Unknown->value] === 0 ? 0 : $kept()
            ->where('validation', AddressValidation::Unknown)
            ->whereJsonContains('validation_reasons', ValidationAnswer::NO_ANSWER)
            ->count();

        $answers[AddressValidation::Unknown->value] -= $unanswered;
        $answers[ValidationAnswer::NO_ANSWER] = $unanswered;

        return $answers;
    }
}
