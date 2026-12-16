<?php

declare(strict_types=1);

use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Laravel\Mcp\Server\Transport\FakeTransporter;
use Mozex\Campaigns\Enums\Rights;
use Mozex\Campaigns\Mcp\CampaignsServer;
use Mozex\Campaigns\Mcp\Tools\AddTestAddressTool;
use Mozex\Campaigns\Mcp\Tools\ArchiveListTool;
use Mozex\Campaigns\Mcp\Tools\ArchiveTemplateTool;
use Mozex\Campaigns\Mcp\Tools\BlockByFilterTool;
use Mozex\Campaigns\Mcp\Tools\CampaignsTool;
use Mozex\Campaigns\Mcp\Tools\CheckAddressesTool;
use Mozex\Campaigns\Mcp\Tools\ReleaseHeldTool;
use Mozex\Campaigns\Mcp\Tools\ResumeCampaignTool;
use Mozex\Campaigns\Mcp\Tools\RunContactsImportTool;
use Mozex\Campaigns\Mcp\Tools\SendTestTool;
use Mozex\Campaigns\Mcp\Tools\SetHouseRulesTool;
use Mozex\Campaigns\Mcp\Tools\SpeedUpCampaignTool;
use Mozex\Campaigns\Mcp\Tools\StartCampaignTool;
use Mozex\Campaigns\Mcp\Tools\UnblockContactTool;
use Mozex\Campaigns\Mcp\Tools\UndoBlockBatchTool;
use Mozex\Campaigns\Mcp\Tools\UpdateSettingsTool;
use Mozex\Campaigns\Mcp\Tools\ValidateAddressesTool;

it('lists every tool the package has on its server', function (): void {
    $listed = (fn (): array => $this->tools)->call(app(CampaignsServer::class, ['transport' => new FakeTransporter]));

    foreach (toolClasses() as $class) {
        expect(in_array($class, $listed, true))->toBeTrue("{$class} isn't listed in CampaignsServer::\$tools.");
    }

    expect(count($listed))->toBe(count(toolClasses()));
});

it('lets every tool\'s output schema carry a refusal', function (): void {
    foreach (toolClasses() as $class) {
        $schema = app($class)->toArray()['outputSchema'] ?? [];

        expect($schema['properties']['error']['type'] ?? null)->toBe('string', "{$class} declares no error field.")
            ->and(array_key_exists('required', $schema))->toBeFalse("{$class} requires a field a refusal doesn't carry.");
    }
});

it('has every tool say whether it only reads or may destroy', function (): void {
    foreach (toolClasses() as $class) {
        $attributes = array_map(fn (ReflectionAttribute $attribute): string => $attribute->getName(), (new ReflectionClass($class))->getAttributes());

        expect(in_array(IsReadOnly::class, $attributes, true) || in_array(IsDestructive::class, $attributes, true))
            ->toBeTrue("{$class} declares neither #[IsReadOnly] nor #[IsDestructive].");
    }
});

it('lets each principal reach exactly the tools its rights allow', function (Rights $rights, bool $person): void {
    foreach (toolClasses() as $class) {
        $response = agent($rights, $person)->tool($class, []);

        if ($rights->allows(app($class)->rights())) {
            $errors = (fn (): array => $this->errors())->call($response);

            expect(array_filter($errors, fn (string $error): bool => str_contains($error, 'not found')))->toBe([], "{$class} is hidden from a {$rights->value} principal.");
        } else {
            $response->assertNotRegistered();
        }
    }
})->with([
    'a read token' => [Rights::Read, false],
    'a full token' => [Rights::Full, false],
    'a person who may read' => [Rights::Read, true],
    'a person who may run campaigns' => [Rights::Full, true],
]);

