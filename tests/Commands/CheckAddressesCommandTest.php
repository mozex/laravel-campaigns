<?php

declare(strict_types=1);

use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Factories\Sequence;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Mozex\Campaigns\Actions\ChangeEmailAction;
use Mozex\Campaigns\Actions\CheckAddressesAction;
use Mozex\Campaigns\Actions\RecordFeedbackAction;
use Mozex\Campaigns\Actions\RequestAddressCheckAction;
use Mozex\Campaigns\Actions\SubscribeAction;
use Mozex\Campaigns\Addresses\Address;
use Mozex\Campaigns\Addresses\AddressFinding;
use Mozex\Campaigns\Addresses\AddressScope;
use Mozex\Campaigns\Addresses\Checks\Syntax;
use Mozex\Campaigns\Addresses\Dns\DnsAnswer;
use Mozex\Campaigns\Addresses\Dns\Resolver;
use Mozex\Campaigns\Addresses\Dns\StaticResolver;
use Mozex\Campaigns\Addresses\DomainCheck;
use Mozex\Campaigns\Addresses\ThrowawayList;
use Mozex\Campaigns\Addresses\Verdicts;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\CampaignsServiceProvider;
use Mozex\Campaigns\Contracts\AddressCheck;
use Mozex\Campaigns\DatabaseFailedException;
use Mozex\Campaigns\Enums\AddressRunStatus;
use Mozex\Campaigns\Enums\AddressState;
use Mozex\Campaigns\Enums\AddressVerdict;
use Mozex\Campaigns\Enums\BlockReason;
use Mozex\Campaigns\Enums\ConsentBasis;
use Mozex\Campaigns\Enums\DeliveryFailure;
use Mozex\Campaigns\Enums\DomainReason;
use Mozex\Campaigns\Enums\DomainState;
use Mozex\Campaigns\Enums\FeedbackType;
use Mozex\Campaigns\Enums\MailboxProvider;
use Mozex\Campaigns\Enums\MessageStatus;
use Mozex\Campaigns\Enums\SubscriptionStatus;
use Mozex\Campaigns\Enums\Throwaway;
use Mozex\Campaigns\Events\AddressesUndeliverableEvent;
use Mozex\Campaigns\Jobs\ProcessFeedbackJob;
use Mozex\Campaigns\Mail\CampaignAlertMail;
use Mozex\Campaigns\Models\AddressRun;
use Mozex\Campaigns\Models\Campaign;
use Mozex\Campaigns\Models\CampaignList;
use Mozex\Campaigns\Models\CampaignMessage;
use Mozex\Campaigns\Models\Domain;
use Mozex\Campaigns\Models\ProviderEvent;
use Mozex\Campaigns\Models\Subscriber;
use Mozex\Campaigns\Reports\AddressChecks;
use Mozex\Campaigns\Sending\Feedback;
use Mozex\Campaigns\Support\ConsentContext;
use Mozex\Campaigns\Support\Stubs;
use Mozex\Campaigns\Tests\Fixtures\MembersInCountry;

/**
 * Does what a test asks in the middle of a run: between the read of an
 * address and the write of what was read in it.
 */
class MidRunCheck implements AddressCheck
{
    public static ?Closure $then = null;

    public function check(Address $address): AddressFinding
    {
        if (static::$then !== null) {
            (static::$then)($address);
        }

        return AddressFinding::pass();
    }
}

/**
 * Calls names of two letters impossible.
 */
class ShortNameCheck implements AddressCheck
{
    public function check(Address $address): AddressFinding
    {
        return strlen($address->name()) === 2 ? AddressFinding::fail('too_short') : AddressFinding::pass();
    }
}

/**
 * Finds every domain's mail servers, and the canary's only the first time
 * it is asked.
 */
class FailingResolver extends StaticResolver
{
    public int $canaries = 0;

    public function mx(array $domains): array
    {
        if ($domains === ['gmail.com'] && ++$this->canaries > 1) {
            return ['gmail.com' => DnsAnswer::unknown()];
        }

        return array_fill_keys($domains, DnsAnswer::records(['93.184.216.34']));
    }
}

/**
 * @param  array<string, mixed>  $options
 * @return array{0: int, 1: string}
 */
function checkAddresses(array $options = []): array
{
    $status = Artisan::call('campaigns:check-addresses', $options);

    return [$status, str_replace("\r\n", "\n", Artisan::output())];
}

/**
 * A row the 1.1 migration found already there: an address and nothing read
 * of it.
 */
function olderSubscriber(string $email): Subscriber
{
    $subscriber = Subscriber::factory()->create(['email' => $email]);
    Subscriber::query()->whereKey($subscriber->id)->toBase()->update(['domain' => null, 'inbox' => null]);

    return $subscriber;
}

/**
 * Everything the check may write, as the database holds it.
 *
 * @return array<string, mixed>
 */
function addressTables(): array
{
    return [
        'subscribers' => DB::table('campaign_subscribers')->orderBy('id')->get()->toArray(),
        'domains' => DB::table('campaign_domains')->orderBy('id')->get()->toArray(),
        'runs' => DB::table('campaign_address_runs')->orderBy('id')->get()->toArray(),
    ];
}

/**
 * Takes the 1.1 migration back out of the test's tables.
 */
function withoutStub(): void
{
    withoutAddressStub();
}

/**
 * A list like a real one, from before the checks: addresses that work,
 * dead, throwaway, misspelled and impossible ones.
 */
function mixedList(): void
{
    Cache::forever(ThrowawayList::CACHE_KEY, ['date' => '2999-01-01', 'text' => "throw1.io\nthrow2.io"]);

    foreach ([
        'jane.doe+shop@gmail.com', 'janedoe@googlemail.com', 'jd@gmail.com', 'mia@company.io', 'info@company.io',
        'sam@gmial.com', 'lee@gone.io', 'ann@slow.io', 'a@throw1.io', 'b@throw2.io', 'c@fresh.io', 'joe@example.com', 'x@[192.0.2.1]',
    ] as $email) {
        olderSubscriber($email);
    }

    resolveDomains([
        'googlemail.com' => 'gmail-smtp-in.l.google.com',
        'company.io' => 'aspmx.l.google.com',
        'gmial.com' => [''],
        'gone.io' => [],
        'slow.io' => null,
        'throw1.io' => 'mx.bin.io',
        'throw2.io' => 'mx.bin.io',
        'fresh.io' => 'mx.bin.io',
    ], [
        'aspmx.l.google.com' => '142.250.102.27',
        'gone.io' => [],
        'mx.bin.io' => '93.184.216.34',
    ]);
}

it('reads every address and domain and writes what it found beside them, once', function (string $driver): void {
    useDatabase($driver);
    mixedList();

    [$status, $output] = checkAddresses(['--force' => true]);

    $facts = Subscriber::query()->orderBy('id')->get()->mapWithKeys(fn (Subscriber $subscriber): array => [$subscriber->email => [
        $subscriber->domain, $subscriber->inbox, $subscriber->address_state?->value, $subscriber->address_reasons,
    ]])->all();
    $domains = Domain::query()->get()->sortBy('domain')->keyBy('domain');

    expect($status)->toBe(0)
        ->and($output)->not->toContain('Dry run')->not->toContain('gone.io')->not->toContain('@')
        ->and($facts)->toBe([
            'jane.doe+shop@gmail.com' => ['gmail.com', 'janedoe@gmail.com', 'pass', []],
            'janedoe@googlemail.com' => ['googlemail.com', 'janedoe@gmail.com', 'pass', []],
            'jd@gmail.com' => ['gmail.com', 'jd@gmail.com', 'fail', ['gmail_name']],
            'mia@company.io' => ['company.io', null, 'pass', []],
            'info@company.io' => ['company.io', null, 'warn', ['role']],
            'sam@gmial.com' => ['gmial.com', null, 'pass', []],
            'lee@gone.io' => ['gone.io', null, 'pass', []],
            'ann@slow.io' => ['slow.io', null, 'pass', []],
            'a@throw1.io' => ['throw1.io', null, 'pass', []],
            'b@throw2.io' => ['throw2.io', null, 'pass', []],
            'c@fresh.io' => ['fresh.io', null, 'pass', []],
            'joe@example.com' => ['example.com', null, 'pass', []],
            'x@[192.0.2.1]' => [null, null, 'fail', ['ip_domain']],
        ])
        ->and($domains->map(fn (Domain $domain): string => $domain->state->value)->all())->toBe([
            'company.io' => 'mail', 'example.com' => 'reserved', 'fresh.io' => 'mail', 'gmail.com' => 'mail', 'gmial.com' => 'dead_once',
            'gone.io' => 'dead_once', 'googlemail.com' => 'mail', 'slow.io' => 'unknown', 'throw1.io' => 'mail', 'throw2.io' => 'mail',
        ])
        ->and($domains['company.io'])->provider->toBeNull()->mail_provider->toBe(MailboxProvider::Gmail)->mx_hosts->toBe(['aspmx.l.google.com'])
        ->and($domains['gmail.com'])->provider->toBe(MailboxProvider::Gmail)
        ->and($domains['gmial.com']->reason)->toBe(DomainReason::NullMx)
        ->and($domains['throw1.io']->throwaway)->toBe(Throwaway::Listed)
        ->and($domains['fresh.io']->throwaway)->toBe(Throwaway::MailServer)
        ->and(AddressRun::query()->sole())
        ->by_hand->toBeTrue()->scope->toBe('everyone')->addresses->toBe(13)->domains->toBe(10)->domains_left->toBe(0)->canary_failed->toBeFalse()
        ->finished_at->not->toBeNull();

    // Again the same day: nothing to read or look up, and no row touched.
    $before = addressTables();
    $resolver = resolveDomains();
    [, $output] = checkAddresses(['--force' => true]);
    $after = addressTables();

    expect($output)->toContain('Looked up 0 domains now.')
        ->and($resolver->asked)->toBe([])
        ->and($after['subscribers'])->toEqual($before['subscribers'])
        ->and($after['domains'])->toEqual($before['domains']);
})->with('databases');

