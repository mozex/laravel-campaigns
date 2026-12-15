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
use Mozex\Campaigns\Addresses\ListHealth;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Enums\AddressVerdict;
use Mozex\Campaigns\Mcp\Schemas;
use Mozex\Campaigns\Mcp\Tools\Concerns\NamesPeople;
use Mozex\Campaigns\Reports\AddressChecks;
use Mozex\Campaigns\Support\Stubs;

#[Name('get_list_health')]
#[Title('Get a list\'s health')]
#[Description('How reachable the people on lists, in an audience or of a campaign are, or everyone\'s, in counts only: by the verdict on their address (undeliverable: no mail can reach it; risky: a sign that goes with bounces; unknown: nothing for or against it; unchecked: no check has read it), by what is against them, how many would bounce hard, the Gmail inboxes several addresses share, the domains behind the trouble with what a misspelled one probably meant, and what check_addresses would read and look up now. Read it before proposing a first campaign to any list, and before asking for a check.')]
#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld(false)]
#[IsDestructive(false)]
class GetListHealthTool extends CampaignsTool
{
    use NamesPeople;

    public function schema(JsonSchema $schema): array
    {
        return static::peopleInput($schema);
    }

    protected function output(JsonSchema $schema): array
    {
        $verdicts = [];

        foreach (AddressVerdict::cases() as $verdict) {
            $verdicts[$verdict->value] = $schema->integer()->required();
        }

        return [
            'targeted' => $schema->integer()->description('Everyone meant, the opted out, blocked and sunset included.'),
            'people' => $schema->integer()->description('Those not opted out, blocked or sunset, whom every other number counts.'),
            'by_verdict' => $schema->object($verdicts),
            'by_reason' => $schema->array()->items($schema->object([
                'reason' => $schema->string()->required(),
                'people' => $schema->integer()->required(),
            ]))->description('What is against the checked ones, the most first; one person can have several. The addresses topic of get_guide says what each means.'),
            'expected_hard_bounces' => $schema->number()->description('How many of these people\'s emails would bounce hard, were each mailed once, at the rates forecast_campaign explains; the undeliverable are left out of it while campaigns leave them out, and so are people on a domain that takes no mail.'),
            'shared_inboxes' => $schema->object([
                'inboxes' => $schema->integer()->required(),
                'addresses' => $schema->integer()->required(),
            ])->nullable()->description('Gmail inboxes that more than one of the addresses reach (Gmail ignores dots and +tags), and how many addresses those are: a campaign mails each inbox once, and none that one of them opted out of or was blocked on. Null until a check has read every address.'),
            'domains' => $schema->array()->items($schema->object([
                'domain' => $schema->string()->required(),
                'people' => $schema->integer()->required(),
                'verdict' => $schema->string()->enum([AddressVerdict::Undeliverable->value, AddressVerdict::Risky->value])->required()->description('What the domain makes of the addresses on it.'),
                'reasons' => $schema->array()->items($schema->string())->required(),
                'typo_of' => $schema->string()->nullable()->required()->description('What it was probably meant to be.'),
            ]))->description('The domains that are undeliverable or risky themselves, the '.ListHealth::DOMAINS.' with the most people; only domains at least '.ListHealth::LEAST_PEOPLE.' of these people are on are named.'),
            'domains_total' => $schema->integer()->description('How many such domains there are with that many people.'),
            'small_domains' => $schema->object([
                'domains' => $schema->integer()->required(),
                'people' => $schema->integer()->required(),
            ])->description('Such domains with fewer people, never named: a small one may name its person.'),
            'due' => $schema->object([
                'addresses' => $schema->integer()->required()->description('Addresses no check has read as they stand, by today\'s rules.'),
                'undeliverable' => $schema->integer()->required()->description('People it makes undeliverable whatever DNS answers: no mailbox can have their address, or their domain is known to take no mail.'),
                'domains' => $schema->integer()->required()->description('Domains due a lookup.'),
                'unconfirmed' => $schema->integer()->required()->description('People on domains due a lookup that said once they take no mail: if the lookup agrees, they become undeliverable, and everyone else on the domain with them. With undeliverable, the most of these people a check now can make undeliverable.'),
            ])->description('What a check would do now for these people; it reads the opted out, blocked and sunset of them too.'),
            'last_check' => Schemas::addressRun($schema)->nullable()->description('The latest address check, whoever started it and whomever it was about; null before the first.'),
            'last_request' => Schemas::addressRun($schema)->nullable()->description('The latest one asked for with check_addresses; null when none was.'),
        ];
    }

    public function perform(Request $request, ListHealth $health): ResponseFactory
    {
        if (! Stubs::ran('1.1')) {
            throw CampaignsException::addressChecksNotMigrated();
        }

        return Response::structured([
            ...$health->of(static::people($request)),
            'last_check' => AddressChecks::last(),
            'last_request' => AddressChecks::last(requested: true),
        ]);
    }
}
