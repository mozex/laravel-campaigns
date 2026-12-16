<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Listeners;

use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Traits\Localizable;
use Mozex\Campaigns\Addresses\Verdicts;
use Mozex\Campaigns\Campaigns;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Events\AddressesUndeliverableEvent;
use Mozex\Campaigns\Events\CampaignFirstComplaintEvent;
use Mozex\Campaigns\Events\CampaignGroupHeldEvent;
use Mozex\Campaigns\Events\CampaignPausedEvent;
use Mozex\Campaigns\Events\CampaignQueueStalledEvent;
use Mozex\Campaigns\Events\QueueStalledEvent;
use Mozex\Campaigns\Events\SettingsChangedEvent;
use Mozex\Campaigns\Mail\CampaignAlertMail;
use Mozex\Campaigns\Sending\SendFailed;
use Mozex\Campaigns\Sending\StopLoss;
use Mozex\Campaigns\Support\EmailAddress;
use Mozex\Campaigns\Support\Settings;
use Throwable;

/**
 * The package's own alert: a mail to the alert address (the stored
 * setting, else campaigns.alert_address; nobody when there is none) when a
 * campaign paused itself (never for a person's own pause), got its first
 * spam report, held a group of addresses bouncing well above its estimate,
 * or has emails waiting on a queue nobody works, and when the
 * campaigns queue's oldest job has waited past
 * campaigns.alerts.queue_minutes. The two stalls share one mark: at most one
 * mail every STALLED_HOURS hours, whichever campaign or the queue itself,
 * since a stopped worker fires both.
 *
 * A run of the address check that found far more people than usual whom no
 * mail can reach is told with why, whoever started it: campaigns leave them
 * out, and a resolver answering wrongly looks the same.
 *
 * A change to the settings or the house rules is never unseen, since only
 * some clients ask the person before a call: each mails the alert address,
 * and a changed alert address the one it replaced too, with every change of
 * the call and who made it.
 *
 * Written in campaigns.locale, the language every email's main content is
 * in, whichever one is current when it goes out: a worker's, the
 * scheduler's, or the visitor's whose request fired the event.
 *
 * Sent at once through the app's default mailer, never queued and never
 * through the campaigns mailer: a stalled queue would hold a queued alert,
 * and the marketing domain may be what the provider just refused. A send
 * that fails is reported without the address, never thrown, so it can't
 * fail what paused.
 */
class SendCampaignAlert
{
    use Localizable;

    /**
     * Hours between two alerts about a stalled queue.
     */
    public const STALLED_HOURS = 6;

    /**
     * The mark in campaigns.cache_store that holds the next stalled-queue
     * alert back.
     */
    public const STALLED_MARK = 'campaigns:alerts:stalled';

    public function paused(CampaignPausedEvent $event): void
    {
        $this->inItsLanguage(function () use ($event): void {
            if (! $event->automatic) {
                return;
            }

            $campaign = $event->campaign;

            $this->send(__('campaigns::mail.alert.paused_subject', ['app' => $this->app(), 'campaign' => $campaign->name]), [
                __('campaigns::mail.alert.paused', ['campaign' => $campaign->name, 'key' => $campaign->key]),
                (string) $event->reason,
                __('campaigns::mail.alert.paused_next'),
            ]);
        });
    }

    public function firstComplaint(CampaignFirstComplaintEvent $event): void
    {
        $this->inItsLanguage(function () use ($event): void {
            $campaign = $event->campaign;
            $limits = StopLoss::thresholds($campaign);

            $this->send(__('campaigns::mail.alert.complaint_subject', ['app' => $this->app(), 'campaign' => $campaign->name]), [
                __('campaigns::mail.alert.complaint', [
                    'campaign' => $campaign->name,
                    'key' => $campaign->key,
                    'count' => number_format((int) $limits['complaints']),
                    'until' => number_format((int) $limits['complaints_until']),
                    'rate' => (string) $limits['complaint_rate'],
                ]),
            ]);
        });
    }

    public function groupHeld(CampaignGroupHeldEvent $event): void
    {
        $this->inItsLanguage(function () use ($event): void {
            $campaign = $event->campaign;

            $this->send(__('campaigns::mail.alert.held_subject', ['app' => $this->app(), 'campaign' => $campaign->name]), [
                __('campaigns::mail.alert.held', [
                    'campaign' => $campaign->name,
                    'key' => $campaign->key,
                    'count' => number_format($event->held),
                    'group' => $event->group,
                ]),
                $event->reason,
                __('campaigns::mail.alert.held_next'),
            ]);
        });
    }

    public function stalled(CampaignQueueStalledEvent $event): void
    {
        $this->inItsLanguage(function () use ($event): void {
            $campaign = $event->campaign;

            $this->sendStalled(__('campaigns::mail.alert.stalled_subject', ['app' => $this->app()]), [
                __('campaigns::mail.alert.stalled', [
                    'count' => number_format($event->stalledMessages),
                    'campaign' => $campaign->name,
                    'key' => $campaign->key,
                    'queue' => (string) config('campaigns.queue.name'),
                    'since' => $event->oldestClaimedAt->format('Y-m-d H:i T'),
                ]),
                __('campaigns::mail.alert.stalled_next', ['hours' => static::STALLED_HOURS]),
            ]);
        });
    }

