<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Contracts\Drivers;

use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Support\WebhookAddress;
use SensitiveParameter;

/**
 * A driver whose service's webhooks can be read and added through its API,
 * so campaigns:check names the events missing the app's address and
 * campaigns:webhooks --create adds them. It reads nothing back by itself, so
 * the overview's abilities leave it out; the package asks for it through
 * DriverManager::ability() like any other. A key given to it is the
 * person's, typed at a prompt: it is never kept, and each implementation
 * marks every parameter carrying it #[SensitiveParameter] again, since an
 * attribute on the interface's parameter doesn't reach the class's.
 */
interface SetsUpWebhooks
{
    /**
     * Each event the package needs the service to post, mapped to whether
     * $url is among the addresses the service posts it to, matched as
     * WebhookAddress::same() matches them. Without a key, the driver reads
     * with its own configured key.
     *
     * @return array<string, bool>
     *
     * @throws CampaignsException when the service can't be read, or no key
     *                            is given and none is configured (naming
     *                            the setting)
     */
    public function webhooks(string $url, #[SensitiveParameter] ?string $key = null): array;

    /**
     * The key creating webhooks takes, in the service's words, for the
     * prompt that asks for it ("an Admin or Developer API key, from ...").
     */
    public function webhookKey(): string;

    /**
     * Adds $url to every needed event that lacks it, beside the addresses
     * the event already has, and returns the events it added. An event the
     * service can't give another address is refused, by name.
     *
     * @return list<string>
     *
     * @throws CampaignsException
     */
    public function createWebhooks(string $url, #[SensitiveParameter] string $key): array;
}
