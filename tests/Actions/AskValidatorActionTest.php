<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Mozex\Campaigns\Actions\AskValidatorAction;
use Mozex\Campaigns\Actions\BlockAction;
use Mozex\Campaigns\Actions\ForgetSubscriberAction;
use Mozex\Campaigns\Actions\OptOutAction;
use Mozex\Campaigns\Actions\ValidateAddressesAction;
use Mozex\Campaigns\Addresses\Address;
use Mozex\Campaigns\Addresses\AddressScope;
use Mozex\Campaigns\Addresses\ValidationAnswer;
use Mozex\Campaigns\Addresses\ValidationFailed;
use Mozex\Campaigns\Addresses\Verdicts;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Enums\AddressState;
use Mozex\Campaigns\Enums\AddressValidation;
use Mozex\Campaigns\Enums\AddressVerdict;
use Mozex\Campaigns\Enums\BlockReason;
use Mozex\Campaigns\Enums\CampaignStatus;
use Mozex\Campaigns\Enums\ValidationFailure;
use Mozex\Campaigns\Enums\ValidationRunStatus;
use Mozex\Campaigns\Models\Campaign;
use Mozex\Campaigns\Models\CampaignList;
use Mozex\Campaigns\Models\Domain;
use Mozex\Campaigns\Models\SavedAudience;
use Mozex\Campaigns\Models\Subscriber;
use Mozex\Campaigns\Models\ValidationRun;
use Mozex\Campaigns\Support\ConsentContext;
use Mozex\Campaigns\Tests\Fixtures\ScriptedValidator;

/**
 * Subscribers a check has read, unknown or with a spelling warning, on a
 * domain that takes mail.
 *
 * @return list<Subscriber>
 */
function askable(int $count, AddressState $state = AddressState::Pass, string $name = 'person'): array
{
    Domain::query()->where('domain', 'mail.io')->exists() || Domain::factory()->create(['domain' => 'mail.io']);

    return array_map(function (int $number) use ($state, $name): Subscriber {
        $subscriber = Subscriber::factory()->create(['email' => "{$name}{$number}@mail.io"]);
        $subscriber->forceFill([
            'address_state' => $state, 'address_reasons' => $state === AddressState::Pass ? [] : ['role'],
            'address_checksum' => Address::parse($subscriber->email)->checksum(), 'address_checked_at' => now(),
        ])->save();

        return $subscriber->refresh();
    }, range(1, $count));
}

function approve(int $people, ?AddressScope $scope = null): ValidationRun
{
    return app(ValidateAddressesAction::class)->execute($scope ?? AddressScope::everyone(), $people, 'Sam');
}

/**
 * One turn of the schedule.
 */
function askNow(float $seconds = 60): ?ValidationRun
{
    $validator = new ScriptedValidator;

    return app(AskValidatorAction::class)->execute($validator, $seconds)['run'] ?? null;
}

beforeEach(function (): void {
    ScriptedValidator::answers();
});

it('asks about each person approved once, and keeps what came back', function (string $driver): void {
    useDatabase($driver);
    askable(3);
    askable(2, AddressState::Warn, 'info');
    ScriptedValidator::answers(fn (string $email): ValidationAnswer => match ($email) {
        'person1@mail.io' => new ValidationAnswer(AddressValidation::Deliverable),
        'person2@mail.io' => new ValidationAnswer(AddressValidation::Undeliverable, ['mailbox_does_not_exist']),
        'person3@mail.io' => new ValidationAnswer(AddressValidation::CatchAll),
        'info1@mail.io' => new ValidationAnswer(AddressValidation::Deliverable),
        default => new ValidationAnswer(AddressValidation::Unknown, ['no_data']),
    });

    expect(app(ValidateAddressesAction::class)->preview(AddressScope::everyone()))->toBe([
        'people' => 5,
        'by_verdict' => ['unknown' => 3, 'risky' => 2],
        'cost' => 0.06,
        'unchecked' => 0,
        'answers' => ['deliverable' => 0, 'undeliverable' => 0, 'do_not_send' => 0, 'catch_all' => 0, 'unknown' => 0, 'no_answer' => 0],
    ]);

    $run = approve(5);

    expect($run->status())->toBe(ValidationRunStatus::Asking)->and($run->cost)->toBe('0.06')->and($run->by)->toBe('Sam');

    $run = askNow();

    expect($run?->status())->toBe(ValidationRunStatus::Finished)
        ->and($run?->asked)->toBe(5)
        ->and($run?->audience)->toBeNull()
        ->and(ScriptedValidator::$asked)->toBe(['person1@mail.io', 'person2@mail.io', 'person3@mail.io', 'info1@mail.io', 'info2@mail.io'])
        ->and(array_map(fn (array $verdict): string => $verdict['verdict']->value, array_values(Verdicts::of(Subscriber::query()->orderBy('id')->get()))))
        ->toBe(['likely', 'risky', 'unknown', 'likely', 'risky'])
        ->and(Subscriber::findByEmail('person2@mail.io')?->validation_reasons)->toBe(['mailbox_does_not_exist']);

    // Nobody is left, and the answers are there to read.
    $preview = app(ValidateAddressesAction::class)->preview(AddressScope::everyone());

    expect($preview['people'])->toBe(0)
        ->and($preview['answers'])->toBe(['deliverable' => 2, 'undeliverable' => 1, 'do_not_send' => 0, 'catch_all' => 1, 'unknown' => 1, 'no_answer' => 0])
        ->and(askNow())->toBeNull()
        ->and(ScriptedValidator::$asked)->toHaveCount(5);
})->with('databases');

