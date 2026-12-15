<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Audiences;

use Mozex\Campaigns\Addresses\Forecast;

/**
 * Who a campaign would reach, in counts only: no address ever appears.
 * The breakdowns count the recipients; a person on two target lists counts
 * once in each list's number. The dropped reasons don't overlap: someone
 * blocked counts as blocked whatever else holds, then opted out, then
 * sunset, then undeliverable, then left out for another address of their
 * Gmail inbox (opted out, blocked, or mailed already), so recipients and the
 * dropped add up to the targeted. The sunset
 * splits by its reason the same way, and the two add up to it. Waiting are
 * the recipients a hold back leaves for a later campaign: the approved
 * count holds them, the forecast doesn't. The forecast is of a campaign not
 * started yet; null for one that has.
 */
readonly class AudiencePreview
{
    /**
     * @param  array{blocked: int, opted_out: int, sunset: int, undeliverable: int, shared_inbox: int}  $dropped
     * @param  array<string, int>  $byList  by list key
     * @param  array<string, int>  $byLocale  by the subscriber's locale, "none" for none
     * @param  array<string, int>  $byTier
     * @param  array<string, int>  $byProvider
     * @param  array{time: int, ignored_emails: int}  $sunsetBy  the dropped sunset, by SunsetReason
     * @param  array<string, int>  $byVerdict  by the verdict on their address
     */
    public function __construct(
        public int $recipients,
        public int $targeted,
        public array $dropped,
        public array $byList,
        public array $byLocale,
        public array $byTier,
        public array $byProvider,
        public int $unmatchedEmails = 0,
        public array $sunsetBy = ['time' => 0, 'ignored_emails' => 0],
        public array $byVerdict = [],
        public ?Forecast $forecast = null,
        public int $waiting = 0,
    ) {}

    /**
     * @return array{recipients: int, targeted: int, dropped: array{blocked: int, opted_out: int, sunset: int, undeliverable: int, shared_inbox: int}, sunset_by: array{time: int, ignored_emails: int}, by_list: array<string, int>, by_locale: array<string, int>, by_tier: array<string, int>, by_provider: array<string, int>, by_verdict: array<string, int>, unmatched_emails: int, waiting: int, forecast: ?array<string, mixed>}
     */
    public function toArray(): array
    {
        return [
            'recipients' => $this->recipients,
            'targeted' => $this->targeted,
            'dropped' => $this->dropped,
            'sunset_by' => $this->sunsetBy,
            'by_list' => $this->byList,
            'by_locale' => $this->byLocale,
            'by_tier' => $this->byTier,
            'by_provider' => $this->byProvider,
            'by_verdict' => $this->byVerdict,
            'unmatched_emails' => $this->unmatchedEmails,
            'waiting' => $this->waiting,
            'forecast' => $this->forecast?->toArray(),
        ];
    }
}
