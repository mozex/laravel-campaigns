<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Mcp\Tools\Concerns;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Mozex\Campaigns\Audiences\CampaignAudience;
use Mozex\Campaigns\Enums\CampaignStatus;
use Mozex\Campaigns\Enums\MessageStatus;
use Mozex\Campaigns\Mcp\Schemas;
use Mozex\Campaigns\Models\Campaign;
use Mozex\Campaigns\Models\CampaignMessage;
use Mozex\Campaigns\Reports\CampaignProgress;
use Mozex\Campaigns\Reports\GmailReading;
use Mozex\Campaigns\Reports\Overview;
use Mozex\Campaigns\Reports\ProviderUsage;
use Mozex\Campaigns\Sending\Allowance;
use Mozex\Campaigns\Sending\Pace;
use Mozex\Campaigns\Support\DatabaseErrors;
use PDOException;
use Throwable;

/**
 * What the sending tools share: a campaign named by its key, and an answer
 * showing where its sending stands after the call (as get_campaign_status
 * shows it). Starting, resuming and speeding up also answer the readings an
 * agent checks (Gmail's spam rate for the sending domain, the provider's
 * usage) and what they warn of, a start with what its hard bounces are
 * forecast to do, starting and resuming also when the driver
 * reads nothing back from its service, which the stop-loss and the blocks
 * depend on.
 */
trait SendsCampaigns
{
    /**
     * How long a start's answer may spend reading who it goes to again for
     * the forecast: the start is already made, and a web server that gives up
     * on the answer would read as one that failed.
     */
    protected const FORECAST_SECONDS = 10;

    /**
     * @return array<string, Type>
     */
    protected function output(JsonSchema $schema): array
    {
        return [
            'campaign' => Schemas::progress($schema),
        ];
    }

    /**
     * The output of a tool answering with checked().
     *
     * @return array<string, Type>
     */
    protected static function checkedOutput(JsonSchema $schema): array
    {
        return [
            'campaign' => Schemas::progress($schema),
            'readings' => Schemas::readings($schema),
            'warnings' => $schema->array()->items($schema->string())->description('What the readings and the driver warn of, in words: Gmail\'s spam rate at or above 0.1% (at or above 0.3%, Google\'s stop line), a campaign that would take the account past its plan or quota, for a start hard bounces that may pause it, and, for a start or a resume, a driver that reads nothing back from its service. Tell the person you work for.'),
        ];
    }

    protected static function keyInput(JsonSchema $schema): Type
    {
        return $schema->string()->required()->description('The campaign\'s key.');
    }

    protected static function paceInput(JsonSchema $schema): Type
    {
        return $schema->object()->description(Schemas::PACE);
    }

    protected static function progress(Campaign $campaign): ResponseFactory
    {
        return Response::structured([
            'campaign' => CampaignProgress::of($campaign),
        ]);
    }

    /**
     * The campaign's answer with the readings and their warnings. They are
     * read after the change, which is already made, so one that fails is a
     * warning, never a refusal.
     *
     * @param  ?int  $approved  the recipients a start was approved for, which its freeze makes into messages; null for anything but a start
     */
    protected static function checked(Campaign $campaign, bool $readBack, ?int $approved = null): ResponseFactory
    {
        $warnings = [];
        // A start's forecast, first, since its hold back leaves some of the
        // approved waiting, whom the freeze makes no messages for.
        [$forecastWarning, $waiting] = $approved === null ? [null, 0] : static::forecastWarning($campaign);

        try {
            // A driver an app registered may fail to build with anything.
            $warnings[] = $readBack ? Overview::readsNothingBack() : null;
            $gmail = GmailReading::for($campaign->sendingDomain());
            $usage = ProviderUsage::read();
            $readings = ['gmail' => $gmail, 'usage' => $usage];

            $warnings[] = is_string($gmail['warning'] ?? null) ? $gmail['warning'] : null;
            $warnings[] = ProviderUsage::warning($usage, static::unsent($campaign, $approved === null ? null : $approved - $waiting), static::nextDay($campaign), static::othersUnsent($campaign));

            // Checked here, so a value JSON can't hold never fails the answer
            // to a change already made.
            json_encode($readings, JSON_THROW_ON_ERROR);
        } catch (Throwable $exception) {
            report($exception);
            $readings = null;
            $warnings[] = 'The readings couldn\'t be read ('.class_basename($exception).'), so nothing here says how Gmail\'s spam rate, the provider\'s usage or the driver stand: read get_overview before going on.';
        }

        $warnings[] = $forecastWarning;

        return Response::structured([
            'campaign' => CampaignProgress::of($campaign),
            'readings' => $readings,
            'warnings' => array_values(array_filter($warnings, is_string(...))),
        ]);
    }

