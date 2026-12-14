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
use Mozex\Campaigns\Actions\UpdateListAction;
use Mozex\Campaigns\Mcp\Schemas;
use Mozex\Campaigns\Models\CampaignList;
use Mozex\Campaigns\Reports\ListSummary;

#[Name('update_list')]
#[Title('Change a list')]
#[Description('Changes a static list\'s name, any list\'s description (null clears it; at most '.ListSummary::DESCRIPTION_LENGTH.' characters), and whether any list is a default list (is_default): a campaign created without lists of its own goes to the default lists, while a list not marked default gets only the campaigns that name it. Marking or unmarking a list changes no campaign that already exists. An archived list can\'t be marked default. Its key never changes, and a dynamic list\'s name comes from the app.')]
#[IsIdempotent]
#[IsOpenWorld(false)]
#[IsDestructive]
class UpdateListTool extends CampaignsTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'key' => $schema->string()->required(),
            'name' => $schema->string(),
            'description' => $schema->string()->nullable()->description('What the list is for and how campaigns may use it, which agents read in list_lists and the overview.'),
            'is_default' => $schema->boolean()->description('True makes it a default list, false takes the mark away.'),
        ];
    }

    protected function output(JsonSchema $schema): array
    {
        return ['list' => Schemas::list($schema)];
    }

    public function perform(Request $request, UpdateListAction $update): ResponseFactory
    {
        $input = $request->validate([
            'key' => ['required', 'string'],
            'name' => ['sometimes', 'string'],
            'description' => ['sometimes', 'nullable', 'string'],
            'is_default' => ['sometimes', 'required', 'boolean'],
        ]);

        $list = $update->execute(CampaignList::forKey($input['key']), array_intersect_key($input, array_flip(UpdateListAction::FIELDS)));

        return Response::structured(['list' => ListSummary::rows([$list], details: true)[0]]);
    }
}