it('counts in a dry run what the real run then writes, and changes nothing', function (string $driver): void {
    useDatabase($driver);
    mixedList();
    $before = addressTables();

    [$status, $dry] = checkAddresses();
    $after = addressTables();
    [, $real] = checkAddresses(['--force' => true]);

    expect($status)->toBe(0)
        ->and($dry)->toContain('Dry run: nothing was written.')
        ->and($after)->toEqual($before)
        ->and(AddressRun::query()->count())->toBe(1)
        // Every line but the one saying it was dry.
        ->and(str_replace("Dry run: nothing was written. Run it again with --force to keep what it found.\n", '', $dry))->toBe($real)
        ->and(preg_replace('/ +/', ' ', $dry))
        ->toContain('| Subscribers | 13 |')
        ->toContain('| Nothing against them | 10 |')
        ->toContain('| A warning sign | 1 |')
        ->toContain('| No mailbox can have them | 2 |')
        ->toContain('| gmail_name | 1 |')
        ->toContain('| All of theirs | 10 | 12 |')
        ->toContain('| Take mail | 6 | 8 |')
        ->toContain('| Take no mail, told once (a second check confirms it) | 2 | 2 |')
        ->toContain('| Reserved names nobody has | 1 | 1 |')
        ->toContain('| Throwaway | 3 | 3 |')
        ->toContain('| Probably misspelled | 0 | 0 |')
        ->toContain('Looked up 10 domains now.');
})->with('databases');

it('takes a domain for dead on the next day\'s run, and for living again when it answers', function (string $driver): void {
    useDatabase($driver);
    Carbon::setTestNow('2026-01-10 00:00:00');
    olderSubscriber('sam@gmal.com');
    resolveDomains(['gmal.com' => []], ['gmal.com' => []]);

    checkAddresses(['--force' => true]);
    expect(Domain::query()->sole())->state->toBe(DomainState::DeadOnce)->typo_of->toBeNull();

    Carbon::setTestNow('2026-01-11 00:00:00');
    checkAddresses(['--force' => true, '--scheduled' => true]);
    expect(Domain::query()->sole())->state->toBe(DomainState::Dead)->typo_of->toBe('gmail.com')
        ->and(AddressRun::query()->orderByDesc('id')->first()?->by_hand)->toBeFalse();

    resolveDomains(['gmal.com' => 'mx.gmal.com'], ['mx.gmal.com' => '93.184.216.34']);
    Carbon::setTestNow('2026-01-17 00:00:00');
    checkAddresses(['--force' => true, '--scheduled' => true]);
    expect(Domain::query()->sole())->state->toBe(DomainState::Mail)->typo_of->toBeNull()->dead_at->toBeNull();
})->with('databases');

it('counts the verdicts before and after for everyone and each default list, among people still mailed', function (string $driver): void {
    useDatabase($driver);
    $this->travelTo(Carbon::parse('2026-01-10 00:00:00'));
    $readers = CampaignList::factory()->create(['key' => 'readers', 'is_default' => true]);
    $members = CampaignList::factory()->create(['key' => 'members', 'is_default' => true]);
    $other = CampaignList::factory()->create(['key' => 'other']);
    subscriberOn([$readers, $members], ['email' => 'lee@gone.io']);
    subscriberOn([$readers], ['email' => 'jd@gmail.com']);
    subscriberOn([$readers], ['email' => 'mia@company.io']);
    subscriberOn([$members, $other], ['email' => 'x@[192.0.2.1]']);
    subscriberOn([$readers], ['email' => 'sam@gone.io', 'opted_out_at' => now()]);
    subscriberOn([$readers], ['email' => 'kd@gmail.com', 'blocked_at' => now()]);
    subscriberOn([$readers], ['email' => 'ld@gmail.com', 'first_mailed_at' => now()->subMonths(13)]);
    subscriberOn([$readers], ['email' => 'md@gmail.com'], SubscriptionStatus::Unsubscribed);
    $dns = fn () => resolveDomains(['gone.io' => [], 'company.io' => 'mx.company.io'], ['gone.io' => [], 'mx.company.io' => '93.184.216.34']);
    $numbers = fn (string $output): string => (string) preg_replace('/ +/', ' ', $output);

    $dns();
    [, $dry] = checkAddresses();
    $dns();
    [, $real] = checkAddresses(['--force' => true]);

    expect($numbers($dry))
        ->toContain('| People not opted out, blocked or sunset | Before | After |')
        ->toContain('| Unchecked | 5 | 0 |')
        ->toContain('| Undeliverable: no mail can reach them | 0 | 3 |')
        ->toContain('| Risky: a sign that goes with bounces | 0 | 1 |')
        ->toContain('| Unknown: nothing for or against them | 0 | 1 |')
        ->toContain('| members | 2 | 0 | 1 | 2 |')
        ->toContain('| readers | 3 | 0 | 1 | 2 |')
        ->not->toContain('| other')
        ->toContain('Undeliverable by this run, on any list: 3. On domains that said once they take no mail, which a check 20 hours later confirms or clears: 1.')
        ->and(str_replace("Dry run: nothing was written. Run it again with --force to keep what it found.\n", '', $dry))->toBe($real)
        ->and(AddressRun::query()->sole()->newly_undeliverable)->toBe(3);

    // The domain's second answer takes its person with it, counted once
    // whichever run brings it.
    $this->travel(1)->day();
    $dns();
    [, $dry] = checkAddresses();
    $dns();
    [, $real] = checkAddresses(['--force' => true]);
    [, $again] = checkAddresses(['--force' => true]);

    expect($numbers($dry))
        ->toContain('| Undeliverable: no mail can reach them | 3 | 4 |')
        ->toContain('| members | 2 | 1 | 2 | 2 |')
        ->toContain('Undeliverable by this run, on any list: 1.')
        ->and($numbers($real))->toContain('| members | 2 | 1 | 2 | 2 |')
        ->and($numbers($again))->toContain('| Undeliverable: no mail can reach them | 4 | 4 |')
        ->and(AddressRun::query()->orderBy('id')->pluck('newly_undeliverable')->all())->toBe([3, 1, 0]);

    // One list's run counts that list, default or not; one person's none.
    [, $list] = checkAddresses(['--list' => 'other']);
    [, $one] = checkAddresses(['--id' => (string) Subscriber::query()->where('email', 'lee@gone.io')->value('id')]);

    expect($numbers($list))->toContain('| other | 1 | 1 | 1 | 1 |')->not->toContain('| readers')
        ->and($numbers($one))->not->toContain('| List |');
})->with('databases');

