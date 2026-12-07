<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Tests\Fixtures\OAuth;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * An app whose login page is in routes/web.php, which Laravel loads once
 * every provider has booted.
 */
class RegistersLoginOnceBooted extends ServiceProvider
{
    public function register(): void
    {
        $this->app->booted(function (): void {
            Route::middleware('web')->get('account/sign-in', fn (): string => 'Sign in')->name('login');
            Route::getRoutes()->refreshNameLookups();
        });
    }
}
