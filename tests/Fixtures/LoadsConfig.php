<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Tests\Fixtures;

use Illuminate\Support\ServiceProvider;

/**
 * Sets config while the app registers, ahead of the package's provider, as
 * an app's config files hold it: for what the package reads while it
 * registers, which a test's defineEnvironment() sets too late.
 */
class LoadsConfig extends ServiceProvider
{
    /** @var array<string, mixed> */
    public static array $config = [];

    public function register(): void
    {
        foreach (static::$config as $key => $value) {
            $this->app['config']->set($key, $value);
        }
    }
}
