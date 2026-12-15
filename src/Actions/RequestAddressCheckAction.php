<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Actions;

use Mozex\Campaigns\Addresses\AddressScope;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Enums\AddressRunStatus;
use Mozex\Campaigns\Models\AddressRun;
use Mozex\Campaigns\Support\Stubs;

/**
 * Asks for an address check, which the schedule starts within 5 minutes
 * (campaigns:check-addresses --requested): no request can wait for DNS, and
 * the campaigns queue's workers send the mail. The scheduler's server is
 * also the one whose resolver a person proved (campaigns:check --network).
 *
 * One at a time: while another waits or runs, this one is refused. One the
 * scheduler never took gives way to the new one.
 */
class RequestAddressCheckAction
{
    /**
     * @throws CampaignsException when the app hasn't migrated, or a check asked for is still to come or running
     */
    public function execute(AddressScope $scope): AddressRun
    {
        if (! Stubs::ran('1.1')) {
            throw CampaignsException::addressChecksNotMigrated();
        }

        foreach (AddressRun::query()->whereNotNull('requested_at')->whereNull('finished_at')->orderBy('id')->get() as $run) {
            $status = $run->status();

            if (in_array($status, [AddressRunStatus::Requested, AddressRunStatus::Running], true)) {
                throw CampaignsException::addressCheckWaiting($status->value, (string) ($run->started_at ?? $run->requested_at)?->toIso8601String());
            }

            // Only while the scheduler still hasn't taken it.
            AddressRun::query()->whereKey($run->id)->whereNull('started_at')->delete();
        }

        return AddressRun::query()->create([
            'by_hand' => true,
            'scope' => $scope->kind ?? AddressRun::AUDIENCE,
            'requested_at' => now(),
            'audience' => $scope->kind === AddressRun::EVERYONE ? null : $scope->toArray(),
        ])->refresh();
    }
}
