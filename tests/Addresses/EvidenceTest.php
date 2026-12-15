<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Mozex\Campaigns\Actions\ChangeEmailAction;
use Mozex\Campaigns\Actions\CheckAddressesAction;
use Mozex\Campaigns\Actions\ForgetSubscriberAction;
use Mozex\Campaigns\Actions\RecordFeedbackAction;
use Mozex\Campaigns\Addresses\AddressScope;
use Mozex\Campaigns\Addresses\Verdicts;
use Mozex\Campaigns\Enums\AddressVerdict;
use Mozex\Campaigns\Enums\DeliveryFailure;
use Mozex\Campaigns\Enums\DomainState;
use Mozex\Campaigns\Enums\FeedbackType;
use Mozex\Campaigns\Enums\MessageStatus;
use Mozex\Campaigns\Jobs\ProcessFeedbackJob;
use Mozex\Campaigns\Models\CampaignMessage;
use Mozex\Campaigns\Models\Domain;
use Mozex\Campaigns\Models\ProviderEvent;
use Mozex\Campaigns\Models\Subscriber;
use Mozex\Campaigns\Sending\Feedback;
use Mozex\Campaigns\Support\ConsentContext;

beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-12-15 12:00:00'));
});

/**
 * A subscriber as the 1.1 migration finds one: nothing read of the address.
 */
function unreadSubscriber(string $email): Subscriber
{
    $subscriber = Subscriber::factory()->create(['email' => $email]);
    Subscriber::query()->whereKey($subscriber->id)->toBase()->update(['domain' => null, 'inbox' => null]);

    return $subscriber;
}

/**
 * An email the subscriber was sent, to the address given or their own.
 *
 * @param  array<string, mixed>  $attributes
 */
function mailedTo(Subscriber $subscriber, array $attributes = []): CampaignMessage
{
    return CampaignMessage::factory()->for($subscriber)->create([
        'status' => MessageStatus::Delivered,
        'sent_at' => now()->subYears(3),
        ...$attributes,
    ]);
}

/**
 * Each subscriber's verdict by address, as PHP works it out.
 *
 * @return array<string, string>
 */
function verdictsByEmail(): array
{
    $people = Subscriber::query()->orderBy('email')->get();
    $verdicts = Verdicts::of($people);

    return $people->mapWithKeys(fn (Subscriber $subscriber): array => [$subscriber->email => $verdicts[$subscriber->id]['verdict']->value])->all();
}

it('fills what an address\'s past mail proved, the same in a dry run, and never from mail to another address', function (string $driver): void {
    useDatabase($driver);
    resolveDomains(['company.io' => 'mx.company.io'], ['mx.company.io' => '93.184.216.34']);

    $jane = unreadSubscriber('jane@company.io');
    mailedTo($jane, ['delivered_at' => now()->subMonths(3)]);
    mailedTo($jane, ['delivered_at' => now()->subMonths(4), 'opened_at' => now()->subMonths(2)]);
    // Mail to the address she had before, moved to her row by an address change.
    mailedTo($jane, ['email' => 'jane-old@company.io', 'delivered_at' => now()->subDay(), 'clicked_at' => now()->subDay()]);
    // A Gmail name Google gives nobody, which mail reached all the same.
    $jd = unreadSubscriber('jd@gmail.com');
    mailedTo($jd, ['delivered_at' => now()->subMonths(18)]);
    $lee = unreadSubscriber('lee@company.io');
    mailedTo($lee, ['status' => MessageStatus::Failed, 'delivered_at' => null, 'failed_at' => now()->subMonth(), 'failure_reason' => DeliveryFailure::SoftBounce->value, 'failure_status' => '4.2.2']);
    // The domain's own failure, and the sender's: neither is the mailbox's.
    $ann = unreadSubscriber('ann@company.io');
    mailedTo($ann, ['status' => MessageStatus::Failed, 'delivered_at' => null, 'failed_at' => now()->subMonth(), 'failure_reason' => DeliveryFailure::HardBounce->value, 'failure_status' => '5.1.10', 'failure_no_mail' => true]);
    mailedTo($ann, ['status' => MessageStatus::Failed, 'delivered_at' => null, 'failed_at' => now()->subWeek(), 'failure_reason' => DeliveryFailure::SenderBlocked->value]);

    $dry = app(CheckAddressesAction::class)->execute(write: false);
    $untouched = Subscriber::query()->whereNotNull('proven_at')->orWhereNotNull('failed_at')->count();
    $real = app(CheckAddressesAction::class)->execute(write: true);

    expect($untouched)->toBe(0)
        ->and($dry)->toEqual($real)
        ->and($jane->refresh())->proven_by->toBe('opened')
        ->and($jane->proven_at?->toIso8601String())->toBe(now()->subMonths(2)->toIso8601String())
        ->and($jd->refresh()->proven_by)->toBe('delivered')
        ->and($lee->refresh())->proven_at->toBeNull()
        ->and($lee->failed_at?->toIso8601String())->toBe(now()->subMonth()->toIso8601String())
        ->and($ann->refresh())->failed_at->toBeNull()->proven_at->toBeNull()
        ->and(verdictsByEmail())->toBe([
            'ann@company.io' => 'unknown',
            'jane@company.io' => 'proven',
            'jd@gmail.com' => 'proven',
            'lee@company.io' => 'risky',
        ])
        ->and($real->newlyUndeliverable)->toBe(0);
})->with('databases');

