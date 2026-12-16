<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Lang;
use Mozex\Campaigns\Addresses\Address;
use Mozex\Campaigns\Addresses\AddressRules;
use Mozex\Campaigns\Addresses\Dns\HttpsResolver;
use Mozex\Campaigns\Addresses\Dns\Resolver;
use Mozex\Campaigns\Addresses\DomainCheck;
use Mozex\Campaigns\Addresses\DomainMarks;
use Mozex\Campaigns\Addresses\Typos;
use Mozex\Campaigns\Enums\AddressState;
use Mozex\Campaigns\Enums\DomainState;
use Mozex\Campaigns\Enums\Throwaway;
use Mozex\Campaigns\Models\Domain;
use Mozex\Campaigns\Models\Subscriber;
use Mozex\Campaigns\Support\DatabaseErrors;
use Mozex\Campaigns\Support\EmailAddress;
use Mozex\Campaigns\Support\Stubs;
use Throwable;

/**
 * For a sign-up form's email field, beside Laravel's own email rule: refuses
 * an address no mail can reach while the person is there to correct it. A
 * refusal here turns a real person away, so only what is reliable counts:
 *
 * - an address the address checks fail (campaigns.addresses.checks): one no
 *   mailbox can have, such as a Gmail name Google gives out to nobody,
 *   unless mail has reached it before;
 * - a domain kept for documentation or tests;
 * - a throwaway domain the package's list or the app's deny_domains names,
 *   unless its allow_domains does;
 * - a domain that takes no mail and is one letter from a big provider's,
 *   with the correction. Never one of the app's own commonest domains, as
 *   the address check suggests them, since that would tell any visitor
 *   whose domain it is.
 *
 * What a domain takes is read from the address check's own row while that
 * is fresh, and takes the two answers the check itself waits for. Otherwise
 * it is looked up only by an app that chose the HTTPS resolver, and for a
 * second in all: PHP's own lookup, the default, has no time limit. Anything
 * that can't be told lets the address through, and so does anything that
 * breaks, which is reported. Nothing is written. Whether the mailbox exists
 * only an email can tell, so a double opt-in is the real check.
 */
class Deliverable implements ValidationRule
{
    /**
     * How long the live lookup may take, in seconds.
     */
    public const SECONDS = 1.0;

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        // Text in another encoding would be read with "?" for its letters.
        if (! is_string($value) || ! mb_check_encoding($value, 'UTF-8')) {
            $fail($this->message('invalid'));

            return;
        }

        $address = Address::parse($value);

        // Whatever the app's own checks leave out, nothing below reads a
        // form's worth of text as an address.
        if (mb_strlen($address->email) > EmailAddress::MAX_LENGTH) {
            $fail($this->message('invalid'));

            return;
        }

        // Each by itself, so one that breaks leaves the others.
        foreach ([$this->refusedByChecks(...), $this->refusedByDomain(...), $this->refusedAsTypo(...)] as $refused) {
            try {
                $message = $refused($address);
            } catch (Throwable $exception) {
                report($exception);

                continue;
            }

            if ($message !== null) {
                $fail($message);

                return;
            }
        }
    }

    protected function refusedByChecks(Address $address): ?string
    {
        $read = app(AddressRules::class)->read($address);

        return match (true) {
            $read['state'] !== AddressState::Fail, $this->isProven($address) => null,
            $read['failed_by'] === 'gmail_name' => $this->message('gmail_name'),
            default => $this->message('invalid'),
        };
    }

    protected function refusedByDomain(Address $address): ?string
    {
        if (DomainCheck::isReserved($address->domain)) {
            return $this->message('reserved');
        }

        $named = app(DomainMarks::class)->named($address->domain);

        if ($named === null) {
            return null;
        }

        // Some misspellings of a big provider's domain hand out throwaway
        // addresses, and whoever types one meant the provider.
        $meant = $named === Throwaway::Listed ? app(Typos::class)->ofBigProvider($address->domain) : null;

        return $meant === null ? $this->message('throwaway') : $this->didYouMean($address, $meant);
    }

    protected function refusedAsTypo(Address $address): ?string
    {
        $domain = $address->storedDomain();
        $meant = $domain === null ? null : $this->meantInstead($domain);

        return $meant === null ? null : $this->didYouMean($address, $meant);
    }

    protected function didYouMean(Address $address, string $domain): string
    {
        return $this->message('typo', ['suggestion' => $address->local.'@'.$domain]);
    }

    /**
     * The big provider a domain that takes no mail was probably meant to be,
     * or null for one that takes mail, that nobody can tell about, or that
     * is near none of them.
     */
    protected function meantInstead(string $domain): ?string
    {
        $near = app(Typos::class)->ofBigProvider($domain);

        if ($near === null) {
            return null;
        }

        return match ($this->known($domain)) {
            DomainState::Dead => $near,
            null => $this->takesNoMail($domain, app(Resolver::class)) ? $near : null,
            default => null,
        };
    }

    /**
     * What the address check knows of the domain while its answer holds. One
     * answer that it takes no mail tells nothing yet. A database error
     * carries no domain.
     */
    protected function known(string $domain): ?DomainState
    {
        if (! Stubs::ran('1.1')) {
            return null;
        }

        $known = DatabaseErrors::scrubbed('reading what is known about a domain', fn (): ?Domain => Domain::query()->where('domain', $domain)->first());

        return $known?->check_after?->isFuture() === true && $known->state->isDefinite() && $known->state !== DomainState::DeadOnce
            ? $known->state
            : null;
    }

    /**
     * Whether mail ever reached the address, which outweighs a rule about
     * how it is spelled. Nobody asks the database about what isn't an
     * address at all, which it may refuse to compare.
     */
    protected function isProven(Address $address): bool
    {
        return EmailAddress::normalize($address->email) !== null && Stubs::ran('1.1') && DatabaseErrors::scrubbed('reading whether an address is proven', fn (): bool => Subscriber::query()
            ->where('email', $address->email)
            ->whereNotNull('proven_at')
            ->exists());
    }

    protected function takesNoMail(string $domain, Resolver $resolver): bool
    {
        if (! $resolver instanceof HttpsResolver) {
            return false;
        }

        $until = microtime(true) + static::SECONDS;
        $findings = (new DomainCheck($resolver->within(static::SECONDS)))->look([$domain], fn (): bool => microtime(true) >= $until);

        return ($findings[$domain] ?? null)?->state === DomainState::Dead;
    }

    /**
     * The package's words in the app's language, else in its fallback, else
     * in English.
     *
     * @param  array<string, string>  $replace
     */
    protected function message(string $key, array $replace = []): string
    {
        $line = "campaigns::validation.deliverable.{$key}";

        return (string) trans($line, $replace, Lang::has($line) ? null : 'en');
    }
}
