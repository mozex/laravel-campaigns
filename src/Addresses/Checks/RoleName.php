<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Addresses\Checks;

use Mozex\Campaigns\Addresses\Address;
use Mozex\Campaigns\Addresses\AddressFinding;
use Mozex\Campaigns\Contracts\AddressCheck;

/**
 * An address for a job rather than a person (info@, support@), which often
 * reaches several people who never signed up, or nobody. Only a warning: a
 * one-person company reads its info@.
 */
class RoleName implements AddressCheck
{
    /**
     * Written without dots, dashes and underscores, as names are compared.
     */
    protected const ROLES = [
        'abuse', 'accounting', 'accounts', 'admin', 'administrator', 'billing', 'careers', 'contact', 'contactus',
        'customerservice', 'donotreply', 'enquiries', 'feedback', 'finance', 'help', 'helpdesk', 'hostmaster', 'hr',
        'info', 'information', 'inquiries', 'jobs', 'legal', 'mailerdaemon', 'marketing', 'media', 'newsletter',
        'noc', 'noreply', 'office', 'orders', 'postmaster', 'press', 'privacy', 'reception', 'recruitment', 'root',
        'sales', 'security', 'service', 'support', 'sysadmin', 'team', 'webmaster',
    ];

    public function check(Address $address): AddressFinding
    {
        return in_array(str_replace(['.', '-', '_'], '', $address->name()), static::ROLES, true)
            ? AddressFinding::warn('role')
            : AddressFinding::pass();
    }
}
