<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Models;

use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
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
     * The context kept for the record and list, or null. Read without a
     * lock, which on MySQL would lock the gap a missing row leaves and
     * deadlock two sign-ups: two syncs of one record finding it both record
     * the same join, and the second delete removes nothing.
     */
    public static function for(Model $record, string $listKey): ?self
    {
        return static::query()
            ->where('subscribable_type', $record->getMorphClass())
            ->where('subscribable_id', $record->getKey())
            ->where('list_key', $listKey)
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
     * global scopes; a soft-deleted record counts as gone only when asked,
     * as the sync command's orphan pass reads them, since a soft delete
     * otherwise keeps what the account can come back to. Nothing goes for a
     * model on another connection, or while its table holds no rows at all
     * (a truncate, a restore under way).
     *
     * The kept rows are walked and their records looked up by key, never a
     * delete over a subquery of the records' table, which MySQL would read
     * under shared locks, holding up the app's own saves.
     */
    public static function forgetOrphans(Model $model, ?string $listKey = null, bool $trashedAreGone = true): int
    {
        if ($model->getConnection()->getName() !== (new self)->getConnection()->getName() || ! $model->newQueryWithoutScopes()->exists()) {
            return 0;
        }

        $deleted = 0;

        static::query()
            ->select(['id', 'subscribable_id'])
            ->where('subscribable_type', $model->getMorphClass())
            ->when($listKey !== null, fn (Builder $query): Builder => $query->where('list_key', $listKey))
            ->chunkById(500, function (Collection $kept) use ($model, $trashedAreGone, &$deleted): void {
                $records = $model->newQueryWithoutScopes()->whereIn($model->getQualifiedKeyName(), $kept->pluck('subscribable_id')->all());

                // A model using SoftDeletes.
                if ($trashedAreGone && method_exists($model, 'getQualifiedDeletedAtColumn')) {
                    $records->whereNull($model->getQualifiedDeletedAtColumn());
                }

                $present = array_map('strval', $records->pluck($model->getKeyName())->all());
                $gone = $kept->reject(fn (self $row): bool => in_array((string) $row->subscribable_id, $present, true))->modelKeys();

                $deleted += $gone === [] ? 0 : static::query()->whereKey($gone)->delete();
            });

        return $deleted;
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
