<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Lists;

use Carbon\CarbonInterface;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Date;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Contracts\Lists\KnowsAddressEvidence;
use Mozex\Campaigns\Contracts\ListSource;
use Mozex\Campaigns\Models\Subscriber;
use Throwable;

/**
 * The app's accounts as a dynamic list, ready to register as it is or to
 * extend: the user model of the Eloquent provider behind
 * campaigns.accounts.guard (the app's default guard unless set), whose model
 * uses HasCampaignSubscriber. Its own setting, never the sign-in's guard, so
 * letting admins connect chat apps through another guard leaves the list on
 * the accounts.
 *
 * An account joins once its address is confirmed when the model implements
 * MustVerifyEmail, at once otherwise. While a changed address waits for its
 * confirmation (Fortify, Breeze and Jetstream write it at once and clear
 * the confirmation), the list keeps the address the person confirmed, so
 * the unconfirmed one never takes over their lists, nor another person's
 * row; it follows once confirmed.
 *
 * Its details are the email and name columns, read only when the row holds
 * them, so a model without a name column works under strict models; the
 * first name is the name's first word, left out when the name is the
 * address's local part as written (a name a sign-up filled in from the
 * address) or holds an address. The language is preferredLocale() when the
 * model implements HasLocalePreference.
 *
 * A confirmed address is proof it takes mail: campaigns:sync-list records
 * when it was confirmed (email_verified_at, when the row holds it).
 *
 * Extend it for a rule of the app's own (a ban, a test account) by
 * overriding isEligible() and calling the parent, or fields() for more
 * details.
 */
class AccountList implements KnowsAddressEvidence, ListSource
{
    public function name(): string
    {
        return 'Accounts';
    }

    /**
     * @return Builder<Model>
     */
    public function query(): Builder
    {
        return $this->model()::query();
    }

    public function isEligible(Model $record): bool
    {
        return ! $record instanceof MustVerifyEmail || $record->hasVerifiedEmail();
    }

    /**
     * @return array{email: ?string, name?: ?string, first_name?: ?string, locale?: ?string}
     */
    public function fields(Model $record): array
    {
        $attributes = $record->getAttributes();
        $email = array_key_exists('email', $attributes) ? $record->getAttribute('email') : null;
        $email = is_string($email) ? $email : null;

        // An address waiting for confirmation: the confirmed one stays. A
        // row loaded without its confirmation counts as unconfirmed.
        if ($record instanceof MustVerifyEmail && ! rescue(fn (): bool => $record->hasVerifiedEmail(), false, false)) {
            $email = Subscriber::findFor($record)->email ?? $email;
        }

        $fields = ['email' => $email];

        if (array_key_exists('name', $attributes)) {
            $name = $record->getAttribute('name');
            $name = is_string($name) && trim($name) !== '' ? trim($name) : null;

            $fields['name'] = $name;
            $fields['first_name'] = $this->firstName($name, $email);
        }

        if ($record instanceof HasLocalePreference) {
            $locale = $record->preferredLocale();
            $fields['locale'] = is_string($locale) && trim($locale) !== '' ? $locale : null;
        }

        return $fields;
    }

    /**
     * When the address was confirmed (email_verified_at, when the row holds
     * a date there), or the later of that and otherProofAt(). Only while
     * the record's address is confirmed: while a changed one waits, the list
     * keeps the old, which no proof of the new one is about.
     */
    public function addressProvenAt(Model $record): ?CarbonInterface
    {
        try {
            $confirmed = ! $record instanceof MustVerifyEmail || $record->hasVerifiedEmail();
        } catch (Throwable) {
            return null;
        }

        if (! $confirmed) {
            return null;
        }

        $verifiedAt = $record instanceof MustVerifyEmail && array_key_exists('email_verified_at', $record->getAttributes())
            ? static::date($record->getAttribute('email_verified_at'))
            : null;
        $other = $this->otherProofAt($record);

        return $other !== null && ($verifiedAt === null || $other->greaterThan($verifiedAt)) ? $other : $verifiedAt;
    }

    /**
     * A date as the model gives it: cast, or as the database stores it, in
     * the app's timezone, for a model that doesn't cast the column.
     */
    protected static function date(mixed $value): ?CarbonInterface
    {
        if ($value instanceof CarbonInterface) {
            return $value;
        }

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Date::parse($value, (string) config('app.timezone'));
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * The app's own proof of the record's address besides its confirmation,
     * such as the last password reset used: override it to add one. Read
     * only while the address is confirmed.
     */
    protected function otherProofAt(Model $record): ?CarbonInterface
    {
        return null;
    }

    /**
     * The name's first word, unless the name is the address's local part as
     * written or the word holds an address.
     */
    protected function firstName(?string $name, ?string $email): ?string
    {
        if ($name === null) {
            return null;
        }

        $first = preg_split('/\s+/u', $name)[0] ?? '';
        $local = $email === null ? null : strstr($email, '@', true);

        if ($first === '' || str_contains($first, '@') || (is_string($local) && $name === $local)) {
            return null;
        }

        return $first;
    }

    /**
     * The guard whose user model the list reads.
     */
    protected function guard(): string
    {
        return (string) config('campaigns.accounts.guard');
    }

    /**
     * @return class-string<Model>
     *
     * @throws CampaignsException when the guard's provider isn't Eloquent
     */
    protected function model(): string
    {
        $guard = $this->guard();
        $settings = ((array) config('auth.guards', []))[$guard] ?? null;
        $provider = is_array($settings) ? ($settings['provider'] ?? null) : null;
        $providerSettings = is_string($provider) ? (((array) config('auth.providers', []))[$provider] ?? null) : null;
        $model = is_array($providerSettings) && ($providerSettings['driver'] ?? null) === 'eloquent' ? ($providerSettings['model'] ?? null) : null;

        if (! is_string($model) || ! is_subclass_of($model, Model::class)) {
            throw CampaignsException::accountsUnknown($guard);
        }

        return $model;
    }
}
