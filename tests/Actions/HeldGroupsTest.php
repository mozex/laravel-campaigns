<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Mozex\Campaigns\Actions\ChangeEmailAction;
use Mozex\Campaigns\Actions\EnforceStopLossAction;
use Mozex\Campaigns\Actions\ForgetSubscriberAction;
use Mozex\Campaigns\Actions\HoldGroupsAction;
use Mozex\Campaigns\Actions\PumpCampaignsAction;
use Mozex\Campaigns\Actions\RecordFeedbackAction;
use Mozex\Campaigns\Actions\ReleaseHeldAction;
use Mozex\Campaigns\Addresses\BounceRates;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Enums\AddressVerdict;
use Mozex\Campaigns\Enums\CampaignStatus;
use Mozex\Campaigns\Enums\DeliveryFailure;
use Mozex\Campaigns\Enums\FeedbackType;
use Mozex\Campaigns\Enums\MailboxProvider;
use Mozex\Campaigns\Enums\MessageStatus;
use Mozex\Campaigns\Enums\SendFailure;
use Mozex\Campaigns\Events\CampaignGroupHeldEvent;
use Mozex\Campaigns\Jobs\ProcessFeedbackJob;
use Mozex\Campaigns\Jobs\SendMessageJob;
use Mozex\Campaigns\Mail\CampaignAlertMail;
use Mozex\Campaigns\Models\Campaign;
use Mozex\Campaigns\Models\CampaignMessage;
use Mozex\Campaigns\Models\ProviderEvent;
use Mozex\Campaigns\Reports\CampaignProgress;
use Mozex\Campaigns\Reports\CampaignReport;
use Mozex\Campaigns\Sending\AppliedFeedback;
use Mozex\Campaigns\Sending\Feedback;
use Mozex\Campaigns\Sending\SendFailed;
use Mozex\Campaigns\Support\ConsentContext;

const GROUP = 'other:unchecked';

beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-03-02 12:00:00'));
    config()->set(['campaigns.enabled' => true, 'campaigns.alert_address' => 'alerts@example.com', 'campaigns.name' => 'Example']);
    // Limits neither the campaign nor its domain reaches.
    config()->set(['campaigns.stop_loss.early_hard_bounces' => 1000, 'campaigns.stop_loss.early_hard_bounce_rate' => 100, 'campaigns.stop_loss.hard_bounce_rate' => 100]);
    Queue::fake([SendMessageJob::class]);
});

/**
 * A sending campaign whose every email is in GROUP, estimated at 3% with a
 * range reaching 5% (so held once its share's low end passes 5%).
 */
function groupCampaign(int $recipients = 120, string $key = 'news'): Campaign
{
    $campaign = sendingCampaign($recipients, key: $key, list: $key);
    $campaign->forceFill(['risk_groups' => [GROUP => ['rate' => 300, 'top' => 500]]])->save();

    return $campaign->refresh();
}

/**
 * Marks the campaign's first emails sent an hour ago, the first $hard of
 * them hard bounces.
 */
function sentInGroup(Campaign $campaign, int $sent, int $hard, ?Carbon $at = null, bool $readsBack = true): void
{
    $ids = CampaignMessage::query()->where('campaign_id', $campaign->id)->where('status', MessageStatus::Pending)->orderBy('position')->limit($sent)->pluck('id')->all();
    $at ??= now()->subHour();

    CampaignMessage::query()->whereIn('id', $ids)->update(['status' => MessageStatus::Delivered, 'sent_at' => $at, 'delivered_at' => $at, 'reads_back' => $readsBack]);
    CampaignMessage::query()->whereIn('id', array_slice($ids, 0, $hard))->update(['status' => MessageStatus::Failed, 'failure_reason' => DeliveryFailure::HardBounce->value, 'failed_at' => $at]);
}

function bounceIn(Campaign $campaign, ?string $group = GROUP): void
{
    app(EnforceStopLossAction::class)->execute(new AppliedFeedback($campaign->id, DeliveryFailure::HardBounce, riskGroup: $group));
}

/**
 * @return array<string, int>
 */
function groupStatuses(Campaign $campaign): array
{
    return CampaignMessage::query()->where('campaign_id', $campaign->id)->toBase()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status')->map(fn (mixed $total): int => (int) $total)->sortKeys()->all();
}

it('keeps each group\'s estimate as its start read it', function (): void {
    $campaign = sendingCampaign(3);
    $risk = BounceRates::current()->risk(MailboxProvider::Other, AddressVerdict::Unchecked);

    expect($campaign->risk_groups)->toBe([GROUP => ['rate' => $risk->chance, 'top' => (int) round(100 * BounceRates::current()->of($risk)['high'])]])
        ->and(CampaignMessage::query()->pluck('risk_group')->unique()->all())->toBe([GROUP]);
});

