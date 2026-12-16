<?php

declare(strict_types=1);

use Illuminate\Database\DeadlockException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Mozex\Campaigns\Actions\BlockAction;
use Mozex\Campaigns\Actions\BlockByFilterAction;
use Mozex\Campaigns\Actions\ForgetSubscriberAction;
use Mozex\Campaigns\Actions\UnblockAction;
use Mozex\Campaigns\Actions\UndoBlockBatchAction;
use Mozex\Campaigns\Addresses\AddressScope;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Enums\BlockBatchStatus;
use Mozex\Campaigns\Enums\BlockReason;
use Mozex\Campaigns\Enums\ConsentAction;
use Mozex\Campaigns\Events\SubscriberBlockedEvent;
use Mozex\Campaigns\Imports\ImportedContact;
use Mozex\Campaigns\Jobs\BlockBatchJob;
use Mozex\Campaigns\Models\BlockBatch;
use Mozex\Campaigns\Models\CampaignList;
use Mozex\Campaigns\Models\ConsentRecord;
use Mozex\Campaigns\Models\SavedAudience;
use Mozex\Campaigns\Models\Subscriber;
use Mozex\Campaigns\Support\ConsentContext;

function bulkContext(): ConsentContext
{
    return new ConsentContext('agent', meta: ['by' => 'laptop']);
}

/**
 * @param  array<string, mixed>  $filters
 */
function byFilters(array $filters): AddressScope
{
    return AddressScope::audience([], ['filters' => $filters]);
}

it('blocks everyone the filters name as one batch, keeping the first reason of those blocked already', function (): void {
    Event::fake([SubscriberBlockedEvent::class]);
    $list = CampaignList::factory()->create();
    $traps = collect(range(1, 3))->map(fn (int $i): Subscriber => subscriberOn([$list], ['email' => "trap{$i}@example.org", 'locale' => 'xx']));
    $bounced = subscriberOn([$list], ['email' => 'gone@example.org', 'locale' => 'xx', 'blocked_at' => now()->subDay(), 'blocked_reason' => BlockReason::HardBounce]);
    $reader = subscriberOn([$list], ['email' => 'reader@example.org', 'locale' => 'en']);
    $block = app(BlockByFilterAction::class);
    $scope = byFilters(['locales' => ['xx']]);

    expect($block->preview($scope))->toMatchArray(['people' => 3, 'shared_inbox' => 0])
        ->and($block->preview($scope)['by_verdict'])->toMatchArray(['unchecked' => 3]);

    $batch = $block->execute($scope, 3, bulkContext());

    expect($batch->refresh())
        ->status()->toBe(BlockBatchStatus::Blocked)
        ->people->toBe(3)->blocked->toBe(3)->by->toBe('laptop')
        ->and(Subscriber::query()->whereKey($traps->pluck('id'))->get())
        ->each(fn ($person) => $person->blocked_reason->toBe(BlockReason::Bulk)->blocked_batch_id->toBe($batch->id))
        ->and($bounced->refresh())->blocked_reason->toBe(BlockReason::HardBounce)->blocked_batch_id->toBeNull()
        ->and($reader->refresh()->blocked_at)->toBeNull()
        ->and(ConsentRecord::query()->where('action', ConsentAction::Block)->pluck('meta')->all())
        ->each->toBe(['by' => 'laptop', 'batch' => $batch->id, 'reason' => 'bulk']);

    Event::assertDispatchedTimes(SubscriberBlockedEvent::class, 3);
});

it('refuses a block that narrows nothing, names nobody left, reads another number, or comes before the 1.1 migration', function (): void {
    $list = CampaignList::factory()->create();
    subscriberOn([$list], ['locale' => 'xx']);
    subscriberOn([], ['locale' => 'en']);
    $block = app(BlockByFilterAction::class);

    expect(fn () => $block->execute(AddressScope::everyone(), 1, bulkContext()))->toThrow(CampaignsException::class, 'never blocks everyone')
        ->and(fn () => $block->preview(AddressScope::audience([], ['filters' => []])))->toThrow(CampaignsException::class, 'never blocks everyone')
        ->and(fn () => $block->preview(byFilters(['blocked' => false])))->toThrow(CampaignsException::class, 'never blocks everyone')
        ->and(fn () => $block->execute(byFilters(['verdicts' => ['unchecked', 'unknown']]), 2, bulkContext()))->toThrow(CampaignsException::class, 'never blocks everyone')
        ->and(fn () => $block->execute(byFilters(['locales' => ['xx']]), 2, bulkContext()))->toThrow(CampaignsException::class, 'now names 1 people not blocked yet, not the 2 approved')
        ->and(fn () => $block->execute(byFilters(['locales' => ['zz']]), 1, bulkContext()))->toThrow(CampaignsException::class, 'Nobody it names is left to block')
        ->and(BlockBatch::query()->count())->toBe(0);

    withoutAddressStub();

    expect(fn () => $block->preview(byFilters(['locales' => ['xx']])))->toThrow(CampaignsException::class, 'needs the 1.1 migration');
});

