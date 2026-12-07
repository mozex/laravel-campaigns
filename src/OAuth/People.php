<?php

declare(strict_types=1);

namespace Mozex\Campaigns\OAuth;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use Mozex\Campaigns\Contracts\HasCampaignRights;
use Mozex\Campaigns\Enums\Rights;

/**
 * The person behind a sign-in: stored as the sign-in guard's name, the user
 * model's class and its identifier (a string, for int, UUID and ULID keys
 * alike), and found again through that guard's own user provider, so a
 * person the app deleted, or one now of another class, is no one. Their
 * rights are their own model's answer, read again whenever it matters.
 */
class People
{
    /**
     * Who a signed-in person is, as a connection or code stores them.
     *
     * @return array{guard: string, user_type: string, user_id: string}
     */
    public static function key(Authenticatable $person): array
    {
        $id = $person->getAuthIdentifier();

        return [
            'guard' => SignIn::guard(),
            'user_type' => $person::class,
            'user_id' => is_scalar($id) ? (string) $id : '',
        ];
    }

    /**
     * The person a connection or code names, or null when they can't be
     * found as they were: a guard that is no longer the sign-in's (or no
     * longer exists), a person gone, or a model of another class.
     */
    public static function find(string $guard, string $type, string $id): ?Authenticatable
    {
        if ($guard === '' || $id === '' || $guard !== SignIn::guard()) {
            return null;
        }

        $provider = config("auth.guards.{$guard}.provider");

        if (! is_string($provider) || $provider === '') {
            return null;
        }

        try {
            $person = Auth::createUserProvider($provider)?->retrieveById($id);
        } catch (InvalidArgumentException) {
            // A provider the app no longer defines.
            return null;
        }

        return $person !== null && $person::class === $type ? $person : null;
    }

    /**
     * What the person may do: their model's campaignRights(), or null when
     * their model doesn't say.
     */
    public static function rights(Authenticatable $person): ?Rights
    {
        return $person instanceof HasCampaignRights ? $person->campaignRights() : null;
    }

    /**
     * A key for the person that limits and logs may hold: a hash, never the
     * identifier itself.
     */
    public static function hash(Authenticatable $person): string
    {
        return hash('sha256', implode('|', static::key($person)));
    }
}
