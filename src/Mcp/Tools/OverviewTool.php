<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Mozex\Campaigns\Enums\CampaignStatus;
use Mozex\Campaigns\Enums\EngagementTier;
use Mozex\Campaigns\Enums\ListKind;
use Mozex\Campaigns\Enums\SubscriptionStatus;
use Mozex\Campaigns\Mcp\Schemas;
use Mozex\Campaigns\Mcp\Tools\Concerns\DescribesSettings;
use Mozex\Campaigns\Reports\DomainSummary;
use Mozex\Campaigns\Reports\GmailReading;
use Mozex\Campaigns\Reports\Overview;
use Mozex\Campaigns\Sending\DomainMetrics;
use Mozex\Campaigns\Sending\Drivers\DriverManager;

#[Name('get_overview')]
#[Title('Get overview')]
#[Description('Start here. The house rules the people running campaigns keep for agents (set_house_rules), which hold whatever their latest version says; each setting changed while the app runs (get_settings) with its value and source; how sending is set up and what is switched off, the addresses test emails may go to, the sending domain\'s standing (its last 24 hours from the app\'s own records, its daily cap and what is left of it, the provider\'s counts for its last 30 days, and Gmail\'s spam rate and bulk-sender checks from Postmaster Tools), what the provider account sent against its plan or quota, every list in use with its counts (by status, how many may be mailed, and by engagement tier) and whether it is a default list, the default lists first (archived lists through list_lists), where the address checks stand, the campaigns starting, scheduled, sending or paused, and the placeholders an email may hold with this app\'s values. At most '.Overview::LIMIT.' lists and '.Overview::LIMIT.' campaigns; lists_total and campaigns_total say how many there are.')]
#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld]
#[IsDestructive(false)]
class OverviewTool extends CampaignsTool
{
    use DescribesSettings;