it('is refused on another number than the one approved, with nobody to ask, or beside a run still asking', function (): void {
    expect(fn () => approve(1))->toThrow(CampaignsException::class, 'There is nobody to ask about');

    askable(2);

    expect(fn () => approve(3))->toThrow(CampaignsException::class, 'It is now about 2 people, not the 3 approved');

    $run = approve(2);

    expect(fn () => approve(2))->toThrow(CampaignsException::class, "Run {$run->id} is still asking: 0 of its 2 people so far")
        ->and(ValidationRun::query()->count())->toBe(1);
});

it('never asks about more people than were approved, nor about anyone who came after', function (): void {
    $people = askable(4);
    // Two more than the number approved come into the scope: one already
    // there whom a check reads now, and a new one.
    $late = Subscriber::factory()->create(['email' => 'late@mail.io']);
    $run = approve(4);
    $late->forceFill(['address_state' => AddressState::Pass, 'address_checksum' => Address::parse('late@mail.io')->checksum(), 'address_checked_at' => now()])->save();
    askable(1, name: 'newcomer');
    app(OptOutAction::class)->execute($people[0], new ConsentContext('test'));

    expect(askNow()?->status())->toBe(ValidationRunStatus::Finished)
        ->and(ScriptedValidator::$asked)->toBe(['person2@mail.io', 'person3@mail.io', 'person4@mail.io', 'late@mail.io'])
        ->and($run->refresh()->asked)->toBe(4);
});

it('passes over whoever opted out, was blocked, moved or left between the approval and their turn', function (string $driver): void {
    useDatabase($driver);
    askable(1, name: 'first');
    [$optsOut, $blocked, $moves, $leaves] = askable(5);
    $run = approve(6);
    // Each once the turn has read its people, while the first is asked about.
    ScriptedValidator::answers(function (string $email) use ($optsOut, $blocked, $moves, $leaves): AddressValidation {
        if ($email === 'first1@mail.io') {
            app(OptOutAction::class)->execute($optsOut, new ConsentContext('test'));
            app(BlockAction::class)->execute($blocked, BlockReason::Manual, new ConsentContext('test'));
            $moves->update(['email' => 'elsewhere@mail.io']);
            app(ForgetSubscriberAction::class)->execute($leaves);
        }

        return AddressValidation::Deliverable;
    });

    askNow();

    expect(ScriptedValidator::$asked)->toBe(['first1@mail.io', 'person5@mail.io'])
        ->and($run->refresh())->asked->toBe(2)->status()->toBe(ValidationRunStatus::Finished)
        ->and(Subscriber::query()->whereNotNull('validation')->pluck('email')->all())->toEqualCanonicalizing(ScriptedValidator::$asked);
})->with('databases');

it('never asks again about someone whose answer a killed process never wrote', function (): void {
    askable(2);
    $run = approve(2);
    // What a process killed here leaves behind.
    ScriptedValidator::answers(function (string $email) use ($run): never {
        $person = Subscriber::findByEmail($email);

        expect($person?->validation)->toBe(AddressValidation::Unknown)
            ->and($person?->validation_reasons)->toBe([ValidationAnswer::NO_ANSWER])
            ->and($run->refresh()->asked)->toBe(1)
            ->and($run->last_id)->toBe($person?->id);

        throw new Error('killed');
    });

    askNow();
    ScriptedValidator::$script = null;
    askNow();

    $first = Subscriber::findByEmail('person1@mail.io');

    expect(ScriptedValidator::$asked)->toBe(['person1@mail.io', 'person2@mail.io'])
        ->and($first?->validation)->toBe(AddressValidation::Unknown)
        ->and($first?->validation_reasons)->toBe([ValidationAnswer::NO_ANSWER])
        ->and($run->refresh()->asked)->toBe(2)
        ->and($run->failures)->toBe(0)
        ->and(app(ValidateAddressesAction::class)->preview(AddressScope::everyone()))->toMatchArray(['people' => 0, 'answers' => ['deliverable' => 1, 'undeliverable' => 0, 'do_not_send' => 0, 'catch_all' => 0, 'unknown' => 0, 'no_answer' => 1]]);
});

