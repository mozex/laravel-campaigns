<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Contracts\Drivers;

use Mozex\Campaigns\Sending\SendFailed;

/**
 * A driver that sends through a mailer of the app's and can say, without
 * sending or connecting, whether that mailer would refuse the next send:
 * campaigns:check asks before the first campaign does. It reads nothing
 * back, so the overview's abilities leave it out; the package asks for it
 * through DriverManager::ability() like any other, and a driver without it
 * has its mailer left unchecked.
 */
interface ChecksMailer
{
    /**
     * Throws what the next send would throw for the mailer alone (not
     * named, can't be built, the wrong transport, delivering nothing in
     * production), in the driver's own words; returns when it would send.
     *
     * @throws SendFailed
     */
    public function checkMailer(): void;
}
