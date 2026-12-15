<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Sending;

use Mozex\Campaigns\Enums\DeliveryFailure;
use Mozex\Campaigns\Enums\SendFailure;
use RuntimeException;

/**
 * A send the provider didn't confirm. Its message never holds a recipient's
 * address and never chains the transport's own exception, whose message
 * quotes the provider's answer: an error tracker sends both. A rejected
 * email may say its refusal named a mailbox that doesn't exist
 * (deliveryFailure: a hard bounce), which then acts as the service's own
 * bounce would; no other delivery failure is read here. enhancedStatus is
 * the refusal's RFC 3463 code (5.1.1) when the server gave one, and noMail
 * says it means the recipient's domain takes no mail.
 */
class SendFailed extends RuntimeException
{
    public function __construct(
        public readonly SendFailure $failure,
        string $message,
        public readonly ?int $status = null,
        public readonly ?DeliveryFailure $deliveryFailure = null,
        public readonly ?string $enhancedStatus = null,
        public readonly bool $noMail = false,
    ) {
        parent::__construct($message);
    }

    /**
     * Keeps addresses out of a text that may quote one (a provider's error
     * message), and cuts it to fit a column.
     */
    public static function scrub(string $text, int $max = 200): string
    {
        $text = (string) preg_replace('/[^\s<>"\'(),;:]+@[^\s<>"\'(),;:]+/u', '[address]', $text);
        $text = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $text));

        return mb_strimwidth($text, 0, $max, '...');
    }
}
