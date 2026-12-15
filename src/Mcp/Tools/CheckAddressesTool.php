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
use Mozex\Campaigns\Actions\RequestAddressCheckAction;
use Mozex\Campaigns\Mcp\Schemas;
use Mozex\Campaigns\Mcp\Tools\Concerns\NamesPeople;
use Mozex\Campaigns\Reports\AddressChecks;

#[Name('check_addresses')]
#[Title('Check addresses')]
#[Description('Asks for a check of the addresses on lists, in an audience or of a campaign, or of everyone\'s: which no mailbox can have, and which are on domains that take no mail, looked up in DNS. Nobody is mailed and no mail server is asked about a person. It answers at once, and the app\'s scheduler starts the check within 5 minutes; get_list_health\'s last_request shows when it ends. Before asking for one, read get_list_health for the same people and tell the person its due: how many addresses and domains the check reads, and how many people it can make undeliverable. It never starts the app\'s daily check, which a person runs for the first time on the server.')]
#[IsOpenWorld]
#[IsDestructive(false)]
class CheckAddressesTool extends CampaignsTool
{
    use NamesPeople;

    protected bool $requiresApproval = true;

    public function schema(JsonSchema $schema): array
    {
        return static::peopleInput($schema);
    }

    protected function output(JsonSchema $schema): array
    {
        return [
            'people' => $schema->integer()->description('Whose addresses it covers.'),
            'check' => Schemas::addressRun($schema),
        ];
    }

    public function perform(Request $request, RequestAddressCheckAction $ask): ResponseFactory
    {
        $people = static::people($request);
        // First, so an audience that can't be read leaves no request behind.
        $count = $people->query()->count();

        return Response::structured([
            'people' => $count,
            'check' => AddressChecks::row($ask->execute($people)),
        ]);
    }
}
