<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Models;

use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Mozex\Campaigns\Database\Factories\TestAddressFactory;

/**
 * A test address added while the app runs (AddTestAddressAction), beside
 * the configured ones (campaigns.test_addresses), which only the app's
 * environment changes. Stored cleaned, as every address is.
 *
 * @property int $id
 * @property string $email
 * @property ?string $added_by
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 */
#[UseFactory(TestAddressFactory::class)]
class TestAddress extends Model
{
    /** @use HasFactory<TestAddressFactory> */
    use HasFactory;

    protected $table = 'campaign_test_addresses';

    protected $fillable = [
        'email',
        'added_by',
    ];
}
