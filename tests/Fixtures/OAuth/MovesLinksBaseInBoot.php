<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Tests\Fixtures\OAuth;

use Illuminate\Support\ServiceProvider;

/**
 * A provider booting before the package's that changes the links' base in
 * its boot(), after the sign-in's routes were registered.
 */
class MovesLinksBaseInBoot extends ServiceProvider
{
    public function boot(): void
    {
        config(['campaigns.url' => 'http://app.example.com']);
    }
}
