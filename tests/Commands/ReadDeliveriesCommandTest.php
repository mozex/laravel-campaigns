<?php

declare(strict_types=1);

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Mozex\Campaigns\Contracts\Drivers\ReadsDeliveries;
use Mozex\Campaigns\Enums\DeliveryFailure;
use Mozex\Campaigns\Enums\DomainState;
use Mozex\Campaigns\Models\CampaignList;
use Mozex\Campaigns\Models\DeliveryRead;
use Mozex\Campaigns\Models\Domain;
use Mozex\Campaigns\Models\Subscriber;
use Mozex\Campaigns\Sending\Delivery;
use Mozex\Campaigns\Sending\Drivers\DriverManager;
use Mozex\Campaigns\Sending\Drivers\FakeSendOnlyDriver;
use Mozex\Campaigns\Tests\Fixtures\Member;
use SensitiveParameter;

beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-03-10 12:00:00', 'UTC'));
    config()->set('campaigns.addresses.evidence_domains', ['mg.example.com']);
});

/**
 * A delivery of the app's other mail $hours ago.
 */
function deliveredTo(string $recipient, float $hours): Delivery
{
    return new Delivery($recipient, true, now()->subMinutes((int) round($hours * 60)));
}

/**
 * A final failure of the app's other mail $hours ago.
 */
function bouncedAt(string $recipient, float $hours, DeliveryFailure $failure = DeliveryFailure::HardBounce, ?string $status = '5.1.1', bool $noMail = false): Delivery
{
    return new Delivery($recipient, false, now()->subMinutes((int) round($hours * 60)), true, $failure, 550, $status, $noMail);
}

/**
 * The command's output, run with the given options.
 *
 * @param  array<string, mixed>  $options
 */
function readDeliveries(array $options = []): string
{
    Artisan::call('campaigns:read-deliveries', $options);

    return Artisan::output();
}

/**
 * The count a row of the command's table holds.
 */
function deliveriesCount(string $output, string $row): int
{
    preg_match('/\|\s*'.preg_quote($row, '/').'\s*\|\s*(\d+)\s*\|/', $output, $match);

    return (int) ($match[1] ?? -1);
}

/**
 * A row's counts summed over every domain's table.
 */
function deliveriesSum(string $output, string $row): int
{
    preg_match_all('/\|\s*'.preg_quote($row, '/').'\s*\|\s*(\d+)\s*\|/', $output, $matches);

    return array_sum(array_map('intval', $matches[1]));
}

function listed(string $email, array $attributes = []): Subscriber
{
    return subscriberOn([CampaignList::factory()->create()], ['email' => $email, ...$attributes]);
}

