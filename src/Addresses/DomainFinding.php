<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Addresses;

use Mozex\Campaigns\Enums\DomainReason;
use Mozex\Campaigns\Enums\DomainState;

/**
 * What one look at a domain's mail said, before it is held against what
 * the domain said the last time (DomainCheck::settle()). Dead here is one
 * answer, which alone leaves nobody out.
 */
readonly class DomainFinding
{
    /**
     * @param  ?list<string>  $hosts  its mail servers' names by preference, null when they couldn't be told
     */
    public function __construct(
        public DomainState $state,
        public ?DomainReason $reason = null,
        public bool $privateMx = false,
        public ?array $hosts = null,
    ) {}
}
