<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Support;

/**
 * One line of campaigns:check: what was checked, how it went, and what to
 * do about it. Only a failed line fails the command; a warning names an
 * extra left unset or a risk the app may accept, and a skipped line says
 * why a check couldn't run here.
 */
readonly class SetupCheck
{
    public const OK = 'ok';

    public const WARN = 'warn';

    public const FAIL = 'fail';

    public const SKIP = 'skip';

    public function __construct(
        public string $status,
        public string $item,
        public string $text,
    ) {}

    public static function ok(string $item, string $text): self
    {
        return new self(static::OK, $item, $text);
    }

    public static function warn(string $item, string $text): self
    {
        return new self(static::WARN, $item, $text);
    }

    public static function fail(string $item, string $text): self
    {
        return new self(static::FAIL, $item, $text);
    }

    public static function skip(string $item, string $text): self
    {
        return new self(static::SKIP, $item, $text);
    }

    public function failed(): bool
    {
        return $this->status === static::FAIL;
    }

    /**
     * The line as printed: the status padded to one width, the item, then
     * the text.
     */
    public function line(): string
    {
        return str_pad($this->status, 4).'  '.$this->item.': '.$this->text;
    }
}
