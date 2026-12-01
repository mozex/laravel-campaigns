<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Support;

use Mozex\Campaigns\Actions\AddTestAddressAction;
use Mozex\Campaigns\Models\Subscriber;
use Mozex\Campaigns\Models\TestAddress;

/**
 * The only addresses a test email may go to: the configured ones
 * (campaigns.test_addresses), which only the app's environment changes,
 * then those added while the app runs (AddTestAddressAction), cleaned as
 * every address is stored, so a test can't reach anyone else whatever an
 * agent asks for.
 */
class TestAddresses
{
    /**
     * @return list<string>
     */
    public static function configured(): array
    {
        $addresses = static::fromEnvironment();

        foreach (static::added() as $address) {
            if (! in_array($address, $addresses, true)) {
                $addresses[] = $address;
            }
        }

        return $addresses;
    }

    /**
     * The addresses campaigns.test_addresses lists.
     *
     * @return list<string>
     */
    public static function fromEnvironment(): array
    {
        $addresses = [];

        foreach ((array) config('campaigns.test_addresses', []) as $value) {
            $address = is_string($value) ? EmailAddress::normalize($value) : null;

            if ($address !== null && ! in_array($address, $addresses, true)) {
                $addresses[] = $address;
            }
        }

        return $addresses;
    }

    /**
     * The addresses added while the app runs, oldest first: the first
     * AddTestAddressAction::MAX rows, which two adds at once may pass, less
     * any blocked since it was added (a bounce, a spam report), since a test
     * email's own feedback never blocks it.
     *
     * @return list<string>
     */
    public static function added(): array
    {
        // One query whose only binding is the limit: the send job reads it
        // outside any scrubbing, and a database error's message carries
        // its bindings.
        $blocked = Subscriber::query()
            ->selectRaw('1')
            ->whereColumn((new Subscriber)->qualifyColumn('email'), (new TestAddress)->qualifyColumn('email'))
            ->whereNotNull('blocked_at');

        $rows = TestAddress::query()
            ->select('email')
            ->selectSub($blocked, 'blocked')
            ->orderBy('id')
            ->limit(AddTestAddressAction::MAX)
            ->toBase()
            ->get();

        $added = [];

        foreach ($rows as $row) {
            if ($row->blocked === null) {
                $added[] = (string) $row->email;
            }
        }

        return $added;
    }

    public static function allows(string $address): bool
    {
        return in_array(EmailAddress::clean($address), static::configured(), true);
    }
}