it('blocks nobody who joined after the approval', function (): void {
    Queue::fake([BlockBatchJob::class]);
    subscriberOn([], ['locale' => 'xx']);
    subscriberOn([], ['locale' => 'en']);
    $batch = app(BlockByFilterAction::class)->execute(byFilters(['locales' => ['xx']]), 1, bulkContext());
    $late = subscriberOn([], ['locale' => 'xx']);

    Queue::assertPushed(BlockBatchJob::class, fn (BlockBatchJob $job): bool => $job->batchId === $batch->id && ! $job->undo);

    app()->call([new BlockBatchJob($batch->id, false, 'agent'), 'handle']);

    expect($late->refresh()->blocked_at)->toBeNull()
        ->and($batch->refresh()->blocked)->toBe(1);
});

it('reads a saved audience as it was approved', function (): void {
    Queue::fake([BlockBatchJob::class]);
    $saved = SavedAudience::factory()->create(['key' => 'traps', 'filters' => ['locales' => ['xx']]]);
    $trap = subscriberOn([], ['locale' => 'xx']);
    $other = subscriberOn([], ['locale' => 'yy']);
    $batch = app(BlockByFilterAction::class)->execute(AddressScope::audience([], ['saved_audience' => 'traps']), 1, bulkContext());
    $saved->update(['filters' => ['locales' => ['yy']]]);

    app()->call([new BlockBatchJob($batch->id, false, 'agent'), 'handle']);

    expect($trap->refresh()->blocked_reason)->toBe(BlockReason::Bulk)
        ->and($other->refresh()->blocked_at)->toBeNull();
});

it('tells of a spam report from an address a batch blocked, as of a block of its own', function (): void {
    $list = CampaignList::factory()->create();
    $person = subscriberOn([$list], ['locale' => 'xx']);
    subscriberOn([$list], ['locale' => 'en']);
    $batch = app(BlockByFilterAction::class)->execute(byFilters(['locales' => ['xx']]), 1, bulkContext());
    $heard = [];
    Event::listen(SubscriberBlockedEvent::class, function (SubscriberBlockedEvent $event) use (&$heard): void {
        $heard[] = [$event->subscriber->id, $event->reason, $event->context->source];
    });

    expect(app(BlockAction::class)->execute($person, BlockReason::Complaint, new ConsentContext('mailgun')))->toBeFalse()
        // Blocked already for that reason: nothing replaced, nothing told.
        ->and(app(BlockAction::class)->execute($person, BlockReason::HardBounce, new ConsentContext('mailgun')))->toBeFalse()
        ->and($heard)->toBe([[$person->id, BlockReason::Complaint, 'mailgun']])
        ->and($person->refresh())->blocked_reason->toBe(BlockReason::Complaint)->blocked_batch_id->toBeNull()
        ->and($batch->refresh()->blocked)->toBe(1);
});

