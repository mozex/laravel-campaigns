<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Mozex\Campaigns\Actions\UndoBlockBatchAction;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Mcp\Schemas;
use Mozex\Campaigns\Models\BlockBatch;
use Mozex\Campaigns\Reports\BlockBatchSummary;
use Mozex\Campaigns\Support\Stubs;

#[Name('undo_block_batch')]
#[Title('Undo a block by filter')]
#[Description('Lifts a block block_by_filter made: everyone its batch still blocks gets email again, while anyone blocked since for another reason (a bounce, a complaint, block_contact) stays blocked. A dry run (the default) answers the batch, how far it got, and how many people it still blocks: tell the person, then run it with dry_run false. It answers at once and unblocks on the queue. Someone whose Gmail inbox has another address opted out or blocked stays stopped. The batch id is in block_by_filter\'s answer, and in get_subscriber\'s blocked_batch for anyone it blocked.')]
#[IsIdempotent]
#[IsOpenWorld(false)]
#[IsDestructive]
class UndoBlockBatchTool extends CampaignsTool
{
    protected bool $requiresApproval = true;

    public function schema(JsonSchema $schema): array
    {
        return [
            'batch' => $schema->integer()->required()->description('The batch id.'),
            'dry_run' => $schema->boolean()->default(true)->description('True (the default) only answers; false undoes it.'),
        ];
    }

    protected function output(JsonSchema $schema): array
    {
        return [
            'dry_run' => $schema->boolean(),
            'holding' => $schema->integer()->description('People it still blocks.'),
            'changed' => $schema->boolean()->description('With dry_run false: false when its undo had ended already. An undo still running is queued again.'),
            'batch' => Schemas::blockBatch($schema),
            'notes' => $schema->array()->items($schema->string()),
        ];
    }

    public function perform(Request $request, UndoBlockBatchAction $undo): ResponseFactory
    {
        $input = $request->validate([
            'batch' => ['required', 'integer', 'min:1'],
            'dry_run' => ['nullable', 'boolean'],
        ]);

        if (! Stubs::ran('1.1')) {
            throw CampaignsException::blockNeedsMigration();
        }

        $batch = BlockBatch::query()->find((int) $input['batch']) ?? throw CampaignsException::unknownBlockBatch();
        $dryRun = (bool) ($input['dry_run'] ?? true);
        $changed = $dryRun ? null : $undo->execute($batch, static::agentContext());

        return Response::structured([
            'dry_run' => $dryRun,
            'holding' => $undo->holding($batch),
            ...$changed === null ? [] : ['changed' => $changed],
            'batch' => BlockBatchSummary::of($batch),
            'notes' => $dryRun ? [] : ['It unblocks on the queue, a chunk at a time; a dry run shows how far it got.'],
        ]);
    }
}
