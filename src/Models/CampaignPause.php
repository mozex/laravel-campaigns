<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Models;

use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Mozex\Campaigns\Database\Factories\CampaignPauseFactory;

/**
 * One pause of a campaign and the resume that ended it: when and why it
 * paused, whether the package paused it itself (a limit passed, the
 * provider refusing) or someone did, who, and when and by whom it resumed.
 * PauseCampaignAction writes it once the pause has committed, and
 * ResumeCampaignAction closes it; a pause in the second of a row already
 * there marks that row's automatic unknown; automatic is null for a pause a resume
 * found no record of (one before the package kept them, or whose record
 * failed), which reads as unknown, never as no pause.
 *
 * @property int $id
 * @property int $campaign_id
 * @property Carbon $paused_at
 * @property ?string $reason
 * @property ?bool $automatic
 * @property ?string $paused_by
 * @property ?Carbon $resumed_at
 * @property ?string $resumed_by
 * @property-read ?Campaign $campaign
 */
#[UseFactory(CampaignPauseFactory::class)]
class CampaignPause extends Model
{
    /** @use HasFactory<CampaignPauseFactory> */
    use HasFactory;

    /** The most a name of who paused or resumed holds. */
    public const NAME_LENGTH = 255;

    public $timestamps = false;

    protected $table = 'campaign_pauses';

    protected $fillable = [
        'campaign_id',
        'paused_at',
        'reason',
        'automatic',
        'paused_by',
        'resumed_at',
        'resumed_by',
    ];

    /**
     * @return array{campaign_id: 'integer', paused_at: 'datetime', automatic: 'boolean', resumed_at: 'datetime'}
     */
    protected function casts(): array
    {
        return [
            'campaign_id' => 'integer',
            'paused_at' => 'datetime',
            'automatic' => 'boolean',
            'resumed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Campaign, $this> */
    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class);
    }

    /**
     * A name as the table holds it: cut to NAME_LENGTH characters.
     */
    public static function name(?string $name): ?string
    {
        return $name === null ? null : mb_substr($name, 0, static::NAME_LENGTH);
    }
}
