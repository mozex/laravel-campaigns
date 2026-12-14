<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Models;

use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Mozex\Campaigns\Database\Factories\StoredSettingFactory;

/**
 * One version of a setting changed while the app runs, or of the app's
 * house rules for agents (Support\Settings). Rows are only ever added: a
 * key's highest version is what holds, so the rows are its history too.
 * value holds ['value' => ...], so a stored null differs from none; a null
 * value gives the key back to the config.
 *
 * @property int $id
 * @property string $key
 * @property ?array{value: mixed} $value
 * @property int $version
 * @property ?string $changed_by
 * @property Carbon $created_at
 */
#[UseFactory(StoredSettingFactory::class)]
class StoredSetting extends Model
{
    /** @use HasFactory<StoredSettingFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    protected $table = 'campaign_stored_settings';

    protected $fillable = [
        'key',
        'value',
        'version',
        'changed_by',
    ];

    /**
     * @return array{value: 'array', version: 'integer'}
     */
    protected function casts(): array
    {
        return ['value' => 'array', 'version' => 'integer'];
    }

    /**
     * Whether this version gives the key back to the config.
     */
    public function isReset(): bool
    {
        return $this->value === null;
    }
}