it('keeps proof from outside campaigns through the first check, the same in a dry run', function (string $driver): void {
    useDatabase($driver);
    resolveDomains(['company.io' => 'mx.company.io'], ['mx.company.io' => '93.184.216.34']);

    // Proven by the app's record a month ago, mailed by a campaign before.
    $ana = unreadSubscriber('ana@company.io');
    Subscriber::query()->whereKey($ana->id)->toBase()->update(['proven_at' => now()->subMonth(), 'proven_by' => 'app_record']);
    mailedTo($ana, ['delivered_at' => now()->subMonths(3)]);
    // A Gmail name Google gives nobody, which the app's own mail reached.
    $jd = unreadSubscriber('jd@gmail.com');
    Subscriber::query()->whereKey($jd->id)->toBase()->update(['proven_at' => now()->subWeek(), 'proven_by' => 'app_mail']);
    // Unproven, with a real person behind it.
    $bo = unreadSubscriber('bo@company.io');
    Subscriber::query()->whereKey($bo->id)->toBase()->update(['real_person_at' => now()->subDay()]);

    $dry = app(CheckAddressesAction::class)->execute(write: false);
    $real = app(CheckAddressesAction::class)->execute(write: true);

    expect($dry)->toEqual($real)
        ->and([$ana->refresh()->proven_at?->toIso8601String(), $ana->proven_by])->toBe([now()->subMonth()->toIso8601String(), 'app_record'])
        ->and([$jd->refresh()->proven_at?->toIso8601String(), $jd->proven_by])->toBe([now()->subWeek()->toIso8601String(), 'app_mail'])
        ->and($bo->refresh()->real_person_at?->toIso8601String())->toBe(now()->subDay()->toIso8601String())
        ->and(verdictsByEmail())->toBe([
            'ana@company.io' => 'proven',
            'bo@company.io' => 'likely',
            'jd@gmail.com' => 'proven',
        ]);
})->with('databases');

it('clears what proved an address that a query changed, then fills what proves the new one', function (string $driver): void {
    useDatabase($driver);
    resolveDomains(['company.io' => 'mx.company.io'], ['mx.company.io' => '93.184.216.34']);
    $mia = unreadSubscriber('mia@company.io');
    mailedTo($mia, ['delivered_at' => now()->subWeek()]);
    app(CheckAddressesAction::class)->execute(write: true);

    $proven = $mia->refresh()->proven_at;
    $mia->forceFill(['real_person_at' => now()->subDay(), 'failed_at' => now()->subDay(), 'failure_status' => '5.2.2'])->save();
    Subscriber::query()->whereKey($mia->id)->toBase()->update(['email' => 'mia.new@company.io']);
    mailedTo($mia->refresh(), ['email' => 'mia.new@company.io', 'delivered_at' => now()->subHour()]);
    app(CheckAddressesAction::class)->execute(write: true);

    expect($proven)->not->toBeNull()
        ->and($mia->refresh())
        ->real_person_at->toBeNull()->failed_at->toBeNull()->failure_status->toBeNull()
        ->proven_by->toBe('delivered')
        ->and($mia->proven_at?->toIso8601String())->toBe(now()->subHour()->toIso8601String());
})->with('databases');

it('keeps a domain found dead twice from dying while mail reached an address on it lately, the dry run alike', function (string $driver): void {
    useDatabase($driver);
    $doubtful = ['state' => DomainState::DeadOnce, 'dead_at' => now()->subDays(2), 'checked_at' => now()->subDays(2), 'check_after' => now()->subHour()];
    Domain::factory()->create(['domain' => 'quiet.io', ...$doubtful]);
    Domain::factory()->create(['domain' => 'still.io', ...$doubtful]);
    Domain::factory()->create(['domain' => 'gone.io', ...$doubtful]);
    resolveDomains(['quiet.io' => [], 'still.io' => [], 'gone.io' => []], ['quiet.io' => [], 'still.io' => [], 'gone.io' => []]);

    // Proven ten days ago, before this check.
    Subscriber::factory()->create(['email' => 'a@quiet.io'])->forceFill(['proven_at' => now()->subDays(10)])->save();
    // Proven only by the mail this run reads.
    mailedTo(unreadSubscriber('b@still.io'), ['delivered_at' => now()->subDays(5)]);
    Subscriber::factory()->create(['email' => 'c@gone.io'])->forceFill(['proven_at' => now()->subDays(40)])->save();

    $dry = app(CheckAddressesAction::class)->execute(write: false);
    $real = app(CheckAddressesAction::class)->execute(write: true);

    expect($dry)->toEqual($real)
        ->and(Domain::query()->orderBy('domain')->pluck('state', 'domain')->map(fn (DomainState $state): string => $state->value)->all())
        ->toBe(['gone.io' => 'dead', 'quiet.io' => 'dead_once', 'still.io' => 'dead_once']);
})->with('databases');

