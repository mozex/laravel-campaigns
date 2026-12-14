<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Settings or the house rules changed while the app runs
 * (UpdateSettingsAction, SetHouseRulesAction), fired once the change
 * commits: each key (house_rules for the rules) with the value that held
 * before and the one that holds now (the config's, for a key given back to
 * it), and who changed them. The package's alert mails the alert address,
 * and the one a change replaced.
 */
class SettingsChangedEvent
{
    use Dispatchable;

    /**
     * @param  array<string, array{from: mixed, to: mixed}>  $changes  by setting
     */
    public function __construct(
        public array $changes,
        public ?string $by,
    ) {}
}