it('undoes a wrong block as one batch, leaving blocks made since for another reason', function (): void {
    $list = CampaignList::factory()->create();
    $byHand = subscriberOn([$list], ['locale' => 'xx', 'blocked_at' => now()->subDay(), 'blocked_reason' => BlockReason::Manual]);
    subscriberOn([$list], ['locale' => 'en']);
    $people = collect(range(1, 4))->map(fn (): Subscriber => subscriberOn([$list], ['locale' => 'xx', 'soft_bounces' => 2]));
    $batch = app(BlockByFilterAction::class)->execute(byFilters(['locales' => ['xx']]), 4, bulkContext());
    $bounced = $people->first();

    // A hard bounce on an address the batch blocked takes its place.
    expect(app(BlockAction::class)->execute($bounced, BlockReason::HardBounce, new ConsentContext('mailgun')))->toBeFalse()
        ->and($bounced->refresh())->blocked_reason->toBe(BlockReason::HardBounce)->blocked_batch_id->toBeNull()
        ->and(ConsentRecord::query()->where('subscriber_id', $bounced->id)->latest('id')->first()->meta)->toBe(['reason' => 'hard_bounce', 'replaces' => 'bulk']);

    $undo = app(UndoBlockBatchAction::class);

    expect($undo->holding($batch))->toBe(3)
        ->and($undo->execute($batch, new ConsentContext('agent', meta: ['by' => 'desk'])))->toBeTrue()
        ->and($batch->refresh())->status()->toBe(BlockBatchStatus::Undone)->unblocked->toBe(3)->undone_by->toBe('desk')
        ->and(Subscriber::query()->whereKey($people->skip(1)->pluck('id'))->get())
        ->each(fn ($person) => $person->blocked_at->toBeNull()->blocked_batch_id->toBeNull()->soft_bounces->toBe(2))
        ->and($bounced->refresh()->blocked_reason)->toBe(BlockReason::HardBounce)
        ->and($byHand->refresh()->blocked_reason)->toBe(BlockReason::Manual)
        ->and(ConsentRecord::query()->where('action', ConsentAction::Unblock)->pluck('meta')->all())
        ->each->toBe(['by' => 'desk', 'batch' => $batch->id, 'reason' => 'bulk'])
        ->and($undo->execute($batch, bulkContext()))->toBeFalse();

    // An unblock by hand of someone the batch blocked frees them of it.
    $again = app(BlockByFilterAction::class)->execute(byFilters(['locales' => ['xx']]), 3, bulkContext());
    $person = $people->last()->refresh();
    app(UnblockAction::class)->execute($person, bulkContext());

    expect($person->refresh()->blocked_batch_id)->toBeNull()
        ->and($person->soft_bounces)->toBe(0)
        ->and($undo->holding($again))->toBe(2);
});

it('stops a block its undo overtakes, and unblocks every address it blocked', function (): void {
    Queue::fake([BlockBatchJob::class]);
    $now = now()->format('Y-m-d H:i:s');
    DB::table('campaign_subscribers')->insert(array_map(fn (int $i): array => [
        'email' => "trap{$i}@example.org", 'domain' => 'example.org', 'locale' => 'xx', 'soft_bounces' => 0, 'created_at' => $now, 'updated_at' => $now,
    ], range(1, BlockByFilterAction::CHUNK + 20)));
    subscriberOn([], ['locale' => 'en']);
    $block = app(BlockByFilterAction::class);
    $undo = app(UndoBlockBatchAction::class);
    $batch = $block->execute(byFilters(['locales' => ['xx']]), BlockByFilterAction::CHUNK + 20, bulkContext());

    // One chunk, then the undo comes.
    expect($block->run($batch, bulkContext(), 0))->toBeTrue()
        ->and($batch->refresh()->blocked)->toBe(BlockByFilterAction::CHUNK)
        ->and($undo->execute($batch, bulkContext()))->toBeTrue()
        ->and($block->run($batch, bulkContext(), INF))->toBeFalse()
        ->and(Subscriber::query()->whereNotNull('blocked_at')->count())->toBe(BlockByFilterAction::CHUNK);

    Queue::assertPushed(BlockBatchJob::class, fn (BlockBatchJob $job): bool => $job->undo);

    expect($undo->run($batch, bulkContext(), INF))->toBeFalse()
        ->and(Subscriber::query()->whereNotNull('blocked_at')->count())->toBe(0)
        ->and($batch->refresh())->status()->toBe(BlockBatchStatus::Undone)->unblocked->toBe(BlockByFilterAction::CHUNK);
});

it('notes why its job stopped, and queues a stopped undo again when asked', function (): void {
    Queue::fake([BlockBatchJob::class]);
    subscriberOn([], ['locale' => 'xx']);
    subscriberOn([], ['locale' => 'en']);
    $batch = app(BlockByFilterAction::class)->execute(byFilters(['locales' => ['xx']]), 1, bulkContext());
    Queue::fake([BlockBatchJob::class]);

    $this->travelTo(now());
    $job = new BlockBatchJob($batch->id, false, 'agent');
    app()->call([$job, 'handle']);

    expect($batch->refresh()->status())->toBe(BlockBatchStatus::Blocked);

    $job->failed(new RuntimeException('Connection lost to someone@example.org'));

    expect($batch->refresh()->error)->toBe('It stopped with an error (RuntimeException), which the app\'s error tracker or log holds.');

    // A stopped undo, or one whose job was lost, is queued again when asked
    // for again; one that ended isn't.
    $batch->update(['undone_at' => now(), 'error' => 'It stopped.']);

    expect(app(UndoBlockBatchAction::class)->execute($batch, bulkContext()))->toBeTrue()
        ->and($batch->refresh()->error)->toBeNull()
        ->and(app(UndoBlockBatchAction::class)->execute($batch, bulkContext()))->toBeTrue();

    $batch->update(['undo_finished_at' => now()]);

    expect(app(UndoBlockBatchAction::class)->execute($batch, bulkContext()))->toBeFalse();

    Queue::assertPushed(BlockBatchJob::class, 2);
});