it('says how many of each list campaigns leave out, the Gmail inboxes another address stops and the repeats included', function (string $driver): void {
    useDatabase($driver);
    $readers = CampaignList::factory()->create(['key' => 'readers', 'is_default' => true]);

    foreach (['ann.lee@gmail.com', 'annlee+a@gmail.com', 'annlee+b@googlemail.com', 'bob.lee@gmail.com', 'mia.smith@gmail.com'] as $email) {
        $person = subscriberOn([$readers], ['email' => $email]);
        Subscriber::query()->whereKey($person->id)->toBase()->update(['domain' => null, 'inbox' => null]);
    }

    // On no list, which a check of everyone reads and one of the list doesn't.
    $stopping = olderSubscriber('boblee@gmail.com');
    $stopping->update(['opted_out_at' => now()]);
    $numbers = fn (string $output): string => (string) preg_replace('/ +/', ' ', $output);
    $dns = fn () => resolveDomains(['googlemail.com' => 'gmail-smtp-in.l.google.com']);

    // Its inbox isn't known yet, and the list's check doesn't read it.
    $dns();
    [, $list] = checkAddresses(['--list' => 'readers']);
    $dns();
    [, $everyone] = checkAddresses();
    $dns();
    checkAddresses(['--force' => true]);
    $dns();
    [, $after] = checkAddresses(['--list' => 'readers']);

    expect($numbers($list))->toContain('| readers | 5 | 0 | 0 | 0 | 0 | 2 |')
        ->and($numbers($everyone))->toContain('| Gmail inbox opted out or blocked | Repeats of a Gmail inbox |')->toContain('| readers | 5 | 0 | 0 | 0 | 1 | 2 |')
        ->toContain('Campaigns leave the undeliverable out.')
        ->and($numbers($after))->toContain('| readers | 5 | 0 | 0 | 0 | 1 | 2 |');

    config()->set('campaigns.addresses.leave_out_undeliverable', false);
    $dns();
    expect(checkAddresses()[1])->toContain('Campaigns mail the undeliverable like the rest (addresses.leave_out_undeliverable is off).');
})->with('databases');

it('tells the alert address of a run that found far more people than usual no mail can reach, with why', function (string $driver, bool $leavesOut): void {
    useDatabase($driver);
    Mail::fake();
    config()->set(['campaigns.alert_address' => 'alerts@example.com', 'campaigns.name' => 'Example', 'campaigns.addresses.leave_out_undeliverable' => $leavesOut, 'campaigns.addresses.checks.ours' => ShortNameCheck::class]);
    $this->travelTo(Carbon::parse('2026-01-10 00:00:00'));
    $join = fn (string $at, int $people) => Subscriber::factory()->count($people)->sequence(fn (Sequence $sequence): array => ['email' => str_replace('#', (string) $sequence->index, $at)])->create();
    $join('reader-number#@gone.io', 60);
    $join('x@[192.0.2.#]', 30);
    $join('jd@host#.io', 11);
    $dns = fn () => resolveDomains(['gone.io' => [], ...array_fill_keys(array_map(fn (int $i): string => "host{$i}.io", range(0, 10)), 'mx.host.io')], ['gone.io' => [], 'mx.host.io' => '93.184.216.34']);

    // 41 the first day, when the domain has said so once: nothing is told.
    $dns();
    checkAddresses(['--force' => true]);
    Mail::assertNothingSent();

    // 60 with it the next day, and as many who join on it: 120 people, all
    // but nobody else. A dry run tells nobody.
    $this->travel(1)->day();
    $join('late-reader#@gone.io', 60);
    $dns();
    checkAddresses();
    Mail::assertNothingSent();
    $dns();
    checkAddresses(['--force' => true, '--scheduled' => true]);

    Mail::assertSentCount(1);
    Mail::assertSent(CampaignAlertMail::class, function (CampaignAlertMail $mail) use ($leavesOut): bool {
        expect($mail->hasTo('alerts@example.com'))->toBeTrue()
            ->and($mail->heading)->toBe('Example: an address check found 120 people no mail can reach')
            ->and($mail->lines[0])->toBe('An address check found 120 more people no mail can reach, among the 161 who aren\'t opted out, blocked or sunset. Why:')
            ->and($mail->lines[1])->toBe('120: their domain has no mail server and no address')
            ->and($mail->lines[2])->toStartWith($leavesOut ? 'Campaigns leave them out' : 'Campaigns still mail them')
            ->and($mail->render())->not->toContain('gone.io');

        return true;
    });
})->with('databases')->with(['left out' => true, 'mailed' => false]);

it('tells of people the addresses alone rule out by their own reasons, of a run an error stopped too, and never of 1% or less', function (): void {
    Event::fake([AddressesUndeliverableEvent::class]);
    config()->set('campaigns.addresses.checks', ['ours' => ShortNameCheck::class, 'syntax' => Syntax::class]);
    Subscriber::factory()->count(90)->sequence(fn (Sequence $sequence): array => ['email' => "jd@host{$sequence->index}.io"])->create();
    Subscriber::factory()->count(12)->sequence(fn (Sequence $sequence): array => ['email' => "reader@[192.0.2.{$sequence->index}]"])->create();
    // Its addresses are read and kept before its lookups fail.
    app()->bind(Resolver::class, fn () => new class extends StaticResolver
    {
        public function mx(array $domains): array
        {
            throw new RuntimeException('No resolver.');
        }
    });

    expect(fn () => checkAddresses(['--force' => true]))->toThrow(RuntimeException::class);

    Event::assertDispatched(AddressesUndeliverableEvent::class, fn (AddressesUndeliverableEvent $event): bool => $event->people === 102
        && $event->reasons === ['too_short' => 90, 'ip_domain' => 12] && $event->among === 102 && $event->run->error !== null);

    // As many again, among enough others to be nothing unusual.
    Event::fake([AddressesUndeliverableEvent::class]);
    resolveDomains();
    Subscriber::query()->toBase()->update(['address_state' => null, 'address_rules' => null, 'address_checksum' => null, 'address_checked_at' => null]);
    $now = now()->format('Y-m-d H:i:s');

    foreach (array_chunk(range(1, 10_200), 1_000) as $chunk) {
        Subscriber::query()->toBase()->insert(array_map(fn (int $i): array => ['email' => "someone{$i}@company.io", 'created_at' => $now, 'updated_at' => $now], $chunk));
    }

    checkAddresses(['--force' => true]);
    expect(AddressRun::query()->orderByDesc('id')->value('newly_undeliverable'))->toBe(102);
    Event::assertNotDispatched(AddressesUndeliverableEvent::class);
});

it('counts people another run made undeliverable meanwhile for that run alone, and keeps the count of one that is killed', function (string $driver): void {
    useDatabase($driver);
    olderSubscriber('jd@gmail.com');
    olderSubscriber('lee@gone.io');
    Domain::factory()->due()->create(['domain' => 'gone.io', 'state' => DomainState::DeadOnce, 'dead_at' => now()->subDays(2), 'checked_at' => now()->subDays(2)]);
    config()->set('campaigns.addresses.checks.mid_run', MidRunCheck::class);
    resolveDomains(['gone.io' => []], ['gone.io' => []]);

    // A whole run between this one's read of the addresses and its writes.
    MidRunCheck::$then = function (): void {
        MidRunCheck::$then = null;
        app(CheckAddressesAction::class)->execute(write: true, byHand: false);
    };
    checkAddresses(['--force' => true]);

    expect(AddressRun::query()->where('by_hand', false)->sole()->newly_undeliverable)->toBe(2)
        ->and(AddressRun::query()->where('by_hand', true)->sole()->newly_undeliverable)->toBe(0);

    // Killed at its first lookup, the addresses read: no later run would
    // count them.
    olderSubscriber('kd@gmail.com');
    Domain::query()->update(['check_after' => null]);
    app()->instance(Resolver::class, new class extends StaticResolver
    {
        public function mx(array $domains): array
        {
            throw new RuntimeException('killed');
        }
    });

    expect(fn () => checkAddresses(['--force' => true]))->toThrow(RuntimeException::class)
        ->and(AddressRun::query()->orderByDesc('id')->first())
        ->newly_undeliverable->toBe(1)
        ->finished_at->not->toBeNull()
        ->error->toBe('It stopped with an error (RuntimeException), which the app\'s error tracker or log holds.')
        ->status()->toBe(AddressRunStatus::Failed)
        ->and(AddressRun::startedByHand())->toBeTrue();
})->with('databases');

it('counts nobody as made undeliverable whose dead domain the same run finds alive', function (string $driver): void {
    useDatabase($driver);
    olderSubscriber('ann@back.io');
    olderSubscriber('tom@back.io');
    olderSubscriber('jd@gmail.com');
    Domain::factory()->dead()->due()->create(['domain' => 'back.io']);
    $dns = fn () => resolveDomains(['back.io' => 'mx.back.io'], ['mx.back.io' => '93.184.216.34']);

    $dns();
    [, $dry] = checkAddresses();
    $dns();
    [, $real] = checkAddresses(['--force' => true]);

    expect($dry)->toContain('Undeliverable by this run, on any list: 1.')
        ->and($real)->toContain('Undeliverable by this run, on any list: 1.')
        ->and(AddressRun::query()->sole()->newly_undeliverable)->toBe(1);
})->with('databases');