it('gives the claim back where the service took no question, and asks again at the next turn', function (): void {
    askable(2);
    $run = approve(2);
    ScriptedValidator::answers(fn (string $email) => throw new ValidationFailed(ValidationFailure::Later, 'Busy.'));

    askNow();

    expect($run->refresh())->asked->toBe(0)->failures->toBe(1)->finished_at->toBeNull()
        ->and(ScriptedValidator::$asked)->toBe(['person1@mail.io'])
        ->and(Subscriber::findByEmail('person1@mail.io'))->validation->toBeNull()->validated_at->toBeNull();

    ScriptedValidator::$script = null;

    expect(askNow())->asked->toBe(2)->failures->toBe(0)
        ->and(ScriptedValidator::$asked)->toBe(['person1@mail.io', 'person1@mail.io', 'person2@mail.io']);
});

it('stops when the service refuses the account, or after ten questions in a row with no answer', function (ValidationFailure $failure, int $turns, int $asked, string $why): void {
    Exceptions::fake();
    askable(12);
    $run = approve(12);
    ScriptedValidator::answers(fn (string $email) => throw new ValidationFailed($failure, 'The service said no.'));

    for ($turn = 1; $turn <= 12; $turn++) {
        askNow();
    }

    expect($run->refresh())->status()->toBe(ValidationRunStatus::Stopped)->asked->toBe($asked)->error->toBe($why)->audience->toBeNull()
        ->and(ScriptedValidator::$asked)->toHaveCount($turns)
        ->and(Subscriber::query()->whereNotNull('validation')->count())->toBe($asked);

    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(fn (CampaignsException $exception): bool => str_contains($exception->getMessage(), 'The service said no.'));

    // Whoever it didn't ask about takes a new approval.
    ScriptedValidator::$script = null;
    approve(12 - $asked);

    expect(askNow())->status()->toBe(ValidationRunStatus::Finished);
})->with([
    'refused' => [ValidationFailure::Refused, 1, 0, 'The service said no.'],
    'busy' => [ValidationFailure::Later, 10, 0, '10 questions in a row brought no answer. The last one: The service said no.'],
    'unclear' => [ValidationFailure::Unclear, 10, 10, '10 questions in a row brought no answer. The last one: The service said no.'],
]);

it('keeps an app\'s own failure from naming the address, and counts it as asked', function (): void {
    askable(1);
    $run = approve(1);
    ScriptedValidator::answers(fn (string $email) => throw new RuntimeException("no {$email} here"));

    askNow();
    $run->refresh();

    expect($run)->asked->toBe(1)->failures->toBe(1)
        ->and(Subscriber::query()->sole()->validation)->toBe(AddressValidation::Unknown);
});

it('asks about nobody further once cancelled, in the middle of a turn too', function (): void {
    askable(3);
    $run = approve(3);
    ScriptedValidator::answers(function (string $email) use ($run): AddressValidation {
        app(ValidateAddressesAction::class)->cancel($run);

        return AddressValidation::Deliverable;
    });

    askNow();

    expect($run->refresh())->status()->toBe(ValidationRunStatus::Cancelled)->asked->toBe(1)->audience->toBeNull()
        ->and(ScriptedValidator::$asked)->toBe(['person1@mail.io'])
        ->and(Subscriber::findByEmail('person1@mail.io')?->validation)->toBe(AddressValidation::Deliverable)
        ->and(app(ValidateAddressesAction::class)->cancel($run))->toBeFalse()
        ->and(askNow())->toBeNull();
});

it('stops when its time is up, and goes on from there', function (): void {
    askable(3);
    $run = approve(3);

    askNow(0);
    expect(ScriptedValidator::$asked)->toBe([])->and($run->refresh()->status())->toBe(ValidationRunStatus::Asking);

    ScriptedValidator::answers(function (string $email): AddressValidation {
        usleep(60_000);

        return AddressValidation::Deliverable;
    });
    askNow(0.1);
    expect(ScriptedValidator::$asked)->toBe(['person1@mail.io', 'person2@mail.io']);

    askNow();
    expect(ScriptedValidator::$asked)->toBe(['person1@mail.io', 'person2@mail.io', 'person3@mail.io']);
});