it('refuses bulk as an imported block\'s reason', function (): void {
    expect(fn () => ImportedContact::fromArray(['email' => 'ann@example.org', 'blocked' => 'bulk']))->toThrow(CampaignsException::class, 'never imported')
        ->and(fn () => new ImportedContact('ann@example.org', block: BlockReason::Bulk))->toThrow(CampaignsException::class, 'never imported')
        ->and(fn () => ImportedContact::fromArray(['email' => 'ann@example.org', 'blocked' => 'nope']))->toThrow(CampaignsException::class, 'hard_bounce, complaint, soft_bounces, manual, imported.');
});

it('counts the people outside it whose Gmail inbox it stops, and not those stopped already', function (): void {
    subscriberOn([], ['email' => 'ann.lee@gmail.com', 'locale' => 'xx']);
    subscriberOn([], ['email' => 'annlee+shop@gmail.com', 'locale' => 'en']);
    subscriberOn([], ['email' => 'ann.lee+old@gmail.com', 'locale' => 'en', 'opted_out_at' => now()->subYear()]);
    $blocked = subscriberOn([], ['email' => 'a.n.n.lee@gmail.com', 'locale' => 'en', 'blocked_at' => now(), 'blocked_reason' => BlockReason::Manual]);
    subscriberOn([], ['email' => 'bob@gmail.com', 'locale' => 'en']);
    $preview = fn (): array => app(BlockByFilterAction::class)->preview(byFilters(['locales' => ['xx']]));

    // The block on one of them stops the inbox already, and an opt-out too.
    expect($preview())->toMatchArray(['people' => 1, 'shared_inbox' => 0]);

    app(UnblockAction::class)->execute($blocked, bulkContext());
    Subscriber::query()->whereNotNull('opted_out_at')->update(['opted_out_at' => null]);

    // Now its three other spellings are mailable, and the block stops them.
    expect($preview())->toMatchArray(['people' => 1, 'shared_inbox' => 3]);
});

it('carries on with the batch of the same people rather than starting a second one', function (): void {
    Queue::fake([BlockBatchJob::class]);
    collect(range(1, 3))->each(fn (): Subscriber => subscriberOn([], ['locale' => 'xx']));
    subscriberOn([], ['locale' => 'en']);
    $block = app(BlockByFilterAction::class);
    $first = $block->execute(byFilters(['locales' => ['xx']]), 3, bulkContext());

    // Asked again before its job ran: the same batch, queued again.
    expect($block->execute(byFilters(['locales' => ['xx']]), 3, bulkContext())->id)->toBe($first->id)
        ->and(BlockBatch::query()->count())->toBe(1);

    Queue::assertPushed(BlockBatchJob::class, 2);

    // Its job stopped after a chunk: asked again with what is left.
    $first->update(['error' => 'It stopped.']);

    expect($block->execute(byFilters(['locales' => ['xx']]), 3, bulkContext())->refresh())->id->toBe($first->id)->error->toBeNull();

    // Other people are another batch, whatever a value's numeric reading.
    subscriberOn([], ['locale' => 'en', 'custom_fields' => ['code' => '01']]);
    subscriberOn([], ['locale' => 'en', 'custom_fields' => ['code' => '1']]);

    // The same values in another order are the same people.
    expect(BlockBatch::sameScope(['lists' => [], 'audience' => ['filters' => ['verdicts' => ['risky', 'unknown']]]], ['audience' => ['filters' => ['verdicts' => ['unknown', 'risky']]], 'lists' => []]))->toBeTrue()
        ->and(BlockBatch::sameScope(['audience' => ['filters' => ['custom_fields' => ['code' => '1'], 'locales' => ['1', '01']]]], ['audience' => ['filters' => ['locales' => ['01', '1'], 'custom_fields' => ['code' => '1']]]]))->toBeTrue()
        ->and(BlockBatch::sameScope(['audience' => ['filters' => ['custom_fields' => ['code' => '1']]]], ['audience' => ['filters' => ['custom_fields' => ['code' => '01']]]]))->toBeFalse()
        ->and(BlockBatch::sameScope(['audience' => ['audience' => ['name' => 'top', 'parameters' => ['order' => ['a', 'b']]]]], ['audience' => ['audience' => ['name' => 'top', 'parameters' => ['order' => ['b', 'a']]]]]))->toBeFalse()
        ->and($block->execute(byFilters(['locales' => ['en']]), 3, bulkContext())->id)->not->toBe($first->id)
        ->and($zero = $block->execute(byFilters(['custom_fields' => ['code' => '01']]), 1, bulkContext())->id)
        ->not->toBe($block->execute(byFilters(['custom_fields' => ['code' => '1']]), 1, bulkContext())->id);
});

