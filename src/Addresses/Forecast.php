<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Addresses;

/**
 * How many of a campaign's emails will bounce hard, as far as their
 * addresses tell, and how likely that is to pause it (Forecaster works it
 * out). An estimate to decide by: it refuses nothing.
 *
 * The chance of a pause, and what it makes likely, are null when nobody can
 * tell: the app's driver never hears of most bounces, or only people no
 * check has read would bring it about.
 */
readonly class Forecast
{
    /**
     * @param  float  $expected  hard bounces among all its emails
     * @param  float  $low  the fewest and the most, were every group's rate at that end of its 90% range
     * @param  int  $ownEmails  how many of the app's own emails those rates rest on, beside the configured ones
     * @param  ?int  $pauseChance  in percent
     * @param  ?array{emails: int, from: int, to: int, expected: float, pauses_at: int, day: int, limits: string}  $window  the stretch of emails where the most is expected against what pauses it
     * @param  int  $days  how many days its pace takes
     * @param  int  $unchecked  people no address check has read
     * @param  int  $onDeadDomains  people whose domain takes no mail, whom the expected leaves out
     * @param  int  $domainsDue  their domains due a lookup
     * @param  int  $waiting  people the campaign's hold back leaves for a later one, whom the rest leaves out
     * @param  ?bool  $fitsBudget  whether its worst stretch stays within the risk budget; null for the engagement order, which has none
     */
    public function __construct(
        public int $recipients,
        public float $expected,
        public float $low,
        public float $high,
        public int $ownEmails,
        public ?int $pauseChance,
        public ?array $window,
        public int $days,
        public int $unchecked,
        public int $onDeadDomains,
        public int $domainsDue,
        public ?string $warning,
        public int $waiting = 0,
        public ?bool $fitsBudget = null,
    ) {}

    public function isLikelyToPause(): ?bool
    {
        return $this->pauseChance === null ? null : $this->pauseChance >= Forecaster::LIKELY;
    }

    public function mayPause(): ?bool
    {
        return $this->pauseChance === null ? null : $this->pauseChance >= Forecaster::MAY;
    }

    /**
     * @return array{recipients: int, expected_hard_bounces: float, expected_low: float, expected_high: float, own_emails: int, pause_chance: ?int, likely_to_pause: ?bool, may_pause: ?bool, worst_window: ?array{emails: int, from: int, to: int, expected: float, pauses_at: int, day: int, limits: string}, days: int, unchecked: int, on_dead_domains: int, domains_due: int, waiting: int, fits_budget: ?bool, warning: ?string}
     */
    public function toArray(): array
    {
        return [
            'recipients' => $this->recipients,
            'expected_hard_bounces' => $this->expected,
            'expected_low' => $this->low,
            'expected_high' => $this->high,
            'own_emails' => $this->ownEmails,
            'pause_chance' => $this->pauseChance,
            'likely_to_pause' => $this->isLikelyToPause(),
            'may_pause' => $this->mayPause(),
            'worst_window' => $this->window,
            'days' => $this->days,
            'unchecked' => $this->unchecked,
            'on_dead_domains' => $this->onDeadDomains,
            'domains_due' => $this->domainsDue,
            'waiting' => $this->waiting,
            'fits_budget' => $this->fitsBudget,
            'warning' => $this->warning,
        ];
    }
}
