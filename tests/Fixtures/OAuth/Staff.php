<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Tests\Fixtures\OAuth;

use Illuminate\Foundation\Auth\User;
use Mozex\Campaigns\Contracts\HasCampaignRights;
use Mozex\Campaigns\Enums\Rights;

/**
 * An app's user model that grants campaign rights, signed in through its
 * session guard: what turns the package's sign-in on.
 */
class Staff extends User implements HasCampaignRights
{
    protected $table = 'members';

    protected $guarded = [];

    public function campaignRights(): ?Rights
    {
        return Rights::Full;
    }
}
