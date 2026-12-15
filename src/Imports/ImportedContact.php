<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Imports;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use DateTimeInterface;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Enums\BlockReason;
use Throwable;

/**
 * One person brought in from another system: their address and details,
 * when they last read the other system's email or used the app, and whether
 * that system had them opted out or blocked.
 */
readonly class ImportedContact
{
    /**
     * The keys fromArray() reads.
     */
    public const FIELDS = [
        'email', 'name', 'first_name', 'locale', 'timezone', 'country', 'custom_fields',
        'last_opened_at', 'last_clicked_at', 'last_active_at', 'first_mailed_at', 'opted_out', 'blocked', 'meta',
        'last_delivered_at',
    ];

    /**
     * @param  array<string, mixed>  $customFields  Free-form data, added to what the subscriber lacks.
     * @param  ?CarbonInterface  $lastOpenedAt  The other system's last open of its email to the address, which proves it takes mail (that system can't tell a machine's open from a person's); it only ever moves later.
     * @param  ?CarbonInterface  $lastClickedAt  The other system's last click in its email to the address, which proves it takes mail; it only ever moves later.
     * @param  bool  $optOut  The other system had the person opted out of marketing.
     * @param  ?BlockReason  $block  The other system couldn't or mustn't mail the address, and why.
     * @param  array<string, mixed>  $meta  Kept in this contact's consent records, such as its original lists and the date it was added there.
     * @param  ?CarbonInterface  $firstMailedAt  When the other system first mailed the address, so the sunset counts that history; it only ever moves earlier.
     * @param  ?CarbonInterface  $lastDeliveredAt  When the other system's mail last reached the address, which proves it takes mail; it only ever moves later.
     */
    public function __construct(
        public string $email,
        public ?string $name = null,
        public ?string $firstName = null,
        public ?string $locale = null,
        public ?string $timezone = null,
        public ?string $country = null,
        public array $customFields = [],
        public ?CarbonInterface $lastOpenedAt = null,
        public ?CarbonInterface $lastClickedAt = null,
        public ?CarbonInterface $lastActiveAt = null,
        public bool $optOut = false,
        public ?BlockReason $block = null,
        public array $meta = [],
        public ?CarbonInterface $firstMailedAt = null,
        public ?CarbonInterface $lastDeliveredAt = null,
    ) {
        if ($block === BlockReason::Bulk) {
            throw static::bulkRefused();
        }
    }

    /**
     * A contact from a row such as a CSV line or a tool's input, keyed by
     * FIELDS. Empty strings count as missing; dates take any format Carbon
     * reads; opted_out takes true, false, 1, 0, yes or no; blocked takes a
     * BlockReason value.
     *
     * @param  array<array-key, mixed>  $row
     *
     * @throws CampaignsException for an unknown key or a value that can't be read
     */
    public static function fromArray(array $row): self
    {
        foreach (array_keys($row) as $key) {
            if (! in_array($key, static::FIELDS, true)) {
                throw CampaignsException::unknownImportField((string) $key);
            }
        }

        $email = static::text($row, 'email');

        if ($email === null) {
            throw CampaignsException::invalidImportValue('email', 'it is missing');
        }

        return new self(
            email: $email,
            name: static::text($row, 'name'),
            firstName: static::text($row, 'first_name'),
            locale: static::text($row, 'locale'),
            timezone: static::text($row, 'timezone'),
            country: static::text($row, 'country'),
            customFields: static::map($row, 'custom_fields'),
            lastOpenedAt: static::date($row, 'last_opened_at'),
            lastClickedAt: static::date($row, 'last_clicked_at'),
            lastActiveAt: static::date($row, 'last_active_at'),
            optOut: static::flag($row, 'opted_out'),
            block: static::reason($row, 'blocked'),
            meta: static::map($row, 'meta'),
            firstMailedAt: static::date($row, 'first_mailed_at'),
            lastDeliveredAt: static::date($row, 'last_delivered_at'),
        );
    }

    /**
     * Only the opt-out and block a row carries, for a row whose other values
     * can't be read or stored: a bad date or name must never cost the
     * address its suppression. Each is read on its own, so an opt-out stays
     * when the block beside it can't be read, and the other way round. Null
     * when it carries neither that can be read, or has no address.
     *
     * @param  self|array<array-key, mixed>  $row
     */
    public static function suppressionOf(self|array $row): ?self
    {
        if ($row instanceof self) {
            return $row->suppresses() ? new self($row->email, optOut: $row->optOut, block: $row->block) : null;
        }

        try {
            $email = static::text($row, 'email');
        } catch (CampaignsException) {
            return null;
        }

        $suppression = $email === null ? null : new self(
            $email,
            optOut: static::readable(fn (): bool => static::flag($row, 'opted_out')) ?? false,
            block: static::readable(fn (): ?BlockReason => static::reason($row, 'blocked')),
        );

        return $suppression?->suppresses() === true ? $suppression : null;
    }

    /**
     * Whether the row says the address was opted out or blocked, its address
     * aside: an opt-out or block that can be read, or a value in either
     * column that can't, which may have been one. A row of another type (a
     * database cursor's object, which an import can't read) holds none.
     */
    public static function carriesSuppression(mixed $row): bool
    {
        if ($row instanceof self) {
            return $row->suppresses();
        }

        if (! is_array($row)) {
            return false;
        }

        return static::unreadableSuppressions($row) !== []
            || static::readable(fn (): bool => static::flag($row, 'opted_out')) === true
            || static::readable(fn (): ?BlockReason => static::reason($row, 'blocked')) !== null;
    }

    /**
     * The row's opted_out and blocked columns whose value is there but can't
     * be read, so whatever it meant can't be recorded.
     *
     * @param  self|array<array-key, mixed>  $row
     * @return list<string>
     */
    public static function unreadableSuppressions(self|array $row): array
    {
        if ($row instanceof self) {
            return [];
        }

        $reads = ['opted_out' => fn (): bool => static::flag($row, 'opted_out'), 'blocked' => fn (): ?BlockReason => static::reason($row, 'blocked')];
        $unread = [];

        foreach ($reads as $column => $read) {
            try {
                $read();
            } catch (CampaignsException) {
                $unread[] = $column;
            }
        }

        return $unread;
    }

    /**
     * Whether the contact carries an opt-out or a block.
     */
    public function suppresses(): bool
    {
        return $this->optOut || $this->block !== null;
    }

    /**
     * The value read, or null when it can't be.
     *
     * @template TValue
     *
     * @param  Closure(): TValue  $read
     * @return TValue|null
     */
    protected static function readable(Closure $read): mixed
    {
        try {
            return $read();
        } catch (CampaignsException) {
            return null;
        }
    }

    /**
     * @param  array<array-key, mixed>  $row
     */
    protected static function text(array $row, string $key): ?string
    {
        $value = $row[$key] ?? null;

        if ($value !== null && ! is_scalar($value)) {
            throw CampaignsException::invalidImportValue($key, 'it is not text');
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    /**
     * @param  array<array-key, mixed>  $row
     * @return array<string, mixed>
     */
    protected static function map(array $row, string $key): array
    {
        $value = $row[$key] ?? null;

        if ($value === null || $value === '') {
            return [];
        }

        if (! is_array($value) || array_is_list($value) && $value !== []) {
            throw CampaignsException::invalidImportValue($key, 'it is not a map of names to values');
        }

        /** @var array<string, mixed> $value */
        return $value;
    }

    /**
     * @param  array<array-key, mixed>  $row
     */
    protected static function date(array $row, string $key): ?CarbonInterface
    {
        $value = $row[$key] ?? null;

        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value);
        }

        $text = static::text($row, $key);

        if ($text === null) {
            return null;
        }

        try {
            return CarbonImmutable::parse($text);
        } catch (Throwable) {
            throw CampaignsException::invalidImportValue($key, 'it is not a date');
        }
    }

    /**
     * @param  array<array-key, mixed>  $row
     */
    protected static function flag(array $row, string $key): bool
    {
        $value = $row[$key] ?? null;

        if (is_bool($value)) {
            return $value;
        }

        $text = static::text($row, $key);

        if ($text === null) {
            return false;
        }

        return filter_var($text, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)
            ?? throw CampaignsException::invalidImportValue($key, 'it is not true or false');
    }

    /**
     * @param  array<array-key, mixed>  $row
     */
    protected static function reason(array $row, string $key): ?BlockReason
    {
        $value = $row[$key] ?? null;

        $text = $value instanceof BlockReason ? $value->value : static::text($row, $key);

        if ($text === null) {
            return null;
        }

        $reasons = array_filter(BlockReason::cases(), fn (BlockReason $reason): bool => $reason !== BlockReason::Bulk);

        return $text === BlockReason::Bulk->value
            ? throw static::bulkRefused()
            : BlockReason::tryFrom($text) ?? throw CampaignsException::invalidImportValue($key, 'it is not one of '.implode(', ', array_column($reasons, 'value')));
    }

    /**
     * A bulk block belongs to its batch, which an import has none of, so its
     * undo could never find the address.
     */
    protected static function bulkRefused(): CampaignsException
    {
        return CampaignsException::invalidImportValue('blocked', 'bulk is the reason of a block made by filter here, never imported; use imported');
    }
}
