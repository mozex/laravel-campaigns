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
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Mozex\Campaigns\Actions\BlockByFilterAction;
use Mozex\Campaigns\Enums\AddressVerdict;
use Mozex\Campaigns\Enums\BlockBatchStatus;
use Mozex\Campaigns\Mcp\Schemas;
use Mozex\Campaigns\Mcp\Tools\Concerns\NamesPeople;
use Mozex\Campaigns\Reports\BlockBatchSummary;

#[Name('block_by_filter')]
#[Title('Block people by filter')]
#[Description('Blocks many people at once as one batch, which undo_block_batch lifts: those subscribed on lists, in an audience (a saved audience, filters such as verdicts), or both; never everyone. A dry run (the default) answers how many it would block, people not blocked yet, with their verdicts and how many others share a Gmail inbox with them: a block stops every address of its inbox. Tell the person, then run it with dry_run false and people set to that number once they approve; it is refused when the number has changed. The same people asked for again while their batch hasn\'t ended carry on with that batch. It answers at once and blocks on the queue; undo_block_batch\'s dry run shows how far it got. One address: block_contact.')]
#[IsOpenWorld(false)]
#[IsDestructive]
class BlockByFilterTool extends CampaignsTool
{
    use NamesPeople;

    /**
     * Minutes after which an open batch that nothing touched may have lost
     * its job.
     */
    protected const STUCK_MINUTES = 15;

    protected bool $requiresApproval = true;

    public function schema(JsonSchema $schema): array
    {
        $people = static::peopleInput($schema);

        return [
            'lists' => $people['lists'],
            'audience' => $people['audience'],
            'dry_run' => $schema->boolean()->default(true)->description('True (the default) only counts; false blocks.'),
            'people' => $schema->integer()->description('With dry_run false: the number the dry run gave, as the person approved it.'),
        ];
    }

    protected function output(JsonSchema $schema): array
    {
        return [
            'dry_run' => $schema->boolean(),
            'people' => $schema->integer()->description('People it blocks, not blocked yet.'),
            'by_verdict' => $schema->object(array_combine(
                array_column(AddressVerdict::cases(), 'value'),
                array_map(fn (): mixed => $schema->integer()->required(), AddressVerdict::cases()),
            ))->description('Those people by the verdict on their address.'),
            'shared_inbox' => $schema->integer()->description('People outside it who are mailable on a Gmail inbox someone it blocks reaches: the block stops them too.'),
            'batch' => Schemas::blockBatch($schema)->description('The batch, once it runs, or in a dry run the one of these people that hasn\'t ended.'),
            'notes' => $schema->array()->items($schema->string()),
        ];
    }

    public function perform(Request $request, BlockByFilterAction $block): ResponseFactory
    {
        $input = $request->validate([
            'dry_run' => ['nullable', 'boolean'],
            'people' => ['nullable', 'integer', 'min:1', 'required_if_declined:dry_run'],
        ]);

        $scope = static::people($request);

        if ($input['dry_run'] ?? true) {
            ['open_batch' => $open] = $preview = $block->preview($scope);
            $notes = $preview['shared_inbox'] > 0 ? ['A block stops every address of its Gmail inbox, so shared_inbox people outside it stop getting email too.'] : [];

            if ($open !== null) {
                // A job working on it touches it at every chunk.
                $notes[] = $open->status() === BlockBatchStatus::Blocking && $open->updated_at->gt(now()->subMinutes(static::STUCK_MINUTES))
                    ? "Batch {$open->id} of these people is still blocking them on the queue: wait for it to end, then ask again for anyone who joined since."
                    : "Batch {$open->id} of these people hasn't ended and isn't moving: a run with this number queues it again, for the people there when it was approved; anyone who joined since takes another run once it ends.";
            }

            return Response::structured([
                'dry_run' => true,
                'people' => $preview['people'],
                'by_verdict' => $preview['by_verdict'],
                'shared_inbox' => $preview['shared_inbox'],
                ...$open === null ? [] : ['batch' => BlockBatchSummary::of($open)],
                'notes' => $notes,
            ]);
        }

        $batch = $block->execute($scope, (int) $input['people'], static::agentContext());

        return Response::structured([
            'dry_run' => false,
            'people' => (int) $input['people'],
            'batch' => BlockBatchSummary::of($batch),
            'notes' => ['It blocks on the queue, a chunk at a time. undo_block_batch with batch '.$batch->id.' lifts it; its dry run shows how far it got.'],
        ]);
    }
}