it('takes back people counted through a dead domain as soon as it is found alive, so a run killed later keeps no one too many', function (): void {
    olderSubscriber('ann@back.io');
    Domain::factory()->dead()->due()->create(['domain' => 'back.io', 'check_after' => now()->subYear()]);

    foreach (range(1, DomainCheck::BATCH) as $n) {
        olderSubscriber("mia@company{$n}.io");
        Domain::factory()->due()->create(['domain' => "company{$n}.io"]);
    }

    app()->instance(Resolver::class, new class extends StaticResolver
    {
        protected int $canaries = 0;

        public function mx(array $domains): array
        {
            if ($domains === ['gmail.com'] && ++$this->canaries > 1) {
                throw new RuntimeException('killed');
            }

            return array_fill_keys($domains, DnsAnswer::records(['93.184.216.34']));
        }
    });

    expect(fn () => checkAddresses(['--force' => true]))->toThrow(RuntimeException::class)
        ->and(Domain::query()->where('domain', 'back.io')->sole()->state)->toBe(DomainState::Mail)
        ->and(AddressRun::query()->sole()->newly_undeliverable)->toBe(0);
});

it('takes back people counted through a dead domain that another run finds alive first', function (string $driver): void {
    useDatabase($driver);
    olderSubscriber('ann@back.io');
    Domain::factory()->dead()->due()->create(['domain' => 'back.io']);
    config()->set('campaigns.addresses.checks.mid_run', MidRunCheck::class);
    resolveDomains();

    // Between this run's read of the domain and its lookups.
    MidRunCheck::$then = function (): void {
        MidRunCheck::$then = null;
        Domain::query()->update(['state' => DomainState::Mail, 'reason' => null, 'dead_at' => null, 'check_after' => now()->addDays(3)]);
    };
    checkAddresses(['--force' => true]);

    expect(AddressRun::query()->sole()->newly_undeliverable)->toBe(0);
})->with('databases');

it('prints the same number from a dry run when rows changed as well as a domain that dies', function (string $driver, Closure $change): void {
    useDatabase($driver);

    foreach (['jd@gone.io', 'kd@gone.io', 'ann@gone.io', 'tom@company.io', 'lee@company.io'] as $email) {
        olderSubscriber($email);
    }

    resolveDomains(['gone.io' => 'mx.gone.io', 'company.io' => 'mx.gone.io'], ['mx.gone.io' => '93.184.216.34']);
    checkAddresses(['--force' => true]);
    Domain::query()->where('domain', 'gone.io')->update(['state' => DomainState::DeadOnce, 'dead_at' => now()->subDays(2), 'check_after' => null]);
    $change();
    $before = Verdicts::where(Subscriber::query(), AddressVerdict::Undeliverable)->count();
    $dns = fn () => resolveDomains(['gone.io' => []], ['gone.io' => []]);

    $dns();
    [, $dry] = checkAddresses();
    $dns();
    checkAddresses(['--force' => true]);
    $left = Verdicts::where(Subscriber::query(), AddressVerdict::Undeliverable)->count() - $before;

    expect($left)->toBeGreaterThan(2)
        ->and($dry)->toContain("Undeliverable by this run, on any list: {$left}.")
        ->and(AddressRun::query()->orderByDesc('id')->first()?->newly_undeliverable)->toBe($left);
})->with('databases')->with([
    'the rules, against some of its people' => [function (): void {
        config()->set('campaigns.addresses.checks.ours', ShortNameCheck::class);
    }],
    'an address, moved onto it by a query' => [function (): void {
        Subscriber::query()->where('email', 'tom@company.io')->toBase()->update(['email' => 'tom@gone.io']);
    }],
    'an address, moved off it by a query' => [function (): void {
        olderSubscriber('mia@gone.io');
        Subscriber::query()->where('email', 'ann@gone.io')->toBase()->update(['email' => 'ann@company.io']);
    }],
]);

it('counts nobody again who was undeliverable all along, now for their domain instead of their address', function (string $driver): void {
    useDatabase($driver);
    config()->set('campaigns.addresses.checks.ours', ShortNameCheck::class);

    foreach (['jd@gone.io', 'kd@gone.io', 'ann@gone.io'] as $email) {
        olderSubscriber($email);
    }

    resolveDomains(['gone.io' => 'mx.gone.io'], ['mx.gone.io' => '93.184.216.34']);
    checkAddresses(['--force' => true]);

    // The app drops the rule that failed two of them, and their domain dies.
    config()->set('campaigns.addresses.checks.ours', null);
    Domain::query()->update(['state' => DomainState::DeadOnce, 'dead_at' => now()->subDays(2), 'check_after' => null]);
    resolveDomains(['gone.io' => []], ['gone.io' => []]);
    [, $dry] = checkAddresses();
    checkAddresses(['--force' => true]);

    expect($dry)->toContain('Undeliverable by this run, on any list: 1.')
        ->and(AddressRun::query()->orderBy('id')->pluck('newly_undeliverable')->all())->toBe([2, 1]);
})->with('databases');

it('counts everyone on a domain that dies, whomever the run was about', function (string $driver): void {
    useDatabase($driver);
    $list = CampaignList::factory()->create(['key' => 'readers']);
    subscriberOn([$list], ['email' => 'ann@gone.io']);
    subscriberOn([$list], ['email' => 'new@gone.io']);

    foreach (['tom@gone.io', 'lee@gone.io'] as $email) {
        olderSubscriber($email);
    }

    olderSubscriber('out@gone.io')->update(['opted_out_at' => now()]);
    resolveDomains(['gone.io' => 'mx.gone.io'], ['mx.gone.io' => '93.184.216.34']);
    checkAddresses(['--force' => true]);
    // One signed up since, which this run reads as well.
    Subscriber::query()->where('email', 'new@gone.io')->sole()->forceFill(Subscriber::UNCHECKED)->save();
    Domain::query()->update(['state' => DomainState::DeadOnce, 'dead_at' => now()->subDays(2), 'check_after' => null]);
    $dns = fn () => resolveDomains(['gone.io' => []], ['gone.io' => []]);

    $dns();
    [, $dry] = checkAddresses(['--list' => 'readers']);
    $dns();
    [, $real] = checkAddresses(['--list' => 'readers', '--force' => true]);

    expect($dry)->toContain('Undeliverable by this run, on any list: 4.')
        ->and($real)->toContain('Undeliverable by this run, on any list: 4.')
        ->and(AddressRun::query()->orderByDesc('id')->first()?->newly_undeliverable)->toBe(4);
})->with('databases');

