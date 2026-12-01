<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Actions;

use Mozex\Campaigns\Models\TestAddress;
use Mozex\Campaigns\Support\EmailAddress;

/**
 * Removes a test address added while the app runs. A test already queued
 * for it fails rather than going out, since the send job checks the
 * address again. A configured address (campaigns.test_addresses) stays
 * until the app's environment drops it.
 */
class RemoveTestAddressAction
{
    /**
     * Returns false when the address wasn't an added one.
     */
    public function execute(string $email): bool
    {
        return TestAddress::query()->where('email', EmailAddress::clean($email))->delete() > 0;
    }
}