it('suggests one of the app\'s own commonest proven domains for a misspelled one, only once enough people hold it', function (int $proven, ?string $typo): void {
    resolveDomains(['acme-mail.io' => 'mx.acme-mail.io', 'acme-mial.io' => []], ['mx.acme-mail.io' => '93.184.216.34', 'acme-mial.io' => []]);
    Domain::factory()->create(['domain' => 'acme-mail.io', 'state' => DomainState::Mail]);
    // Its second answer that it takes no mail comes now.
    Domain::factory()->create(['domain' => 'acme-mial.io', 'state' => DomainState::DeadOnce, 'dead_at' => now()->subDays(2), 'checked_at' => now()->subDays(2), 'check_after' => now()->subHour()]);

    foreach (range(1, $proven) as $n) {
        Subscriber::factory()->create(['email' => "p{$n}@acme-mail.io"])->forceFill(['proven_at' => now()->subWeek()])->save();
    }

    unreadSubscriber('sam@acme-mial.io');
    app(CheckAddressesAction::class)->execute(write: true);

    expect(Domain::query()->where('domain', 'acme-mial.io')->value('typo_of'))->toBe($typo);
})->with([
    'five people' => [5, 'acme-mail.io'],
    'four' => [4, null],
]);

it('clears what proved an address when it changes or its person leaves, and keeps a moved-onto row\'s own', function (string $driver): void {
    useDatabase($driver);
    $proof = ['proven_at' => now()->subDay(), 'proven_by' => 'delivered', 'failed_at' => now()->subHour(), 'failure_status' => '5.2.2', 'real_person_at' => now()->subDay()];
    $proved = function (Subscriber $subscriber) use ($proof): Subscriber {
        $subscriber->forceFill($proof)->save();

        return $subscriber;
    };
    $renamed = $proved(Subscriber::factory()->create(['email' => 'mia@company.io']));
    $leaving = $proved(Subscriber::factory()->optedOut()->create(['email' => 'lee@company.io']));
    $mover = Subscriber::factory()->create(['email' => 'sam@company.io']);
    $target = $proved(Subscriber::factory()->create(['email' => 'sam@new.io']));

    $renamed->update(['email' => 'mia@new.io']);
    app(ForgetSubscriberAction::class)->execute($leaving);
    app(ChangeEmailAction::class)->execute($mover, 'sam@new.io', new ConsentContext(source: 'account'));

    $cleared = ['proven_at' => null, 'proven_by' => null, 'failed_at' => null, 'failure_status' => null, 'real_person_at' => null];

    expect($renamed->refresh()->only(array_keys($cleared)))->toBe($cleared)
        ->and(Subscriber::findByEmail('lee@company.io')?->only(array_keys($cleared)))->toBe($cleared)
        ->and($target->refresh()->proven_by)->toBe('delivered')
        ->and($target->failure_status)->toBe('5.2.2');
})->with('databases');

it('judges an address proven only while its provider keeps a mailbox nobody signs in to', function (): void {
    Domain::factory()->create(['domain' => 'gmail.com', 'provider' => 'gmail']);
    Domain::factory()->create(['domain' => 'company.io']);
    $gmail = Subscriber::factory()->create(['email' => 'jane.doe@gmail.com']);
    $company = Subscriber::factory()->create(['email' => 'mia@company.io']);

    foreach ([$gmail, $company] as $subscriber) {
        $subscriber->forceFill(['address_state' => 'pass', 'address_checked_at' => now(), 'proven_at' => now()->subMonths(13)])->save();
    }

    expect(verdictsByEmail())->toBe(['jane.doe@gmail.com' => 'proven', 'mia@company.io' => 'unknown']);

    config()->set('campaigns.addresses.proof_months.other', 14);

    expect(verdictsByEmail()['mia@company.io'])->toBe('proven')
        ->and(Verdicts::where(Subscriber::query(), AddressVerdict::Proven)->count())->toBe(2);
});

