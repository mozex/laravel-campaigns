<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Tests\Fixtures;

use Illuminate\Database\Eloquent\Builder;

class ShopCustomerList extends MemberList
{
    public function name(): string
    {
        return 'Customers';
    }

    /** @return Builder<covariant ShopCustomer> */
    public function query(): Builder
    {
        return ShopCustomer::query();
    }
}
