<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Tests\Fixtures\OAuth;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * An app whose login page is an admin panel's, on a host of its own.
 */
class RegistersLoginOnDomain extends ServiceProvider
{
    public function boot(): void
    {
        Route::middleware('web')->domain('admin.example.com')->get('login', fn (): string => 'Sign in')->name('filament.admin.auth.login');
    }
}