    /**
     * What the forecast of a campaign just started warns of, and how many of
     * its approved its hold back leaves waiting. It reads the audience the
     * freeze reads, whose facts no email of its own has changed yet.
     *
     * @return array{0: ?string, 1: int}
     */
    protected static function forecastWarning(Campaign $campaign): array
    {
        // Handed back to a draft on a sync queue: start_error says why.
        if ($campaign->status === CampaignStatus::Draft) {
            return [null, 0];
        }

        try {
            $forecaster = CampaignAudience::for($campaign)->forecaster(static::FORECAST_SECONDS);

            return $forecaster === null
                ? ['Its hard bounces weren\'t forecast again here, since reading so many recipients takes too long: go by the forecast preview_audience gave before the start.', 0]
                // A started campaign takes no hold back, so none is named.
                : [$forecaster->forecast(advise: false)->warning, $forecaster->waiting()];
        } catch (Throwable $exception) {
            // The query holds the domains it asked about.
            report($exception instanceof PDOException ? DatabaseErrors::scrub('forecasting a campaign\'s hard bounces', $exception) : $exception);

            return ['Its hard bounces couldn\'t be forecast ('.class_basename($exception).'): go by the forecast preview_audience gave before the start.', 0];
        }
    }

    /**
     * The campaign's emails still to send: a starting campaign's approved
     * count, less whom its hold back leaves waiting, since its freeze is
     * queued and its messages don't exist yet; none for one that won't send.
     */
    protected static function unsent(Campaign $campaign, ?int $approved): ?int
    {
        return match ($campaign->status) {
            CampaignStatus::Starting => $approved,
            CampaignStatus::Draft, CampaignStatus::Completed, CampaignStatus::Canceled => null,
            default => CampaignMessage::query()
                ->where('campaign_id', $campaign->id)
                ->whereIn('status', [MessageStatus::Pending, MessageStatus::Queued, MessageStatus::Sending])
                ->count(),
        };
    }

    /**
     * The app's other open campaigns' emails still to send, which the same
     * plan pays for. A campaign still starting has none yet: its approved
     * count isn't stored, and its freeze takes seconds.
     */
    protected static function othersUnsent(Campaign $campaign): int
    {
        return CampaignMessage::query()
            ->whereIn('campaign_id', Campaign::query()
                ->select('id')
                ->whereKeyNot($campaign->getKey())
                ->whereIn('status', [CampaignStatus::Scheduled, CampaignStatus::Sending, CampaignStatus::Paused]))
            ->whereIn('status', [MessageStatus::Pending, MessageStatus::Queued, MessageStatus::Sending])
            ->count();
    }

    /**
     * The most the campaign's pace lets it send in the next 24 hours, held
     * to per_minute through a whole day: its first pace day's volume before
     * it starts (that day can't end within them), else what its current
     * pace day has left and the whole next day's volume, since the pump
     * sends a day's volume as fast as per_minute allows and the next day
     * always starts within them (Allowance::for() counts the days alike).
     */
    protected static function nextDay(Campaign $campaign): int
    {
        $pace = Pace::resolve($campaign);
        $started = $campaign->pace_started_at ?? $campaign->started_at;

        if ($started === null) {
            $volume = Pace::dayVolume($pace, 1);
        } else {
            $day = intdiv(max(0, now()->getTimestamp() - $started->getTimestamp()), Allowance::DAY) + 1;
            $dayStart = $started->copy()->addSeconds(($day - 1) * Allowance::DAY);
            $volume = max(0, Pace::dayVolume($pace, $day) - Allowance::claimed([$campaign->id], $dayStart)) + Pace::dayVolume($pace, $day + 1);
        }

        return min($volume, $pace['per_minute'] * 1440);
    }

    /**
     * The pace as given: an empty object arrives as an empty array.
     *
     * @return array<string, mixed>
     */
    protected static function pace(mixed $given): array
    {
        /** @var array<string, mixed> */
        return is_array($given) ? $given : [];
    }
}
