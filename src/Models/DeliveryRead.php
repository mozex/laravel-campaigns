<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Where campaigns:read-deliveries last read a sending domain's mail up to,
 * through one driver: the next scheduled run starts there. A domain with no
 * row is read only once a person has run the command for it.
 *
 * @property int $id
 * @property string $driver
 * @property string $domain
 * @property ?Carbon $read_until
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 */
class DeliveryRead extends Model
{
    protected $table = 'campaign_delivery_reads';

    protected $fillable = ['driver', 'domain', 'read_until'];

    protected function casts(): array
    {
        return [
            'read_until' => 'datetime',
        ];
    }
}