describe('proof from the app\'s other mail', function (): void {
    it('proves addresses its mail reached, matched as stored, only ever forward, and keeps a bookmark per domain', function (string $driver): void {
        useDatabase($driver);
        $reader = listed('reader@example.org');
        $proven = listed('proven@example.org', ['proven_at' => now()->subHours(2), 'proven_by' => 'opened']);
        $stranger = 'nobody@example.org';

        fakeDriver()->deliver('mg.example.com',
            deliveredTo(' Reader@Example.org ', 30),
            deliveredTo('reader@example.org', 20),
            // Older than the proof the row holds: nothing moves back.
            deliveredTo('proven@example.org', 10),
            deliveredTo($stranger, 5),
        );

        $output = readDeliveries(['--force' => true]);
        $bookmark = DeliveryRead::query()->sole();

        expect(deliveriesCount($output, 'Deliveries'))->toBe(4)
            ->and(deliveriesCount($output, 'Addresses'))->toBe(3)
            ->and(deliveriesCount($output, 'Subscribers among them'))->toBe(2)
            ->and(deliveriesCount($output, 'Proven for the first time'))->toBe(1)
            ->and(deliveriesCount($output, 'Proof moved later'))->toBe(0)
            ->and($reader->fresh()?->proven_at?->toIso8601String())->toBe(now()->subHours(20)->toIso8601String())
            ->and($reader->fresh()?->proven_by)->toBe('app_mail')
            ->and($proven->fresh()?->proven_by)->toBe('opened')
            ->and(Subscriber::query()->where('email', $stranger)->exists())->toBeFalse()
            ->and([$bookmark->driver, $bookmark->domain])->toBe(['fake', 'mg.example.com'])
            ->and($bookmark->read_until?->toIso8601String())->toBe(now()->subMinutes(30)->toIso8601String());

        // The next day's run starts at the bookmark: what it read stays read.
        $this->travel(1)->day();
        fakeDriver()->deliver('mg.example.com', deliveredTo('proven@example.org', 2));

        $next = readDeliveries(['--force' => true, '--scheduled' => true]);

        expect(deliveriesCount($next, 'Deliveries'))->toBe(1)
            ->and(deliveriesCount($next, 'Proof moved later'))->toBe(1)
            ->and($proven->fresh()?->proven_by)->toBe('app_mail')
            ->and($proven->fresh()?->proven_at?->toIso8601String())->toBe(now()->subHours(2)->toIso8601String());
    })->with('databases');

    it('records a hard bounce with its code, and nothing for a soft bounce, the sender\'s refusal or a domain that takes no mail', function (string $driver): void {
        useDatabase($driver);
        $hard = listed('hard@example.org', ['proven_at' => now()->subDays(3), 'proven_by' => 'delivered']);
        $soft = listed('soft@example.org');
        $sender = listed('sender@example.org');
        $noMail = listed('nomail@example.org');

        fakeDriver()->deliver('mg.example.com',
            bouncedAt('hard@example.org', 10),
            bouncedAt('soft@example.org', 10, DeliveryFailure::SoftBounce, '5.2.2'),
            bouncedAt('sender@example.org', 10, DeliveryFailure::SenderBlocked, '5.7.1'),
            bouncedAt('nomail@example.org', 10, DeliveryFailure::HardBounce, '5.1.10', noMail: true),
            new Delivery('soft@example.org', false, now()->subHours(9), false, DeliveryFailure::Deferred, 450, '4.2.0'),
        );

        $output = readDeliveries(['--force' => true]);

        expect(deliveriesCount($output, 'Bounces that count against an address'))->toBe(1)
            ->and(deliveriesCount($output, 'Other events'))->toBe(4)
            ->and(deliveriesCount($output, 'Bounces recorded'))->toBe(1)
            ->and($hard->fresh()?->failed_at?->toIso8601String())->toBe(now()->subHours(10)->toIso8601String())
            ->and($hard->fresh()?->failure_status)->toBe('5.1.1')
            ->and([$soft->fresh()?->failed_at, $sender->fresh()?->failed_at, $noMail->fresh()?->failed_at])->toBe([null, null, null])
            ->and($hard->fresh()?->blocked_at)->toBeNull();
    })->with('databases');

    it('writes nothing on a row kept only for its opt-out or block', function (string $driver): void {
        useDatabase($driver);
        $left = Subscriber::factory()->create(['email' => 'left@example.org', 'opted_out_at' => now()->subYear()]);
        $member = Member::query()->create(['email' => 'member@example.org']);
        $linked = Subscriber::findFor($member);

        fakeDriver()->deliver('mg.example.com', deliveredTo('left@example.org', 10), deliveredTo('member@example.org', 10));

        $output = readDeliveries(['--force' => true]);

        expect($left->fresh()?->proven_at)->toBeNull()
            ->and($linked?->fresh()?->proven_by)->toBe('app_mail')
            ->and(deliveriesCount($output, 'Subscribers among them'))->toBe(1);
    })->with('databases');

    it('looks a domain found dead up again once the app\'s mail reaches it, and judges no domain by a bounce', function (string $driver): void {
        useDatabase($driver);
        listed('someone@revived.example');
        listed('someone@bouncing.example');
        $revived = Domain::query()->create(['domain' => 'revived.example', 'state' => DomainState::Dead, 'dead_at' => now()->subDays(2), 'checked_at' => now()->subDay()]);
        $older = Domain::query()->create(['domain' => 'older.example', 'state' => DomainState::DeadOnce, 'dead_at' => now()->subHours(5), 'checked_at' => now()->subHours(5)]);
        $bouncing = Domain::query()->create(['domain' => 'bouncing.example', 'state' => DomainState::Mail, 'checked_at' => now()->subDays(3)]);
        listed('someone@older.example');

        fakeDriver()->deliver('mg.example.com',
            deliveredTo('someone@revived.example', 10),
            deliveredTo('someone@older.example', 10),
            bouncedAt('someone@bouncing.example', 10, noMail: true),
        );

        readDeliveries(['--force' => true]);

        expect($revived->fresh()?->state)->toBe(DomainState::Unknown)
            ->and($older->fresh()?->state)->toBe(DomainState::DeadOnce)
            ->and($bouncing->fresh()?->state)->toBe(DomainState::Mail)
            ->and($bouncing->fresh()?->check_after)->toBeNull();
    })->with('databases');

    it('writes its times in the app\'s timezone', function (): void {
        config()->set('app.timezone', 'America/New_York');
        date_default_timezone_set('America/New_York');
        $reader = listed('reader@example.org');

        fakeDriver()->deliver('mg.example.com', deliveredTo('reader@example.org', 10), bouncedAt('reader@example.org', 12));

        readDeliveries(['--force' => true]);

        $raw = Subscriber::query()->toBase()->where('id', $reader->id)->first(['proven_at', 'failed_at']);
        $bookmark = DeliveryRead::query()->toBase()->sole(['read_until']);
        date_default_timezone_set('UTC');

        expect((string) $raw?->proven_at)->toBe(now()->subHours(10)->setTimezone('America/New_York')->format('Y-m-d H:i:s'))
            ->and((string) $raw?->failed_at)->toBe(now()->subHours(12)->setTimezone('America/New_York')->format('Y-m-d H:i:s'))
            ->and((string) $bookmark->read_until)->toBe(now()->subMinutes(30)->setTimezone('America/New_York')->format('Y-m-d H:i:s'));
    });
});

