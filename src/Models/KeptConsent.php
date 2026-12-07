<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Models;

use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;
use Mozex\Campaigns\Database\Factories\KeptConsentFactory;
use Mozex\Campaigns\Enums\ConsentBasis;
use Mozex\Campaigns\Support\ConsentContext;

/**
 * The consent context a record was created under while it couldn't join a
 * list yet (an account whose address isn't confirmed): what the sign-up
 * page showed and the request that made it, kept against the record and
 * the list, with no subscriber and no address. When the record later joins
 * that list without a context of its own (a confirmation the app didn't
 * wrap, a sync), this is the join's consent, and the row goes; it goes too
 * when a context set then wins, and with the record.
 *
 * The first context kept for a record and list stays: a later save under
 * another context can't replace what the sign-up recorded.
 *
 * @property int $id
 * @property string $subscribable_type
 * @property int|string $subscribable_id
 * @property string $list_key
 * @property string $source
 * @property ?ConsentBasis $basis
 * @property ?string $notice_version
 * @property ?string $ip_address
 * @property ?string $user_agent
 * @property ?array<string, mixed> $meta
 * @property Carbon $created_at
 */
#[UseFactory(KeptConsentFactory::class)]
class KeptConsent extends Model
{
    /** @use HasFactory<KeptConsentFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $table = 'campaign_kept_consents';

    protected $fillable = [
        'subscribable_type',
        'subscribable_id',
        'list_key',
        'source',
        'basis',
        'notice_version',
        'ip_address',
        'user_agent',
        'meta',
        'created_at',
    ];

    protected $hidden = ['ip_address', 'user_agent'];

    /**
     * @return array{basis: class-string<ConsentBasis>, meta: 'array', created_at: 'datetime'}
     */
    protected function casts(): array
    {
        return [
            'basis' => ConsentBasis::class,
            'meta' => 'array',
            'created_at' => 'datetime',
        ];
    }

    /**
     * Keeps the context for the record and list, unless one is kept
     * already. Its choice is never kept: a context holding one is recorded
     * at once.
     */
    public static function keep(Model $record, string $listKey, ConsentContext $context): void
    {
        static::query()->insertOrIgnore([
            'subscribable_type' => $record->getMorphClass(),
            'subscribable_id' => $record->getKey(),
            'list_key' => $listKey,
            'source' => $context->source,
            'basis' => $context->basis?->value,
            'notice_version' => $context->noticeVersion,
            'ip_address' => $context->ipAddress,
            'user_agent' => $context->userAgent,
            'meta' => $context->meta === [] ? null : json_encode($context->meta, JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);
    }

    /**
     * The context kept for the record and list, read under a lock, or null.
     */
    public static function for(Model $record, string $listKey): ?self
    {
        return static::query()
            ->where('subscribable_type', $record->getMorphClass())
            ->where('subscribable_id', $record->getKey())
            ->where('list_key', $listKey)
            ->lockForUpdate()
            ->first();
    }

    /**
     * Deletes what is kept for the record, on every list or one.
     */
    public static function forget(Model $record, ?string $listKey = null): int
    {
        return static::query()
            ->where('subscribable_type', $record->getMorphClass())
            ->where('subscribable_id', $record->getKey())
            ->when($listKey !== null, fn (Builder $query): Builder => $query->where('list_key', $listKey))
            ->delete();
    }

    /**
     * Deletes what is kept for records of the model that are gone without a
     * model event (a query-builder delete, a cascade, a mass prune of
     * unconfirmed accounts), on one list or all, so a sign-up's IP and
     * browser leave with the account. The model's table is read without its
     * global scopes, and a soft-deleted record counts as gone, as the sync
     * command's orphan pass reads them. Nothing goes for a model on another
     * connection, whose records the subquery can't see, or while its table
     * holds no rows at all (a truncate, a restore under way).
     */
    public static function forgetOrphans(Model $model, ?string $listKey = null): int
    {
        if ($model->getConnection()->getName() !== (new self)->getConnection()->getName() || ! $model->newQueryWithoutScopes()->exists()) {
            return 0;
        }

        $records = $model->newQueryWithoutScopes()->select($model->getQualifiedKeyName());

        // A model using SoftDeletes.
        if (method_exists($model, 'getQualifiedDeletedAtColumn')) {
            $records->whereNull($model->getQualifiedDeletedAtColumn());
        }

        return static::query()
            ->where('subscribable_type', $model->getMorphClass())
            ->whereNotIn('subscribable_id', $records)
            ->when($listKey !== null, fn (Builder $query): Builder => $query->where('list_key', $listKey))
            ->delete();
    }

    /**
     * The kept context, as the join's consent: when the record was signed
     * up goes into its meta.
     */
    public function context(): ConsentContext
    {
        return new ConsentContext(
            source: $this->source,
            basis: $this->basis,
            noticeVersion: $this->notice_version,
            ipAddress: $this->ip_address,
            userAgent: $this->user_agent,
            meta: [...$this->meta ?? [], 'signed_up_at' => $this->created_at->toIso8601String()],
        );
    }

    /** @return MorphTo<Model, $this> */
    public function subscribable(): MorphTo
    {
        return $this->morphTo();
    }
}
