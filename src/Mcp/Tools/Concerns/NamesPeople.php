<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Mcp\Tools\Concerns;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Mozex\Campaigns\Addresses\AddressScope;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Mcp\Schemas;
use Mozex\Campaigns\Models\Campaign;
use Mozex\Campaigns\Support\CampaignSettings;

/**
 * Whom an address tool is about: a campaign's lists and audience, lists
 * and an audience given here (either may come alone), or, with none of
 * these, everyone.
 */
trait NamesPeople
{
    /**
     * @return array<string, Type>
     */
    protected static function peopleInput(JsonSchema $schema): array
    {
        return [
            'campaign' => $schema->string()->description('A campaign\'s key: its own lists and audience. Left out with lists and audience, everyone is meant.'),
            'lists' => $schema->array()->items($schema->string())->description('Lists\' keys: the people subscribed on any of them.'),
            'audience' => $schema->object()->description('Within the lists, or without lists among everyone. '.Schemas::AUDIENCE),
        ];
    }

    /**
     * @throws CampaignsException for a campaign with no lists, or a part that can't be used
     */
    protected static function people(Request $request): AddressScope
    {
        $input = $request->validate([
            'campaign' => ['nullable', 'string', 'prohibits:lists,audience'],
            'lists' => ['nullable', 'array'],
            'audience' => ['nullable', 'array'],
        ]);

        if (isset($input['campaign'])) {
            $campaign = Campaign::forKey((string) $input['campaign']);
            $lists = array_values(array_map(intval(...), $campaign->target_lists ?? []));

            return $lists === [] ? throw CampaignsException::noTargetLists() : AddressScope::audience($lists, $campaign->audience);
        }

        // Checked as update_campaign checks them.
        $columns = CampaignSettings::columns(array_filter([
            'lists' => $input['lists'] ?? null,
            'audience' => $input['audience'] ?? null,
        ], fn (mixed $part): bool => $part !== null));

        /** @var list<int> $lists */
        $lists = $columns['target_lists'] ?? [];

        /** @var ?array<string, mixed> $audience */
        $audience = $columns['audience'] ?? null;

        return AddressScope::audience($lists, $audience);
    }
}