it('waits while a campaign is starting, whose freeze holds its recipients', function (): void {
    askable(1);
    approve(1);
    $campaign = Campaign::factory()->create(['status' => CampaignStatus::Starting]);

    expect(askNow())->toBeNull()->and(ScriptedValidator::$asked)->toBe([]);

    $campaign->update(['status' => CampaignStatus::Draft]);

    expect(askNow()?->asked)->toBe(1);
});

it('asks about the people as they were approved, whatever becomes of the saved audience', function (): void {
    $list = CampaignList::factory()->create(['key' => 'readers']);
    $audience = SavedAudience::factory()->create(['key' => 'risky', 'filters' => ['verdicts' => ['risky']]]);

    foreach ([...askable(2), ...askable(1, AddressState::Warn, 'info')] as $subscriber) {
        $subscriber->subscriptions()->create(['list_id' => $list->id, 'status' => 'subscribed', 'basis' => 'consent', 'source' => 'test']);
    }

    $run = approve(1, AddressScope::audience([$list->id], ['saved_audience' => 'risky']));
    $audience->delete();
    askNow();

    expect(ScriptedValidator::$asked)->toBe(['info1@mail.io'])
        ->and($run->refresh()->status())->toBe(ValidationRunStatus::Finished);
});

it('ends a run whose audience is gone rather than trying it every minute', function (): void {
    Exceptions::fake();
    $list = CampaignList::factory()->create(['key' => 'readers']);
    askable(1)[0]->subscriptions()->create(['list_id' => $list->id, 'status' => 'subscribed', 'basis' => 'consent', 'source' => 'test']);
    $run = approve(1, AddressScope::list($list));
    // An audience the app no longer names.
    $run->update(['audience' => [...(array) $run->audience, 'audience' => ['audience' => ['name' => 'gone', 'parameters' => []]]]]);

    askNow();

    expect($run->refresh())->status()->toBe(ValidationRunStatus::Stopped)->error->not->toBeNull()
        ->and(ScriptedValidator::$asked)->toBe([]);

    Exceptions::assertReportedCount(1);
});

it('leaves a locked row for the next turn, and writes an answer it paid for past a lock', function (): void {
    askable(1);
    $run = approve(1);
    $locks = 0;
    DB::connection()->beforeExecuting(function (string $query, array $bindings) use (&$locks): void {
        if (str_contains($query, 'update "campaign_subscribers"') && $locks > 0) {
            $locks--;

            throw new QueryException('testing', $query, $bindings, new PDOException('database is locked'));
        }
    });

    // The claim's write.
    $locks = 1;
    askNow();
    expect(ScriptedValidator::$asked)->toBe([])->and($run->refresh())->asked->toBe(0)->failures->toBe(0);

    // The answer's, twice.
    ScriptedValidator::answers(function (string $email) use (&$locks): AddressValidation {
        $locks = 2;

        return AddressValidation::Undeliverable;
    });
    askNow();

    expect(ScriptedValidator::$asked)->toBe(['person1@mail.io'])
        ->and(Subscriber::query()->sole()->validation)->toBe(AddressValidation::Undeliverable)
        ->and(Verdicts::of(Subscriber::query()->get())[Subscriber::query()->sole()->id]['verdict'])->toBe(AddressVerdict::Risky);
});

it('names what keeps the service from being asked', function (): void {
    $preview = fn () => app(ValidateAddressesAction::class)->preview(AddressScope::everyone());

    ScriptedValidator::$missing = 'campaigns.our.key holds one';
    expect($preview)->toThrow(CampaignsException::class, 'can\'t be asked until campaigns.our.key holds one');

    config()->set('campaigns.addresses.validation.driver', null);
    expect($preview)->toThrow(CampaignsException::class, 'No validation service is set');

    ScriptedValidator::answers();
    withoutOrderStub();
    expect($preview)->toThrow(CampaignsException::class, 'needs the 1.2 migration');
});

it('gives no cost it wasn\'t told', function (mixed $price, ?float $cost): void {
    config()->set('campaigns.addresses.validation.price_per_100', $price);

    expect(ValidateAddressesAction::cost(250))->toBe($cost);
})->with([[1.2, 3.0], ['0.8', 2.0], [0, 0.0], [null, null], ['a lot', null], [-1, null]]);

it('forgets the answer with the person, and keeps none for their next address', function (): void {
    [$blocked, $moves] = askable(2);
    approve(2);
    askNow();
    $blocked->refresh()->forceFill(['blocked_at' => now(), 'blocked_reason' => BlockReason::Manual])->save();
    app(ForgetSubscriberAction::class)->execute($blocked);
    $moves->refresh()->update(['email' => 'elsewhere@mail.io']);

    expect($blocked->refresh())->validation->toBeNull()->validation_checksum->toBeNull()->validated_at->toBeNull()
        ->and(Verdicts::answer((object) $moves->refresh()->getAttributes()))->toBeNull();
});
