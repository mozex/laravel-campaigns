<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Mozex\Campaigns\Actions\SetHouseRulesAction;
use Mozex\Campaigns\Actions\UpdateSettingsAction;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Enums\Rights;
use Mozex\Campaigns\Mail\CampaignAlertMail;
use Mozex\Campaigns\Mcp\CampaignsServer;
use Mozex\Campaigns\Mcp\Tools\GetSettingsTool;
use Mozex\Campaigns\Mcp\Tools\OverviewTool;
use Mozex\Campaigns\Mcp\Tools\SetHouseRulesTool;
use Mozex\Campaigns\Mcp\Tools\UpdateSettingsTool;
use Mozex\Campaigns\Models\Campaign;
use Mozex\Campaigns\Models\CampaignList;
use Mozex\Campaigns\Models\StoredSetting;
use Mozex\Campaigns\Support\Settings;

beforeEach(function (): void {
    Mail::fake();
    config()->set('campaigns.name', 'Example');
});

describe('get_settings', function (): void {
    it('gives every setting\'s value, the config\'s, its source and who changed it, and a setting\'s history a page at a time', function (string $driver): void {
        useDatabase($driver);
        $this->freezeSecond();
        config()->set('campaigns.pace.per_minute', '25');
        config()->set('campaigns.stop_loss.early_hard_bounce_rate', 5);

        agent()->tool(UpdateSettingsTool::class, ['changes' => settingChanges(['pace.first_day' => ['value' => 300, 'current' => 100]])])->assertOk();
        agent()->tool(UpdateSettingsTool::class, ['changes' => settingChanges(['pace.first_day' => ['reset' => true, 'current' => 300, 'default' => 100]])])->assertOk();
        agent()->tool(UpdateSettingsTool::class, ['changes' => settingChanges(['pace.first_day' => ['value' => 200, 'current' => 100]])])->assertOk();

        $settings = structuredContent(agent(Rights::Read)->tool(GetSettingsTool::class)->assertOk());

        expect(array_keys($settings['settings']))->toBe(['pace', 'engagement', 'addresses', 'send_order', 'alert_address', 'mail', 'stop_loss'])
            ->and($settings['settings']['pace']['first_day'])->toBe(['value' => 200, 'config' => 100, 'source' => 'stored', 'changed_by' => 'laptop', 'changed_at' => now()->toIso8601String()])
            ->and($settings['settings']['pace']['per_minute'])->toBe(['value' => 25, 'config' => 25, 'source' => 'config', 'changed_by' => null, 'changed_at' => null])
            // 5 for 5.0 is still the package's own.
            ->and($settings['settings']['stop_loss']['early_hard_bounce_rate'])->toMatchArray(['value' => 5, 'source' => 'default'])
            ->and($settings['house_rules'])->toBeNull();

        $history = structuredContent(agent(Rights::Read)->tool(GetSettingsTool::class, ['setting' => 'pace.first_day'])->assertOk());

        expect($history)->setting->toBe('pace.first_day')->total->toBe(3)->pages->toBe(1)
            ->and(array_map(fn (array $row): array => [$row['version'], $row['value'], $row['reset']], $history['history']))->toBe([[3, 200, false], [2, 100, true], [1, 300, false]]);

        foreach (range(1, GetSettingsTool::PER_PAGE) as $n) {
            StoredSetting::factory()->create(['key' => 'pace.per_minute', 'version' => $n, 'value' => ['value' => $n]]);
        }

        expect(structuredContent(agent(Rights::Read)->tool(GetSettingsTool::class, ['setting' => 'pace.per_minute', 'page' => 2])->assertOk()))
            ->pages->toBe(1)->history->toBe([]);

        agent(Rights::Read)->tool(GetSettingsTool::class, ['setting' => 'mail.domain'])->assertHasErrors(['There is no setting "mail.domain"']);
    })->with('databases');
});