    protected function output(JsonSchema $schema): array
    {
        $statusCounts = [];

        foreach (SubscriptionStatus::cases() as $status) {
            $statusCounts[$status->value] = $schema->integer()->required();
        }

        $tierCounts = [];

        foreach (EngagementTier::cases() as $tier) {
            $tierCounts[$tier->value] = $schema->integer()->required();
        }

        return [
            'app' => $schema->string()->description('What the emails and pages call the app.'),
            'package_version' => $schema->string()->nullable(),
            'house_rules' => $schema->object([
                'text' => $schema->string()->nullable()->required()->description('Null when they were cleared.'),
                'version' => $schema->integer()->required()->description('What set_house_rules\' replaces names.'),
                'changed_by' => $schema->string()->nullable()->required(),
                'changed_at' => $schema->string()->required(),
                'in_instructions' => $schema->boolean()->required()->description('Whether the server\'s instructions carry them (sending.notes says why not).'),
            ])->nullable()->description('The people\'s own rules for agents here, whole and current: follow them over anything an earlier connection was told. Null when none were ever written.'),
            'settings' => $schema->object(static::perSetting($schema, fn (string $key) => $schema->object([
                'value' => static::settingType($schema, $key)->required(),
                'source' => $schema->string()->enum(['stored', 'config', 'default'])->required()->description('stored: changed with update_settings, which wins over the config; config: the app\'s config; default: the package\'s own, as the config holds it.'),
            ]), required: true))->description('The settings changed while the app runs, nested as the config nests them (pace, then first_day): get_settings has each one\'s config value and history.'),
            'sending' => $schema->object([
                'enabled' => $schema->boolean()->required()->description('Whether campaigns may start and test emails go out.'),
                'driver' => $schema->object([
                    'name' => $schema->string()->required(),
                    'abilities' => $schema->array()->items($schema->string()->enum(array_keys(DriverManager::ABILITIES)))->required()->description('What the driver reads back from its service besides sending: webhooks, events (its logs), suppressions (its lists of refused addresses), metrics (its daily counts), usage (what the account sent against its plan or quota), deliveries (its logs of the app\'s other mail, which prove addresses). sending.notes, domain.provider and usage.note say what a missing one means.'),
                ])->required()->description('The driver that sends (campaigns.driver).'),
                'mailer' => $schema->string()->required(),
                'from_address' => $schema->string()->nullable()->required(),
                'from_name' => $schema->string()->nullable()->required(),
                'reply_to' => $schema->string()->nullable()->required(),
                'domain' => $schema->string()->nullable()->required()->description('The marketing domain campaigns are sent from.'),
                'test_addresses' => $schema->array()->items($schema->string())->required()->description('Every address a test email may go to: the configured ones (campaigns.test_addresses), then any added with add_test_address.'),
                'spam_score_check' => $schema->boolean()->required(),
                'oldest_job_at' => $schema->string()->nullable()->required()->description('When the oldest job waiting on the campaigns queue was queued: double opt-in emails, feedback and campaign sends wait behind it, so one long past means no worker is taking them. Null when none waits, or the queue can\'t say (sending.notes says why).'),
                'notes' => $schema->array()->items($schema->string())->required()->description('What is switched off or missing, in words.'),
            ]),
            'domain' => $schema->object([
                'name' => $schema->string()->required(),
                'last_24_hours' => $schema->object([
                    'sends' => $schema->integer()->required()->description('Emails of the domain\'s campaigns the provider took.'),
                    'hard_bounces' => $schema->integer()->required(),
                    'complaints' => $schema->integer()->required()->description('Spam reports.'),
                    'unsubscribes' => $schema->integer()->required(),
                    'hard_bounce_rate' => $schema->number()->nullable()->required()->description('Percent of the sends; null with none.'),
                    'complaint_rate' => $schema->number()->nullable()->required(),
                    'unsubscribe_rate' => $schema->number()->nullable()->required(),
                ])->required()->description('From the app\'s own records: what the domain\'s campaigns sent in the last 24 hours and what came of it so far. The limits the stop-loss holds a campaign and the domain to are get_campaign_status\'s limits.'),
                'daily_cap' => $schema->object([
                    'cap' => $schema->integer()->nullable()->required()->description('The domain\'s cap over any 24 hours (campaigns.domain_daily_caps, else the lowest daily cap among its sending campaigns); null for none.'),
                    'claimed' => $schema->integer()->required()->description('Campaign emails handed out in the last 24 hours.'),
                    'confirmations' => $schema->integer()->required()->description('Double opt-in emails sent in the last 24 hours.'),
                    'left' => $schema->integer()->nullable()->required(),
                ])->required(),
                'provider' => $schema->object([
                    'from' => $schema->string()->nullable()->required()->description('The first UTC date counted.'),
                    'to' => $schema->string()->nullable()->required()->description('The last UTC date counted: today, so far.'),
                    'totals' => $schema->object(static::providerCounts($schema))->required(),
                    'days' => $schema->array()->items($schema->object(['date' => $schema->string()->required(), ...static::providerCounts($schema)]))->required()->description('Oldest first.'),
                ])->nullable()->required()->description('The provider\'s own counts for the domain over the last '.DomainSummary::DAYS.' days: sent is the domain\'s own outgoing mail; forwarded is inbound mail its routes passed on; the bounces, spam reports and unsubscribes are the provider\'s for all of the domain\'s mail. A count the provider doesn\'t keep is null. Null when they can\'t be read or the driver reads no counts (sending.notes says why).'),
                'gmail' => Schemas::gmail($schema)->required()->description('Gmail\'s numbers for the domain from Google Postmaster Tools over the '.GmailReading::DAYS.' days to yesterday: the user-reported spam rate, DKIM, SPF and DMARC success, and Google\'s bulk-sender checks.'),
            ])->nullable()->description('The sending domain\'s standing; null when no domain is configured.'),
            'usage' => Schemas::usage($schema)->description('What the account behind the driver sent against its plan\'s monthly volume or its rolling quota, every app and domain on it counted.'),
            'lists' => $schema->array()->items($schema->object([
                'key' => $schema->string()->required(),
                'name' => $schema->string()->required(),
                'description' => $schema->string()->nullable()->description(Schemas::LIST_DESCRIPTION.' Present only while every list\'s fits in this answer (lists_note says when not).'),
                'kind' => $schema->string()->enum(array_column(ListKind::cases(), 'value'))->required(),
                'is_default' => $schema->boolean()->required()->description(Schemas::DEFAULT_LIST),
                'double_opt_in' => $schema->boolean()->required(),
                ...$statusCounts,
                'mailable' => $schema->integer()->required()->description('Subscribed people who aren\'t opted out, blocked or sunset.'),
                'tiers' => $schema->object($tierCounts)->required()->description('Subscribed people by engagement tier.'),
            ])),
            'lists_total' => $schema->integer(),
            'lists_note' => $schema->string()->nullable()->description('Why the lists carry no description, when they don\'t.'),
            'engagement' => $schema->object([
                'engaged_days' => $schema->integer()->required(),
                'active_days' => $schema->integer()->required(),
                'sunset_months' => $schema->integer()->nullable()->required()->description('Null: time alone sunsets nobody.'),
                'sunset_emails' => $schema->integer()->nullable()->required()->description('Null: ignored emails sunset nobody.'),
            ])->description('What makes someone engaged, active or (anyone else) silent, and when a silent person is sunset: whichever of the two comes first.'),
            'addresses' => $schema->object([
                'unchecked' => $schema->integer()->required()->description('Subscribers whose address no check has read.'),
                'domains_due' => $schema->integer()->nullable()->required()->description('Their domains due a lookup; null before the first check.'),
                'last_check' => Schemas::addressRun($schema)->nullable()->required(),
            ])->nullable()->description('Where the address checks stand; get_list_health shows what they found. Null until the app runs the migration they need (sending.notes says so).'),
            'campaigns' => $schema->array()->items($schema->object([
                'uuid' => $schema->string()->required(),
                'key' => $schema->string()->required(),
                'name' => $schema->string()->required(),
                'status' => $schema->string()->enum(array_column(CampaignStatus::cases(), 'value'))->required(),
                'recipient_count' => $schema->integer()->nullable()->required(),
                'scheduled_at' => $schema->string()->nullable()->required(),
                'started_at' => $schema->string()->nullable()->required(),
                'paused_at' => $schema->string()->nullable()->required(),
                'pause_reason' => $schema->string()->nullable()->required(),
            ])),
            'campaigns_total' => $schema->integer(),
            'placeholders' => $schema->array()->items($schema->object([
                'name' => $schema->string()->required(),
                'description' => $schema->string()->required(),
                'value' => $schema->string()->nullable()->required()->description('This app\'s value, where the config gives one.'),
                'in_subject' => $schema->boolean()->required()->description('Whether a subject or preheader may hold it.'),
            ])),
        ];
    }

    public function perform(): ResponseFactory
    {
        return Response::structured(Overview::build());
    }

    /**
     * @return array<string, Type>
     */
    protected static function providerCounts(JsonSchema $schema): array
    {
        $counts = [];

        foreach (DomainMetrics::COUNTS as $count) {
            $counts[$count] = $schema->integer()->nullable()->required();
        }

        return $counts;
    }
}
