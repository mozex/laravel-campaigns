<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Sending;

use Carbon\CarbonInterface;
use Mozex\Campaigns\Enums\DeliveryFailure;

/**
 * One delivery or failure the sending service logged for the app's other
 * mail (its sign-in links, receipts and resets), read back to prove the
 * addresses it reached: the recipient as the service gave it, whether the
 * mail was delivered or failed, and for a failure whether it is final, what
 * it means in the package's terms, its code, its enhanced status code
 * (5.1.1) and whether it says the recipient's domain takes no mail. An
 * ignored one is mail the read leaves out (a test-mode send, the package's
 * own campaign and test emails, which their own events settle), given so
 * the read moves on through it. It is never stored: only a date and a code
 * per address are.
 */
readonly class Delivery
{
    public function __construct(
        public string $recipient,
        public bool $delivered,
        public CarbonInterface $occurredAt,
        public bool $final = true,
        public ?DeliveryFailure $failure = null,
        public ?int $code = null,
        public ?string $enhancedStatus = null,
        public bool $noMail = false,
        public bool $ignored = false,
    ) {}
}
