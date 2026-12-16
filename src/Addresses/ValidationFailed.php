<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Addresses;

use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Enums\ValidationFailure;

/**
 * A validation service that gave no answer. Its message never holds the
 * address and never chains the request's own exception, which quotes the
 * service's answer: it is reported, and shown to an agent.
 */
class ValidationFailed extends CampaignsException
{
    public function __construct(public readonly ValidationFailure $failure, string $message)
    {
        parent::__construct($message);
    }
}
