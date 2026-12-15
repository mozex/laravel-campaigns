<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Models;

use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Mozex\Campaigns\Database\Factories\DomainFactory;
use Mozex\Campaigns\Enums\DomainReason;
use Mozex\Campaigns\Enums\DomainState;
use Mozex\Campaigns\Enums\MailboxProvider;
use Mozex\Campaigns\Enums\Throwaway;

/**
 * A domain on at least one subscriber's address, and what is known about
 * its mail: what DNS answered (state, reason, mx_hosts), and what the
 * package's lists say (throwaway, parked, typo_of). Subscribers name it by
 * their own domain column, with no foreign key, since a sign-up writes an
 * address before anything has looked its domain up.
 *
 * Facts only: who may be mailed is worked out from them when asked.
 *
 * @property int $id
 * @property string $domain
 * @property ?MailboxProvider $provider
 * @property ?MailboxProvider $mail_provider
 * @property DomainState $state
 * @property ?DomainReason $reason
 * @property bool $private_mx
 * @property ?list<string> $mx_hosts
 * @property ?Throwaway $throwaway
 * @property bool $parked
 * @property ?string $typo_of
 * @property int $unknown_count
 * @property ?Carbon $checked_at
 * @property ?Carbon $dead_at
 * @property ?Carbon $check_after
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 */
#[UseFactory(DomainFactory::class)]
class Domain extends Model
{
    /** @use HasFactory<DomainFactory> */
    use HasFactory;

    protected $table = 'campaign_domains';

    protected $fillable = [
        'domain',
        'provider',
        'mail_provider',
        'state',
        'reason',
        'private_mx',
        'mx_hosts',
        'throwaway',
        'parked',
        'typo_of',
        'unknown_count',
        'checked_at',
        'dead_at',
        'check_after',
    ];

    /**
     * @return array{provider: class-string<MailboxProvider>, mail_provider: class-string<MailboxProvider>, state: class-string<DomainState>, reason: class-string<DomainReason>, private_mx: 'boolean', mx_hosts: 'array', throwaway: class-string<Throwaway>, parked: 'boolean', unknown_count: 'integer', checked_at: 'datetime', dead_at: 'datetime', check_after: 'datetime'}
     */
    protected function casts(): array
    {
        return [
            'provider' => MailboxProvider::class,
            'mail_provider' => MailboxProvider::class,
            'state' => DomainState::class,
            'reason' => DomainReason::class,
            'private_mx' => 'boolean',
            'mx_hosts' => 'array',
            'throwaway' => Throwaway::class,
            'parked' => 'boolean',
            'unknown_count' => 'integer',
            'checked_at' => 'datetime',
            'dead_at' => 'datetime',
            'check_after' => 'datetime',
        ];
    }

    /**
     * A row for a domain nothing has looked up yet, with the provider its
     * name says.
     */
    public static function unchecked(string $domain): self
    {
        $provider = MailboxProvider::fromEmail($domain);

        return new self([
            'domain' => $domain,
            'provider' => $provider === MailboxProvider::Other ? null : $provider,
            'state' => DomainState::Unknown,
            'reason' => null,
            'private_mx' => false,
            'mx_hosts' => null,
            'mail_provider' => null,
            'throwaway' => null,
            'parked' => false,
            'typo_of' => null,
            'unknown_count' => 0,
            'checked_at' => null,
            'dead_at' => null,
            'check_after' => null,
        ]);
    }

    /**
     * The domains due a lookup: never looked up, or past their time.
     *
     * @param  Builder<self>  $query
     */
    public function scopeDue(Builder $query): void
    {
        $query->where(fn (Builder $query): Builder => $query->whereNull('check_after')->orWhere('check_after', '<=', now()));
    }

    public function isDue(): bool
    {
        return $this->check_after === null || $this->check_after->lessThanOrEqualTo(now());
    }
}
