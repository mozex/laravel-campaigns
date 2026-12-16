<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Sending\Drivers;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Mozex\Campaigns\Addresses\ValidationAnswer;
use Mozex\Campaigns\Addresses\ValidationFailed;
use Mozex\Campaigns\Contracts\AddressValidator;
use Mozex\Campaigns\Enums\AddressValidation;
use Mozex\Campaigns\Enums\ValidationFailure;
use SensitiveParameter;
use Throwable;

/**
 * Mailgun's single address validation, in the sending driver's region. It
 * goes by an account API key: campaigns.addresses.validation.key, else the
 * one the driver reads its logs with. With provider_lookup Mailgun may ask
 * the mailbox's own provider, from its own servers, when it has no data of
 * its own; without it, such an address comes back unknown.
 *
 * The address goes in the request's body, never its path or query, and
 * nothing of the answer but its result and reasons is kept.
 */
class MailgunValidator implements AddressValidator
{
    /**
     * Seconds one question may take: a lookup at the mailbox's provider is
     * slow, and an answer that came too late may still be charged.
     */
    public const TIMEOUT = 30;

    /**
     * Nothing was asked: too many questions at once, or no server to ask.
     */
    protected const BUSY = [429, 503];

    /**
     * The key, its role or the account's plan.
     */
    protected const REFUSED = [401, 402, 403, 404];

    /**
     * curl's errors for a connection that was never made: the host not
     * found, nothing listening, no secure connection. A timeout isn't here,
     * since the question may have been asked by then.
     */
    protected const NOT_CONNECTED = [6, 7, 35];

    public function missingSetup(): ?string
    {
        return static::key() === null
            ? 'campaigns.addresses.validation.key (CAMPAIGNS_VALIDATION_KEY), or campaigns.drivers.mailgun.api_key (CAMPAIGNS_MAILGUN_API_KEY), holds an account API key of Mailgun\'s'
            : null;
    }

    public function validate(#[SensitiveParameter] string $email): ValidationAnswer
    {
        $key = static::key() ?? throw new ValidationFailed(ValidationFailure::Refused, 'Mailgun wasn\'t asked: '.$this->missingSetup().'.');
        $lookup = config('campaigns.addresses.validation.provider_lookup') === false ? 'false' : 'true';

        try {
            $response = Http::withBasicAuth('api', $key)
                ->acceptJson()
                ->asForm()
                ->connectTimeout(10)
                ->timeout(static::TIMEOUT)
                ->withoutRedirecting()
                ->post((new MailgunDriver)->apiBase().'/v4/address/validate?provider_lookup='.$lookup, ['address' => $email]);
        } catch (Throwable $exception) {
            $asked = preg_match('/^cURL error (\d+)\b/', $exception->getMessage(), $error) !== 1 || ! in_array((int) $error[1], static::NOT_CONNECTED, true);

            throw new ValidationFailed($asked ? ValidationFailure::Unclear : ValidationFailure::Later, 'Mailgun gave no answer ('.class_basename($exception).').');
        }

        $status = $response->status();

        if (in_array($status, static::BUSY, true)) {
            throw new ValidationFailed(ValidationFailure::Later, "Mailgun is busy ({$status}).");
        }

        if (in_array($status, static::REFUSED, true)) {
            throw new ValidationFailed(ValidationFailure::Refused, "Mailgun answered {$status}: the key must be an account API key that may validate addresses, in the region campaigns.drivers.mailgun.endpoint names, and the account's plan must include validations.");
        }

        return $this->answer($response) ?? throw new ValidationFailed(ValidationFailure::Unclear, "Mailgun's answer ({$status}) couldn't be read.");
    }

    protected function answer(Response $response): ?ValidationAnswer
    {
        $body = $response->successful() ? json_decode($response->body(), true) : null;
        $given = is_array($body) ? $body['result'] ?? null : null;
        $result = is_string($given) ? AddressValidation::tryFrom($given) : null;

        if ($result === null) {
            return null;
        }

        // Some are words ("failed custom grammar check"), which become keys.
        $reasons = array_map(
            fn (mixed $reason): string => is_string($reason) ? Str::snake(strtolower($reason)) : '',
            is_array($body['reason'] ?? null) ? $body['reason'] : [],
        );

        return new ValidationAnswer($result, $reasons);
    }

    protected static function key(): ?string
    {
        foreach (['campaigns.addresses.validation.key', 'campaigns.drivers.mailgun.api_key'] as $setting) {
            $key = config($setting);

            if (is_string($key) && trim($key) !== '') {
                return trim($key);
            }
        }

        return null;
    }
}
