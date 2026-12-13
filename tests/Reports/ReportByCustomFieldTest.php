<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Mozex\Campaigns\Actions\ForgetSubscriberAction;
use Mozex\Campaigns\Actions\FreezeReportAction;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Enums\CampaignStatus;
use Mozex\Campaigns\Enums\MessageStatus;
use Mozex\Campaigns\Enums\Rights;
use Mozex\Campaigns\Mcp\Tools\CampaignsTool;
use Mozex\Campaigns\Mcp\Tools\GetCampaignReportTool;
use Mozex\Campaigns\Models\Campaign;
use Mozex\Campaigns\Models\CampaignMessage;
use Mozex\Campaigns\Models\Subscriber;
use Mozex\Campaigns\Reports\CampaignReport;
use Mozex\Campaigns\Reports\ReportSummary;
use Mozex\Campaigns\Reports\SubscriberSummary;

/**
 * A campaign's delivered email to a person holding these custom fields.
 *
 * @param  ?array<string, mixed>  $fields
 * @param  array<string, mixed>  $email
 */
function emailTo(Campaign $campaign, ?array $fields, array $email = []): CampaignMessage
{
    return CampaignMessage::factory()->for($campaign)->for(Subscriber::factory()->create(['custom_fields' => $fields]))->create([
        'status' => MessageStatus::Delivered,
        'sent_at' => now()->subDay(),
        'delivered_at' => now()->subDay(),
        ...$email,
    ]);
}

/**
 * A breakdown's row with these counts, the rest 0.
 *
 * @param  array<string, int>  $counts
 * @return array<string, int>
 */
function rowOf(array $counts): array
{
    return [...array_fill_keys(['messages', 'sends', 'delivered', 'hard_bounces', 'sender_blocked', 'complaints', 'unsubscribes', 'opened', 'clicked'], 0), ...$counts];
}

it('counts a campaign by what its people hold in one field, each value as it is stored, frozen or not', function (string $driver): void {
    useDatabase($driver);
    $campaign = Campaign::factory()->create(['key' => 'spring', 'status' => CampaignStatus::Completed]);
    $read = ['opened_at' => now(), 'clicked_at' => now()];

    emailTo($campaign, ['vip' => true], $read);
    emailTo($campaign, ['vip' => true, 'city' => 'Rome'], ['unsubscribed_at' => now(), 'complained_at' => now()]);
    emailTo($campaign, ['vip' => true], ['status' => MessageStatus::Skipped, 'sent_at' => null, 'delivered_at' => null]);
    emailTo($campaign, ['vip' => false], ['status' => MessageStatus::Failed, 'failure_reason' => 'hard_bounce']);
    // Look-alikes, each a value of its own.
    emailTo($campaign, ['vip' => 'true']);
    emailTo($campaign, ['vip' => 1]);
    emailTo($campaign, ['vip' => '1']);
    emailTo($campaign, ['vip' => 'TRUE']);
    emailTo($campaign, ['city' => 'Rome'], ['opened_at' => now()]);
    emailTo($campaign, ['vip' => null]);
    emailTo($campaign, null, ['status' => MessageStatus::Failed, 'failure_reason' => 'sender_blocked']);
    $left = emailTo($campaign, ['vip' => true], $read);
    app(ForgetSubscriberAction::class)->execute($left->subscriber);
    emailTo(Campaign::factory()->create(), ['vip' => true], $read);

    $report = CampaignReport::byCustomField($campaign, 'vip');
    $one = rowOf(['messages' => 1, 'sends' => 1, 'delivered' => 1]);

    expect($report['field'])->toBe('vip')
        ->and($report['values'])->toBe([
            ['value' => true, ...rowOf(['messages' => 3, 'sends' => 2, 'delivered' => 2, 'complaints' => 1, 'unsubscribes' => 1, 'opened' => 1, 'clicked' => 1])],
            ['value' => false, ...rowOf(['messages' => 1, 'sends' => 1, 'hard_bounces' => 1])],
            ['value' => 'true', ...$one],
            ['value' => 1, ...$one],
            ['value' => '1', ...$one],
            ['value' => 'TRUE', ...$one],
        ])
        ->and($report['without'])->toBe(rowOf(['messages' => 3, 'sends' => 3, 'delivered' => 2, 'sender_blocked' => 1, 'opened' => 1]))
        ->and($report['gone'])->toBe(rowOf(['messages' => 1, 'sends' => 1, 'delivered' => 1, 'opened' => 1, 'clicked' => 1]));

    // Everyone adds up, count by count, to the campaign's own numbers.
    $whole = CampaignReport::build($campaign);
    $sum = fn (string $count): int => array_sum(array_column($report['values'], $count)) + $report['without'][$count] + $report['gone'][$count];

    expect([$sum('messages'), $sum('sends'), $sum('delivered'), $sum('opened'), $sum('complaints')])
        ->toBe([$whole['messages'], $whole['sends'], $whole['delivered'], $whole['opens']['people'], $whole['complaints']]);

    // Frozen, its events gone: the messages still say it.
    app(FreezeReportAction::class)->execute($campaign);
    $answer = structuredContent(agent(Rights::Read)->tool(GetCampaignReportTool::class, ['key' => 'spring', 'custom_field' => 'vip'])->assertOk()->assertHasNoErrors());
    $unasked = structuredContent(agent(Rights::Read)->tool(GetCampaignReportTool::class, ['key' => 'spring'])->assertOk());

    expect($answer['frozen_at'])->not->toBeNull()
        ->and($answer['by_custom_field'])
        ->values->toHaveCount(6)
        ->values_total->toBe(6)
        ->other_values->toBe(rowOf([]))
        ->without->toBe($report['without'])
        ->gone->toBe($report['gone'])
        ->and($answer['by_custom_field']['values'][0])->toBe(['value' => true, ...rowOf(['messages' => 3, 'sends' => 2, 'delivered' => 2, 'complaints' => 1, 'unsubscribes' => 1, 'opened' => 1, 'clicked' => 1])])
        ->and($unasked)->not->toHaveKey('by_custom_field');
})->with('databases');