it('carries on with an open batch only for the number it has left, and starts afresh once it has none', function (): void {
    Queue::fake([BlockBatchJob::class]);
    subscriberOn([], ['locale' => 'xx']);
    subscriberOn([], ['locale' => 'xx']);
    subscriberOn([], ['locale' => 'en']);
    $block = app(BlockByFilterAction::class);
    $first = $block->execute(byFilters(['locales' => ['xx']]), 2, bulkContext());
    $first->update(['error' => 'It stopped.']);
    $late = subscriberOn([], ['locale' => 'xx']);

    // The dry run counts what the open batch has left, never the one who
    // joined since, and names it.
    expect($block->preview(byFilters(['locales' => ['xx']])))->people->toBe(2)->open_batch->id->toBe($first->id)
        ->and(fn () => $block->execute(byFilters(['locales' => ['xx']]), 3, bulkContext()))->toThrow(CampaignsException::class, 'now names 2 people not blocked yet, not the 3 approved');

    app()->call([new BlockBatchJob($first->id, false, 'agent'), 'handle']);
    $first->update(['finished_at' => null]);

    // Nobody left in it: the next run ends it and starts a batch of its own.
    expect($block->preview(byFilters(['locales' => ['xx']])))->people->toBe(1)->open_batch->toBeNull();

    $second = $block->execute(byFilters(['locales' => ['xx']]), 1, bulkContext());

    expect($second->id)->not->toBe($first->id)
        ->and($second->max_id)->toBe($late->id)
        ->and($first->refresh()->finished_at)->not->toBeNull();
});

it('waits its turn when a freeze holds the rows it needs, without spending its tries', function (): void {
    Queue::fake([BlockBatchJob::class]);
    subscriberOn([], ['locale' => 'xx']);
    subscriberOn([], ['locale' => 'en']);
    $batch = app(BlockByFilterAction::class)->execute(byFilters(['locales' => ['xx']]), 1, bulkContext());
    Queue::fake([BlockBatchJob::class]);

    app()->bind(BlockAction::class, fn () => new class extends BlockAction
    {
        public function execute(Subscriber $subscriber, BlockReason $reason, ConsentContext $context, ?BlockBatch $batch = null): bool
        {
            throw new DeadlockException('Lock wait timeout exceeded', 40001);
        }
    });

    app()->call([new BlockBatchJob($batch->id, false, 'agent'), 'handle']);

    Queue::assertPushed(BlockBatchJob::class, fn (BlockBatchJob $job): bool => $job->batchId === $batch->id && $job->delay === BlockBatchJob::LOCKED_DELAY);

    expect($batch->refresh())->blocked->toBe(0)->error->toBeNull();
});

it('forgets an address its undo leaves with nothing to keep it for', function (): void {
    $person = subscriberOn([], ['email' => 'gone@example.org', 'locale' => 'xx']);
    subscriberOn([], ['locale' => 'en']);
    $batch = app(BlockByFilterAction::class)->execute(byFilters(['locales' => ['xx']]), 1, bulkContext());

    // The person leaves; their blocked address is kept stripped to itself.
    app(ForgetSubscriberAction::class)->execute($person->refresh());
    expect(Subscriber::query()->whereKey($person->id)->exists())->toBeTrue();

    app(UndoBlockBatchAction::class)->execute($batch, bulkContext());

    expect(Subscriber::query()->whereKey($person->id)->exists())->toBeFalse()
        ->and($batch->refresh()->unblocked)->toBe(1);
});

it('blocks and unblocks one address as before on an app that hasn\'t run the 1.1 migration', function (): void {
    $person = Subscriber::factory()->create();
    withoutAddressStub();

    expect(app(BlockAction::class)->execute($person, BlockReason::Manual, bulkContext()))->toBeTrue()
        ->and(app(BlockAction::class)->execute($person, BlockReason::HardBounce, bulkContext()))->toBeFalse()
        ->and(app(UnblockAction::class)->execute($person, bulkContext()))->toBeTrue()
        ->and($person->refresh()->blocked_at)->toBeNull();
});
