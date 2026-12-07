<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Lists;

use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Contracts\ListSource;
use Mozex\Campaigns\Models\Subscriber;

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
 * Extend it for a rule of the app's own (a ban, a test account) by
 * overriding isEligible() and calling the parent, or fields() for more
 * details.
 */
class AccountList implements ListSource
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