it('holds the rest of a group bouncing well above its estimate, tells the alert address, and shows why', function (string $driver): void {
    useDatabase($driver);
    Mail::fake();
    $heard = [];
    Event::listen(CampaignGroupHeldEvent::class, function (CampaignGroupHeldEvent $event) use (&$heard): void {
        $heard[] = [$event->campaign->id, $event->group, $event->held, $event->reason];
    });
    $campaign = groupCampaign();
    sentInGroup($campaign, 60, 9);

    bounceIn($campaign);

    $why = '9 of its 60 emails bounced hard (15%), well above the 3% expected, whose range reached 5%.';

    expect(groupStatuses($campaign))->toBe(['delivered' => 51, 'failed' => 9, 'held' => 60])
        ->and($heard)->toBe([[$campaign->id, GROUP, 60, $why]])
        ->and($campaign->fresh()->status)->toBe(CampaignStatus::Sending)
        ->and(CampaignProgress::heldGroups($campaign->fresh()))->toBe([['group' => GROUP, 'held' => 60, 'held_at' => now()->toIso8601String(), 'why' => $why]]);

    Mail::assertSent(CampaignAlertMail::class, fn (CampaignAlertMail $mail): bool => $mail->hasTo('alerts@example.com')
        && $mail->heading === 'Example: the campaign "News" held a group of addresses'
        && $mail->lines === [
            'The campaign "News" (news) holds back its 60 unsent emails to the group other:unchecked, which bounces well above its estimate. It keeps sending to everyone else. Why:',
            $why,
            'Its status lists the groups it holds (held_groups). Find out why the group bounces before releasing it (release_held).',
        ]);

    // Held already: a later bounce changes nothing.
    sentInGroup($campaign, 0, 0);
    bounceIn($campaign);

    expect($heard)->toHaveCount(1);
})->with('databases');

it('leaves the group\'s queued emails to go, and holds through the send job\'s own hard bounce', function (string $driver): void {
    useDatabase($driver);
    $campaign = groupCampaign(120);
    sentInGroup($campaign, 60, 8);
    app(PumpCampaignsAction::class)->execute();
    $jobs = Queue::pushed(SendMessageJob::class);

    // The first refused for a mailbox that doesn't exist: 9 of 61.
    fakeDriver()->failNext(new SendFailed(SendFailure::Rejected, 'No such mailbox.', 550, DeliveryFailure::HardBounce, '5.1.1'));

    foreach ($jobs as $job) {
        app()->call([$job, 'handle']);
    }

    expect($jobs)->toHaveCount(10)
        ->and(fakeDriver()->sent())->toHaveCount(9)
        ->and(groupStatuses($campaign))->toBe(['delivered' => 52, 'failed' => 9, 'held' => 50, 'sent' => 9]);
})->with('databases');

it('holds nothing within reach of its estimate, before 50 sends or 3 bounces, or with hold_groups off', function (): void {
    $campaign = groupCampaign();

    // 8 of 60 is 13%, but the share's low end stays under 5%.
    sentInGroup($campaign, 60, 8);
    bounceIn($campaign);
    expect(groupStatuses($campaign)['held'] ?? 0)->toBe(0);

    // Through a driver that reads nothing back, no bounce would come.
    $unread = groupCampaign(120, 'unread');
    sentInGroup($unread, 60, 30, readsBack: false);
    bounceIn($unread);
    expect(groupStatuses($unread)['held'] ?? 0)->toBe(0);

    $few = groupCampaign(60, 'few');
    sentInGroup($few, 49, 30);
    bounceIn($few);
    expect(groupStatuses($few)['held'] ?? 0)->toBe(0);

    $off = groupCampaign(120, 'off');
    $off->forceFill(['order_settings' => [...$off->order_settings ?? [], 'hold_groups' => false]])->save();
    sentInGroup($off, 60, 30);
    bounceIn($off);
    expect(groupStatuses($off)['held'] ?? 0)->toBe(0);

    // The stored default, for a campaign whose settings don't say.
    $stored = groupCampaign(120, 'stored');
    $stored->forceFill(['order_settings' => null])->save();
    config()->set('campaigns.send_order.hold_groups', false);
    sentInGroup($stored, 60, 30);
    bounceIn($stored);
    expect(groupStatuses($stored)['held'] ?? 0)->toBe(0);
});

it('never holds a group its start kept no estimate for, nor one a bounce didn\'t name', function (): void {
    $campaign = groupCampaign();
    sentInGroup($campaign, 60, 30);

    bounceIn($campaign, null);
    expect(groupStatuses($campaign)['held'] ?? 0)->toBe(0);

    $campaign->forceFill(['risk_groups' => null])->save();
    bounceIn($campaign->refresh());
    expect(groupStatuses($campaign)['held'] ?? 0)->toBe(0);
});

