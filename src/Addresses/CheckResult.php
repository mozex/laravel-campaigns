<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Addresses;

use Mozex\Campaigns\Enums\AddressState;
use Mozex\Campaigns\Enums\AddressVerdict;
use Mozex\Campaigns\Enums\DomainState;
use Mozex\Campaigns\Models\Domain;

/**
 * What a run of the address check read: how many, never who or which
 * domain, since a family's or a one-person company's domain names the
 * person.
 */
class CheckResult
{
    /** The subscribers the run was about. */
    public int $people = 0;

    /** The addresses read now: new, changed, or read by other rules before. */
    public int $read = 0;

    /** @var array<value-of<AddressState>, int> */
    public array $states;

    /** @var array<string, int> */
    public array $reasons = [];

    /** The domains on their addresses. */
    public int $domains = 0;

    /** The domains looked up now. */
    public int $lookedUp = 0;

    /** Due, but not looked up before the time ran out or the canary failed. */
    public int $left = 0;

    public bool $canaryFailed = false;

    /**
     * Every domain the run was about by what is known of it, looked up now
     * or before, with the people on them.
     *
     * @var array<value-of<DomainState>, array{domains: int, people: int}>
     */
    public array $domainStates;

    /** @var array{private_mx: array{domains: int, people: int}, throwaway: array{domains: int, people: int}, parked: array{domains: int, people: int}, typo_of: array{domains: int, people: int}} */
    public array $marks;

    /**
     * The people not opted out, blocked or sunset, by the verdict on them
     * before the run and after it (a dry run's: as the run would leave
     * them).
     *
     * @var array{before: array<value-of<AddressVerdict>, int>, after: array<value-of<AddressVerdict>, int>}
     */
    public array $verdicts;

    /** How many of them this run made undeliverable. */
    public int $newlyUndeliverable = 0;

    /**
     * Those by why, each under one reason: the check that fails the address
     * itself, else why its domain takes no mail.
     *
     * @var array<string, int>
     */
    public array $undeliverableBy = [];

    /** How many more a second check would, their domain having said once that it takes no mail. */
    public int $unconfirmed = 0;

    /**
     * The same for each list the run can tell whole (AddressScope::lists()),
     * by its key, with the people campaigns leave out after it for their
     * Gmail inbox (InboxTally).
     *
     * @var array<string, array{people: int, undeliverable_before: int, undeliverable_after: int, unconfirmed: int, inbox_stopped: int, inbox_repeated: int}>
     */
    public array $lists = [];

    public function __construct()
    {
        $none = ['domains' => 0, 'people' => 0];

        $this->states = array_fill_keys(array_column(AddressState::cases(), 'value'), 0);
        $this->domainStates = array_fill_keys(array_column(DomainState::cases(), 'value'), $none);
        $this->marks = ['private_mx' => $none, 'throwaway' => $none, 'parked' => $none, 'typo_of' => $none];
        $verdicts = array_fill_keys(array_column(AddressVerdict::cases(), 'value'), 0);
        $this->verdicts = ['before' => $verdicts, 'after' => $verdicts];
    }

    /**
     * Counts people whose verdict was one and is the other, on a list by
     * its key or, without one, among everyone.
     *
     * @param  bool  $unconfirmed  whether their domain has said once, not twice, that it takes no mail
     */
    public function verdict(AddressVerdict $before, AddressVerdict $after, bool $unconfirmed, int $people, ?string $list): void
    {
        $unconfirmed = $unconfirmed && ! in_array($after, [AddressVerdict::Undeliverable, AddressVerdict::Unchecked], true);

        if ($list === null) {
            $this->verdicts['before'][$before->value] += $people;
            $this->verdicts['after'][$after->value] += $people;
            $this->unconfirmed += $unconfirmed ? $people : 0;

            return;
        }

        $this->lists[$list]['people'] += $people;
        $this->lists[$list]['undeliverable_before'] += $before === AddressVerdict::Undeliverable ? $people : 0;
        $this->lists[$list]['undeliverable_after'] += $after === AddressVerdict::Undeliverable ? $people : 0;
        $this->lists[$list]['unconfirmed'] += $unconfirmed ? $people : 0;
    }

    /**
     * @param  list<string>  $reasons
     */
    public function address(AddressState $state, array $reasons): void
    {
        $this->read++;
        $this->states[$state->value]++;

        foreach ($reasons as $reason) {
            $this->reasons[$reason] = ($this->reasons[$reason] ?? 0) + 1;
        }
    }

    public function domain(Domain $domain, int $people): void
    {
        $this->domains++;
        $this->domainStates[$domain->state->value]['domains']++;
        $this->domainStates[$domain->state->value]['people'] += $people;

        foreach (['private_mx' => $domain->private_mx, 'throwaway' => $domain->throwaway !== null, 'parked' => $domain->parked, 'typo_of' => $domain->typo_of !== null] as $mark => $has) {
            if ($has) {
                $this->marks[$mark]['domains']++;
                $this->marks[$mark]['people'] += $people;
            }
        }
    }
}
