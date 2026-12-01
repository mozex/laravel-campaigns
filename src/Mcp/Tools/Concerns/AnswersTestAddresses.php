<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Mcp\Tools\Concerns;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Mozex\Campaigns\Actions\AddTestAddressAction;
use Mozex\Campaigns\Models\TestAddress;
use Mozex\Campaigns\Support\ShownText;
use Mozex\Campaigns\Support\TestAddresses;

/**
 * The test addresses as adding or removing one answers them: the whole
 * list, as the overview shows it, and the added ones with who added each.
 * The added ones are plain addresses, at most AddTestAddressAction::MAX,
 * and who added each is cut, so the answer stays small.
 */
trait AnswersTestAddresses
{
    protected const ADDED_BY_LENGTH = 100;

    /**
     * @return array<string, Type>
     */
    protected static function testAddressesOutput(JsonSchema $schema, string $changed): array
    {
        return [
            'changed' => $schema->boolean()->description($changed),
            'test_addresses' => $schema->array()->items($schema->string())->description('Every address a test email may go to now: the configured ones (campaigns.test_addresses), then the added ones.'),
            'test_addresses_added' => $schema->array()->items($schema->object([
                'email' => $schema->string()->required(),
                'added_by' => $schema->string()->nullable()->required()->description('The token or person who added it, cut to '.static::ADDED_BY_LENGTH.' characters.'),
                'added_at' => $schema->string()->nullable()->required(),
            ]))->description('The addresses added with add_test_address, oldest first, at most '.AddTestAddressAction::MAX.'; remove_test_address takes one off. One blocked since it was added (a bounce, a spam report) is listed here but gets no test, so it is missing from test_addresses.'),
            'notes' => $schema->array()->items($schema->string()),
        ];
    }

    /**
     * @param  list<string>  $notes
     * @return array<string, mixed>
     */
    protected static function testAddressesAnswer(bool $changed, array $notes = []): array
    {
        $added = TestAddress::query()->orderBy('id')->limit(AddTestAddressAction::MAX)->get();

        return [
            'changed' => $changed,
            'test_addresses' => TestAddresses::configured(),
            'test_addresses_added' => $added->map(fn (TestAddress $address): array => [
                'email' => $address->email,
                'added_by' => ShownText::of($address->added_by, static::ADDED_BY_LENGTH),
                'added_at' => $address->created_at?->toIso8601String(),
            ])->values()->all(),
            'notes' => $notes,
        ];
    }
}
