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
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Enums\AddressVerdict;
use Mozex\Campaigns\Enums\MailboxProvider;
use Mozex\Campaigns\Mcp\Schemas;
use Mozex\Campaigns\Mcp\Tools\Concerns\NamesAudience;

#[Name('forecast_campaign')]
#[Title('Forecast a campaign\'s hard bounces')]
#[Description('How many of a campaign\'s emails will bounce hard, as far as its recipients\' addresses tell, and how likely that is to pause it: a draft campaign by its own lists, audience, pace and limits, or lists and an audience not saved anywhere yet by the default ones. It puts the recipients in the order they would be sent in and holds every stretch of them against the stop-loss\'s limits. groups says where the bounces come from, with the rate each was taken at and what that rests on; advice says what the same campaign would risk without some of them. Read it before a list\'s first campaign, and whenever preview_audience\'s forecast has a warning. It estimates and refuses nothing: the person decides.')]
#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld(false)]
#[IsDestructive(false)]
class ForecastCampaignTool extends CampaignsTool
{
    use NamesAudience;

    /** The most groups answered, those with the most bounces expected first. */
    public const GROUPS = 30;

    public function schema(JsonSchema $schema): array
    {
        return static::audienceInput($schema);
    }

    protected function output(JsonSchema $schema): array
    {
        $verdicts = [];

        foreach (AddressVerdict::cases() as $verdict) {
            $verdicts[$verdict->value] = $schema->integer()->required();
        }

        return [
            'forecast' => Schemas::forecast($schema),
            'by_verdict' => $schema->object($verdicts)->description('The emails it sends by the verdict on their address, the people its hold_back leaves waiting aside: undeliverable is 0 while campaigns leave them out.'),
            'groups' => $schema->array()->items($schema->object([
                ...Schemas::bounceGroup($schema),
                'people' => $schema->integer()->required(),
                'expected_hard_bounces' => $schema->number()->nullable()->required()->description('Null for people on a domain that takes no mail.'),
                'rate' => $schema->number()->nullable()->required()->description('The percentage taken to bounce hard.'),
                'rate_low' => $schema->number()->nullable()->required(),
                'rate_high' => $schema->number()->nullable()->required()->description('The range the rate lies in, with 90% confidence.'),
                'own_emails' => $schema->integer()->nullable()->required()->description('How many of the app\'s own campaign emails to this group it rests on, beside the configured rate, which counts for 200.'),
            ]))->description('The recipients by what their estimate goes by, the '.static::GROUPS.' groups with the most bounces expected.'),
            'groups_total' => $schema->integer(),
            'advice' => $schema->array()->items($schema->object([
                'leave_out' => $schema->array()->items($schema->object([
                    'provider' => $schema->string()->enum([...array_column(MailboxProvider::cases(), 'value'), null])->nullable()->required()->description('Null for every provider.'),
                    'verdict' => $schema->string()->enum(array_column(AddressVerdict::cases(), 'value'))->required(),
                ]))->required(),
                'people' => $schema->integer()->required()->description('How many that leaves out.'),
                'recipients' => $schema->integer()->required()->description('How many are left.'),
                'expected_hard_bounces' => $schema->number()->required(),
                'pause_chance' => $schema->integer()->nullable()->required()->description('In percent; null when nobody can tell, as in forecast.'),
                'worst_window' => Schemas::bounceWindow($schema)->nullable()->required(),
                'days' => $schema->integer()->required(),
            ]))->description('While the campaign may pause: the same forecast without some of its recipients, one choice a row, the last all of them together. Empty otherwise.'),
        ];
    }

    public function perform(Request $request): ResponseFactory
    {
        $audience = static::audience($request);

        if ($audience->hasStarted()) {
            throw CampaignsException::forecastStarted();
        }

        $forecaster = $audience->forecaster();
        $groups = $forecaster->groups();

        return Response::structured([
            'forecast' => $forecaster->forecast()->toArray(),
            'by_verdict' => $forecaster->byVerdict(sent: true),
            'groups' => array_slice($groups, 0, static::GROUPS),
            'groups_total' => count($groups),
            'advice' => $forecaster->advice(),
        ]);
    }
}
