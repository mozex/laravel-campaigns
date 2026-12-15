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
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Mozex\Campaigns\Enums\AddressVerdict;
use Mozex\Campaigns\Enums\EngagementTier;
use Mozex\Campaigns\Enums\MailboxProvider;
use Mozex\Campaigns\Mcp\Schemas;
use Mozex\Campaigns\Mcp\Tools\Concerns\NamesAudience;
use Mozex\Campaigns\Support\ShownText;

#[Name('preview_audience')]
#[Title('Preview an audience')]
#[Description('Who a campaign would reach, in counts only, never addresses: a campaign\'s own lists and audience, or lists and an audience not saved anywhere yet. recipients is the number a start freezes and asks to be confirmed; the dropped (blocked, then opted out, sunset, undeliverable, and last left out for their Gmail inbox, never overlapping) and the recipients add up to the targeted, with the sunset split by why (time, or emails ignored). Broken down by list, language, engagement tier, mailbox provider and the verdict on their addresses. forecast estimates how many of its emails bounce hard and how likely that is to pause it: tell the person its warning, and read forecast_campaign for what would lower the chance.')]
#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld(false)]
#[IsDestructive(false)]
class PreviewAudienceTool extends CampaignsTool
{
    use NamesAudience;

    /** The most lists and languages a breakdown names, the largest first. */
    public const BREAKDOWN_LIMIT = 50;

    public function schema(JsonSchema $schema): array
    {
        return static::audienceInput($schema);
    }

    protected function output(JsonSchema $schema): array
    {
        $counts = function (array $keys) use ($schema): array {
            $fields = [];

            foreach ($keys as $key) {
                $fields[(string) $key] = $schema->integer()->required();
            }

            return $fields;
        };

        return [
            'recipients' => $schema->integer()->description('Who would be mailed.'),
            'targeted' => $schema->integer()->description('Everyone subscribed on the lists and in the audience.'),
            'dropped' => $schema->object([
                'blocked' => $schema->integer()->required(),
                'opted_out' => $schema->integer()->required(),
                'sunset' => $schema->integer()->required(),
                'undeliverable' => $schema->integer()->required()->description('No mail can reach their address, as the address checks found. 0 before the first check, and while addresses.leave_out_undeliverable is off.'),
                'shared_inbox' => $schema->integer()->required()->description('Another address of theirs reaches the same Gmail inbox (Gmail ignores dots and +tags): one opted out or was blocked, which stops them all, or one gets this campaign already.'),
            ]),
            'sunset_by' => $schema->object([
                'time' => $schema->integer()->required()->description('Silent for the app\'s sunset_months.'),
                'ignored_emails' => $schema->integer()->required()->description('Silent, and ignored its sunset_emails campaign emails before that: 0 while that isn\'t set.'),
            ])->description('The dropped sunset, by why.'),
            'by_list' => $schema->object()->description('Recipients by list key (one on two lists counts in each), the '.static::BREAKDOWN_LIMIT.' largest.'),
            'by_list_total' => $schema->integer()->description('How many lists the breakdown has in all.'),
            'by_locale' => $schema->object()->description('Recipients by language ("none" for none set), the '.static::BREAKDOWN_LIMIT.' largest.'),
            'by_locale_total' => $schema->integer(),
            'by_tier' => $schema->object($counts(array_column(EngagementTier::cases(), 'value'))),
            'by_provider' => $schema->object($counts(array_column(MailboxProvider::cases(), 'value'))),
            'by_verdict' => $schema->object($counts(array_column(AddressVerdict::cases(), 'value')))->description('Recipients by the verdict on their address: undeliverable is 0 while campaigns leave them out (dropped counts them).'),
            'unmatched_emails' => $schema->integer()->description('Addresses the audience names that matched no subscriber.'),
            'waiting' => $schema->integer()->description('Recipients its hold_back leaves for a later campaign, all of them counted in recipients, which start_campaign takes; the forecast is of the rest.'),
            'forecast' => Schemas::forecast($schema)->nullable()->description('Null for a campaign that has started: its own deliveries have changed what is known of its people since. get_campaign_report then shows what was expected beside what came.'),
        ];
    }

    public function perform(Request $request): ResponseFactory
    {
        $preview = static::audience($request)->preview()->toArray();

        return Response::structured([
            ...$preview,
            'by_list' => static::largest($preview['by_list']),
            'by_list_total' => count($preview['by_list']),
            'by_locale' => static::largest($preview['by_locale']),
            'by_locale_total' => count($preview['by_locale']),
        ]);
    }

    /**
     * @param  array<string, int>  $counts
     */
    protected static function largest(array $counts): object
    {
        arsort($counts);
        $shown = [];

        foreach (array_slice($counts, 0, static::BREAKDOWN_LIMIT, true) as $key => $count) {
            $shown[(string) ShownText::of((string) $key)] = $count;
        }

        return (object) $shown;
    }
}