    public function queueStalled(QueueStalledEvent $event): void
    {
        $this->inItsLanguage(function () use ($event): void {
            $this->sendStalled(__('campaigns::mail.alert.queue_stalled_subject', ['app' => $this->app()]), [
                __('campaigns::mail.alert.queue_stalled', [
                    'queue' => $event->queue,
                    'connection' => $event->connection,
                    'since' => $event->oldestJobAt->format('Y-m-d H:i T'),
                ]),
                __('campaigns::mail.alert.stalled_next', ['hours' => static::STALLED_HOURS]),
            ]);
        });
    }

    public function settingsChanged(SettingsChangedEvent $event): void
    {
        $this->inItsLanguage(function () use ($event): void {
            $recipients = [];
            $replaced = $event->changes['alert_address']['from'] ?? null;

            if (is_string($replaced) && trim($replaced) !== '') {
                $recipients[] = EmailAddress::clean($replaced);
            }

            if (($address = $this->address()) !== null) {
                $recipients[] = EmailAddress::clean($address);
            }

            if ($recipients === []) {
                return;
            }

            $lines = [__('campaigns::mail.alert.settings', ['by' => $event->by ?? __('campaigns::mail.alert.settings_someone')])];

            foreach ($event->changes as $key => $change) {
                $lines[] = $key === Settings::HOUSE_RULES
                    ? __('campaigns::mail.alert.settings_rules')."\n\n".(is_string($change['to']) ? $change['to'] : __('campaigns::mail.alert.settings_no_rules'))
                    : __('campaigns::mail.alert.settings_change', ['setting' => $key, 'from' => static::shown($change['from']), 'to' => static::shown($change['to'])]);
            }

            $lines[] = __('campaigns::mail.alert.settings_next');

            foreach (array_unique($recipients) as $recipient) {
                $this->send(__('campaigns::mail.alert.settings_subject', ['app' => $this->app()]), $lines, $recipient);
            }
        });
    }

    public function undeliverable(AddressesUndeliverableEvent $event): void
    {
        $this->inItsLanguage(function () use ($event): void {
            // An app's own check has a reason of its own, shown as its key.
            $reasons = array_map(function (string $reason, int $people): string {
                $key = "campaigns::mail.alert.undeliverable_reasons.{$reason}";
                $words = __($key);

                return __('campaigns::mail.alert.undeliverable_reason', ['count' => number_format($people), 'reason' => $words === $key ? $reason : $words]);
            }, array_map(strval(...), array_keys($event->reasons)), $event->reasons);

            $this->send(__('campaigns::mail.alert.undeliverable_subject', ['app' => $this->app(), 'count' => number_format($event->people)]), [
                __('campaigns::mail.alert.undeliverable', ['count' => number_format($event->people), 'among' => number_format($event->among)]),
                implode("\n", $reasons),
                Verdicts::leavesOut() ? __('campaigns::mail.alert.undeliverable_left_out') : __('campaigns::mail.alert.undeliverable_mailed'),
                __('campaigns::mail.alert.undeliverable_next'),
            ]);
        });
    }

    /**
     * Builds and sends an alert in campaigns.locale: its words are read as
     * it is built, its layout as it is sent.
     *
     * @param  Closure(): void  $alert
     */
    protected function inItsLanguage(Closure $alert): void
    {
        $locale = config('campaigns.locale');

        $this->withLocale(is_string($locale) && $locale !== '' ? $locale : null, $alert);
    }

    /**
     * Mails a stall unless one went out in the last STALLED_HOURS hours.
     *
     * @param  list<string>  $lines
     */
    protected function sendStalled(string $subject, array $lines): void
    {
        if ($this->address() === null) {
            return;
        }

        $first = rescue(fn (): bool => Cache::store(config('campaigns.cache_store'))
            ->add(static::STALLED_MARK, true, now()->addHours(static::STALLED_HOURS)), false);

        if (! $first) {
            return;
        }

        // A notice that never went out holds nothing back.
        if (! $this->send($subject, $lines)) {
            rescue(fn (): bool => Cache::store(config('campaigns.cache_store'))->forget(static::STALLED_MARK));
        }
    }

    /**
     * Returns whether the mail went out. To the alert address unless
     * another is given.
     *
     * @param  list<string>  $lines
     */
    protected function send(string $subject, array $lines, ?string $to = null): bool
    {
        $address = $to ?? $this->address();

        if ($address === null) {
            return false;
        }

        try {
            Mail::to($address)->send(new CampaignAlertMail($subject, $lines));

            return true;
        } catch (Throwable $exception) {
            // A mailer's refusal quotes the address ("550 5.1.1 <...>:
            // Recipient rejected"), so it is reported scrubbed and unchained.
            report(new CampaignsException(SendFailed::scrub('The alert mail could not be sent ('.class_basename($exception).'): '.mb_scrub($exception->getMessage(), 'UTF-8'), 1000)));

            return false;
        }
    }

    protected function address(): ?string
    {
        $address = Settings::value('alert_address');

        return is_string($address) ? $address : null;
    }

    protected static function shown(mixed $value): string
    {
        return mb_strimwidth((string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 0, 300, '...');
    }

    protected function app(): string
    {
        return app(Campaigns::class)->name();
    }
}
