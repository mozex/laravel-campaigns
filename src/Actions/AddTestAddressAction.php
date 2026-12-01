<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Actions;

use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Enums\BlockReason;
use Mozex\Campaigns\Models\Subscriber;
use Mozex\Campaigns\Models\TestAddress;
use Mozex\Campaigns\Support\EmailAddress;
use Mozex\Campaigns\Support\Rows;
use Mozex\Campaigns\Support\TestAddresses;

/**
 * Adds a test address while the app runs, so a reviewer gets test emails
 * without a change to the app's environment. Whoever calls it has chosen
 * the address: the MCP tool asks the person first. A blocked address is
 * refused, and so is one with a character an MCP answer escapes (a quote,
 * a backslash, a control character), which keeps every answer listing the
 * test addresses within its limit.
 *
 * At most MAX are added. Two adds at once may both pass the count, but the
 * test addresses read only the first MAX rows, so an extra one gets no
 * test until another is removed.
 */
class AddTestAddressAction
{
    /**
     * The most addresses added, beside the configured ones.
     */
    public const MAX = 10;

    /**
     * Returns false when the address already was a test address.
     *
     * @param  ?string  $by  who added it, kept for the record
     *
     * @throws CampaignsException when the address can't be mailed, isn't a
     *                            plain one, is blocked, or MAX are added
     */
    public function execute(string $email, ?string $by = null): bool
    {
        $address = EmailAddress::normalize($email) ?? throw CampaignsException::invalidEmail();

        if (preg_match('/["\\\\\p{Cc}\x{2028}\x{2029}]/u', $address) === 1) {
            throw CampaignsException::testAddressNotPlain();
        }

        if (in_array($address, TestAddresses::configured(), true)) {
            return false;
        }

        $subscriber = Subscriber::findByEmail($address);

        if ($subscriber !== null && $subscriber->blocked_at !== null) {
            throw CampaignsException::blockedTestAddress($subscriber->blocked_reason ?? BlockReason::Manual);
        }

        if (TestAddress::query()->count() >= static::MAX) {
            throw CampaignsException::tooManyTestAddresses(static::MAX);
        }

        $by = $by === null ? null : mb_substr($by, 0, 255);

        return Rows::firstOrCreate(TestAddress::query(), ['email' => $address], ['added_by' => $by])->wasRecentlyCreated;
    }
}
