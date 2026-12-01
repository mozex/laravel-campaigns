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
use Mozex\Campaigns\Actions\RemoveTestAddressAction;
use Mozex\Campaigns\Mcp\Tools\Concerns\AnswersTestAddresses;
use Mozex\Campaigns\Support\EmailAddress;
use Mozex\Campaigns\Support\TestAddresses;

#[Name('remove_test_address')]
#[Title('Remove a test address')]
#[Description('Takes off an address add_test_address added, so test emails stop going to it; a test already queued for it isn\'t sent. A configured address (campaigns.test_addresses) stays until the app\'s settings drop it.')]
#[IsIdempotent]
#[IsDestructive]
class RemoveTestAddressTool extends CampaignsTool
{
    use AnswersTestAddresses;

    public function schema(JsonSchema $schema): array
    {
        return ['email' => $schema->string()->required()];
    }

    protected function output(JsonSchema $schema): array
    {
        return static::testAddressesOutput($schema, 'False when the address wasn\'t an added one.');
    }

    public function perform(Request $request, RemoveTestAddressAction $remove): ResponseFactory
    {
        $input = $request->validate(['email' => ['required', 'string']]);
        $changed = $remove->execute($input['email']);
        $notes = in_array(EmailAddress::clean($input['email']), TestAddresses::fromEnvironment(), true)
            ? ['The address stays a test address: it is one of the configured ones (campaigns.test_addresses), which only a change to the app\'s settings removes.']
            : [];

        return Response::structured(static::testAddressesAnswer($changed, $notes));
    }
}