it('holds the group of a paused campaign, and holds nothing of a completed one', function (): void {
    $campaign = groupCampaign();
    sentInGroup($campaign, 60, 9);
    $campaign->forceFill(['status' => CampaignStatus::Paused, 'paused_at' => now()])->save();

    bounceIn($campaign);

    expect(groupStatuses($campaign)['held'])->toBe(60);

    $done = groupCampaign(120, 'done');
    sentInGroup($done, 60, 9);
    $done->forceFill(['status' => CampaignStatus::Completed, 'completed_at' => now()])->save();

    bounceIn($done);

    expect(groupStatuses($done)['held'] ?? 0)->toBe(0);
});

/**
 * The release, reading the pending emails three at a time, so its scan
 * goes on from one chunk to the next.
 */
function release(Campaign $campaign, string $group = GROUP, ?string $by = null): int
{
    $release = new class extends ReleaseHeldAction
    {
        protected const CHUNK = 3;
    };

    return $release->execute($campaign, $group, $by);
}

it('releases a group spread evenly through the emails still to send, and measures it again from the release', function (string $driver): void {
    useDatabase($driver);
    $campaign = groupCampaign(120);
    sentInGroup($campaign, 60, 9);
    bounceIn($campaign);

    // Ten of the group's held emails go back to pending by other ways
    // (here: by hand) to give the release pending emails to spread among.
    $pending = CampaignMessage::query()->where('campaign_id', $campaign->id)->where('status', MessageStatus::Held)->orderBy('position')->limit(10)->get(['id', 'position']);
    CampaignMessage::query()->whereKey($pending->modelKeys())->update(['risk_group' => 'gmail:unchecked', 'status' => MessageStatus::Pending]);
    $positions = $pending->pluck('position')->map(fn (mixed $position): int => (int) $position)->all();

    $released = release($campaign->fresh(), by: 'desk');
    $back = CampaignMessage::query()->where('campaign_id', $campaign->id)->where('risk_group', GROUP)->where('status', MessageStatus::Pending)->orderBy('position')->orderBy('id')->pluck('position')->map(fn (mixed $position): int => (int) $position)->all();

    // 50 among 10: five at each of the pending positions, in order.
    expect($released)->toBe(50)
        ->and(array_count_values($back))->toBe(array_fill_keys($positions, 5))
        ->and($campaign->fresh()->risk_groups[GROUP])->toMatchArray(['released_at' => now()->toIso8601String(), 'released_by' => 'desk', 'released' => 50])
        ->and(CampaignProgress::heldGroups($campaign->fresh()))->toBe([]);

    // The bounces that held it count no more.
    $this->travel(1)->minutes();
    bounceIn($campaign->fresh());
    expect(groupStatuses($campaign)['held'] ?? 0)->toBe(0);
})->with('databases');

it('reads pending emails that share a position a chunk at a time, by key', function (string $driver): void {
    useDatabase($driver);
    $campaign = groupCampaign(120);
    sentInGroup($campaign, 60, 9);
    bounceIn($campaign);
    $shared = CampaignMessage::query()->where('campaign_id', $campaign->id)->where('status', MessageStatus::Held)->orderBy('position')->limit(10)->pluck('id');
    CampaignMessage::query()->whereKey($shared)->update(['risk_group' => 'gmail:unchecked', 'status' => MessageStatus::Pending, 'position' => 7]);

    expect(release($campaign->fresh()))->toBe(50)
        ->and(CampaignMessage::query()->where('campaign_id', $campaign->id)->where('status', MessageStatus::Pending)->pluck('position')->unique()->values()->all())->toBe([7]);
})->with('databases');

it('matches the group by its exact name, and ends a hold whose people all left', function (): void {
    $campaign = groupCampaign(120);
    sentInGroup($campaign, 60, 9);
    bounceIn($campaign);

    expect(fn () => release($campaign->fresh(), 'Other:Unchecked'))->toThrow(CampaignsException::class, 'holds nothing of the group "Other:Unchecked"')
        ->and(groupStatuses($campaign)['held'])->toBe(60);

    CampaignMessage::query()->where('campaign_id', $campaign->id)->where('status', MessageStatus::Held)->update(['status' => MessageStatus::Skipped]);

    expect(release($campaign->fresh()))->toBe(0)
        ->and($campaign->fresh()->risk_groups[GROUP])->toMatchArray(['released' => 0])
        ->and(CampaignProgress::heldGroups($campaign->fresh()))->toBe([]);
});

