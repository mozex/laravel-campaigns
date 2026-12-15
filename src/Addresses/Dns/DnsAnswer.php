<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Addresses\Dns;

/**
 * A lookup's answer: records, none, or couldn't tell. The last two must
 * never be mixed up: none leaves people out, couldn't tell never does.
 */
readonly class DnsAnswer
{
    /**
     * @param  ?list<string>  $records  null when the lookup couldn't tell
     * @param  bool  $missing  whether the resolver said the name itself doesn't exist
     * @param  bool  $partial  whether part of what was asked couldn't be told, so more records may exist
     */
    protected function __construct(
        public ?array $records,
        public bool $missing = false,
        public bool $partial = false,
    ) {}

    /**
     * @param  non-empty-list<string>  $records
     */
    public static function records(array $records, bool $partial = false): self
    {
        return new self($records, partial: $partial);
    }

    public static function none(bool $missing = false): self
    {
        return new self([], missing: $missing);
    }

    public static function unknown(): self
    {
        return new self(null);
    }

    public function isUnknown(): bool
    {
        return $this->records === null;
    }

    public function isNone(): bool
    {
        return $this->records === [];
    }

    /**
     * A name's IPv4 and IPv6 answers as one: none only when both are, and
     * partial when one of them couldn't tell.
     */
    public static function both(self $ipv4, self $ipv6): self
    {
        $records = [...$ipv4->records ?? [], ...$ipv6->records ?? []];
        $partial = $ipv4->isUnknown() || $ipv6->isUnknown();

        return match (true) {
            $records !== [] => static::records($records, $partial),
            $partial => static::unknown(),
            default => static::none($ipv4->missing || $ipv6->missing),
        };
    }
}