it('fills nothing from an open after the email failed or from a failure the domain caused, and keeps a failure\'s code', function (string $driver): void {
    useDatabase($driver);
    resolveDomains(['company.io' => 'mx.company.io'], ['mx.company.io' => '93.184.216.34']);
    $copy = unreadSubscriber('copy@company.io');
    // Its copy opened in the provider's logs after it bounced.
    mailedTo($copy, ['status' => MessageStatus::Failed, 'delivered_at' => null, 'failed_at' => now()->subWeek(), 'opened_at' => now()->subDay(), 'clicked_at' => now()->subDay(), 'failure_reason' => DeliveryFailure::SoftBounce->value, 'failure_status' => '5.2.2']);
    $noMx = unreadSubscriber('nomx@company.io');
    mailedTo($noMx, ['status' => MessageStatus::Failed, 'delivered_at' => null, 'failed_at' => now()->subWeek(), 'failure_reason' => DeliveryFailure::SoftBounce->value, 'failure_no_mail' => true]);

    app(CheckAddressesAction::class)->execute(write: true);

    expect($copy->refresh())->proven_at->toBeNull()->failure_status->toBe('5.2.2')
        ->and($copy->failed_at?->toIso8601String())->toBe(now()->subWeek()->toIso8601String())
        ->and($noMx->refresh())->failed_at->toBeNull()
        ->and(verdictsByEmail())->toBe(['copy@company.io' => 'risky', 'nomx@company.io' => 'unknown']);
})->with('databases');

it('finds the same in a dry run as in the run when proof sits on a row a query moved, or comes only from its mail', function (string $driver): void {
    useDatabase($driver);
    $doubtful = ['state' => DomainState::DeadOnce, 'dead_at' => now()->subDays(2), 'checked_at' => now()->subDays(2), 'check_after' => now()->subHour()];
    Domain::factory()->create(['domain' => 'x.io', ...$doubtful]);
    Domain::factory()->create(['domain' => 'acme-mail.io', 'state' => DomainState::Mail]);
    Domain::factory()->create(['domain' => 'acme-mial.io', ...$doubtful]);
    resolveDomains(['x.io' => [], 'y.io' => 'mx.y.io', 'acme-mail.io' => 'mx.y.io', 'acme-mial.io' => []], ['x.io' => [], 'acme-mial.io' => [], 'mx.y.io' => '93.184.216.34']);

    // Proven on x.io, then moved to y.io by a query: its proof is about x.io's address.
    $moved = Subscriber::factory()->create(['email' => 'a@x.io']);
    $moved->forceFill(['address_state' => 'pass', 'address_checked_at' => now()->subDays(3), 'proven_at' => now()->subDays(5)])->save();
    app(CheckAddressesAction::class)->execute(write: true, scope: AddressScope::subscriber($moved->id));
    Subscriber::query()->whereKey($moved->id)->toBase()->update(['email' => 'b@y.io']);
    Subscriber::factory()->create(['email' => 'c@x.io']);
    // Never read by a check, proven, then moved by a query: its domain column still says x.io.
    $unread = Subscriber::factory()->create(['email' => 'd@x.io']);
    $unread->forceFill(['proven_at' => now()->subDays(4)])->save();
    Subscriber::query()->whereKey($unread->id)->toBase()->update(['email' => 'd@y.io']);
    // Proven only by mail the run reads: no typo target until it is written.
    foreach (range(1, 5) as $n) {
        mailedTo(unreadSubscriber("p{$n}@acme-mail.io"), ['delivered_at' => now()->subWeek()]);
    }
    unreadSubscriber('sam@acme-mial.io');
    Domain::query()->where('domain', 'x.io')->update($doubtful);

    $dry = app(CheckAddressesAction::class)->execute(write: false);
    $real = app(CheckAddressesAction::class)->execute(write: true);

    expect($dry)->toEqual($real)
        ->and(Domain::query()->where('domain', 'x.io')->value('state'))->toBe(DomainState::Dead)
        ->and($moved->refresh()->proven_at)->toBeNull();
})->with('databases');

it('looks a dead domain up again when mail reaches an address on it that no check has read', function (): void {
    $dead = Domain::factory()->dead()->create(['domain' => 'back.io', 'dead_at' => now()->subDays(2)]);
    $subscriber = unreadSubscriber('sam@back.io');
    $message = mailedTo($subscriber, ['status' => MessageStatus::Sent, 'delivered_at' => null, 'sent_at' => now()->subHour()]);
    Queue::fake([ProcessFeedbackJob::class]);

    app(RecordFeedbackAction::class)->execute(new Feedback(providerEventId: 'delivered', type: FeedbackType::Delivered, occurredAt: now()->subMinute(), messageUuid: $message->uuid), 'fake');
    app()->call([new ProcessFeedbackJob(ProviderEvent::query()->sole()->id), 'handle']);

    expect($dead->fresh()?->state)->toBe(DomainState::Unknown)
        ->and($subscriber->refresh()->proven_by)->toBe('delivered');
});
