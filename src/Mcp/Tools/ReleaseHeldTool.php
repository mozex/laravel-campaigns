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
use Mozex\Campaigns\Actions\ReleaseHeldAction;
use Mozex\Campaigns\Mcp\Principal;
use Mozex\Campaigns\Mcp\Tools\Concerns\SendsCampaigns;
use Mozex\Campaigns\Models\Campaign;

#[Name('release_held')]
#[Title('Release a held group of a campaign')]
#[Description('Puts the emails a sending or paused campaign holds for one group back into its send order, spread evenly through the emails it still has to send, once the person you work for has approved it knowing why the group was held: get_campaign_status names each held group and its hard bounces against its estimate (held_groups). The group is then measured again from the release, and held again if it keeps bouncing well above its estimate; the stop-loss still pauses the whole campaign past its limits. Refused for a completed or cancelled campaign.')]
#[IsOpenWorld]
#[IsDestructive]
class ReleaseHeldTool extends CampaignsTool
{
    use SendsCampaigns;

    protected bool $requiresApproval = true;

    public function schema(JsonSchema $schema): array
    {
        return [
            'key' => static::keyInput($schema),
            'group' => $schema->string()->required()->description('The group, as held_groups names it.'),
        ];
    }

    protected function output(JsonSchema $schema): array
    {
        return [
            'key' => $schema->string(),
            'group' => $schema->string(),
            'released' => $schema->integer()->description('Its emails back in the send order.'),
        ];
    }

    public function perform(Request $request, ReleaseHeldAction $release): ResponseFactory
    {
        $input = $request->validate([
            'key' => ['required', 'string'],
            'group' => ['required', 'string', 'max:255'],
        ]);

        $campaign = Campaign::forKey($input['key']);
        $released = $release->execute($campaign, $input['group'], Principal::current()?->name());

        return Response::structured([
            'key' => $campaign->key,
            'group' => $input['group'],
            'released' => $released,
        ]);
    }
}
