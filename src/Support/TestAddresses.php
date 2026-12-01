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
        /** @var list<string> $added */
        $added = array_values(TestAddress::query()->orderBy('id')->limit(AddTestAddressAction::MAX)->pluck('email')->all());

        if ($added === []) {
            return [];
        }

        $blocked = Subscriber::query()->whereIn('email', $added)->whereNotNull('blocked_at')->pluck('email')->all();

        return array_values(array_diff($added, $blocked));
    }

    public static function allows(string $address): bool
    {
        return in_array(EmailAddress::clean($address), static::configured(), true);
    }
}