describe('a check asked for through the MCP server', function (): void {
    it('ends as failed when the checks can\'t even be built, so another can be asked for', function (): void {
        Exceptions::fake();
        olderSubscriber('mia@company.io');
        $run = app(RequestAddressCheckAction::class)->execute(AddressScope::everyone());
        config()->set('campaigns.addresses.resolver', 'cloudflare');
        (new CampaignsServiceProvider(app()))->packageRegistered();

        expect(checkAddresses(['--requested' => true])[0])->toBe(1)
            ->and($run->refresh())->status()->toBe(AddressRunStatus::Failed)->error->toContain('names "cloudflare"');

        resolveDomains();
        expect(app(RequestAddressCheckAction::class)->execute(AddressScope::everyone())->status())->toBe(AddressRunStatus::Requested);
    });

    it('ends even when its last write fails', function (): void {
        Exceptions::fake();
        olderSubscriber('mia@company.io');
        resolveDomains();
        $run = app(RequestAddressCheckAction::class)->execute(AddressScope::everyone());
        $failed = false;
        DB::connection()->beforeExecuting(function (string $query) use (&$failed): void {
            if (! $failed && str_starts_with($query, 'update "campaign_address_runs"') && str_contains($query, 'finished_at')) {
                $failed = true;

                throw new PDOException('SQLSTATE[HY000]: General error: 5 database is locked');
            }
        });

        expect(checkAddresses(['--requested' => true])[0])->toBe(1)
            ->and($failed)->toBeTrue()
            ->and($run->refresh()->status())->toBe(AddressRunStatus::Failed);
    });

    it('never keeps the daily check from running, whatever an app\'s own code throws in it', function (): void {
        Exceptions::fake();
        $subscriber = olderSubscriber('mia@company.io');
        AddressRun::factory()->create();
        $run = app(RequestAddressCheckAction::class)->execute(AddressScope::everyone());
        resolveDomains();
        $first = true;
        app()->bind(CheckAddressesAction::class, function ($app) use (&$first): CheckAddressesAction {
            if ($first) {
                $first = false;

                throw new LogicException('The app\'s own.');
            }

            return $app->build(CheckAddressesAction::class);
        });

        expect(checkAddresses(['--force' => true, '--scheduled' => true])[0])->toBe(1)
            ->and($run->refresh())->status()->toBe(AddressRunStatus::Failed)->error->toContain('LogicException')
            ->and($subscriber->refresh()->address_state)->toBe(AddressState::Pass);
        Exceptions::assertReported(LogicException::class);
    });

    it('waits through a scheduled dry run, which writes nothing', function (): void {
        olderSubscriber('mia@company.io');
        resolveDomains();
        $run = app(RequestAddressCheckAction::class)->execute(AddressScope::everyone());

        checkAddresses(['--scheduled' => true]);

        expect($run->refresh()->status())->toBe(AddressRunStatus::Requested);
    });

    it('may be about one subscriber', function (): void {
        $subscriber = olderSubscriber('mia@company.io');
        olderSubscriber('sam@company.io');
        resolveDomains();
        app(RequestAddressCheckAction::class)->execute(AddressScope::subscriber($subscriber->id));

        checkAddresses(['--requested' => true]);

        expect(Subscriber::query()->whereNotNull('address_state')->pluck('id')->all())->toBe([$subscriber->id]);
    });

    it('is taken by the schedule\'s next look, for the people it was asked for, and starts no daily check', function (): void {
        $list = CampaignList::factory()->create(['key' => 'readers']);
        subscriberOn([$list], ['email' => 'mia@company.io', 'locale' => 'fr']);
        subscriberOn([$list], ['email' => 'sam@company.io']);
        resolveDomains(['company.io' => 'mx.company.io'], ['mx.company.io' => '93.184.216.34']);

        expect(checkAddresses(['--requested' => true]))->toBe([0, "No check is waiting.\n"]);

        $run = app(RequestAddressCheckAction::class)->execute(AddressScope::audience([$list->id], ['filters' => ['locales' => ['fr']]]));
        expect($run)->status()->toBe(AddressRunStatus::Requested)->scope->toBe('audience');

        [$status, $output] = checkAddresses(['--requested' => true]);

        expect($status)->toBe(0)
            ->and($output)->not->toContain('Dry run')
            ->and(Subscriber::query()->whereNotNull('address_state')->pluck('email')->all())->toBe(['mia@company.io'])
            ->and($run->refresh())->status()->toBe(AddressRunStatus::Finished)->audience->toBeNull()->addresses->toBe(1)->domains->toBe(1)
            ->and(checkAddresses(['--requested' => true])[1])->toBe("No check is waiting.\n");

        // Everyone's, whole: still not a dry run a person has read.
        app(RequestAddressCheckAction::class)->execute(AddressScope::everyone());
        checkAddresses(['--requested' => true]);

        expect(AddressRun::query()->where('scope', 'everyone')->sole()->status())->toBe(AddressRunStatus::Finished)
            ->and(AddressRun::startedByHand())->toBeFalse()
            ->and(checkAddresses(['--force' => true, '--scheduled' => true])[1])->toStartWith('Nothing checked');
    });

    it('is taken by the daily run too, which goes on whatever became of it', function (): void {
        Exceptions::fake();
        olderSubscriber('mia@company.io');
        resolveDomains();
        AddressRun::factory()->create();
        config()->set('campaigns.audiences', ['in-country' => MembersInCountry::class]);
        $run = app(RequestAddressCheckAction::class)->execute(AddressScope::audience([], ['audience' => ['name' => 'in-country', 'parameters' => ['country' => 'TR']]]));

        // The app drops the audience before the check runs.
        config()->set('campaigns.audiences', []);
        [$status] = checkAddresses(['--force' => true, '--scheduled' => true]);

        expect($status)->toBe(1)
            ->and($run->refresh())->status()->toBe(AddressRunStatus::Failed)->audience->toBeNull()
            ->and($run->error)->toContain('in-country')
            ->and(AddressRun::query()->orderByDesc('id')->first())->by_hand->toBeFalse()->status()->toBe(AddressRunStatus::Finished)
            ->and(Subscriber::query()->sole()->address_state)->not->toBeNull();
        Exceptions::assertReported(fn (CampaignsException $exception): bool => str_contains($exception->getMessage(), 'in-country'));
    });

    it('is one at a time, and gives way once the scheduler never took it or its run was killed', function (): void {
        $ask = fn (): AddressRun => app(RequestAddressCheckAction::class)->execute(AddressScope::everyone());
        $first = $ask();

        expect($ask)->toThrow(CampaignsException::class, 'An address check is already requested (since');

        // Nobody took it: the next takes its place.
        $this->travel(16)->minutes();
        expect($first->status())->toBe(AddressRunStatus::Unclaimed);
        $second = $ask();
        expect(AddressRun::query()->pluck('id')->all())->toBe([$second->id]);

        $claimed = AddressRun::claim();
        expect($claimed?->id)->toBe($second->id)
            ->and(AddressRun::claim())->toBeNull()
            ->and($ask)->toThrow(CampaignsException::class, 'An address check is already running (since');

        $this->travel(CheckAddressesAction::minutes() + 61)->minutes();
        expect($claimed->status())->toBe(AddressRunStatus::Stopped)
            ->and($ask()->status())->toBe(AddressRunStatus::Requested)
            ->and(AddressRun::query()->count())->toBe(2);
    });
});

it('does nothing on the schedule until a person has run it for everyone', function (): void {
    $list = CampaignList::factory()->create(['key' => 'readers']);
    $subscriber = subscriberOn([$list], ['email' => 'mia@company.io']);
    $scheduled = fn (): array => checkAddresses(['--force' => true, '--scheduled' => true]);
    $resolver = resolveDomains(['company.io' => 'mx.company.io'], ['mx.company.io' => '93.184.216.34']);

    expect($scheduled())->toBe([0, "Nothing checked: run php artisan campaigns:check-addresses yourself first, then again with --force once its numbers look right. The schedule keeps it up from then on.\n"])
        ->and($resolver->asked)->toBe([]);

    // None of these is a person having judged everyone's numbers: a dry
    // run, one subscriber, one list, a resolver that can't be trusted, a run
    // that never finished, the schedule's own.
    checkAddresses();
    checkAddresses(['--force' => true, '--id' => (string) $subscriber->id]);
    checkAddresses(['--force' => true, '--list' => 'readers']);
    Domain::query()->update(['check_after' => null]);
    resolveDomains(['gmail.com' => null]);
    checkAddresses(['--force' => true]);
    AddressRun::factory()->create(['finished_at' => null]);
    AddressRun::factory()->create(['by_hand' => false]);

    expect($scheduled()[1])->toStartWith('Nothing checked')
        ->and(AddressRun::query()->orderBy('id')->pluck('scope')->all())->toBe(['list', 'everyone', 'everyone', 'everyone']);

    resolveDomains(['company.io' => 'mx.company.io'], ['mx.company.io' => '93.184.216.34']);
    checkAddresses(['--force' => true]);

    expect($scheduled()[1])->toContain('Looked up 0 domains now.');
});

it('judges no domain while the resolver can\'t find the canary\'s mail servers, and leaves every row as it was', function (): void {
    olderSubscriber('mia@company.io');
    olderSubscriber('lee@gone.io');
    Domain::factory()->dead()->due()->create(['domain' => 'gone.io']);
    $before = Domain::query()->sole()->getAttributes();
    $resolver = resolveDomains(['gmail.com' => [], 'company.io' => [], 'gone.io' => []], ['company.io' => [], 'gone.io' => []]);

    [$status, $output] = checkAddresses(['--force' => true]);

    expect($status)->toBe(1)
        ->and($output)->toContain('The resolver gave no mail servers for gmail.com (campaigns.addresses.canary)')
        ->toContain('Looked up 0 domains now, and left 2 that are due.')
        ->and($resolver->asked)->toBe(['mx gmail.com'])
        ->and(Domain::query()->where('domain', 'gone.io')->sole()->getAttributes())->toBe($before)
        ->and(Domain::query()->where('domain', 'company.io')->sole())->state->toBe(DomainState::Unknown)->checked_at->toBeNull()
        ->and(AddressRun::query()->sole())->canary_failed->toBeTrue()->domains_left->toBe(2)
        // The addresses ask nothing of the network, so they are read.
        ->and(Subscriber::query()->whereNull('address_state')->count())->toBe(0);
});

it('asks for the canary again before each batch, keeping the batches before it failed', function (): void {
    foreach (range(1, 201) as $n) {
        olderSubscriber("mia@company{$n}.io");
    }

    app()->instance(Resolver::class, new FailingResolver);

    [$status, $output] = checkAddresses(['--force' => true]);

    expect($status)->toBe(1)
        ->and($output)->toContain('Looked up 200 of 201 domains.')->toContain('and left 1 that are due')
        ->and(Domain::query()->where('state', DomainState::Mail)->count())->toBe(200);
});

