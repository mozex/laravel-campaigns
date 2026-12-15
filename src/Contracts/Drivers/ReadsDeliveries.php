<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Contracts\Drivers;

use Carbon\CarbonInterface;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Sending\Delivery;
use SensitiveParameter;

/**
 * A driver whose service keeps logs of every email sent through a domain,
 * campaigns' or not, with each recipient, so campaigns:read-deliveries can
 * prove the addresses the app's other mail (sign-in links, receipts)
 * reached. Kept apart from ReadsEvents, which apps' drivers implement and
 * whose events carry no recipient. A read that can't be made throws a
 * CampaignsException whose message holds no address.
 */
interface ReadsDeliveries
{
    /**
     * The deliveries and failures the service logged for a sending domain
     * in a period, oldest first, read a page at a time; with a recipient,
     * only that address's (matched as the service matches it, which the
     * caller checks again). Mail the read leaves out comes as an ignored
     * Delivery rather than not at all, so a long read of it still reaches
     * the caller's time limit.
     *
     * @return iterable<Delivery>
     *
     * @throws CampaignsException
     */
    public function deliveriesBetween(string $domain, CarbonInterface $from, CarbonInterface $to, #[SensitiveParameter] ?string $recipient = null): iterable;

    /**
     * How many days back the service's logs of deliveries reach.
     */
    public function deliveryDays(): int;
}
