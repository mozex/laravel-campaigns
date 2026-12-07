<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Tests\Fixtures\OAuth;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * An app whose login page a provider registers in its boot(), after the
 * package's routes, as Fortify does.
 */
class RegistersLogin extends ServiceProvider
{
    public function boot(): void
    {
        Route::middleware('web')->get('login', fn (): string => 'Sign in')->name('login');
    }
}