it('lets every nullable choice in an answer be null, as a client checking the answer against its schema requires', function (): void {
    $broken = [];

    $walk = function (mixed $node, string $path) use (&$walk, &$broken): void {
        if (! is_array($node)) {
            return;
        }

        $types = (array) ($node['type'] ?? []);

        if (isset($node['enum']) && in_array('null', $types, true) && ! in_array(null, (array) $node['enum'], true)) {
            $broken[] = $path;
        }

        foreach ($node as $key => $child) {
            $walk($child, "{$path}.{$key}");
        }
    };

    foreach (toolClasses() as $class) {
        $walk(app($class)->toArray()['outputSchema'] ?? [], class_basename($class));
    }

    expect($broken)->toBe([]);
});

it('answers the readings and their warnings on exactly a start, a resume and a speed-up', function (): void {
    $answering = [];

    foreach (toolClasses() as $class) {
        $properties = app($class)->toArray()['outputSchema']['properties'] ?? [];

        expect($properties)->not->toHaveKey('warning', "{$class} still answers the single warning.");

        if (isset($properties['readings']) || isset($properties['warnings'])) {
            $answering[] = $class;

            expect($properties['readings']['type'] ?? null)->toBe(['object', 'null'])
                ->and(array_keys($properties['readings']['properties'] ?? []))->toBe(['gmail', 'usage'])
                ->and($properties['warnings'])->toMatchArray(['type' => 'array', 'items' => ['type' => 'string']]);
        }
    }

    sort($answering);

    expect($answering)->toBe([ResumeCampaignTool::class, SpeedUpCampaignTool::class, StartCampaignTool::class]);
});

it('names every argument as the strictest clients take a property\'s name', function (): void {
    // Some clients have refused a dot or any other character in a property's
    // name, dropping every tool of the server with it.
    $names = function (array $node, string $path) use (&$names): array {
        $bad = [];

        foreach ($node['properties'] ?? [] as $key => $child) {
            if (preg_match('/^[a-zA-Z0-9_-]{1,64}$/', (string) $key) !== 1) {
                $bad[] = "{$path}.{$key}";
            }

            $bad = [...$bad, ...$names((array) $child, "{$path}.{$key}")];
        }

        return is_array($node['items'] ?? null) ? [...$bad, ...$names($node['items'], "{$path}[]")] : $bad;
    };

    foreach (toolClasses() as $class) {
        expect($names(app($class)->toArray()['inputSchema'], ''))->toBe([], "{$class} names an argument a client may refuse.");
    }
});

it('asks the person before exactly the risky calls', function (): void {
    $asking = array_values(array_filter(toolClasses(), fn (string $class): bool => app($class)->requiresApproval()));
    sort($asking);

    expect($asking)->toBe([
        AddTestAddressTool::class,
        ArchiveListTool::class,
        ArchiveTemplateTool::class,
        BlockByFilterTool::class,
        CheckAddressesTool::class,
        ReleaseHeldTool::class,
        ResumeCampaignTool::class,
        RunContactsImportTool::class,
        SendTestTool::class,
        SetHouseRulesTool::class,
        SpeedUpCampaignTool::class,
        StartCampaignTool::class,
        UnblockContactTool::class,
        UndoBlockBatchTool::class,
        UpdateSettingsTool::class,
        ValidateAddressesTool::class,
    ])
        ->and(app(ArchiveListTool::class)->toArray()['_meta'] ?? null)->toBe([CampaignsTool::APPROVAL_META => true]);
});

it('refuses on every tool an argument it doesn\'t take, naming its own, and lets no schema use a name clients add to every call', function (): void {
    foreach (toolClasses() as $class) {
        $tool = app($class);
        $takes = array_keys($tool->schema(new JsonSchemaTypeFactory));

        expect(array_intersect($takes, CampaignsTool::CLIENT_ARGUMENTS))->toBe([], "{$class} takes an argument clients add to every call.");

        agent()->tool($class, ['not_an_argument' => 1])->assertHasErrors([
            $tool->name().' takes no argument named "not_an_argument"; '.($takes === [] ? 'it takes no arguments.' : 'it takes: '.implode(', ', $takes).'.'),
        ]);
    }
});
