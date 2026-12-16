<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Sending;

use Carbon\CarbonImmutable;
use Mozex\Campaigns\CampaignsException;

/**
 * What one read of a sending domain's other mail through one driver found
 * and wrote (or, dry, would have): the period read, its deliveries, the
 * bounces that count against an address and the other events, the distinct
 * addresses and the subscribers they matched, and the proof and bounces
 * written. skipped says why the domain wasn't read; unreadSince is where
 * the bookmark stood when the logs no longer reached it.
 */
class DeliveriesRead
{
    public ?CarbonImmutable $from = null;

    /** Where the read reached: its end when every event was read. */
    public ?CarbonImmutable $reached = null;

    /** The last event of the last batch handled. */
    public ?CarbonImmutable $reachedBatch = null;

    public ?CarbonImmutable $unreadSince = null;

    public ?string $skipped = null;

    public bool $stoppedEarly = false;

    public ?string $error = null;

    /** The refusal behind error, for a run whose output nobody reads. */
    public ?CampaignsException $exception = null;

    public int $delivered = 0;

    public int $bounced = 0;

    public int $other = 0;

    /** Test-mode mail and the package's own emails, left out. */
    public int $ignored = 0;

    /**
     * Mail a route forwarded to a web address rather than a mailbox, whose
     * recipient holds no @.
     */
    public int $forwards = 0;

    public int $unreadable = 0;

    /** @var array<string, true> */
    public array $addresses = [];

    /** @var array<int, true> */
    public array $matched = [];

    /**
     * The subscribers whose address this read proved with none before, and
     * those whose proof it moved later, by id.
     *
     * @var array<int, true>
     */
    public array $newlyProven = [];

    /** @var array<int, true> */
    public array $proofMoved = [];

    /**
     * The subscribers whose latest bounce it recorded, by id.
     *
     * @var array<int, true>
     */
    public array $bounces = [];

    public int $domainsReopened = 0;

    public function __construct(
        public readonly string $driver,
        public readonly string $domain,
    ) {}
}
