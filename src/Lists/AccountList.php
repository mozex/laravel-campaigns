<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Lists;

use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Contracts\ListSource;
use Mozex\Campaigns\OAuth\SignIn;

/**
 * The app's accounts as a dynamic list, ready to register as it is or to
 * extend: the user model of the sign-in guard's Eloquent provider
 * (campaigns.oauth.guard, the app's default guard unless set), whose model
 * uses HasCampaignSubscriber.
 *
 * An account joins once its address is confirmed when the model implements
 * MustVerifyEmail, at once otherwise. Its details are the email and name
 * columns, read only when the row holds them, so a model without a name
 * column works under strict models; the first name is the name's first
 * word, left out when the whole name is the address's local part (a name a
 * sign-up filled in from the address). The language is preferredLocale() when the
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
        $fields = ['email' => is_string($email) ? $email : null];

        if (array_key_exists('name', $attributes)) {
            $name = $record->getAttribute('name');
            $name = is_string($name) && trim($name) !== '' ? trim($name) : null;

            $fields['name'] = $name;
            $fields['first_name'] = $this->firstName($name, $fields['email']);
        }

        if ($record instanceof HasLocalePreference) {
            $locale = $record->preferredLocale();
            $fields['locale'] = is_string($locale) && trim($locale) !== '' ? $locale : null;
        }

        return $fields;
    }

    /**
     * The name's first word, unless the name is the address's local part.
     */
    protected function firstName(?string $name, ?string $email): ?string
    {
        if ($name === null) {
            return null;
        }

        $first = preg_split('/\s+/u', $name)[0] ?? '';
        $local = $email === null ? null : strstr($email, '@', true);

        if ($first === '' || (is_string($local) && mb_strtolower($name) === mb_strtolower($local))) {
            return null;
        }

        return $first;
    }

    /**
     * @return class-string<Model>
     *
     * @throws CampaignsException when the sign-in guard's provider isn't Eloquent
     */
    protected function model(): string
    {
        $model = SignIn::model();

        if ($model === null || ! is_subclass_of($model, Model::class)) {
            throw CampaignsException::accountsUnknown(SignIn::guard());
        }

        return $model;
    }
}