it('stops looking up when its time is over, never-checked domains first, and reads every address all the same', function (string $driver): void {
    useDatabase($driver);

    foreach (['a@old.io', 'b@new.io', 'c@older.io', 'd@fine.io'] as $email) {
        olderSubscriber($email);
    }

    Domain::factory()->create(['domain' => 'old.io', 'check_after' => now()->subDay()]);
    Domain::factory()->create(['domain' => 'older.io', 'check_after' => now()->subWeek()]);
    Domain::factory()->create(['domain' => 'fine.io', 'check_after' => now()->addDay()]);
    $resolver = resolveDomains();

    $result = app(CheckAddressesAction::class)->execute(write: true, seconds: 0);

    expect($result)->lookedUp->toBe(0)->left->toBe(3)->read->toBe(4)
        ->and($resolver->asked)->toBe([])
        ->and(Subscriber::query()->whereNull('address_state')->count())->toBe(0);

    app(CheckAddressesAction::class)->execute(write: true);

    expect(array_values(array_diff($resolver->asked, ['mx gmail.com'])))->toBe(['mx new.io', 'mx older.io', 'mx old.io']);
})->with('databases');

it('reads an address again once it changed, whatever changed it', function (string $driver): void {
    useDatabase($driver);
    $renamed = olderSubscriber('jd@gmail.com');
    $behind = olderSubscriber('kd@gmail.com');
    resolveDomains(['new.io' => 'mx.new.io'], ['mx.new.io' => '93.184.216.34']);
    checkAddresses(['--force' => true]);

    expect($renamed->refresh()->address_state)->toBe(AddressState::Fail);

    app(ChangeEmailAction::class)->execute($renamed, 'jane@new.io', new ConsentContext(source: 'account'));

    expect($renamed->refresh())
        ->domain->toBe('new.io')->inbox->toBeNull()
        ->address_state->toBeNull()->address_reasons->toBeNull()->address_rules->toBeNull()->address_checked_at->toBeNull();

    // By code that doesn't know the columns: a query, or a worker still
    // running the version before them.
    Subscriber::query()->whereKey($behind->id)->toBase()->update(['email' => 'janedoe@gmail.com']);
    checkAddresses(['--force' => true]);

    expect($renamed->refresh()->address_state)->toBe(AddressState::Pass)
        ->and($behind->refresh())->inbox->toBe('janedoe@gmail.com')->address_state->toBe(AddressState::Pass);
})->with('databases');

it('reads an address again when nothing but the address itself says it changed', function (string $driver): void {
    useDatabase($driver);
    resolveDomains();

    // Corrected by a query, its domain the same.
    $corrected = olderSubscriber('mia..x@company.io');
    // Changed on a model loaded before the check wrote: its nulls look
    // unchanged to Eloquent, so the old facts stay in the row.
    $held = Subscriber::query()->findOrFail(olderSubscriber('jd@gmail.com')->id);
    checkAddresses(['--force' => true]);

    expect($corrected->refresh()->address_state)->toBe(AddressState::Fail);

    Subscriber::query()->whereKey($corrected->id)->toBase()->update(['email' => 'mia.x@company.io']);
    $held->update(['email' => 'janedoe@new.io']);
    // Copied to another address.
    $copy = $corrected->replicate()->fill(['email' => 'sam@company.io']);
    $copy->save();
    checkAddresses(['--force' => true]);

    expect($corrected->refresh())->address_state->toBe(AddressState::Pass)->address_reasons->toBe([])
        ->and($held->refresh()->address_state)->toBe(AddressState::Pass)
        ->and($copy->refresh()->address_state)->toBe(AddressState::Pass);
})->with('databases');

it('puts back a domain or an inbox that went missing beside an address it has read', function (): void {
    $gmail = olderSubscriber('jane.doe@gmail.com');
    $company = olderSubscriber('mia@company.io');
    resolveDomains();
    checkAddresses(['--force' => true]);

    Subscriber::query()->whereKey($gmail->id)->toBase()->update(['inbox' => null]);
    Subscriber::query()->whereKey($company->id)->toBase()->update(['domain' => null]);
    checkAddresses(['--force' => true]);

    expect($gmail->refresh()->inbox)->toBe('janedoe@gmail.com')
        ->and($company->refresh()->domain)->toBe('company.io');
});

it('never writes one address\'s facts beside another that took its place, nor brings back a person deleted meanwhile', function (string $driver): void {
    useDatabase($driver);
    $changed = olderSubscriber('jd@gmail.com');
    $deleted = olderSubscriber('kd@gmail.com');
    config()->set('campaigns.addresses.checks.mid_run', MidRunCheck::class);
    resolveDomains();

    MidRunCheck::$then = function () use ($changed, $deleted): void {
        MidRunCheck::$then = null;
        $changed->update(['email' => 'jane@new.io']);
        $deleted->delete();
    };

    checkAddresses(['--force' => true]);

    expect(Subscriber::query()->sole())
        ->email->toBe('jane@new.io')->domain->toBe('new.io')
        ->address_state->toBeNull()->address_rules->toBeNull();

    checkAddresses(['--force' => true]);

    expect($changed->refresh()->address_state)->toBe(AddressState::Pass);
})->with('databases');

it('leaves a domain whose row changed while it was looked up, whichever part of it', function (string $driver, array $news): void {
    useDatabase($driver);
    olderSubscriber('lee@gone.io');
    $domain = Domain::factory()->due()->create(['domain' => 'gone.io', 'state' => DomainState::DeadOnce, 'dead_at' => now()->subDays(2), 'checked_at' => now()->subDays(2)]);
    resolveDomains(['gone.io' => []], ['gone.io' => []]);
    $changed = false;

    // News of the domain (a delivery there, another run), once this run has
    // read the row and before it writes.
    DB::listen(function (QueryExecuted $query) use ($domain, $news, &$changed): void {
        if (! $changed && str_starts_with($query->sql, 'select *') && str_contains($query->sql, 'campaign_domains')) {
            $changed = true;
            Domain::query()->whereKey($domain->id)->update($news);
        }
    });

    checkAddresses(['--force' => true]);

    expect($changed)->toBeTrue()
        ->and($domain->refresh()->state)->not->toBe(DomainState::Dead)
        ->and($domain->reason)->toBeNull();
})->with('databases')->with([
    'its state' => [['state' => DomainState::Unknown]],
    'its first answer' => [['dead_at' => null]],
    'its last look' => [['checked_at' => '2026-01-01 00:00:00']],
]);

it('checks one subscriber, or one list\'s, marking their domains by what the whole table taught', function (): void {
    Cache::forever(ThrowawayList::CACHE_KEY, ['date' => '2999-01-01', 'text' => "throw1.io\nthrow2.io"]);
    $list = CampaignList::factory()->create(['key' => 'readers']);
    $one = subscriberOn([$list], ['email' => 'c@fresh.io']);
    $left = subscriberOn([$list], ['email' => 'mia@left.io'], SubscriptionStatus::Unsubscribed);
    $elsewhere = olderSubscriber('sam@company.io');

    foreach (['throw1.io', 'throw2.io'] as $domain) {
        Domain::factory()->create(['domain' => $domain, 'mx_hosts' => ['mx.bin.io'], 'throwaway' => Throwaway::Listed]);
    }

    $resolver = resolveDomains(['fresh.io' => 'mx.bin.io'], ['mx.bin.io' => '93.184.216.34']);
    [$status, $output] = checkAddresses(['--list' => 'readers', '--force' => true]);

    expect($status)->toBe(0)
        ->and(preg_replace('/ +/', ' ', $output))->toContain('| Subscribers | 1 |')
        ->and($resolver->asked)->toBe(['mx gmail.com', 'mx fresh.io', 'addresses mx.bin.io'])
        ->and($one->refresh()->address_state)->toBe(AddressState::Pass)
        ->and($left->refresh()->address_state)->toBeNull()
        ->and($elsewhere->refresh()->address_state)->toBeNull()
        ->and(Domain::query()->where('domain', 'fresh.io')->sole()->throwaway)->toBe(Throwaway::MailServer);

    checkAddresses(['--id' => (string) $elsewhere->id, '--force' => true]);

    expect($elsewhere->refresh()->address_state)->toBe(AddressState::Pass)
        ->and($left->refresh()->address_state)->toBeNull()
        ->and(AddressRun::query()->count())->toBe(1);
});

