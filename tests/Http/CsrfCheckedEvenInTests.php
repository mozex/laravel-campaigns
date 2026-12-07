<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Tests\Http;

use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;

/**
 * Laravel skips its CSRF check under unit tests; this one checks anyway.
 * Bound in place of the kernel's own CSRF class (ValidateCsrfToken on 12,
 * PreventRequestForgery on 13); outside the fixtures PHPStan reads, since
 * it extends the class 13 deprecates and 12 needs.
 */
class CsrfCheckedEvenInTests extends VerifyCsrfToken
{
    protected function runningUnitTests(): bool
    {
        return false;
    }
}
