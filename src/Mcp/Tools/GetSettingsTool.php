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
use Mozex\Campaigns\Mcp\Tools\Concerns\DescribesSettings;
use Mozex\Campaigns\Models\StoredSetting;
use Mozex\Campaigns\Support\Settings;

#[Name('get_settings')]
#[Title('Get the settings')]
#[Description('The settings the people running campaigns change with no deploy (update_settings): the default pace, which campaigns not yet started take, the sunset limits, the alert and reply-to addresses and the stop-loss limits. Each with the value that holds, the config\'s value, where it comes from (stored here, the config, or the package\'s default the config holds) and who changed it when; and the house rules (set_house_rules). With setting, that setting\'s history instead, newest first, '.GetSettingsTool::PER_PAGE.' a page ('.GetSettingsTool::HOUSE_RULES_PER_PAGE.' for house_rules, whose old texts it holds). Everything else (keys, the driver, the domain, the queue, who may connect) stays in the app\'s config.')]
#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld(false)]
#[IsDestructive(false)]
class GetSettingsTool extends CampaignsTool
{
    use DescribesSettings;

    public const PER_PAGE = 10;

    public const HOUSE_RULES_PER_PAGE = 5;

    public function schema(JsonSchema $schema): array
    {
        return [
            'setting' => $schema->string()->enum([...Settings::keys(), Settings::HOUSE_RULES])->description('A setting\'s name, or house_rules, for its history.'),
            'page' => $schema->integer()->min(1)->description('The history\'s page, from 1 (the default).'),
        ];
    }

    protected function output(JsonSchema $schema): array
    {
        return [
            'settings' => $schema->object(static::perSetting($schema, fn (string $key) => $schema->object([
                'value' => static::settingType($schema, $key)->required()->description('What holds.'),
                'config' => static::settingType($schema, $key)->required()->description('The config\'s value, which a reset gives back.'),
                'source' => $schema->string()->enum(['stored', 'config', 'default'])->required(),
                'changed_by' => $schema->string()->nullable()->required()->description('Who stored the value that holds; null when it comes from the config.'),
                'changed_at' => $schema->string()->nullable()->required(),
            ]), required: true))->description('Every setting, nested as the config nests them (pace, then first_day): its value and where it comes from.'),
            'house_rules' => $schema->object([
                'text' => $schema->string()->nullable()->required(),
                'version' => $schema->integer()->required()->description('What set_house_rules\' replaces names.'),
                'changed_by' => $schema->string()->nullable()->required(),
                'changed_at' => $schema->string()->nullable()->required(),
            ])->nullable()->description('Null when none were ever written.'),
            'setting' => $schema->string(),
            'history' => $schema->array()->items($schema->object([
                'version' => $schema->integer()->required(),
                'value' => $schema->union(['string', 'integer', 'number', 'boolean', 'array'])->nullable()->required()->description('The value this version stored, typed as the setting is; the house rules\' text, null where they were cleared.'),
                'reset' => $schema->boolean()->required()->description('This version gave the setting back to the config: value is the config\'s value now.'),
                'changed_by' => $schema->string()->nullable()->required(),
                'changed_at' => $schema->string()->required(),
            ]))->description('The setting\'s versions, newest first.'),
            'page' => $schema->integer(),
            'pages' => $schema->integer(),
            'total' => $schema->integer(),
        ];
    }

    public function perform(Request $request): ResponseFactory
    {
        $input = $request->validate([
            'setting' => ['nullable', 'string'],
            'page' => static::PAGE_RULES,
        ]);

        if (isset($input['setting'])) {
            return Response::structured(static::history($input['setting'], (int) ($input['page'] ?? 1)));
        }

        $settings = Settings::current();
        $answer = [];

        foreach (Settings::keys() as $key) {
            $stored = $settings->source($key) === 'stored' ? $settings->row($key) : null;

            $answer[$key] = [
                'value' => $settings->get($key),
                'config' => Settings::config($key),
                'source' => $settings->source($key),
                'changed_by' => static::changedBy($stored),
                'changed_at' => $stored?->created_at->toIso8601String(),
            ];
        }

        $rules = $settings->row(Settings::HOUSE_RULES);

        return Response::structured([
            'settings' => static::nested($answer),
            'house_rules' => $rules === null ? null : [
                'text' => $settings->houseRules(),
                'version' => $rules->version,
                'changed_by' => static::changedBy($rules),
                'changed_at' => $rules->created_at->toIso8601String(),
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     *
     * @throws CampaignsException for a setting that can't be stored
     */
    protected static function history(string $key, int $page): array
    {
        if ($key !== Settings::HOUSE_RULES && ! Settings::isKey($key)) {
            throw CampaignsException::unknownSetting($key, [...Settings::keys(), Settings::HOUSE_RULES]);
        }

        $perPage = $key === Settings::HOUSE_RULES ? static::HOUSE_RULES_PER_PAGE : static::PER_PAGE;
        $total = StoredSetting::query()->where('key', $key)->count();

        $rows = StoredSetting::query()
            ->where('key', $key)
            ->orderByDesc('version')
            ->forPage($page, $perPage)
            ->get()
            ->map(fn (StoredSetting $row): array => [
                'version' => $row->version,
                // A reset holds no value: the config's is what came back.
                'value' => $row->isReset() && $key !== Settings::HOUSE_RULES ? Settings::config($key) : ($row->value['value'] ?? null),
                'reset' => $row->isReset(),
                'changed_by' => static::changedBy($row),
                'changed_at' => $row->created_at->toIso8601String(),
            ])
            ->all();

        return [
            'setting' => $key,
            'history' => $rows,
            'page' => $page,
            'pages' => max(1, (int) ceil($total / $perPage)),
            'total' => $total,
        ];
    }
}