it('refuses a list or a subscriber it can\'t find', function (array $options, string $words): void {
    resolveDomains();

    [$status, $output] = checkAddresses($options);

    expect($status)->toBe(1)->and($output)->toContain($words);
})->with([
    'no such list' => [['--list' => 'nobody'], 'No list has the key "nobody".'],
    'no such subscriber' => [['--id' => '99999999'], 'No subscriber has the id 99999999.'],
    'not an id' => [['--id' => 'abc'], 'No subscriber has the id abc.'],
    'an id past the largest' => [['--id' => '99999999999999999999'], 'No subscriber has the id 99999999999999999999.'],
    'both' => [['--id' => '1', '--list' => 'readers'], 'Give --list or --id, not both.'],
    'one list on the schedule' => [['--scheduled' => true, '--list' => 'readers'], '--scheduled and --requested take no --list or --id.'],
]);

it('says what is wrong with its settings, and reports a database error without the address in it', function (): void {
    Exceptions::fake();
    olderSubscriber('mia@company.io');
    config()->set('campaigns.addresses.checks.ours', stdClass::class);

    expect(checkAddresses())->toBe([1, 'The address check "ours" in campaigns.addresses.checks must be a class implementing '.AddressCheck::class.", or null to drop it.\n"]);
    Exceptions::assertNothingReported();

    config()->set('campaigns.addresses.checks.ours', null);
    config()->set('campaigns.addresses.resolver', 'cloudflare');
    (new CampaignsServiceProvider(app()))->packageRegistered();
    [$status, $output] = checkAddresses();

    expect($status)->toBe(1)->and($output)->toContain('names "cloudflare": it is "system" or "https"')
        // The schedule has nothing to look up yet, so it isn't refused.
        ->and(checkAddresses(['--force' => true, '--scheduled' => true])[0])->toBe(0);
    Exceptions::assertNothingReported();

    // Once it runs, nobody sees what it prints.
    AddressRun::factory()->create();

    expect(checkAddresses(['--force' => true, '--scheduled' => true])[0])->toBe(1);
    Exceptions::assertReported(fn (CampaignsException $exception): bool => str_contains($exception->getMessage(), 'names "cloudflare"'));

    resolveDomains();
    DB::connection()->beforeExecuting(function (string $query, array $bindings): void {
        if (str_starts_with($query, 'update') && in_array('mia@company.io', $bindings, true)) {
            throw new PDOException('SQLSTATE[HY000]: General error (SQL: update ... mia@company.io)');
        }
    });

    [$status, $output] = checkAddresses(['--force' => true]);

    expect($status)->toBe(1)->and($output)->not->toContain('mia@company.io');
    Exceptions::assertReported(fn (DatabaseFailedException $exception): bool => ! str_contains($exception->getMessage(), 'mia@company.io') && $exception->getPrevious() === null);
});

describe('an app that hasn\'t run the 1.1 migration', function (): void {
    it('signs people up, changes addresses, blocks a bounce and prunes as before, and the checks say what is missing', function (string $driver): void {
        useDatabase($driver);
        withoutStub();
        $list = CampaignList::factory()->create();

        $subscriber = Subscriber::forEmail(' Mia@Company.io ');
        app(SubscribeAction::class)->execute($subscriber, $list, new ConsentContext(source: 'form', basis: ConsentBasis::Consent));
        $moved = app(ChangeEmailAction::class)->execute($subscriber, 'mia@new.io', new ConsentContext(source: 'account'));

        expect($moved->refresh())->email->toBe('mia@new.io')
            ->and(array_key_exists('domain', $moved->getAttributes()))->toBeFalse();

        $message = CampaignMessage::factory()->for($moved)->create(['status' => MessageStatus::Sent, 'sent_at' => now()]);
        Queue::fake([ProcessFeedbackJob::class]);
        app(RecordFeedbackAction::class)->execute(new Feedback(providerEventId: 'bounce', type: FeedbackType::Failed, occurredAt: now(), messageUuid: $message->uuid, severity: 'permanent', failure: DeliveryFailure::HardBounce, code: 550), 'fake');
        app()->call([new ProcessFeedbackJob(ProviderEvent::query()->sole()->id), 'handle']);

        expect($moved->refresh()->blocked_reason)->toBe(BlockReason::HardBounce);

        // Mail that reached an address, and a failure saying its domain
        // takes no mail, change only what they changed in 1.0.
        $other = CampaignMessage::factory()->for(Subscriber::forEmail('sam@company.io'))->create(['status' => MessageStatus::Sent, 'sent_at' => now()]);
        app(RecordFeedbackAction::class)->execute(new Feedback(providerEventId: 'delivered', type: FeedbackType::Delivered, occurredAt: now()->subMinutes(5), messageUuid: $other->uuid), 'fake');
        app(RecordFeedbackAction::class)->execute(new Feedback(providerEventId: 'opened', type: FeedbackType::Opened, occurredAt: now(), messageUuid: $other->uuid), 'fake');
        app(RecordFeedbackAction::class)->execute(new Feedback(providerEventId: 'no-mx', type: FeedbackType::Failed, occurredAt: now(), messageUuid: $other->uuid, severity: 'permanent', failure: DeliveryFailure::SoftBounce, code: 498, enhancedStatus: '5.1.10', noMail: true), 'fake');

        foreach (ProviderEvent::query()->whereNull('processed_at')->orderBy('id')->pluck('id') as $id) {
            app()->call([new ProcessFeedbackJob($id), 'handle']);
        }

        expect($other->refresh())->status->toBe(MessageStatus::Failed)->failure_reason->toBe('soft_bounce')
            ->and($other->subscriber?->soft_bounces)->toBe(1)
            ->and($other->subscriber?->last_opened_at)->not->toBeNull();

        [$status, $output] = checkAddresses(['--force' => true]);

        expect($status)->toBe(1)
            ->and($output)->toBe("The address checks need the 1.1 migration. Run php artisan campaigns:install, then php artisan migrate.\n")
            ->and(checkAddresses(['--force' => true, '--scheduled' => true]))->toBe([0, $output])
            ->and(checkAddresses(['--requested' => true]))->toBe([0, $output])
            ->and(Artisan::call('campaigns:prune'))->toBe(0)
            ->and(Artisan::call('campaigns:refresh-throwaway-domains', ['--force' => true]))->toBe(0)
            ->and(Artisan::output())->toContain('Not fetched. The address checks need the 1.1 migration.');
    })->with('databases');

    it('asks the schema once while the answer is no, and again a minute later', function (): void {
        withoutStub();
        $asked = 0;
        DB::listen(function (QueryExecuted $query) use (&$asked): void {
            $asked += str_contains($query->sql, 'pragma_table') ? 1 : 0;
        });

        Subscriber::forEmail('mia@company.io');
        $once = $asked;
        Subscriber::forEmail('sam@company.io');

        expect($once)->toBeGreaterThan(0)->and($asked)->toBe($once);

        (require __DIR__.'/../../database/migrations/upgrade_campaigns_tables_to_1_1.php.stub')->up();

        expect(array_key_exists('domain', Subscriber::forEmail('lee@company.io')->getAttributes()))->toBeFalse();

        // The minute is the machine's, so what it holds is made older
        // instead of waiting it out.
        (fn () => $this->answers = array_map(fn (float $at): float => $at - 61, $this->answers))->call(app(Stubs::class));

        expect(Subscriber::forEmail('ann@company.io')->domain)->toBe('company.io');
    });

    it('keeps each tenant\'s answer apart, by schema and by prefix', function (): void {
        useDatabase('pgsql');

        expect(Stubs::ran('1.1'))->toBeTrue();

        config()->set('database.connections.pgsql.search_path', 'a_tenant_not_migrated');
        DB::purge('pgsql');
        $elsewhere = Stubs::ran('1.1');
        config()->set('database.connections.pgsql.search_path', 'public');
        DB::purge('pgsql');

        expect($elsewhere)->toBeFalse()->and(Stubs::ran('1.1'))->toBeTrue();

        // As apps from before search_path name it.
        config()->set(['database.connections.pgsql.search_path' => null, 'database.connections.pgsql.schema' => 'a_tenant_not_migrated']);
        DB::purge('pgsql');
        $elsewhere = Stubs::ran('1.1');
        config()->set(['database.connections.pgsql.search_path' => 'public', 'database.connections.pgsql.schema' => null]);
        DB::purge('pgsql');

        expect($elsewhere)->toBeFalse()->and(Stubs::ran('1.1'))->toBeTrue();

        DB::connection()->setTablePrefix('tenant_');

        expect(Stubs::ran('1.1'))->toBeFalse();
    });
});

