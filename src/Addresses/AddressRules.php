<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Addresses;

use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Contracts\AddressCheck;
use Mozex\Campaigns\Enums\AddressState;
use Throwable;

/**
 * The address checks campaigns.addresses.checks names, run together: an
 * address's state is the worst answer among them, its reasons every warning
 * and failure's. A check that throws is reported once, by class, and counts
 * against nobody.
 */
class AddressRules
{
    /**
     * Moved when a rule the package ships answers differently, so every
     * address is read again.
     */
    public const VERSION = 1;

    /**
     * The subscriber's columns haveRead() holds an address against.
     */
    public const READ_COLUMNS = ['email', 'domain', 'inbox', 'address_rules', 'address_checksum'];

    /** @var ?array<string, AddressCheck> */
    protected ?array $checks = null;

    protected ?int $fingerprint = null;

    /** @var array<string, true> */
    protected array $reported = [];

    /**
     * Which rules read an address: the package's version of them and the
     * app's list as one number, so a change to either shows. Within 31 bits,
     * since PostgreSQL's integers are signed.
     *
     * @throws CampaignsException
     */
    public function fingerprint(): int
    {
        if ($this->fingerprint !== null) {
            return $this->fingerprint;
        }

        $named = array_map(fn (AddressCheck $check): string => $check::class, $this->checks());
        ksort($named);

        return $this->fingerprint = crc32(static::VERSION.'|'.json_encode($named)) & 0x7FFFFFFF;
    }

    /**
     * Whether these rules read the address as it stands, so a check leaves
     * the row alone: it was read by them, it is the address they read, and
     * its domain and inbox are beside it.
     *
     * @param  object  $row  a subscriber's, holding READ_COLUMNS
     */
    public function haveRead(object $row, Address $address): bool
    {
        return $row->address_rules !== null && (int) $row->address_rules === $this->fingerprint()
            && $row->address_checksum !== null && (int) $row->address_checksum === $address->checksum()
            && $row->domain === $address->storedDomain() && $row->inbox === $address->inbox();
    }

    /**
     * What the address's own text says: whether it can have a mailbox, the
     * reasons against it, and which of them fails it, the first when several
     * do.
     *
     * @return array{state: AddressState, reasons: list<string>, failed_by: ?string}
     *
     * @throws CampaignsException when the app's list names something that isn't a check
     */
    public function read(Address $address): array
    {
        $state = AddressState::Pass;
        $reasons = [];
        $failedBy = null;

        foreach ($this->checks() as $check) {
            try {
                $finding = $check->check($address);
            } catch (Throwable $exception) {
                $this->report($check, $exception);

                continue;
            }

            if ($finding->reason === null) {
                continue;
            }

            $reasons[] = $finding->reason;

            if ($finding->state === AddressState::Fail) {
                $failedBy ??= $finding->reason;
            }

            if ($state !== AddressState::Fail && $finding->state !== null) {
                $state = $finding->state;
            }
        }

        return ['state' => $state, 'reasons' => array_values(array_unique($reasons)), 'failed_by' => $failedBy];
    }

    /**
     * @return array<string, AddressCheck>
     *
     * @throws CampaignsException
     */
    protected function checks(): array
    {
        if ($this->checks !== null) {
            return $this->checks;
        }

        $checks = [];

        foreach ((array) config('campaigns.addresses.checks') as $name => $class) {
            if ($class === null || $class === false) {
                continue;
            }

            $check = is_string($class) && class_exists($class) ? app($class) : null;

            if (! $check instanceof AddressCheck) {
                throw CampaignsException::invalidAddressCheck((string) $name);
            }

            $checks[(string) $name] = $check;
        }

        return $this->checks = $checks;
    }

    protected function report(AddressCheck $check, Throwable $exception): void
    {
        if (! isset($this->reported[$check::class])) {
            $this->reported[$check::class] = true;

            report(CampaignsException::addressCheckFailed($check::class, $exception));
        }
    }
}
