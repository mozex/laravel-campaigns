<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Tests\Fixtures\Lists;

use Illuminate\Foundation\Auth\User;
use Mozex\Campaigns\Concerns\HasCampaignSubscriber;

/**
 * A user model that neither confirms addresses nor keeps a language.
 */
class PlainAccount extends User
{
    use HasCampaignSubscriber;

    protected $table = 'members';

    protected $guarded = [];
}