it('makes a model where there is no database at all, as an app\'s plain unit test does', function (): void {
    $resolver = Model::getConnectionResolver();

    try {
        Model::unsetConnectionResolver();

        expect(new Subscriber(['email' => ' Mia@Company.io ']))->getAttributes()->toBe(['email' => 'mia@company.io']);

        // Left over from a test whose app is gone.
        Model::setConnectionResolver(new class implements ConnectionResolverInterface
        {
            public function connection($name = null): never
            {
                throw new BindingResolutionException('Target class [config] does not exist.');
            }

            public function getDefaultConnection(): string
            {
                return 'testing';
            }

            public function setDefaultConnection($name): void {}
        });

        expect(new Subscriber(['email' => 'mia@company.io']))->getAttributes()->toBe(['email' => 'mia@company.io']);
    } finally {
        Model::setConnectionResolver($resolver);
    }
});

it('writes the domain and inbox with every address, and keeps what was read of one that didn\'t change', function (string $driver): void {
    useDatabase($driver);
    $subscriber = Subscriber::forEmail('Jane.Doe+news@GoogleMail.com');

    expect($subscriber->refresh())->domain->toBe('googlemail.com')->inbox->toBe('janedoe@gmail.com')->address_state->toBeNull();

    Subscriber::query()->whereKey($subscriber->id)->update(['address_state' => AddressState::Pass, 'address_reasons' => '[]', 'address_rules' => 2147483647, 'address_checked_at' => now()]);
    $subscriber->refresh()->update(['email' => ' JANE.doe+news@googlemail.com', 'name' => 'Jane']);

    expect($subscriber->refresh())->name->toBe('Jane')->address_state->toBe(AddressState::Pass)->address_rules->toBe(2147483647);
})->with('databases');

describe('the addresses that come in between the daily checks', function (): void {
    it('are read within minutes once a person ran the first check, with no lookup', function (string $driver): void {
        useDatabase($driver);
        $resolver = resolveDomains(['company.io' => 'mx.company.io'], ['mx.company.io' => '93.184.216.34']);
        $subscriber = Subscriber::factory()->create(['email' => 'ali@gmail.com']);

        expect(checkAddresses(['--requested' => true]))->toBe([0, "No check is waiting.\n"])
            ->and($subscriber->refresh()->address_checked_at)->toBeNull();

        AddressRun::factory()->create();
        Subscriber::factory()->create(['email' => 'mia@company.io']);
        $older = olderSubscriber('sam@company.io');

        expect(checkAddresses(['--requested' => true]))->toBe([0, "Read 3 new addresses.\nNo check is waiting.\n"])
            ->and($subscriber->refresh())->address_state->toBe(AddressState::Fail)->address_reasons->toBe(['gmail_name'])
            ->and($older->refresh())->domain->toBe('company.io')->address_state->toBe(AddressState::Pass)
            // Each domain is due at the next run, and none was looked up.
            ->and(Domain::query()->orderBy('domain')->get()->map(fn (Domain $domain): array => [$domain->domain, $domain->state->value, $domain->checked_at, $domain->check_after])->all())
            ->toBe([['company.io', 'unknown', null, null], ['gmail.com', 'unknown', null, null]])
            ->and($resolver->asked)->toBe([])
            // It leaves no run of its own.
            ->and(AddressRun::query()->count())->toBe(1);

        // A changed address is new again, one only touched isn't.
        $subscriber->update(['email' => 'alison.b@gmail.com']);
        $older->update(['name' => 'Sam']);

        expect(checkAddresses(['--requested' => true])[1])->toBe("Read 1 new addresses.\nNo check is waiting.\n")
            ->and($subscriber->refresh()->address_state)->toBe(AddressState::Pass)
            ->and(checkAddresses(['--requested' => true])[1])->toBe("No check is waiting.\n");
    })->with('databases');

    it('are proven by the mail that reached them, and told of when many can have no mailbox', function (): void {
        Event::fake([AddressesUndeliverableEvent::class]);
        AddressRun::factory()->create();
        $campaign = Campaign::factory()->create();

        foreach (range(1, 101) as $number) {
            Subscriber::factory()->create(['email' => "a{$number}@gmail.com"]);
        }

        $reached = Subscriber::factory()->create(['email' => 'mia@company.io']);
        CampaignMessage::factory()->create(['campaign_id' => $campaign->id, 'subscriber_id' => $reached->id, 'email' => 'mia@company.io', 'delivered_at' => now()->subDay()]);

        checkAddresses(['--requested' => true]);
        $run = AddressRun::query()->orderByDesc('id')->first();

        expect($reached->refresh()->proven_by)->toBe('delivered')
            ->and($run)->newly_undeliverable->toBe(101)->by_hand->toBeFalse()->addresses->toBe(102)->finished_at->not->toBeNull();
        Event::assertDispatched(AddressesUndeliverableEvent::class, fn (AddressesUndeliverableEvent $event): bool => $event->people === 101 && $event->reasons === ['gmail_name' => 101]);
    });

    it('are told of when an error stops the read too, and leave no row when it was too few to tell', function (): void {
        Event::fake([AddressesUndeliverableEvent::class]);
        Exceptions::fake();
        AddressRun::factory()->create(['canary_failed' => false]);
        AddressRun::factory()->create(['canary_failed' => true, 'by_hand' => false]);
        $make = function (int $count, string $name): void {
            foreach (range(1, $count) as $number) {
                Subscriber::factory()->create(['email' => "{$name}{$number}@gmail.com"]);
            }
        };
        $make(600, 'a');
        $blocks = 0;
        DB::connection()->beforeExecuting(function (string $query) use (&$blocks): void {
            // The second chunk of rows can't be read.
            if (str_contains($query, 'from "campaign_subscribers"') && str_contains($query, '"address_checked_at" is null') && ++$blocks === 2) {
                throw new PDOException('SQLSTATE[HY000]: General error: 1 a1@gmail.com');
            }
        });

        expect(checkAddresses(['--requested' => true])[0])->toBe(1);
        $run = AddressRun::query()->orderByDesc('id')->first();

        expect($run)->newly_undeliverable->toBe(500)->error->not->toBeNull()->error->not->toContain('a1@')
            // The resolver's trouble still shows past it.
            ->and(AddressChecks::note())->toContain('stopped looking domains up');
        Event::assertDispatched(AddressesUndeliverableEvent::class, fn (AddressesUndeliverableEvent $event): bool => $event->people === 500);

        // 101 of them among 11,000 people are no news.
        $runs = AddressRun::query()->count();
        checkAddresses(['--requested' => true]);
        Subscriber::query()->insert(array_map(fn (int $number): array => ['email' => "person{$number}@company.io", 'address_checked_at' => now()], range(1, 11000)));
        $make(101, 'b');

        expect(checkAddresses(['--requested' => true])[1])->toContain('Read 101 new addresses')
            ->and(AddressRun::query()->count())->toBe($runs);
    });

    it('leave a check that was asked for to run, whatever stops them', function (): void {
        Exceptions::fake();
        AddressRun::factory()->create();
        $subscriber = olderSubscriber('mia@company.io');
        resolveDomains();
        $run = app(RequestAddressCheckAction::class)->execute(AddressScope::everyone());
        $failed = false;
        DB::connection()->beforeExecuting(function (string $query) use (&$failed): void {
            if (! $failed && str_contains($query, 'update "campaign_subscribers"')) {
                $failed = true;

                throw new PDOException('SQLSTATE[HY000]: General error: 1 mia@company.io');
            }
        });

        expect(checkAddresses(['--requested' => true])[0])->toBe(1)
            ->and($run->refresh()->status())->toBe(AddressRunStatus::Finished)
            ->and($subscriber->refresh()->address_state)->toBe(AddressState::Pass);
        Exceptions::assertReported(fn (DatabaseFailedException $exception): bool => ! str_contains($exception->getMessage(), 'mia@'));
    });
});

it('keeps what a validation said of an address when other rules read it again', function (): void {
    Domain::factory()->create(['domain' => 'company.io']);
    $subscriber = olderSubscriber('mia@company.io');
    resolveDomains();
    checkAddresses(['--force' => true]);
    $subscriber->refresh()->forceFill(['address_rules' => 1, 'validation' => 'undeliverable', 'validation_checksum' => $subscriber->refresh()->address_checksum, 'validated_at' => now()])->save();

    foreach ([false, true] as $write) {
        $result = app(CheckAddressesAction::class)->execute($write);

        expect($result->read)->toBe(1)->and($result->verdicts['before']['risky'])->toBe(1)->and($result->verdicts['after']['risky'])->toBe(1);
    }

    expect(Verdicts::of([$subscriber->refresh()])[$subscriber->id])->verdict->toBe(AddressVerdict::Risky)->reasons->toBe(['validation']);
});
