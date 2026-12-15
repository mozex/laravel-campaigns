<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Addresses;

use Mozex\Campaigns\Enums\AddressVerdict;
use Mozex\Campaigns\Enums\MailboxProvider;

/**
 * What an email to one address risks: the group its estimate goes by, and
 * its chance of a hard bounce. Everyone whose facts read alike shares one
 * (Risks), so a pass over hundreds of thousands of people holds a few
 * hundred of these.
 *
 * The group is the mailbox provider with the verdict (yahoo:unknown), or the
 * verdict with the reason that sets the chance (risky:gibberish), so what
 * the app's campaigns show about that reason is learned apart. Someone on a
 * domain that takes no mail has no chance: sending services report such an
 * email differently, some as a hard bounce and some not, so it is counted
 * apart (risky:dead_once) rather than guessed.
 */
readonly class Risk
{
    /**
     * @param  MailboxProvider  $provider  by the address's name, as the send order takes turns by it
     * @param  ?string  $reason  what sets the chance, or the domain's state when nobody can say
     * @param  ?int  $chance  in hundredths of a percent, so sums over many people stay whole numbers
     */
    public function __construct(
        public MailboxProvider $provider,
        public AddressVerdict $verdict,
        public ?string $reason,
        public ?int $chance,
    ) {}

    /**
     * The group as a message keeps it (campaign_messages.risk_group).
     */
    public function group(): string
    {
        return $this->reason === null ? "{$this->provider->value}:{$this->verdict->value}" : "{$this->verdict->value}:{$this->reason}";
    }

    /**
     * A kept group's parts: its provider, null for one that goes by a
     * reason, its verdict and that reason.
     *
     * @return array{provider: ?string, verdict: string, reason: ?string}
     */
    public static function named(string $group): array
    {
        [$first, $second] = [...explode(':', $group, 2), ''];

        return AddressVerdict::tryFrom($second) === null
            ? ['provider' => null, 'verdict' => $first, 'reason' => $second]
            : ['provider' => $first, 'verdict' => $second, 'reason' => null];
    }
}