it('breaks a running campaign down too, and finds nobody under a name no one has', function (): void {
    $campaign = sendingCampaign(2);

    $breakdown = structuredContent(agent(Rights::Read)->tool(GetCampaignReportTool::class, ['key' => 'news', 'custom_field' => 'nope'])->assertOk()->assertHasNoErrors())['by_custom_field'];

    expect($breakdown)->values->toBe([])->values_total->toBe(0)->without->messages->toBe(2)
        ->and($campaign->status)->toBe(CampaignStatus::Sending);
});

it('shows the values the most emails went to, the rest added up, under the answer limit', function (string $character): void {
    $campaign = Campaign::factory()->create(['key' => 'spring']);
    $text = fn (int $n): string => $n.str_repeat($character, 200);

    // 25 values, the last the most common, each with an open or none.
    foreach (range(1, 25) as $n) {
        foreach (range(1, $n > 20 ? 2 : 1) as $_) {
            emailTo($campaign, ['city' => $text($n)], ['opened_at' => $n % 2 === 0 ? now() : null]);
        }
    }

    $answer = structuredContent(agent(Rights::Read)->tool(GetCampaignReportTool::class, ['key' => 'spring', 'custom_field' => 'city'])->assertOk()->assertHasNoErrors());
    $breakdown = $answer['by_custom_field'];

    expect($breakdown['values'])->toHaveCount(ReportSummary::BREAKDOWN)
        ->and(array_slice(array_column($breakdown['values'], 'messages'), 0, 6))->toBe([2, 2, 2, 2, 2, 1])
        ->and(mb_strlen($breakdown['values'][0]['value']))->toBeLessThanOrEqual(SubscriberSummary::FIELD_LENGTH + 3)
        ->and($breakdown['values_total'])->toBe(25)
        ->and($breakdown['other_values']['messages'])->toBe(5)
        ->and(array_sum(array_column($breakdown['values'], 'messages')) + $breakdown['other_values']['messages'])->toBe($answer['messages'])
        ->and(array_sum(array_column($breakdown['values'], 'opened')) + $breakdown['other_values']['opened'])->toBe($answer['opens']['people'])
        ->and(mb_strlen((string) json_encode($answer, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)))->toBeLessThan(CampaignsTool::RESULT_LIMIT);
})->with('costly characters');

it('refuses a name no field can have, and a field that names people rather than groups', function (): void {
    $campaign = Campaign::factory()->create(['key' => 'spring']);

    foreach (['a.b', 'a->b', '1st', "city' or 1=1", ''] as $name) {
        expect(fn () => CampaignReport::byCustomField($campaign, $name))->toThrow(CampaignsException::class, 'custom field names are letters');
    }

    agent(Rights::Read)->tool(GetCampaignReportTool::class, ['key' => 'spring', 'custom_field' => 'a.b'])->assertHasErrors(['custom field names are letters']);

    $people = array_map(fn (int $n): array => ['email' => "p{$n}@example.com", 'custom_fields' => json_encode(['order' => $n, 'plan' => 'pro']), 'created_at' => now(), 'updated_at' => now()], range(1, CampaignReport::FIELD_VALUES + 1));
    foreach (array_chunk($people, 1000) as $chunk) {
        Subscriber::query()->insert($chunk);
    }
    DB::table('campaign_messages')->insertUsing(
        ['uuid', 'campaign_id', 'subscriber_id', 'email', 'position', 'status'],
        DB::table('campaign_subscribers')->selectRaw("id, {$campaign->id}, id, email, id, 'delivered'"),
    );

    expect(CampaignReport::byCustomField($campaign, 'plan')['values'][0]['messages'])->toBe(CampaignReport::FIELD_VALUES + 1)
        ->and(fn () => CampaignReport::byCustomField($campaign, 'order'))->toThrow(CampaignsException::class, 'names people rather than groups');
});
