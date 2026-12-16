<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Mcp\Tools\Concerns;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Mozex\Campaigns\Enums\SendOrder;
use Mozex\Campaigns\Mcp\Schemas;
use Mozex\Campaigns\Support\CampaignSettings;

/**
 * A draft campaign's settings, as create_campaign and update_campaign take
 * them and Support\CampaignSettings checks them. Only the settings given
 * change; pace and thresholds merge into what the campaign has.
 */
trait DescribesCampaignSettings
{
    protected static function settingsInput(JsonSchema $schema): Type
    {
        return $schema->object([
            'name' => $schema->string(),
            'from_name' => $schema->string()->description('The sender\'s name; null for none.'),
            'from_email' => $schema->string()->description('An address on the sending domain the overview names.'),
            'reply_to' => $schema->string()->description('Where replies go; null for none.'),
            'lists' => $schema->array()->items($schema->string())->description('The target lists\' keys: everyone subscribed on any of them, once each. They replace the lists it has; a campaign created without them goes to the default lists, and a list not marked default only to a campaign that names it.'),
            'audience' => $schema->object()->description(Schemas::AUDIENCE),
            'track_opens' => $schema->boolean(),
            'track_clicks' => $schema->boolean(),
            'pace' => $schema->object()->description(Schemas::PACE),
            'thresholds' => $schema->object()->description('Its own stop-loss limits, by the names get_settings gives them under stop_loss; left out, a limit follows the stop-loss settings.'),
            'send_order' => $schema->string()->enum(array_column(SendOrder::cases(), 'value'))->description('The order its emails go in; a new campaign takes send_order.default from get_settings.'),
            'order_settings' => $schema->object([
                'risk_budget' => $schema->number(),
                'hold_back' => $schema->number()->nullable(),
                'hold_groups' => $schema->boolean(),
            ])->description('Its risk_budget, hold_back and hold_groups, as get_settings describes them under send_order; they merge into what it has, a new campaign starting from those settings.'),
        ])->description('Any of '.implode(', ', CampaignSettings::KEYS).'. utm takes true for the default UTM tags (source and medium from the config, the key as campaign), false for none, or {"source", "medium", "campaign", "content", "term"} to replace them.');
    }

    /**
     * The settings as given: an empty object arrives as an empty array.
     *
     * @return array<string, mixed>
     */
    protected static function settings(mixed $given): array
    {
        /** @var array<string, mixed> */
        return is_array($given) ? $given : [];
    }
}
