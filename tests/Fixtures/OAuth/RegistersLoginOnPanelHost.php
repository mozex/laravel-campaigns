<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Tests\Fixtures\OAuth;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

/**
 * An app whose panel's login page is on a host named by a placeholder,
 * which its provider fills for every address.
 */
class RegistersLoginOnPanelHost extends ServiceProvider
{
    public function boot(): void
    {
        URL::defaults(['panel' => 'admin']);

        Route::middleware('web')->domain('{panel}.example.com')->get('login', fn (): string => 'Sign in')->name('filament.panel.auth.login');
    }
}