it('holds a released group again when bounces after the release take it past its estimate', function (string $driver): void {
    useDatabase($driver);
    $campaign = groupCampaign(200);
    sentInGroup($campaign, 60, 9);
    bounceIn($campaign);
    release($campaign->fresh());
    $this->travel(1)->minutes();

    sentInGroup($campaign, 60, 9, now());
    bounceIn($campaign->fresh());

    expect(groupStatuses($campaign))->toBe(['delivered' => 102, 'failed' => 18, 'held' => 80])
        ->and($campaign->fresh()->risk_groups[GROUP])->not->toHaveKey('released_at')
        ->and(CampaignProgress::heldGroups($campaign->fresh())[0]['why'])->toBe('9 of its 60 emails since it was released bounced hard (15%), well above the 3% expected, whose range reached 5%.');
})->with('databases');

it('refuses a release of a completed campaign or of a group it doesn\'t hold', function (): void {
    $campaign = groupCampaign();

    expect(fn () => app(ReleaseHeldAction::class)->execute($campaign, GROUP))->toThrow(CampaignsException::class, 'holds nothing of the group "other:unchecked"');

    sentInGroup($campaign, 60, 9);
    bounceIn($campaign);
    $campaign->forceFill(['status' => CampaignStatus::Completed, 'completed_at' => now()])->save();

    expect(fn () => app(ReleaseHeldAction::class)->execute($campaign, GROUP))->toThrow(CampaignsException::class, 'A completed campaign can\'t be released from a hold.')
        ->and(groupStatuses($campaign)['held'])->toBe(60);
});

it('holds again a held group\'s email that came back to pending, claiming the rest, and completes with emails held', function (string $driver): void {
    useDatabase($driver);
    $campaign = groupCampaign(120);
    sentInGroup($campaign, 60, 9);
    bounceIn($campaign);

    // A claim that lapsed after the hold puts its email back.
    $back = CampaignMessage::query()->where('campaign_id', $campaign->id)->where('status', MessageStatus::Held)->orderBy('position')->first();
    $back->forceFill(['status' => MessageStatus::Pending])->save();
    $other = CampaignMessage::query()->where('campaign_id', $campaign->id)->where('status', MessageStatus::Held)->orderByDesc('position')->first();
    $other->forceFill(['status' => MessageStatus::Pending, 'risk_group' => 'gmail:unchecked'])->save();

    $result = app(PumpCampaignsAction::class)->execute();

    expect($result->claimed)->toBe([$campaign->id => 1])
        ->and($back->fresh()->status)->toBe(MessageStatus::Held)
        ->and($other->fresh()->status)->toBe(MessageStatus::Queued);

    $other->forceFill(['status' => MessageStatus::Delivered, 'sent_at' => now()])->save();

    expect(app(PumpCampaignsAction::class)->execute()->completed)->toBe([$campaign->id])
        ->and($campaign->fresh()->status)->toBe(CampaignStatus::Completed)
        ->and(groupStatuses($campaign)['held'])->toBe(59);
})->with('databases');

it('skips a held email of someone who leaves or changes address, and sends one the service says it took', function (): void {
    $campaign = groupCampaign(120);
    sentInGroup($campaign, 60, 9);
    bounceIn($campaign);
    [$left, $moved, $took] = CampaignMessage::query()->where('campaign_id', $campaign->id)->where('status', MessageStatus::Held)->with('subscriber')->orderBy('id')->limit(3)->get()->all();

    app(ForgetSubscriberAction::class)->execute($left->subscriber);
    app(ChangeEmailAction::class)->execute($moved->subscriber, 'moved@example.org', new ConsentContext('agent'));
    app(RecordFeedbackAction::class)->execute(new Feedback(providerEventId: 'took-it', type: FeedbackType::Delivered, occurredAt: now(), messageUuid: $took->uuid, code: 250), 'fake');
    app()->call([new ProcessFeedbackJob((int) ProviderEvent::query()->where('provider_event_id', 'took-it')->value('id')), 'handle']);

    expect($left->fresh()->status)->toBe(MessageStatus::Skipped)
        ->and($moved->fresh()->status)->toBe(MessageStatus::Skipped)
        ->and($took->fresh()->status)->toBe(MessageStatus::Delivered);
});

it('counts held emails in the report, and gives a report kept before them none', function (): void {
    $campaign = groupCampaign(120);
    sentInGroup($campaign, 60, 9);
    bounceIn($campaign);

    expect(CampaignReport::for($campaign->fresh())['statuses']['held'])->toBe(60);

    $kept = CampaignReport::build($campaign->fresh());
    unset($kept['statuses']['held']);
    $campaign->forceFill(['report' => $kept])->save();

    expect(CampaignReport::for($campaign->fresh())['statuses'])->toHaveKey('held', 0)->toHaveKey('delivered', 51);
});

it('measures the low end of a share as Wilson does', function (): void {
    $action = new class extends HoldGroupsAction
    {
        public static function low(int $count, int $of): float
        {
            return self::lowerBound($count, $of);
        }
    };

    expect(round($action::low(9, 60), 4))->toBe(0.0573)
        ->and(round($action::low(8, 60), 4))->toBe(0.048);
});