describe('update_settings', function (): void {
    it('changes settings all or none, says what each reaches, and names the campaigns a stop-loss change reaches', function (string $driver): void {
        useDatabase($driver);
        config()->set('campaigns.alert_address', 'alerts@example.com');
        $running = Campaign::factory()->sending()->create(['key' => 'spring', 'thresholds' => ['complaints' => 1]]);
        Campaign::factory()->create(['key' => 'draft']);

        $answer = structuredContent(agent()->tool(UpdateSettingsTool::class, ['changes' => settingChanges([
            'stop_loss.complaints' => ['value' => 4, 'current' => 2, 'default' => 2],
            'pace.sending_hours' => ['value' => ['09:00', '17:00'], 'current' => null],
        ])])->assertOk());

        expect($answer['changed'])->toBe(settingChanges([
            'pace.sending_hours' => ['from' => null, 'to' => ['09:00', '17:00'], 'source' => 'stored', 'reaches' => 'drafts only: a campaign started or scheduled keeps the default pace it started with (speed_up_campaign and slow_down_campaign change its own)'],
            'stop_loss.complaints' => ['from' => 2, 'to' => 4, 'source' => 'stored', 'reaches' => 'running campaigns and their sending domain\'s last 24 hours, at the next check; a campaign\'s own thresholds still win for it'],
        ]))
            ->and($answer['campaigns'])->toBe([['key' => 'spring', 'name' => $running->name, 'status' => 'sending', 'own_thresholds' => ['complaints']]])
            ->and($answer['campaigns_total'])->toBe(1)
            ->and($answer['notes'])->toBe([]);

        // One change that can't be made changes nothing.
        agent()->tool(UpdateSettingsTool::class, ['changes' => settingChanges([
            'pace.first_day' => ['value' => 500, 'current' => 100],
            'pace.per_minute' => ['value' => 0, 'current' => 10],
        ])])->assertHasErrors(['per_minute can\'t be used: it is a whole number from 1 to 10000']);

        expect(Settings::value('pace.first_day'))->toBe(100)
            ->and(StoredSetting::query()->count())->toBe(2);
    })->with('databases');

    it('refuses a change written against a value that moved, naming what holds and the config\'s', function (string $driver): void {
        useDatabase($driver);
        agent()->tool(UpdateSettingsTool::class, ['changes' => settingChanges(['stop_loss.complaint_rate' => ['value' => 0.1, 'current' => 0.08, 'default' => 0.08]])])->assertOk();

        agent()->tool(UpdateSettingsTool::class, ['changes' => settingChanges([
            'stop_loss.complaint_rate' => ['value' => 0.2, 'current' => 0.08, 'default' => 0.08],
            'pace.first_day' => ['value' => 50, 'current' => 100],
        ])])->assertHasErrors(['Nothing was changed: the settings don\'t hold what the change was written against. Now stop_loss.complaint_rate holds 0.1 and the config\'s value is 0.08.']);

        config()->set('campaigns.stop_loss.complaint_rate', 0.05);

        agent()->tool(UpdateSettingsTool::class, ['changes' => settingChanges(['stop_loss.complaint_rate' => ['value' => 0.2, 'current' => 0.1, 'default' => 0.08]])])
            ->assertHasErrors(['stop_loss.complaint_rate holds 0.1 and the config\'s value is 0.05']);

        expect(Settings::value('pace.first_day'))->toBe(100)->and(Settings::value('stop_loss.complaint_rate'))->toBe(0.1);
    })->with('databases');

    it('refuses what can\'t be stored, and what the person couldn\'t read in the call', function (array $changes, string $error): void {
        agent()->tool(UpdateSettingsTool::class, ['changes' => settingChanges($changes)])->assertHasErrors([$error]);

        expect(StoredSetting::query()->count())->toBe(0);
    })->with([
        'a key of the config only' => [['mail.domain' => ['value' => 'x.example.com', 'current' => null]], 'There is no setting "mail.domain" that can be changed here'],
        'nothing' => [[], 'The changes name at least one setting'],
        'no current' => [['pace.first_day' => ['value' => 200]], 'its change needs current'],
        'a stop-loss limit without its default' => [['stop_loss.complaints' => ['value' => 9, 'current' => 2]], 'its change needs default'],
        'a reset without its default' => [['pace.first_day' => ['reset' => true, 'current' => 100]], 'its change needs default'],
        'a value and a reset' => [['pace.first_day' => ['reset' => true, 'value' => 3, 'current' => 100, 'default' => 100]], 'a reset gives no value'],
        'neither' => [['pace.first_day' => ['current' => 100]], 'its change gives a value, or reset: true'],
        'a field of its own' => [['pace.first_day' => ['value' => 3, 'current' => 100, 'why' => 'x']], 'not why'],
        'a rate over 100' => [['stop_loss.complaint_rate' => ['value' => 101, 'current' => 0.08, 'default' => 0.08]], 'a percentage from 0 to 100'],
        'a count that isn\'t whole' => [['stop_loss.complaints' => ['value' => 2.5, 'current' => 2, 'default' => 2]], 'a whole number from 0 to 100,000,000'],
        'an order it doesn\'t know' => [['send_order.default' => ['value' => 'fastest', 'current' => 'verified']], '"verified" or "engagement"'],
        'no risk budget' => [['send_order.risk_budget' => ['value' => 0, 'current' => 0.5]], 'above 0, up to 1'],
        'a risk budget past the limit' => [['send_order.risk_budget' => ['value' => 1.5, 'current' => 0.5]], 'above 0, up to 1'],
        'a hold back below none' => [['send_order.hold_back' => ['value' => -1, 'current' => null]], 'from 0 to 1,000,000'],
        'a hold back past the most' => [['send_order.hold_back' => ['value' => 2_000_000, 'current' => null]], 'from 0 to 1,000,000'],
        'a hold back in words' => [['send_order.hold_back' => ['value' => '3', 'current' => null]], 'from 0 to 1,000,000'],
        'a sunset of 0' => [['engagement.sunset_emails' => ['value' => 0, 'current' => null]], 'a whole number from 1 to 1000, or null'],
        'a switch that is a number' => [['addresses.leave_out_undeliverable' => ['value' => 0, 'current' => true]], 'it is true or false'],
        'an address that isn\'t one' => [['mail.reply_to' => ['value' => 'nobody', 'current' => null]], 'an email address that can be mailed'],
        'no alert address' => [['alert_address' => ['value' => null, 'current' => null]], 'it can\'t be cleared'],
        'an alert address given back to a config with none' => [['alert_address' => ['reset' => true, 'current' => null, 'default' => null]], 'the config has none to give back'],
    ]);

    it('takes the settings nested as the config nests them, and refuses a shape it can\'t read', function (array $changes, ?string $error): void {
        $response = agent()->tool(UpdateSettingsTool::class, ['changes' => $changes]);

        if ($error === null) {
            $response->assertOk();

            expect(Settings::value('pace.first_day'))->toBe(50);

            return;
        }

        $response->assertHasErrors([$error]);

        expect(StoredSetting::query()->count())->toBe(0);
    })->with([
        'nested' => [['pace' => ['first_day' => ['value' => 50, 'current' => 100]]], null],
        'by its dotted name' => [['pace.first_day' => ['value' => 50, 'current' => 100]], null],
        'named twice' => [['pace.first_day' => ['value' => 50, 'current' => 100], 'pace' => ['first_day' => ['value' => 5000, 'current' => 100]]], 'The setting pace.first_day can\'t be used: it is named twice in this call.'],
        'a group that is a value' => [['pace' => 200], 'is an object of its settings, such as {"pace": {"first_day": {"value": ..., "current": ...}}}'],
        'an empty group' => [['stop_loss' => []], 'such as {"stop_loss": {"early_until"'],
        'an unknown group' => [['queue' => ['name' => ['value' => 'x', 'current' => 'campaigns']]], 'There is no setting "queue"'],
        'an unknown setting of a group' => [['pace' => ['speed' => ['value' => 1, 'current' => 1]]], 'There is no setting "pace.speed"'],
        'a setting that is a value' => [['pace' => ['first_day' => 200]], 'its change is an object'],
        'a list' => [[['value' => 1]], 'There is no setting "0"'],
    ]);

    it('switches off and on again, its history as true and false', function (string $driver): void {
        useDatabase($driver);
        agent()->tool(UpdateSettingsTool::class, ['changes' => ['addresses' => ['leave_out_undeliverable' => ['value' => false, 'current' => true]]]])->assertOk();

        $off = structuredContent(agent(Rights::Read)->tool(GetSettingsTool::class)->assertOk())['settings']['addresses']['leave_out_undeliverable'];

        agent()->tool(UpdateSettingsTool::class, ['changes' => ['addresses' => ['leave_out_undeliverable' => ['reset' => true, 'current' => false, 'default' => true]]]])->assertOk();

        $history = structuredContent(agent(Rights::Read)->tool(GetSettingsTool::class, ['setting' => 'addresses.leave_out_undeliverable'])->assertOk())['history'];

        expect($off)->toMatchArray(['value' => false, 'config' => true, 'source' => 'stored'])
            ->and(array_column($history, 'value'))->toBe([true, false])
            ->and(Settings::value('addresses.leave_out_undeliverable'))->toBeTrue();
    })->with('databases');

    it('refuses a change another made meanwhile, unreported', function (string $driver): void {
        useDatabase($driver);
        Exceptions::fake();
        $table = (new StoredSetting)->getTable();
        config()->set('database.connections.another', config('database.connections.'.DB::getDefaultConnection()));
        $raced = false;

        // Another request stores the same version first, on its own
        // connection, between this one's read and its insert.
        DB::beforeExecuting(function (string $query) use (&$raced, $table): void {
            if (! $raced && str_starts_with($query, 'insert into') && str_contains($query, $table)) {
                $raced = true;
                DB::connection('another')->table($table)->insert(['key' => 'pace.first_day', 'value' => json_encode(['value' => 7]), 'version' => 1, 'changed_by' => 'another', 'created_at' => now()]);
            }
        });

        agent()->tool(UpdateSettingsTool::class, ['changes' => settingChanges(['pace.first_day' => ['value' => 300, 'current' => 100]])])
            ->assertHasErrors(['A setting changed while this change was being made, so nothing was changed.']);
        Settings::current()->forget();

        expect(Settings::value('pace.first_day'))->toBe(7);
        Exceptions::assertNothingReported();
        DB::purge('another');
    })->with(['mysql', 'pgsql']);

    it('mails every change to the alert address, and a changed alert address to the one it replaced', function (): void {
        config()->set('campaigns.alert_address', 'config@example.com');

        agent()->tool(UpdateSettingsTool::class, ['changes' => settingChanges([
            'alert_address' => ['value' => 'New@Example.com', 'current' => 'config@example.com'],
            'stop_loss.complaints' => ['value' => 0, 'current' => 2, 'default' => 2],
        ])])->assertOk();

        Mail::assertSentCount(2);

        foreach (['config@example.com', 'new@example.com'] as $address) {
            Mail::assertSent(CampaignAlertMail::class, fn (CampaignAlertMail $mail): bool => $mail->hasTo($address)
                && $mail->heading === 'Example: campaign settings changed'
                && $mail->lines[0] === 'laptop changed these campaign settings:'
                && $mail->lines[1] === 'alert_address, from "config@example.com" to "new@example.com"'
                && $mail->lines[2] === 'stop_loss.complaints, from 2 to 0');
        }

        agent()->tool(SetHouseRulesTool::class, ['text' => 'Ask before every start.', 'replaces' => 0])->assertOk();

        Mail::assertSentCount(3);
        Mail::assertSent(CampaignAlertMail::class, fn (CampaignAlertMail $mail): bool => $mail->hasTo('new@example.com')
            && $mail->lines[1] === "The house rules every agent session follows now read:\n\nAsk before every start.");
    });

    it('reports an alert the mailer refuses without the address it names', function (): void {
        Exceptions::fake();
        config()->set('campaigns.alert_address', 'old@example.com');
        Mail::shouldReceive('to')->andThrow(new RuntimeException('550 5.1.1 <old@example.com>: Recipient address rejected'));

        agent()->tool(UpdateSettingsTool::class, ['changes' => settingChanges(['alert_address' => ['value' => 'new@example.com', 'current' => 'old@example.com']])])->assertOk();

        Exceptions::assertReported(fn (CampaignsException $exception): bool => str_starts_with($exception->getMessage(), 'The alert mail could not be sent (RuntimeException): 550 5.1.1')
            && ! str_contains($exception->getMessage(), 'old@example.com')
            && $exception->getPrevious() === null);
        Exceptions::assertNotReported(RuntimeException::class);
    });

    it('refuses a clash inside an app\'s own transaction without spoiling it, and mails nothing for a change rolled back', function (string $driver): void {
        useDatabase($driver);
        Exceptions::fake();
        config()->set('campaigns.alert_address', 'alerts@example.com');
        $table = (new StoredSetting)->getTable();
        $clash = function (string $key) use ($table): void {
            $raced = false;

            DB::beforeExecuting(function (string $query) use (&$raced, $table, $key): void {
                if (! $raced && str_starts_with($query, 'insert into') && str_contains($query, $table)) {
                    $raced = true;
                    DB::connection()->table($table)->insert(['key' => $key, 'value' => json_encode(['value' => 'Theirs.']), 'version' => 1, 'changed_by' => 'another', 'created_at' => now()]);
                }
            });
        };

        DB::transaction(function () use ($clash): void {
            $clash('pace.first_day');

            expect(fn () => app(UpdateSettingsAction::class)->execute(['pace.first_day' => ['value' => 300, 'current' => 100]]))
                ->toThrow(CampaignsException::class, 'A setting changed while this change was being made');

            // The app's transaction goes on.
            CampaignList::factory()->create(['key' => 'after-the-clash']);
        });

        DB::transaction(function () use ($clash): void {
            $clash(Settings::HOUSE_RULES);

            expect(fn () => app(SetHouseRulesAction::class)->execute('Mine.', 0))
                ->toThrow(CampaignsException::class, 'The house rules are at version 1');
        });

        expect(CampaignList::query()->where('key', 'after-the-clash')->exists())->toBeTrue()
            ->and(StoredSetting::query()->count())->toBe(0);

        // A change the app's transaction rolls back is never mailed.
        rescue(fn () => DB::transaction(function (): void {
            app(UpdateSettingsAction::class)->execute(['pace.first_day' => ['value' => 300, 'current' => 100]]);
            app(SetHouseRulesAction::class)->execute('Mine.', 0);

            throw new RuntimeException('The app changed its mind.');
        }), report: false);

        expect(StoredSetting::query()->count())->toBe(0);
        Mail::assertNothingSent();
        Exceptions::assertNothingReported();
    })->with('databases');

    it('says nobody was told when no alert address is set', function (): void {
        $answer = structuredContent(agent()->tool(UpdateSettingsTool::class, ['changes' => settingChanges(['pace.first_day' => ['value' => 300, 'current' => 100]])])->assertOk());

        expect($answer['notes'])->toBe([UpdateSettingsTool::UNSEEN]);
        Mail::assertNothingSent();
    });

    it('is offered to full rights only, and asks the person first', function (): void {
        agent(Rights::Read)->tool(UpdateSettingsTool::class, ['changes' => settingChanges(['pace.first_day' => ['value' => 3, 'current' => 100]])])->assertNotRegistered();
        agent(Rights::Read)->tool(SetHouseRulesTool::class, ['text' => 'x', 'replaces' => 0])->assertNotRegistered();

        expect(app(UpdateSettingsTool::class)->requiresApproval())->toBeTrue()
            ->and(app(SetHouseRulesTool::class)->requiresApproval())->toBeTrue();
    });
});

