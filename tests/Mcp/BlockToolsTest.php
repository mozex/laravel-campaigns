<?php

declare(strict_types=1);

use Mozex\Campaigns\Enums\BlockReason;
use Mozex\Campaigns\Enums\Rights;
use Mozex\Campaigns\Mcp\Tools\BlockByFilterTool;
use Mozex\Campaigns\Mcp\Tools\GetSubscriberTool;
use Mozex\Campaigns\Mcp\Tools\UndoBlockBatchTool;
use Mozex\Campaigns\Models\BlockBatch;
use Mozex\Campaigns\Models\CampaignList;
use Mozex\Campaigns\Models\Subscriber;

it('blocks by filter after a dry run of the approved count, and undoes it as one batch', function (): void {
    $list = CampaignList::factory()->create(['key' => 'old-shop']);
    subscriberOn([$list], ['email' => 'ann.lee@gmail.com']);
    subscriberOn([$list], ['email' => 'bob@example.org']);
    $outside = subscriberOn([], ['email' => 'annlee+news@gmail.com']);

    agent(Rights::Read)->tool(BlockByFilterTool::class)->assertNotRegistered();
    agent(Rights::Read)->tool(UndoBlockBatchTool::class)->assertNotRegistered();

    $dryRun = structuredContent(agent()->tool(BlockByFilterTool::class, ['lists' => ['old-shop']])->assertOk()->assertHasNoErrors());

    expect($dryRun)->toMatchArray(['dry_run' => true, 'people' => 2, 'shared_inbox' => 1])
        ->and($dryRun['by_verdict'])->toMatchArray(['unchecked' => 2])
        ->and($dryRun['notes'][0])->toContain('every address of its Gmail inbox')
        ->and(Subscriber::query()->whereNotNull('blocked_at')->count())->toBe(0);

    agent()->tool(BlockByFilterTool::class, ['lists' => ['old-shop'], 'dry_run' => false])->assertHasErrors(['people']);
    agent()->tool(BlockByFilterTool::class, ['lists' => ['old-shop'], 'dry_run' => false, 'people' => 3])->assertHasErrors(['not the 3 approved']);
    agent()->tool(BlockByFilterTool::class, ['dry_run' => false, 'people' => 3])->assertHasErrors(['never blocks everyone']);

    $run = structuredContent(agent()->tool(BlockByFilterTool::class, ['lists' => ['old-shop'], 'dry_run' => false, 'people' => 2])->assertOk()->assertHasNoErrors());

    expect($run['batch'])->toMatchArray(['status' => 'blocked', 'people' => 2, 'blocked' => 2, 'by' => 'laptop'])
        ->and(structuredContent(agent()->tool(BlockByFilterTool::class, ['lists' => ['old-shop']])))->people->toBe(0)->not->toHaveKey('batch')
        ->and(structuredContent(agent()->tool(GetSubscriberTool::class, ['email' => 'bob@example.org']))['blocked_batch'])->toBe($run['batch']['id'])
        ->and(structuredContent(agent()->tool(GetSubscriberTool::class, ['email' => 'annlee+news@gmail.com'])))->mailable->toBeFalse()->inbox_stopped->toBeTrue()
        ->and($outside->refresh()->blocked_at)->toBeNull();

    agent()->tool(UndoBlockBatchTool::class, ['batch' => 999])->assertHasErrors(['No block by filter has that batch id']);

    expect(structuredContent(agent()->tool(UndoBlockBatchTool::class, ['batch' => $run['batch']['id']])))
        ->toMatchArray(['dry_run' => true, 'holding' => 2])
        ->and(Subscriber::query()->where('blocked_reason', BlockReason::Bulk)->count())->toBe(2);

    $undone = structuredContent(agent()->tool(UndoBlockBatchTool::class, ['batch' => $run['batch']['id'], 'dry_run' => false])->assertOk()->assertHasNoErrors());

    expect($undone)->toMatchArray(['dry_run' => false, 'holding' => 0, 'changed' => true])
        ->and($undone['batch'])->toMatchArray(['status' => 'undone', 'unblocked' => 2, 'undone_by' => 'laptop'])
        ->and(Subscriber::query()->whereNotNull('blocked_at')->count())->toBe(0)
        ->and(structuredContent(agent()->tool(UndoBlockBatchTool::class, ['batch' => $run['batch']['id'], 'dry_run' => false]))['changed'])->toBeFalse()
        ->and(BlockBatch::query()->count())->toBe(1);
});

it('refuses both before the 1.1 migration', function (): void {
    CampaignList::factory()->create(['key' => 'old-shop']);
    withoutAddressStub();

    agent()->tool(BlockByFilterTool::class, ['lists' => ['old-shop']])->assertHasErrors(['needs the 1.1 migration']);
    agent()->tool(UndoBlockBatchTool::class, ['batch' => 1])->assertHasErrors(['needs the 1.1 migration']);
});
