<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Addresses;

use Mozex\Campaigns\Enums\MailboxProvider;
use Mozex\Campaigns\Fetching\Fetcher;
use Mozex\Campaigns\Support\EmailAddress;

/**
 * An address taken apart, as it is stored: cleaned, which doesn't mean it
 * is valid, so any part may be empty.
 */
readonly class Address
{
    /**
     * The domains Google's own mailboxes have. A business domain Google
     * hosts follows its own rules for names, dots included.
     */
    public const GMAIL_DOMAINS = ['gmail.com', 'googlemail.com'];

    public function __construct(
        public string $email,
        /** Everything before the last @. */
        public string $local,
        /** Everything after it, or '' without one. */
        public string $domain,
    ) {}

    public static function parse(string $email): self
    {
        $email = EmailAddress::clean($email);
        $at = strrpos($email, '@');

        return $at === false
            ? new self($email, $email, '')
            : new self($email, substr($email, 0, $at), substr($email, $at + 1));
    }

    /**
     * The local part without a "+tag".
     */
    public function name(): string
    {
        $plus = strpos($this->local, '+');

        return $plus === false ? $this->local : substr($this->local, 0, $plus);
    }

    /**
     * The mailbox provider the domain's name says.
     */
    public function provider(): MailboxProvider
    {
        return MailboxProvider::fromEmail($this->email);
    }

    public function isGmail(): bool
    {
        return in_array($this->domain, static::GMAIL_DOMAINS, true);
    }

    /**
     * The domain as a subscriber's row holds it, or null when DNS can't hold
     * it: an IP address, letters outside ASCII, or no domain at all.
     */
    public function storedDomain(): ?string
    {
        return preg_match(Fetcher::HOST_NAME, $this->domain) === 1 ? $this->domain : null;
    }

    /**
     * The address as one number, kept beside what was read in it so that
     * facts about another address are told from its own. Within 31 bits,
     * since PostgreSQL's integers are signed.
     */
    public function checksum(): int
    {
        return crc32($this->email) & 0x7FFFFFFF;
    }

    /**
     * The one inbox every spelling of a Gmail address reaches, since Gmail
     * ignores the dots in a name and anything after a "+": the name without
     * either, at gmail.com. Null elsewhere, where a dot or a "+" may make
     * another person's address.
     */
    public function inbox(): ?string
    {
        if (! $this->isGmail()) {
            return null;
        }

        $name = str_replace('.', '', $this->name());

        return $name === '' ? null : $name.'@gmail.com';
    }
}
