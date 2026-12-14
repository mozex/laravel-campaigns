<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Support;

/**
 * The keys agents name templates, campaigns and saved audiences by, and the
 * form of a link's label (a shorter $max).
 */
class Keys
{
    public const MAX_LENGTH = 125;

    public static function isValid(string $key, int $max = self::MAX_LENGTH): bool
    {
        return strlen($key) <= $max
            && preg_match('/^[a-z0-9][a-z0-9._-]*\z/', $key) === 1;
    }
}
