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
use Mozex\Campaigns\Enums\EngagementTier;
use Mozex\Campaigns\Enums\MailboxProvider;
use Mozex\Campaigns\Enums\MessageStatus;
use Mozex\Campaigns\Mcp\Schemas;
use Mozex\Campaigns\Models\Campaign;
use Mozex\Campaigns\Reports\CampaignReport;
use Mozex\Campaigns\Reports\ReportSummary;
use Mozex\Campaigns\Reports\SubscriberSummary;

#[Name('get_campaign_report')]
#[Title('Get a campaign\'s report')]
#[Description('A campaign\'s numbers, in counts only: its messages by status; its sends (emails the provider took), deliveries, failures by kind, hard bounces, spam reports and unsubscribes (by how they came); the people who opened and clicked, with every open and click by people and by machines (Apple\'s privacy opens, link scanners, and anything that opened or clicked as the email arrived), and per link the email tracks the people who clicked it beside its raw clicks, a link nobody clicked at 0, and the people behind each label its links carry; rates (bounces, spam reports and unsubscribes per send, as the stop-loss measures them; opens and clicks per delivery, machines left out, or per sent email for a driver that reads nothing back, as their basis says); the same by list, language, engagement tier (as it stood at the start) and mailbox provider, and by one custom field when custom_field names it; the hard bounces expected of each group of addresses beside those that came; a timeline by day in the app\'s timezone; how often it paused, the pauses the package made itself counted apart; and the queue now. It is worked out when read, so it keeps moving after the campaign completes (late bounces, opens, the reconciler), and is kept once events are pruned. The '.ReportSummary::LINKS.' links the most people clicked (then the rest by address) and as many labels, the '.ReportSummary::BREAKDOWN.' largest lists and languages and the latest '.ReportSummary::DAYS.' days are shown, each with its total.')]
#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld(false)]
#[IsDestructive(false)]
class GetCampaignReportTool extends CampaignsTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'key' => $schema->string()->required()->description('The campaign\'s key.'),
            'custom_field' => $schema->string()->description('A custom field\'s name, to break the campaign down by what its people hold in it (by_custom_field).'),
        ];
    }

    protected function output(JsonSchema $schema): array
    {
        $row = fn (): array => [
            'messages' => $schema->integer()->required(),
            'sends' => $schema->integer()->required(),
            'delivered' => $schema->integer()->required(),
            'hard_bounces' => $schema->integer()->required(),
            'sender_blocked' => $schema->integer()->required(),
            'complaints' => $schema->integer()->required(),
            'unsubscribes' => $schema->integer()->required(),
            'opened' => $schema->integer()->required(),
            'clicked' => $schema->integer()->required(),
        ];

        $keyed = function (array $keys) use ($schema, $row): array {
            $rows = [];

            foreach ($keys as $key) {
                $rows[$key] = $schema->object($row())->required();
            }

            return $rows;
        };

        $statuses = [];

        foreach (MessageStatus::cases() as $status) {
            $statuses[$status->value] = $schema->integer()->required();
        }

        $people = fn (): array => [
            'people' => $schema->integer()->required(),
            'human' => $schema->integer()->required(),
            'machine' => $schema->integer()->required(),
        ];

        return [
            'campaign' => $schema->object([
                'key' => $schema->string()->required(),
                'name' => $schema->string()->required(),
                'status' => $schema->string()->required(),
                'recipients' => $schema->integer()->nullable()->required(),
                'started_at' => $schema->string()->nullable()->required(),
                'completed_at' => $schema->string()->nullable()->required(),
                'canceled_at' => $schema->string()->nullable()->required(),
                'track_opens' => $schema->boolean()->required()->description('False: its opens weren\'t counted, so opens read 0 whatever happened.'),
                'track_clicks' => $schema->boolean()->required()->description('False: its clicks weren\'t counted and no link is listed.'),
            ]),
            'messages' => $schema->integer(),
            'statuses' => $schema->object($statuses),
            'sends' => $schema->integer()->description('Emails the provider took.'),
            'unsent' => $schema->integer()->description('Still pending or queued; a held group\'s emails are statuses.held.'),
            'delivered' => $schema->integer(),
            'failures' => $schema->object()->description('Failed messages by kind (as get_campaign_status names them).'),
            'hard_bounces' => $schema->integer(),
            'complaints' => $schema->integer()->description('Spam reports.'),
            'unsubscribes' => $schema->object([
                'total' => $schema->integer()->required(),
                'one_click' => $schema->integer()->required()->description('A mail app\'s one-click unsubscribe.'),
                'page' => $schema->integer()->required()->description('The unsubscribe page.'),
                'provider' => $schema->integer()->required()->description('The provider\'s own unsubscribe link.'),
                'other' => $schema->integer()->required(),
            ]),
            'opens' => $schema->object($people())->description('people opened at least once; human and machine count every load of the email\'s open pixel.'),
            'clicks' => $schema->object($people())->description('people clicked at least once; human and machine count every click, repeat clicks included, and a mail app fetching a clicked link again (Gmail can) counts as a person\'s.'),
            'rates' => $schema->object([
                'delivery' => $schema->number()->nullable()->required(),
                'hard_bounce' => $schema->number()->nullable()->required(),
                'complaint' => $schema->number()->nullable()->required(),
                'unsubscribe' => $schema->number()->nullable()->required(),
                'open' => $schema->number()->nullable()->required(),
                'click' => $schema->number()->nullable()->required(),
                'basis' => $schema->string()->enum(['delivered', 'sent', 'delivered_or_sent'])->required()->description('What opens and clicks divide by: delivered emails; sent ones, when the campaign went through a driver that reads nothing back (no webhooks, no logs), so no delivery is ever known and the delivery rate is null; or both, after a switch between the two kinds mid-campaign.'),
            ])->description('Percent, to three places; null with nothing to divide.'),
            'links' => $schema->array()->items($schema->object([
                'url' => $schema->string()->required(),
                'label' => $schema->string()->nullable()->required()->description('What its data-campaigns-label names it; null for a link without one, and for every link of a report kept before links had labels.'),
                'people' => $schema->integer()->required()->description('Emails with a person\'s click on the link: the number to compare links by.'),
                'human' => $schema->integer()->required()->description('Every click counted as a person\'s, repeat clicks included, and a mail app fetching a clicked link again (Gmail can).'),
                'machine' => $schema->integer()->required(),
            ]))->description('Every link the email tracks in the languages it went out in (none while it tracks no clicks), the links the most people clicked first and those nobody clicked last; a part of an address that holds an email address shows as [address]; each address cut to '.ReportSummary::URL_LENGTH.' characters.'),
            'links_total' => $schema->integer()->description('How many links the email tracks, with any other address a click was recorded for.'),
            'labels' => $schema->array()->items($schema->object([
                'label' => $schema->string()->required(),
                'people' => $schema->integer()->required()->description('Emails with a person\'s click on any link with the label, each once.'),
            ]))->nullable()->description('The labels its tracked links carry (data-campaigns-label), the '.ReportSummary::LINKS.' most people clicked first. A campaigns filter takes one in links to reach those people; preview_audience says how many of them can still be mailed. Null for a report kept before links had labels.'),
            'labels_total' => $schema->integer()->nullable(),
            'by_list' => $schema->object()->description('By target list key, the largest first.'),
            'lists_total' => $schema->integer(),
            'by_locale' => $schema->object()->description('By the language each email went in, the largest first.'),
            'locales_total' => $schema->integer(),
            'by_tier' => $schema->object($keyed(array_column(EngagementTier::cases(), 'value'))),
            'by_provider' => $schema->object($keyed([...array_column(MailboxProvider::cases(), 'value'), CampaignReport::UNKNOWN_PROVIDER])),
            'bounces_by_group' => $schema->array()->items($schema->object([
                ...Schemas::bounceGroup($schema),
                'sends' => $schema->integer()->required()->description('Its emails the provider took, through a driver that reports bounces.'),
                'expected_hard_bounces' => $schema->number()->nullable()->required()->description('How many of those were expected to bounce hard when the campaign started; null where nobody could say.'),
                'hard_bounces' => $schema->integer()->required()->description('How many did.'),
            ]))->nullable()->description('The estimate beside what happened, by the group each address was put in as the campaign started, the '.ReportSummary::BREAKDOWN.' largest. Null for a campaign that started before emails were estimated.'),
            'bounce_groups_total' => $schema->integer()->nullable(),
            'by_custom_field' => $schema->object([
                'field' => $schema->string()->required(),
                'values' => $schema->array()->items($schema->object([
                    'value' => $schema->union(['string', 'number', 'boolean'])->required()->description('As it is stored, so a custom_fields filter takes it as it is; text cut to '.SubscriberSummary::FIELD_LENGTH.' characters.'),
                    ...$row(),
                ]))->required()->description('The '.ReportSummary::BREAKDOWN.' values the most emails went to, the largest first.'),
                'values_total' => $schema->integer()->required(),
                'other_values' => $schema->object($row())->required()->description('The values not shown, together.'),
                'without' => $schema->object($row())->required()->description('People without the field, or with null in it: everyone, for a name nobody has.'),
                'gone' => $schema->object($row())->required()->description('Emails whose person has left since, with their fields.'),
            ])->description('Only with custom_field: the emails by the value their people hold in it now, worked out at each read, a frozen report included. The rows add up to the campaign\'s messages.'),
            'timeline' => $schema->object()->description('By day (the app\'s timezone), the latest '.ReportSummary::DAYS.': what was sent, delivered, failed, bounced hard, opened, clicked, reported as spam and unsubscribed that day.'),
            'days_total' => $schema->integer(),
            'computed_at' => $schema->string()->nullable(),
            'frozen_at' => $schema->string()->nullable()->description('When it was kept on the campaign, once its events were to be pruned.'),
            'pauses' => $schema->object(Schemas::pauseCounts($schema))->description('How often it paused and how often the package paused it itself; get_campaign_status lists the latest with their reasons.'),
            'queue' => $schema->object()->description('Where its sending stands now, as get_campaign_status shows it.'),
        ];
    }

    public function perform(Request $request): ResponseFactory
    {
        $input = $request->validate([
            'key' => ['required', 'string'],
            'custom_field' => ['nullable', 'string'],
        ]);

        $campaign = Campaign::forKey($input['key']);
        $field = $input['custom_field'] ?? null;

        // First, since a field it can't break down by is refused.
        $breakdown = $field === null ? [] : ['by_custom_field' => ReportSummary::customField(CampaignReport::byCustomField($campaign, $field))];

        return Response::structured([...ReportSummary::of(CampaignReport::for($campaign)), ...$breakdown]);
    }
}