describe('set_house_rules', function (): void {
    it('keeps each version with who wrote it, from the version it was written from', function (string $driver): void {
        useDatabase($driver);
        config()->set('app.name', 'Acme');

        expect(structuredContent(agent()->tool(SetHouseRulesTool::class, ['text' => "  Ask before every start.\r\nNever mail members directly.  ", 'replaces' => 0])->assertOk()))
            ->toBe(['version' => 1, 'text' => "Ask before every start.\nNever mail members directly.", 'in_instructions' => true, 'notes' => [UpdateSettingsTool::UNSEEN]]);

        agent()->tool(SetHouseRulesTool::class, ['text' => 'Written from nothing.', 'replaces' => 0])
            ->assertHasErrors(['The house rules are at version 1, not the one this text was written from']);
        agent()->tool(SetHouseRulesTool::class, ['text' => 'Written from the future.', 'replaces' => 5])
            ->assertHasErrors(['The house rules are at version 1']);

        expect(CampaignsServer::instructions())->toEndWith("\n\n".str_replace(':version', '1', CampaignsServer::HOUSE_RULES_HEADING)."\nAsk before every start.\nNever mail members directly.")
            ->and(structuredContent(agent(Rights::Read)->tool(OverviewTool::class)->assertOk())['house_rules'])
            ->toMatchArray(['text' => "Ask before every start.\nNever mail members directly.", 'version' => 1, 'changed_by' => 'laptop', 'in_instructions' => true]);

        agent()->tool(SetHouseRulesTool::class, ['text' => null, 'replaces' => 1])->assertOk();

        expect(CampaignsServer::instructions())->not->toContain('House rules')
            ->and(structuredContent(agent(Rights::Read)->tool(OverviewTool::class)->assertOk())['house_rules'])->toMatchArray(['text' => null, 'version' => 2, 'in_instructions' => false])
            ->and(array_column(structuredContent(agent(Rights::Read)->tool(GetSettingsTool::class, ['setting' => 'house_rules'])->assertOk())['history'], 'value'))
            ->toBe([null, "Ask before every start.\nNever mail members directly."]);
    })->with('databases');

    it('refuses rules a client would cut, a blank text, a control character, and a text left out', function (): void {
        config()->set('campaigns.mcp.instructions', 'Acme sells shoes.');
        $room = CampaignsServer::houseRulesRoom(1);

        agent()->tool(SetHouseRulesTool::class, ['text' => str_repeat('a', $room + 1), 'replaces' => 0])
            ->assertHasErrors(['The house rules are '.($room + 1).' characters long', "they can be at most {$room} characters now"]);
        agent()->tool(SetHouseRulesTool::class, ['text' => "Tabs\tare not kept.", 'replaces' => 0])->assertHasErrors(['only line breaks are kept']);
        agent()->tool(SetHouseRulesTool::class, ['text' => "A separator\u{2028}here.", 'replaces' => 0])->assertHasErrors(['only line breaks are kept']);
        agent()->tool(SetHouseRulesTool::class, ['text' => "  \n ", 'replaces' => 0])->assertHasErrors(['they are blank; give null to clear them']);
        // A client that drops blank arguments would clear the rules.
        agent()->tool(SetHouseRulesTool::class, ['text' => '', 'replaces' => 0])->assertHasErrors(['give text']);

        agent()->tool(SetHouseRulesTool::class, ['text' => str_repeat('a', $room), 'replaces' => 0])->assertOk();

        expect(mb_strlen(CampaignsServer::instructions()))->toBe(CampaignsServer::INSTRUCTIONS_LIMIT);
    });

    it('never takes the server down: rules that no longer fit, or can\'t be read, are left out', function (): void {
        Exceptions::fake();
        app(SetHouseRulesAction::class)->execute(str_repeat('a', CampaignsServer::houseRulesRoom(1)), 0, 'Ada');

        // The app's own text grew since.
        config()->set('campaigns.mcp.instructions', 'Acme sells shoes and socks.');
        Settings::current()->forget();

        $overview = structuredContent(agent(Rights::Read)->tool(OverviewTool::class)->assertOk());

        expect(CampaignsServer::instructions())->toEndWith('Acme sells shoes and socks.')
            ->and(CampaignsServer::houseRulesLeftOut())->toBeTrue()
            ->and($overview['house_rules']['in_instructions'])->toBeFalse()
            ->and($overview['sending']['notes'])->toContain('The house rules are left out of the server\'s instructions: beside the package\'s and the app\'s own (campaigns.mcp.instructions) they pass the 4096 characters a client keeps. house_rules here has them; shorten them with set_house_rules.');

        Schema::drop('campaign_stored_settings');
        Settings::current()->forget();

        expect(CampaignsServer::instructions())->toEndWith('Acme sells shoes and socks.');
        Exceptions::assertReportedCount(1);

        // The package's and the app's own text alone, too long, still throws.
        config()->set('campaigns.mcp.instructions', str_repeat('a', CampaignsServer::INSTRUCTIONS_LIMIT));

        expect(fn (): string => CampaignsServer::instructions())->toThrow(CampaignsException::class, 'Shorten campaigns.mcp.instructions');
    });
});

