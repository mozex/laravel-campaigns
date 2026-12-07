<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Listeners;

use Illuminate\Auth\Events\Login;
use Illuminate\Database\Eloquent\Model;
use Mozex\Campaigns\Campaigns;
use Mozex\Campaigns\Models\Subscriber;

/**
 * A sign-in counts as activity (Campaigns::recordActivity()), so a person
 * who uses the app but doesn't open its email is never treated as silent.
 * Registered while campaigns.activity.sign_ins is on.
 *
 * Laravel fires Login from a session guard's login(), a remember-me cookie
 * included, which covers Fortify, Breeze, Jetstream, Filament and Socialite;
 * token guards and once() fire none. An impersonation that calls
 * Auth::login() counts as the person's own sign-in.
 *
 * Only a model that feeds a list source has a subscriber to note it on. The
 * update runs after the sign-in's transaction commits, and a failure is
 * reported, never thrown: a sign-in must never fail for its marketing list.
 */
class RecordSignInActivity
{
    public function __construct(protected Campaigns $campaigns) {}

    public function handle(Login $event): void
    {
        $user = $event->user;

        if (! $user instanceof Model || $this->campaigns->listSourcesFor($user) === []) {
            return;
        }

        (new Subscriber)->getConnection()->afterCommit(
            fn (): mixed => rescue(fn (): bool => $this->campaigns->recordActivity($user)),
        );
    }
}