it('takes a delivery after a bounce the same day, read in one batch or under another domain', function (string $driver): void {
    useDatabase($driver);
    config()->set('campaigns.addresses.evidence_domains', ['mg.example.com', 'mail.example.com']);
    $sameBatch = listed('same@example.org', ['proven_at' => now()->subHours(4), 'proven_by' => 'delivered']);
    $later = listed('later@example.org', ['proven_at' => now()->subHours(4), 'proven_by' => 'delivered']);

    fakeDriver()->deliver('mg.example.com',
        // Proven today already: alone, these deliveries are no news.
        bouncedAt('same@example.org', 3),
        deliveredTo('same@example.org', 2.9),
        deliveredTo('later@example.org', 2.8),
    );
    // Read next: an earlier bounce makes that delivery news.
    fakeDriver()->deliver('mail.example.com', bouncedAt('later@example.org', 3.5));

    $dry = readDeliveries();
    readDeliveries(['--force' => true]);

    expect($sameBatch->fresh()?->proven_at?->toIso8601String())->toBe(now()->subMinutes(174)->toIso8601String())
        ->and($sameBatch->fresh()?->failed_at?->toIso8601String())->toBe(now()->subHours(3)->toIso8601String())
        ->and($later->fresh()?->proven_at?->toIso8601String())->toBe(now()->subMinutes(168)->toIso8601String())
        ->and($later->fresh()?->failed_at?->toIso8601String())->toBe(now()->subMinutes(210)->toIso8601String())
        ->and(deliveriesSum($dry, 'Proof moved later'))->toBe(2);
})->with('databases');