describe('the overview', function (): void {
    it('carries the settings with their sources, and the lists\' descriptions while they fit', function (): void {
        config()->set('campaigns.pace.per_minute', 25);
        CampaignList::factory()->create(['key' => 'readers', 'description' => 'Readers of the blog; mail them weekly at most.']);
        agent()->tool(UpdateSettingsTool::class, ['changes' => settingChanges(['pace.first_day' => ['value' => 300, 'current' => 100]])])->assertOk();

        $overview = structuredContent(agent(Rights::Read)->tool(OverviewTool::class)->assertOk());

        expect($overview['settings'])->toHaveKeys(['pace.first_day', 'engagement.sunset_emails', 'alert_address', 'mail.reply_to', 'stop_loss.complaints'])
            ->and($overview['settings']['pace']['first_day'])->toBe(['value' => 300, 'source' => 'stored'])
            ->and($overview['settings']['pace']['per_minute'])->toBe(['value' => 25, 'source' => 'config'])
            ->and($overview['settings']['pace']['daily_growth'])->toBe(['value' => 20, 'source' => 'default'])
            ->and($overview['lists'][0]['description'])->toBe('Readers of the blog; mail them weekly at most.')
            ->and($overview['lists_note'])->toBeNull();
    });

    it('keeps a page of the house rules\' history under the answer limit at their longest', function (): void {
        // Quotes are the costliest characters they may hold.
        $text = str_repeat('"', CampaignsServer::houseRulesRoom(GetSettingsTool::HOUSE_RULES_PER_PAGE + 1));

        foreach (range(0, GetSettingsTool::HOUSE_RULES_PER_PAGE) as $version) {
            app(SetHouseRulesAction::class)->execute($text, $version, str_repeat('"', 255));
        }

        $history = structuredContent(agent(Rights::Read)->tool(GetSettingsTool::class, ['setting' => 'house_rules'])->assertOk()->assertHasNoErrors());

        expect($history['history'])->toHaveCount(GetSettingsTool::HOUSE_RULES_PER_PAGE)->and($history['pages'])->toBe(2);
    });
});
