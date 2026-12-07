<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Tests\Fixtures\OAuth;

/**
 * An app's user model whose sign-in identifier is a column other than its
 * key.
 */
class StaffByEmail extends Staff
{
    public function getAuthIdentifierName(): string
    {
        return 'email';
    }
}
