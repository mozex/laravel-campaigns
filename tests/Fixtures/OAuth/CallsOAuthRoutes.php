<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Tests\Fixtures\OAuth;

use Illuminate\Support\ServiceProvider;
use Laravel\Mcp\Facades\Mcp;

/**
 * An app whose routes/ai.php calls Mcp::oauthRoutes() for an OAuth server
 * of its own, which laravel/mcp loads in its boot, before the package's:
 * its catch-all discovery routes are registered ahead of the package's
 * routes.
 */
class CallsOAuthRoutes extends ServiceProvider
{
    public function boot(): void
    {
        Mcp::oauthRoutes();
    }
}