describe('running it', function (): void {
    it('counts in a dry run what the run writes, writing nothing', function (): void {
        listed('a@example.org');
        listed('b@example.org', ['proven_at' => now()->subDays(2), 'proven_by' => 'delivered']);
        listed('c@example.org');

        $deliveries = [];

        // Several batches, the same people again and again, as a busy day
        // sends them sign-in links.
        foreach (range(1, 1200) as $i) {
            $deliveries[] = deliveredTo(['a', 'b', 'c', 'd'][$i % 4].'@example.org', 40 - $i / 40);
        }

        fakeDriver()->deliver('mg.example.com', ...$deliveries, ...[bouncedAt('c@example.org', 1)]);

        $dry = readDeliveries();
        $written = Subscriber::query()->whereNotNull('failed_at')->orWhere('proven_by', 'app_mail')->count();
        $bookmarks = DeliveryRead::query()->count();
        $run = readDeliveries(['--force' => true]);

        $rows = ['Deliveries', 'Addresses', 'Subscribers among them', 'Proven for the first time', 'Proof moved later', 'Bounces recorded'];

        expect($written)->toBe(0)
            ->and($bookmarks)->toBe(0)
            ->and($dry)->toContain('Dry run')
            ->and(array_map(fn (string $row): int => deliveriesCount($dry, $row), $rows))
            ->toBe(array_map(fn (string $row): int => deliveriesCount($run, $row), $rows))
            ->and(deliveriesCount($run, 'Proven for the first time'))->toBe(2)
            ->and(deliveriesCount($run, 'Proof moved later'))->toBe(1);
    });

    it('counts the dead domains mail reached alike in a dry run and the run, each once', function (): void {
        listed('someone@revived.example');
        listed('another@revived.example');
        listed('someone@older.example');
        Domain::query()->create(['domain' => 'revived.example', 'state' => DomainState::Dead, 'dead_at' => now()->subDays(2), 'checked_at' => now()->subDay()]);
        Domain::query()->create(['domain' => 'older.example', 'state' => DomainState::DeadOnce, 'dead_at' => now()->subHours(5), 'checked_at' => now()->subHours(5)]);
        config()->set('campaigns.addresses.evidence_domains', ['mg.example.com', 'mail.example.com']);

        $filler = array_map(fn (int $i): Delivery => deliveredTo("filler-{$i}@example.org", 9), range(1, 499));

        fakeDriver()->deliver('mg.example.com', deliveredTo('someone@revived.example', 10), ...$filler, ...[deliveredTo('another@revived.example', 8), deliveredTo('someone@older.example', 10)]);
        fakeDriver()->deliver('mail.example.com', deliveredTo('someone@revived.example', 7));

        $dry = readDeliveries();
        $run = readDeliveries(['--force' => true]);
        expect(deliveriesSum($dry, 'Domains found dead that mail reached'))->toBe(1)
            ->and(deliveriesSum($run, 'Domains found dead that mail reached'))->toBe(1)
            ->and(Domain::query()->where('domain', 'older.example')->value('state'))->toBe(DomainState::DeadOnce);
    });

    it('bookmarks each batch it handled, so a run killed part way starts after the last one', function (): void {
        listed('reader@example.org');
        $failsAfterOneBatch = new class extends FakeSendOnlyDriver implements ReadsDeliveries
        {
            public function deliveriesBetween(string $domain, CarbonInterface $from, CarbonInterface $to, #[SensitiveParameter] ?string $recipient = null): iterable
            {
                foreach (range(1, 500) as $i) {
                    yield new Delivery('reader@example.org', true, now()->subHours(20)->addSeconds($i));
                }

                // As a killed worker's run ends: nothing after this runs.
                throw new RuntimeException('killed');
            }

            public function deliveryDays(): int
            {
                return 5;
            }
        };
        app(DriverManager::class)->swap('fake', $failsAfterOneBatch);

        expect(fn () => Artisan::call('campaigns:read-deliveries', ['--force' => true]))->toThrow(RuntimeException::class, 'killed')
            ->and(DeliveryRead::query()->sole()->read_until?->toIso8601String())->toBe(now()->subHours(20)->addSeconds(500)->toIso8601String());
    });

    it('moves on through mail it leaves out', function (): void {
        $reader = listed('reader@example.org');
        $ignored = array_map(fn (int $i): Delivery => new Delivery("campaign-{$i}@example.org", true, now()->subHours(20), ignored: true), range(1, 500));

        fakeDriver()->deliver('mg.example.com', ...$ignored, ...[deliveredTo('reader@example.org', 10), new Delivery('reader@example.org', true, now()->subHours(5), ignored: true)]);

        $output = readDeliveries(['--force' => true]);

        expect(deliveriesCount($output, 'Left out: test mode, or campaign and test emails'))->toBe(501)
            ->and(deliveriesCount($output, 'Deliveries'))->toBe(1)
            ->and($reader->fresh()?->proven_at?->toIso8601String())->toBe(now()->subHours(10)->toIso8601String());
    });

    it('counts a route\'s forward to a web address apart from addresses it can\'t read', function (): void {
        $reader = listed('reader@example.org');

        fakeDriver()->deliver('mg.example.com',
            deliveredTo('https://hooks.example.com/inbound', 12),
            deliveredTo('http://example.com/mail?to=x', 11),
            deliveredTo('not an address@', 11),
            deliveredTo('reader@example.org', 10),
        );

        $output = readDeliveries(['--force' => true]);

        expect(deliveriesCount($output, 'Forwards to a web address'))->toBe(2)
            ->and(deliveriesCount($output, 'Addresses that can\'t be read'))->toBe(1)
            ->and(deliveriesCount($output, 'Deliveries'))->toBe(1)
            ->and($reader->fresh()?->proven_at?->toIso8601String())->toBe(now()->subHours(10)->toIso8601String());
    });

    it('reads the drivers it can build when another can\'t be built', function (): void {
        Exceptions::fake();
        app(DriverManager::class)->extend('broken', fn (): never => throw new RuntimeException('the creator broke'));
        $reader = listed('reader@example.org');
        fakeDriver()->deliver('mg.example.com', deliveredTo('reader@example.org', 10));

        expect(Artisan::call('campaigns:read-deliveries', ['--force' => true]))->toBe(0)
            ->and($reader->fresh()?->proven_by)->toBe('app_mail');

        Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'the creator broke');
    });

    it('reads one subscriber with --id, making and moving no bookmark', function (): void {
        $reader = listed('reader@example.org');
        listed('other@example.org');
        fakeDriver()->deliver('mg.example.com', deliveredTo('READER@example.org', 50), deliveredTo('other@example.org', 10));

        $output = readDeliveries(['--id' => $reader->id, '--force' => true]);

        expect($reader->fresh()?->proven_by)->toBe('app_mail')
            ->and(Subscriber::query()->where('email', 'other@example.org')->value('proven_at'))->toBeNull()
            ->and(deliveriesCount($output, 'Deliveries'))->toBe(1)
            ->and(DeliveryRead::query()->count())->toBe(0);

        DeliveryRead::query()->create(['driver' => 'fake', 'domain' => 'mg.example.com', 'read_until' => now()->subDays(2)]);
        readDeliveries(['--id' => $reader->id, '--force' => true]);

        expect(DeliveryRead::query()->sole()->read_until?->toIso8601String())->toBe(now()->subDays(2)->toIso8601String());
    });

    it('leaves a domain no one has read by hand to a run by hand, which reads as far back as the logs reach', function (): void {
        $reader = listed('reader@example.org');
        fakeDriver()->keepLogsFor(3)->deliver('mg.example.com', deliveredTo('reader@example.org', 24 * 4), deliveredTo('reader@example.org', 24 * 2));

        $scheduled = readDeliveries(['--force' => true, '--scheduled' => true]);
        $untouched = $reader->fresh()?->proven_at;

        $byHand = readDeliveries(['--force' => true]);

        expect(Artisan::call('campaigns:read-deliveries', ['--force' => true, '--scheduled' => true]))->toBe(0)
            ->and($scheduled)->toContain('Not read: never read by hand')
            ->and($untouched)->toBeNull()
            ->and(deliveriesCount($byHand, 'Deliveries'))->toBe(1)
            ->and($reader->fresh()?->proven_at?->toIso8601String())->toBe(now()->subDays(2)->toIso8601String());
    });

    it('says when its bookmark is further back than the logs reach', function (): void {
        DeliveryRead::query()->create(['driver' => 'fake', 'domain' => 'mg.example.com', 'read_until' => now()->subDays(9)]);
        fakeDriver()->keepLogsFor(5);

        expect(readDeliveries(['--force' => true]))->toContain('further back than the logs reach');
    });

    it('keeps the bookmark where a failed read stopped, and reports the failure of a scheduled run', function (): void {
        Exceptions::fake();
        DeliveryRead::query()->create(['driver' => 'fake', 'domain' => 'mg.example.com', 'read_until' => now()->subDay()]);
        fakeDriver()->failReads();

        $code = Artisan::call('campaigns:read-deliveries', ['--force' => true, '--scheduled' => true]);

        expect($code)->toBe(1)
            ->and(Artisan::output())->toContain('failReads')
            ->and(DeliveryRead::query()->sole()->read_until?->toIso8601String())->toBe(now()->subDay()->toIso8601String());

        Exceptions::assertReportedCount(1);
    });

    it('is quiet on the schedule with nothing to read, and refuses a run by hand naming why', function (): void {
        config()->set('campaigns.addresses.evidence_domains', []);

        expect(Artisan::call('campaigns:read-deliveries', ['--scheduled' => true, '--force' => true]))->toBe(0)
            ->and(Artisan::call('campaigns:read-deliveries'))->toBe(1)
            ->and(Artisan::output())->toContain('campaigns.addresses.evidence_domains');

        config()->set('campaigns.addresses.evidence_domains', ['mg.example.com', 'not a domain']);

        expect(Artisan::call('campaigns:read-deliveries'))->toBe(1)
            ->and(Artisan::output())->toContain('The 2nd of campaigns.addresses.evidence_domains isn\'t a domain name.');

        config()->set('campaigns.addresses.evidence_domains', ['mg.example.com']);

        expect(Artisan::call('campaigns:read-deliveries', ['domain' => 'other.example.com']))->toBe(1)
            ->and(Artisan::output())->toContain('isn\'t in campaigns.addresses.evidence_domains');
    });

    it('refuses before the 1.1 migration ran', function (): void {
        withoutAddressStub();

        expect(Artisan::call('campaigns:read-deliveries'))->toBe(1)
            ->and(Artisan::call('campaigns:read-deliveries', ['--scheduled' => true, '--force' => true]))->toBe(0);
    });

    it('never puts an address in a database error', function (): void {
        listed('private@example.org');
        fakeDriver()->deliver('mg.example.com', deliveredTo('private@example.org', 10));
        Schema::table('campaign_subscribers', fn ($table) => $table->dropColumn('proven_by'));

        $code = Artisan::call('campaigns:read-deliveries', ['--force' => true]);
        $output = Artisan::output();

        expect($code)->toBe(1)
            ->and($output)->not->toContain('private@example.org')
            ->and($output)->toContain('(SQLSTATE');
    });
});
