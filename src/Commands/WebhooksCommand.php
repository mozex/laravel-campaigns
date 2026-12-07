<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Commands;

use Illuminate\Console\Command;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Contracts\CampaignDriver;
use Mozex\Campaigns\Contracts\Drivers\ReceivesWebhooks;
use Mozex\Campaigns\Contracts\Drivers\SetsUpWebhooks;
use Mozex\Campaigns\Fetching\Fetcher;
use Mozex\Campaigns\Sending\Drivers\DriverManager;
use Mozex\Campaigns\Support\Docs;
use Mozex\Campaigns\Support\WebhookAddress;
use SensitiveParameter;
use Symfony\Component\Console\Exception\RuntimeException as ConsoleRuntimeException;

/**
 * The active driver's service's webhooks for the app's webhook address
 * (WebhookAddress::for()): which of the events the package needs post
 * there, and with --create the missing ones added (SetsUpWebhooks). Adding
 * takes a key that may change the service's settings, usually wider than
 * anything the app holds, so it is asked for only at a hidden prompt and
 * never kept: an option or an env value would leave it in the shell's
 * history and in an error tracker that records command lines, and a run
 * with no terminal (a deploy script, a cron job, a pipe) is refused rather
 * than read some other way. Only the address is added, beside whatever
 * else the service posts to.
 */
class WebhooksCommand extends Command
{
    protected $signature = 'campaigns:webhooks
        {--create : Add the app\'s address to the events missing it, with a key asked for at a hidden prompt}';

    protected $description = 'List the sending service\'s webhooks for the app\'s address, or add the missing ones';

    public function handle(DriverManager $drivers): int
    {
        try {
            $driver = $drivers->active();
        } catch (CampaignsException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $name = $drivers->getDefaultDriver();
        $setup = DriverManager::ability($driver, SetsUpWebhooks::class);

        if ($setup === null) {
            $this->error(CampaignsException::driverLacks($name, 'can\'t list or add its service\'s webhooks, so add them in the service\'s own dashboard')->getMessage().Docs::see($drivers->page($name)));

            return self::FAILURE;
        }

        $url = WebhookAddress::for($name);

        return $this->option('create') ? $this->create($setup, $driver, $url) : $this->list($setup, $driver, $url);
    }

    protected function list(SetsUpWebhooks $setup, CampaignDriver $driver, string $url): int
    {
        $this->line("The app's webhook address: {$url}");

        try {
            $events = $setup->webhooks($url);
        } catch (CampaignsException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->table(['Event', 'Posts to the address'], array_map(
            fn (string $event, bool $posts): array => [$event, $posts ? 'yes' : 'missing'],
            array_keys($events),
            array_values($events),
        ));

        $missing = array_keys(array_filter($events, fn (bool $posts): bool => ! $posts));

        if ($missing === []) {
            $this->info('Every event the package needs posts to the app.');
        } else {
            $this->warn(implode(', ', $missing).' '.(count($missing) === 1 ? 'doesn\'t' : 'don\'t').' post to the app yet: run campaigns:webhooks --create to add the address, or add it in the service\'s dashboard.');
        }

        $this->verifying($driver);

        return self::SUCCESS;
    }

    protected function create(SetsUpWebhooks $setup, CampaignDriver $driver, string $url): int
    {
        // A service posts only to a public address over https: anything else
        // is a local run's own address, which would be added to the real
        // sending domain's webhooks.
        $host = parse_url($url, PHP_URL_HOST);

        if (! str_starts_with($url, 'https://') || ! is_string($host) || preg_match(Fetcher::HOST_NAME, $host) !== 1) {
            $this->error("The app's webhook address ({$url}) isn't a public https address, so the service couldn't post to it: set campaigns.url (CAMPAIGNS_URL) or app.url to the address the app answers on, and run it there.");

            return self::FAILURE;
        }

        if (! $this->hasTerminal()) {
            $this->error('campaigns:webhooks --create asks for its key at a hidden prompt, and this run has no terminal to ask at: run it in an interactive shell. It takes no key from an option or the environment, which would keep the key in the shell\'s history and in error trackers that record command lines.');

            return self::FAILURE;
        }

        $this->line("Adding the app's webhook address to the events missing it: {$url}");

        try {
            // No fallback: a terminal that can't hide the key gets no prompt
            // that would show it.
            $key = $this->secret("The key, used for this run only and never stored: {$setup->webhookKey()}", false);
        } catch (ConsoleRuntimeException) {
            $this->error('The key can\'t be asked for here without showing it as it is typed, so nothing was changed: run it in another terminal.');

            return self::FAILURE;
        }

        if (! is_string($key) || trim($key) === '') {
            $this->error('No key was given, so nothing was changed.');

            return self::FAILURE;
        }

        return $this->add($setup, $driver, $url, $key);
    }

    protected function add(SetsUpWebhooks $setup, CampaignDriver $driver, string $url, #[SensitiveParameter] string $key): int
    {
        try {
            $added = $setup->createWebhooks($url, trim($key));
        } catch (CampaignsException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        if ($added === []) {
            $this->info('Every event the package needs already posts to the app, so nothing was added.');
        } else {
            $this->info('Added the address to '.implode(', ', $added).'.');
        }

        $this->verifying($driver);

        return self::SUCCESS;
    }

    /**
     * Whether the key can be asked for: an interactive run whose input is a
     * terminal, as Laravel's own prompts decide, or the test runner, whose
     * questions are answered for it.
     */
    protected function hasTerminal(): bool
    {
        return $this->input->isInteractive()
            && ((defined('STDIN') && stream_isatty(STDIN)) || $this->laravel->runningUnitTests());
    }

    /**
     * Says the webhooks won't be taken while the driver's settings leave its
     * webhooks off (its signing key unset), however many were added.
     */
    protected function verifying(CampaignDriver $driver): void
    {
        if (DriverManager::ability($driver, ReceivesWebhooks::class) === null) {
            $missing = DriverManager::missingSetup($driver, ReceivesWebhooks::class);

            $this->warn($missing === null
                ? 'The driver takes no webhooks, so the app answers 404 to every one.'
                : "The webhooks won't verify until {$missing}: until then the app refuses every one, and the service tries each again for a while.");
        }
    }
}
