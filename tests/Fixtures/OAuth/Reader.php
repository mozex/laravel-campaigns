<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Tests\Fixtures\OAuth;

use Mozex\Campaigns\Enums\Rights;

/**
 * An app's user model that grants read-only campaign rights.
 */
class Reader extends Staff
{
    public function campaignRights(): ?Rights
    {
        return Rights::Read;
    }
}
