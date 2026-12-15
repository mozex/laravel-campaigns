<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Mcp\Tools\Concerns;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Mozex\Campaigns\Audiences\AudienceDefinition;
use Mozex\Campaigns\Audiences\CampaignAudience;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Mcp\Schemas;
use Mozex\Campaigns\Models\Campaign;
use Mozex\Campaigns\Support\CampaignSettings;

/**
 * Whose audience a tool reads: a campaign's own lists and audience, or
 * lists and an audience not saved anywhere yet.
 */
trait NamesAudience
{
    /**
     * @return array<string, Type>
     */
    protected static function audienceInput(JsonSchema $schema): array
    {
        return [
            'campaign' => $schema->string()->description('A campaign\'s key: its own lists and audience. Give this, or lists.'),
            'lists' => $schema->array()->items($schema->string())->description('Target lists\' keys, for an audience not saved on a campaign.'),
            'audience' => $schema->object()->description('With lists. '.Schemas::AUDIENCE),
        ];
    }

    /**
     * @throws CampaignsException for lists or a part of the audience that can't be used
     */
    protected static function audience(Request $request): CampaignAudience
    {
        $input = $request->validate([
            'campaign' => ['nullable', 'string', 'required_without:lists', 'prohibits:lists,audience'],
            'lists' => ['nullable', 'array'],
            'audience' => ['nullable', 'array'],
        ]);

        if (isset($input['campaign'])) {
            return CampaignAudience::for(Campaign::forKey((string) $input['campaign']));
        }

        // Checked as update_campaign checks them.
        $columns = CampaignSettings::columns(['lists' => $input['lists'], 'audience' => $input['audience'] ?? null]);

        /** @var list<int> $lists */
        $lists = $columns['target_lists'];

        /** @var ?array<string, mixed> $audience */
        $audience = $columns['audience'];

        return new CampaignAudience($lists, AudienceDefinition::fromStored($audience));
    }
}
