<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Tests\Fixtures;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A person kept in another system's database, such as a shop's, on a
 * connection of its own.
 */
class ShopCustomer extends Member
{
    protected $connection = 'shop';

    protected $table = 'customers';

    /**
     * Connects the shop's database, empty, beside the app's own.
     */
    public static function connectShop(): void
    {
        config()->set('database.connections.shop', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);

        Schema::connection('shop')->create('customers', function (Blueprint $table): void {
            $table->id();
            $table->string('email', 254)->nullable();
            $table->string('name', 255)->nullable();
            $table->string('locale', 35)->nullable();
            $table->string('country', 2)->nullable();
            $table->timestamp('banned_at')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
    }
}
