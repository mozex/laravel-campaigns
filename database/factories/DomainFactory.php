<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Mozex\Campaigns\Enums\DomainReason;
use Mozex\Campaigns\Enums\DomainState;
use Mozex\Campaigns\Models\Domain;

/**
 * @extends Factory<Domain>
 */
class DomainFactory extends Factory
{
    protected $model = Domain::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $domain = strtolower($this->faker->domainWord()).$this->faker->unique()->numberBetween(1, 1_000_000_000).'.net';

        return [
            'domain' => $domain,
            'provider' => null,
            'mail_provider' => null,
            'state' => DomainState::Mail,
            'reason' => null,
            'private_mx' => false,
            'mx_hosts' => ["mail.{$domain}"],
            'throwaway' => null,
            'parked' => false,
            'typo_of' => null,
            'unknown_count' => 0,
            'checked_at' => now(),
            'dead_at' => null,
            'check_after' => now()->addDays(25),
        ];
    }

    /**
     * A domain two lookups agreed takes no mail.
     */
    public function dead(DomainReason $reason = DomainReason::NoRecords): static
    {
        return $this->state([
            'state' => DomainState::Dead,
            'reason' => $reason,
            'mx_hosts' => null,
            'dead_at' => now()->subDay(),
        ]);
    }

    /**
     * A domain due a lookup now.
     */
    public function due(): static
    {
        return $this->state(['check_after' => now()->subMinute()]);
    }
}
