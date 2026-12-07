<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Tests\Fixtures\Lists;

use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User;
use Mozex\Campaigns\Concerns\HasCampaignSubscriber;

/**
 * An app's user model that confirms addresses and keeps a language, behind
 * the package's own AccountList.
 */
class Account extends User implements HasLocalePreference, MustVerifyEmail
{
    use HasCampaignSubscriber;
    use SoftDeletes;

    protected $table = 'members';

    protected $guarded = [];

    public function preferredLocale(): ?string
    {
        $locale = $this->getAttributes()['locale'] ?? null;

        return is_string($locale) ? $locale : null;
    }
}
