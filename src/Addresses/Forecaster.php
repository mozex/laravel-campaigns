<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Addresses;

use Closure;
use Mozex\Campaigns\Enums\AddressVerdict;
use Mozex\Campaigns\Enums\EngagementTier;
use Mozex\Campaigns\Enums\MailboxProvider;
use Mozex\Campaigns\Enums\SendOrder;
use Mozex\Campaigns\Sending\OrderPlan;
use Mozex\Campaigns\Sending\Pace;
use Mozex\Campaigns\Sending\StopLoss;
use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;
use WeakMap;

/**
 * Works out how likely a campaign's hard bounces are to pause it, from its
 * recipients as one pass reads them in id order (add()).
 *
 * Neither the average nor the worst stretch of emails says: a campaign
 * passes hundreds of overlapping stretches, and crossing a limit in any one
 * pauses it, so 7,000 people at 1% pause more often than not while none of
 * their stretches has more than an 11% chance of it. So the emails are put
 * in the order the freeze gives them (the engagement order's tiers one
 * after another with the mailbox providers in turn within each, or the
 * verified order's plan, OrderPlan, people held back left out) and the whole campaign
 * is played up to RUNS times, each bounce held against the limits as the stop-loss
 * holds it (StopLoss::pausingBounces()): the campaign's own, and the sending
 * domain's over its last 24 hours, which at a slow pace bite first. The
 * draws are seeded, so the same people always give the same number.
 *
 * The domain's hours count only this campaign's emails, since what else goes
 * out by then isn't known. A bounce counts the moment its email goes, where
 * a late one finds more emails sent since, so a slow provider makes the real
 * chance a little lower.
 *
 * Two bytes for a person's chance and two for their group are all that is
 * kept, so half a million people take 2 MB, and the same forecast without a
 * group (advice()) reads nobody again.
 */
class Forecaster
{
    /**
     * The chance of a pause, in percent, from which a campaign may pause,
     * and from which it is likely to.
     */
    public const MAY = 20;

    public const LIKELY = 50;

    /**
     * How often the campaign is played: often enough to land within about 3
     * points of the chance endless runs would give, 19 times in 20. Where a
     * large campaign's bounces would take longer to draw than a request
     * should (DRAWS), fewer, down to LEAST_RUNS (7 points), or to what
     * MOST_DRAWS leaves.
     */
    public const RUNS = 1000;

    protected const LEAST_RUNS = 200;

    protected const DRAWS = 400_000;

    /**
     * The bounces drawn at most, whatever the runs, so a request ends. Only
     * a list of hundreds of thousands under limits raised near what it
     * brings gets there: it is played a few dozen times, and a chance near
     * the middle is then good to about 20 points.
     */
    protected const MOST_DRAWS = 800_000;

    /**
     * Whose limits a stretch is held to.
     */
    public const CAMPAIGN = 'campaign';

    public const DOMAIN = 'domain';

    /** Any number does; changing it moves every chance by a point or two. */
    protected const SEED = 'campaigns.forecast';

    /** A chance of 1, in the hundredths of a percent Risk counts in. */
    protected const CERTAIN = 10_000;

    /**
     * How often the hold back the forecast names is planned again to fit.
     */
    protected const TRIES = 6;

    /**
     * Each recipient's chance, packed, by the stream they go out in (the
     * engagement order's tier and provider, or OrderPlan's stream), in the
     * order they were added; and their group's number beside it.
     *
     * @var array<string, string>
     */
    protected array $chances = [];

    /** @var array<string, string> */
    protected array $codes = [];

    /**
     * How many of everyone a hold back leaves for a later campaign.
     */
    protected int $waiting = 0;

    /**
     * How many people of each group go, by its number: everyone but whom a
     * hold back leaves waiting.
     *
     * @var ?array<int, int>
     */
    protected ?array $sent = null;

    /**
     * Each group's chances added up for the people of it who go, by its
     * number: everyone's but whom a hold back leaves waiting.
     *
     * @var ?array<int, int>
     */
    protected ?array $sentExpected = null;

    /**
     * Under the verified order, the chances added up of the people neither
     * proven nor likely it sends.
     */
    protected int $restSum = 0;

    /**
     * Under the verified order, which of everyone's emails go to the rest
     * ("1") and which to the safe ("0"), in order; and in the stretch the
     * most is expected of, the chances of all and of the rest added up.
     */
    protected string $marks = '';

    /** @var array{all: int, rest: int} */
    protected array $worst = ['all' => 0, 'rest' => 0];

    /**
     * One risk of each group met, by the group's number, which is also its
     * place here; a group is told apart by its provider too, since a
     * reason's holds people of every provider.
     *
     * @var list<Risk>
     */
    protected array $groups = [];

    /** @var array<string, int> */
    protected array $numbers = [];

    /**
     * How many people each group holds, and their chances added up.
     *
     * @var array<int, int>
     */
    protected array $people = [];

    /** @var array<int, int> */
    protected array $expected = [];

    /** @var WeakMap<Risk, array{group: int, chance: string, code: string}> */
    protected WeakMap $known;

    /**
     * The emails sent by the end of each day of the pace.
     *
     * @var list<int>
     */
    protected array $dayEnds = [];

    protected int $domainsDue = 0;

    /**
     * What read() gave of everyone, until somebody is added.
     *
     * @var ?array{recipients: int, expected: float, pause: int, window: ?array{emails: int, from: int, to: int, expected: float, pauses_at: int, day: int, limits: string}, days: int}
     */
    protected ?array $everyone = null;

    /**
     * @param  array<string, int|float>  $limits  the campaign's, as StopLoss::thresholds() gives them
     * @param  array<string, int|float>  $domainLimits  its sending domain's, likewise
     * @param  array{first_day: int, daily_growth: int|float, daily_cap: ?int, per_minute: int, sending_hours: ?array{0: string, 1: string}, timezone: string}  $pace
     * @param  bool  $heard  whether the app's driver hears what becomes of an email after its service takes it
     * @param  float  $riskBudget  the share of what pauses a stretch its expected bounces may reach, under the verified order
     * @param  int|float|null  $holdBack  the expected bounces the verified order's rest may carry; null for everyone
     */
    public function __construct(
        protected BounceRates $rates,
        protected array $limits,
        protected array $domainLimits,
        protected array $pace,
        protected bool $heard = true,
        protected SendOrder $order = SendOrder::Engagement,
        protected float $riskBudget = 0.5,
        protected int|float|null $holdBack = null,
    ) {
        /** @var WeakMap<Risk, array{group: int, chance: string, code: string}> $known */
        $known = new WeakMap;
        $this->known = $known;
    }

    /**
     * @param  Risk  $risk  one shared by everyone it fits, as Risks gives it
     * @param  ?MailboxProvider  $turn  the provider whose servers take their mail, which the verified order's turns go by; the address's own by default
     */
    public function add(EngagementTier $tier, Risk $risk, ?MailboxProvider $turn = null): void
    {
        ['group' => $group, 'chance' => $chance, 'code' => $code] = $this->known[$risk] ??= $this->know($risk);

        $stream = $this->stream($tier, $risk, $turn ?? $risk->provider);
        $this->chances[$stream] ??= '';
        $this->codes[$stream] ??= '';

        // Added in place: put together anew, the whole stream would be
        // copied for every person.
        $this->chances[$stream] .= $chance;
        $this->codes[$stream] .= $code;
        // What a read of everyone kept is stale once somebody joins.
        $this->everyone = $this->sent = $this->sentExpected = null;
        $this->people[$group]++;
        $this->expected[$group] += $risk->chance ?? 0;
    }

    /**
     * How many of their domains are due a lookup (Risks::domainsDue()).
     */
    public function domainsDue(int $domains): void
    {
        $this->domainsDue = $domains;
    }

    /**
     * The stream a person goes out in, by the order.
     */
    public function stream(EngagementTier $tier, Risk $risk, MailboxProvider $turn): string
    {
        return $this->order === SendOrder::Verified
            ? OrderPlan::stream($tier, $risk, $turn)
            : 'e'.array_search($tier, EngagementTier::cases(), true).$risk->provider->index();
    }

    /**
     * How many were added: everyone before a hold back.
     */
    public function people(): int
    {
        return array_sum($this->people);
    }

    /**
     * How many a hold back leaves for a later campaign.
     */
    public function waiting(): int
    {
        $this->everyone ??= $this->read();

        return $this->waiting;
    }

    /**
     * The verified order's positions, for the freeze: each stream's, packed
     * as unsigned 32-bit numbers by place in the stream (OrderPlan::places()
     * gives a person's), with how many of each stream were added and how
     * many of them go.
     *
     * @return array{positions: array<string, string>, counts: array<string, int>, kept: array<string, int>}
     */
    public function positions(): array
    {
        $counts = array_map(fn (string $packed): int => intdiv(strlen($packed), 2), $this->chances);
        $positions = array_fill_keys(array_keys($counts), '');
        $next = 0;

        $kept = OrderPlan::plan($counts, $this->firstDay(), $this->heldBack(), function (string $stream) use (&$positions, &$next): void {
            $positions[$stream] .= pack('V', $next++);
        });

        return ['positions' => $positions, 'counts' => $counts, 'kept' => $kept];
    }

    /**
     * @param  bool  $advise  whether a warning may name the hold back that would fit, which only a draft can still take
     */
    public function forecast(bool $advise = true): Forecast
    {
        $read = $this->everyone ??= $this->read();
        // Of the emails it sends, whom a hold back leaves waiting aside.
        $sent = $this->sent ?? $this->people;
        $unchecked = array_sum(array_intersect_key($sent, $this->groupsOf(AddressVerdict::Unchecked)));
        $guessed = $this->isGuessed($read['pause']);
        $low = $high = 0.0;
        $dead = 0;
        $own = [];

        foreach ($this->groups as $number => $risk) {
            $rate = $this->rates->of($risk);
            $low += $sent[$number] * ($rate['low'] ?? 0.0) / 100;
            $high += $sent[$number] * ($rate['high'] ?? 0.0) / 100;
            $dead += $rate === null ? $sent[$number] : 0;
            // A reason's group is here once per provider, and its emails are
            // one count.
            $own[$risk->group()] = $rate['own_emails'] ?? 0;
        }

        return new Forecast(
            recipients: $read['recipients'],
            expected: $read['expected'],
            low: round($low, 1),
            high: round($high, 1),
            ownEmails: array_sum($own),
            pauseChance: $guessed || ! $this->heard ? null : $read['pause'],
            window: $read['window'],
            days: $read['days'],
            unchecked: $unchecked,
            onDeadDomains: $dead,
            domainsDue: $this->domainsDue,
            warning: $this->warning($read, $guessed, $unchecked, $advise),
            waiting: $this->waiting,
            fitsBudget: $this->order === SendOrder::Verified ? $read['window'] === null || $this->fits($this->worst['all'], $read['window']['pauses_at']) : null,
        );
    }

    /**
     * The recipients by verdict, every verdict named: everyone, or only the
     * people sent, whom a hold back leaves waiting aside.
     *
     * @return array<value-of<AddressVerdict>, int>
     */
    public function byVerdict(bool $sent = false): array
    {
        $verdicts = array_fill_keys(array_column(AddressVerdict::cases(), 'value'), 0);

        if ($sent && $this->order === SendOrder::Verified && $this->holdBack !== null) {
            $this->everyone ??= $this->read();
        }

        $people = $sent ? $this->sent ?? $this->people : $this->people;

        foreach ($this->groups as $number => $risk) {
            $verdicts[$risk->verdict->value] += $people[$number];
        }

        return $verdicts;
    }

    /**
     * Each group with people in it, the most expected bounces first: its
     * rate with the range it lies in and how many of the app's own emails it
     * rests on. All null for those on a domain that takes no mail.
     *
     * @return list<array{provider: ?string, verdict: string, reason: ?string, people: int, expected_hard_bounces: ?float, rate: ?float, rate_low: ?float, rate_high: ?float, own_emails: ?int}>
     */
    public function groups(): array
    {
        // A hold back's cut is known once everyone is read.
        if ($this->order === SendOrder::Verified && $this->holdBack !== null) {
            $this->everyone ??= $this->read();
        }

        $people = $this->sent ?? $this->people;
        $expected = $this->sentExpected ?? $this->expected;
        $groups = [];

        foreach ($this->groups as $number => $risk) {
            if ($people[$number] === 0) {
                continue;
            }

            $name = $risk->group();
            $rate = $this->rates->of($risk);
            $groups[$name] ??= [...Risk::named($name), 'people' => 0, 'expected' => 0, 'rate' => $rate];
            $groups[$name]['people'] += $people[$number];
            $groups[$name]['expected'] += $expected[$number];
        }

        uksort($groups, fn (string $a, string $b): int => [$groups[$b]['expected'], $groups[$b]['people'], $a] <=> [$groups[$a]['expected'], $groups[$a]['people'], $b]);

        return array_map(fn (array $group): array => [
            'provider' => $group['provider'],
            'verdict' => $group['verdict'],
            'reason' => $group['reason'],
            'people' => $group['people'],
            'expected_hard_bounces' => $group['rate'] === null ? null : static::bounces($group['expected']),
            'rate' => $group['rate'] === null ? null : round($group['rate']['rate'], 2),
            'rate_low' => $group['rate'] === null ? null : round($group['rate']['low'], 2),
            'rate_high' => $group['rate'] === null ? null : round($group['rate']['high'], 2),
            'own_emails' => $group['rate']['own_emails'] ?? null,
        ], array_values($groups));
    }

    /**
     * What leaving a group out would change, in numbers, while the campaign
     * may pause: the people no mail can reach, the risky, those no check has
     * read, the unknown at the provider most is expected of, then all of
     * them together. A chance is null where nobody can tell, as the
     * forecast's is.
     *
     * @return list<array{leave_out: list<array{provider: ?string, verdict: string}>, people: int, recipients: int, expected_hard_bounces: float, pause_chance: ?int, worst_window: ?array{emails: int, from: int, to: int, expected: float, pauses_at: int, day: int, limits: string}, days: int}>
     */
    public function advice(): array
    {
        if (($this->everyone ??= $this->read())['pause'] < static::MAY) {
            return [];
        }

        $choices = [];

        foreach ([AddressVerdict::Undeliverable, AddressVerdict::Risky, AddressVerdict::Unchecked] as $verdict) {
            $choices[] = ['named' => [['provider' => null, 'verdict' => $verdict->value]], 'groups' => $this->groupsOf($verdict)];
        }

        // Of the people sent: a choice of those a hold back leaves waiting
        // would change nothing.
        $sent = $this->sent ?? $this->people;
        $unknown = array_filter(array_intersect_key($this->sentExpected ?? $this->expected, $this->groupsOf(AddressVerdict::Unknown)));

        if ($unknown !== []) {
            $worst = (int) array_search(max($unknown), $unknown, true);
            $choices[] = ['named' => [['provider' => $this->groups[$worst]->provider->value, 'verdict' => AddressVerdict::Unknown->value]], 'groups' => [$worst => true]];
        }

        $choices = array_values(array_filter($choices, fn (array $choice): bool => array_sum(array_intersect_key($sent, $choice['groups'])) > 0));

        if (count($choices) > 1) {
            $choices[] = ['named' => array_merge(...array_column($choices, 'named')), 'groups' => array_replace(...array_column($choices, 'groups'))];
        }

        return array_map(function (array $choice): array {
            $read = $this->read(without: $choice['groups']);

            return [
                'leave_out' => $choice['named'],
                'people' => array_sum(array_intersect_key($this->sent ?? $this->people, $choice['groups'])),
                'recipients' => $read['recipients'],
                'expected_hard_bounces' => $read['expected'],
                'pause_chance' => $this->heard && ! $this->isGuessed($read['pause'], $choice['groups']) ? $read['pause'] : null,
                'worst_window' => $read['window'],
                'days' => $read['days'],
            ];
        }, $choices);
    }

    /**
     * Whether only people no check has read bring a chance this high about:
     * their rate is a guess, and every app's audience is theirs until its
     * first check. Their chance is taken away where they stand, since
     * leaving them out would move the others together.
     *
     * @param  array<int, true>  $without  the groups the chance leaves out
     */
    protected function isGuessed(int $pause, array $without = []): bool
    {
        $unread = array_diff_key($this->groupsOf(AddressVerdict::Unchecked), $without);

        return $pause >= static::MAY && $unread !== [] && $this->read($without, $unread)['pause'] < static::MAY;
    }

    /**
     * The forecast's numbers, of everyone or with some groups changed.
     *
     * @param  array<int, true>  $without  the groups left out, by their numbers
     * @param  array<int, true>  $harmless  those kept in their places, as if they couldn't bounce
     * @return array{recipients: int, expected: float, pause: int, window: ?array{emails: int, from: int, to: int, expected: float, pauses_at: int, day: int, limits: string}, days: int}
     */
    protected function read(array $without = [], array $harmless = []): array
    {
        $order = $this->inOrder($without, $harmless);
        $recipients = count($order);
        $window = $this->worstWindow($order);

        if ($this->order === SendOrder::Verified && $without === [] && $harmless === []) {
            $this->worst = $window === null ? ['all' => 0, 'rest' => 0] : $this->split($order, $this->marks, $window);
        }

        return [
            'recipients' => $recipients,
            'expected' => static::bounces(array_sum($order)),
            'pause' => $this->pauseChance($order),
            'window' => $window,
            'days' => $recipients === 0 ? 0 : $this->day($recipients),
        ];
    }

    /**
     * The share of the runs in which the campaign pauses, in percent.
     *
     * A run goes from bounce to bounce, not from email to email. The chances
     * are added up as hazards, -ln(1 - p), along the order: the next bounce
     * is where an exponential draw further along that sum falls, which gives
     * each email exactly its own chance.
     *
     * @param  list<int>  $order
     */
    protected function pauseChance(array $order): int
    {
        $sums = $hazards = [];
        $sum = 0.0;

        foreach ($order as $chance) {
            $sums[] = $sum += $hazards[$chance] ??= -log1p(-min($chance, static::CERTAIN - 1e-6) / static::CERTAIN);
        }

        if ($sum <= 0.0) {
            return 0;
        }

        $emails = count($sums);
        $runs = $this->runs($order);
        $random = new Randomizer(new Xoshiro256StarStar(hash('sha256', static::SEED, true)));
        $measures = $this->measures();
        $pauses = $draws = 0;

        for ($run = 0; $run < $runs && $draws < static::MOST_DRAWS; $run++) {
            $bounces = [];
            $from = ['campaign' => 0, 'domain' => 0];
            $day = 0;
            $at = 0.0;

            while (true) {
                $at -= log($random->getInt(1, 1 << 53) / (1 << 53));

                if ($at >= $sum) {
                    break;
                }

                // The first email whose sum passes the draw.
                $low = $bounces === [] ? 0 : end($bounces);
                $high = $emails - 1;

                while ($low < $high) {
                    $middle = ($low + $high) >> 1;

                    if ($sums[$middle] > $at) {
                        $high = $middle;
                    } else {
                        $low = $middle + 1;
                    }
                }

                // The email counts once, however far the draw fell within
                // it, and the next draw starts after it.
                $sent = $low + 1;
                $draws++;
                $bounces[] = $sent;
                $at = $sums[$low];

                while ($this->dayEnds[$day] < $sent) {
                    $day++;
                }

                foreach ($measures($sent, $day) as $whose => [$size, $pausesAt]) {
                    while ($bounces[$from[$whose]] <= $sent - $size) {
                        $from[$whose]++;
                    }

                    if (count($bounces) - $from[$whose] >= $pausesAt) {
                        $pauses++;

                        continue 3;
                    }
                }
            }
        }

        return (int) round(100 * $pauses / $run);
    }

    /**
     * How often to play these emails, by how many bounces a whole run draws.
     *
     * @param  non-empty-list<int>  $order
     */
    protected function runs(array $order): int
    {
        return (int) max(static::LEAST_RUNS, min(static::RUNS, static::DRAWS * static::CERTAIN / max(1, array_sum($order))));
    }

    /**
     * The stretch of emails where the most is expected against what pauses
     * the campaign: the one to look at, and the day its pace reaches it.
     *
     * @param  list<int>  $order
     * @return ?array{emails: int, from: int, to: int, expected: float, pauses_at: int, day: int, limits: string}
     */
    protected function worstWindow(array $order): ?array
    {
        $totals = [0];
        $total = 0;

        foreach ($order as $chance) {
            $totals[] = $total += $chance;
        }

        $measures = $this->measures();
        $worst = null;
        $most = 0.0;
        $day = 0;

        for ($sent = 1, $emails = count($order); $sent <= $emails; $sent++) {
            while ($this->dayEnds[$day] < $sent) {
                $day++;
            }

            foreach ($measures($sent, $day) as $whose => [$size, $pausesAt]) {
                $expected = $totals[$sent] - $totals[$sent - $size];

                if ($expected > $most * $pausesAt) {
                    $most = $expected / $pausesAt;
                    $worst = ['sent' => $sent, 'size' => $size, 'expected' => $expected, 'pauses_at' => $pausesAt, 'day' => $day + 1, 'limits' => $whose];
                }
            }
        }

        return $worst === null ? null : [
            'emails' => $worst['size'],
            'from' => $worst['sent'] - $worst['size'] + 1,
            'to' => $worst['sent'],
            'expected' => static::bounces($worst['expected']),
            'pauses_at' => $worst['pauses_at'],
            'day' => $worst['day'],
            'limits' => $worst['limits'],
        ];
    }

    /**
     * What the stop-loss measures once this many emails went: how many of
     * the latest its bounces are counted among, and how many of them pause
     * the campaign, by the campaign's limits and by its domain's.
     *
     * The domain's last 24 hours reach back to the same hour of the day
     * before. The pump sends each day's emails from its start as fast as the
     * pace allows, so what they hold is this day's so far and whatever the
     * day before had still to send by then: as many as the larger of the two
     * days' counts up to here.
     *
     * @return Closure(int, int): array{campaign: array{0: int, 1: int}, domain: array{0: int, 1: int}} given the emails sent and the day, from 0
     */
    protected function measures(): Closure
    {
        $known = [];
        $measure = function (int $sends, string $whose, array $limits) use (&$known): array {
            // Past both bounds nothing changes any more.
            $sends = min($sends, max((int) $limits['early_until'], (int) $limits['hard_bounce_window'], 1));

            return $known[$whose][$sends] ??= [StopLoss::window($sends, $limits), StopLoss::pausingBounces($sends, $limits)];
        };

        return function (int $sent, int $day) use ($measure): array {
            $before = $day === 0 ? 0 : $this->dayEnds[$day - 1];
            $yesterday = $before - ($day < 2 ? 0 : $this->dayEnds[$day - 2]);

            return [
                self::CAMPAIGN => $measure($sent, self::CAMPAIGN, $this->limits),
                self::DOMAIN => $measure(max($sent - $before, $yesterday), self::DOMAIN, $this->domainLimits),
            ];
        };
    }

    /**
     * Every chance kept, in the order FreezeCampaignAction's positions send
     * them in, and the pace's days counted up to the last of them.
     *
     * @param  array<int, true>  $without
     * @param  array<int, true>  $harmless
     * @return list<int>
     */
    protected function inOrder(array $without, array $harmless): array
    {
        if ($this->order === SendOrder::Verified) {
            return $this->planned($without, $harmless);
        }

        $order = [];

        foreach (array_keys(EngagementTier::cases()) as $tier) {
            $turns = [];

            foreach (MailboxProvider::cases() as $provider) {
                $turns[] = $this->chancesOf('e'.$tier.$provider->index(), $without, $harmless);
            }

            for ($rank = 0; $turns !== []; $rank++) {
                foreach ($turns as $turn => $chances) {
                    if (isset($chances[$rank])) {
                        $order[] = $chances[$rank];
                    } else {
                        unset($turns[$turn]);
                    }
                }
            }
        }

        $this->day(count($order));

        return $order;
    }

    /**
     * The verified order's chances, by OrderPlan, people held back left
     * out. Those kept harmless keep their places, since the plan goes by
     * the streams' own chances.
     *
     * @param  array<int, true>  $without
     * @param  array<int, true>  $harmless
     * @return list<int>
     */
    protected function planned(array $without, array $harmless): array
    {
        ['order' => $order, 'marks' => $marks, 'kept' => $kept, 'chances' => $chances, 'counts' => $counts] = $this->plan($without, $harmless, $this->heldBack());

        // Everyone's, as they are: what is read with some made harmless
        // keeps their places but not their chances.
        if ($without === [] && $harmless === []) {
            $this->waiting = array_sum($counts) - array_sum($kept);
            $this->marks = $marks;
            $this->restSum = 0;
            $this->sent = $this->people;
            $this->sentExpected = $this->expected;

            foreach ($chances as $stream => $list) {
                $going = $kept[$stream] ?? 0;
                $this->restSum += $stream[0] === 'r' ? array_sum(array_slice($list, 0, $going)) : 0;

                // Every group's people go, but where a hold back cut the stream.
                if ($going === count($list)) {
                    continue;
                }

                $codes = OrderPlan::placed(array_values((array) unpack('v*', $this->codes[$stream])));

                for ($at = $going; $at < count($list); $at++) {
                    $this->sent[$codes[$at]]--;
                    $this->sentExpected[$codes[$at]] -= $list[$at];
                }
            }
        }

        $this->day(count($order));

        return $order;
    }

    /**
     * The verified order's chances by OrderPlan for a hold back, each
     * stream's by the places its people take, with which go to the rest
     * ("1") and which to the safe ("0").
     *
     * @param  array<int, true>  $without
     * @param  array<int, true>  $harmless
     * @return array{order: list<int>, marks: string, kept: array<string, int>, chances: array<string, list<int>>, counts: array<string, int>}
     */
    protected function plan(array $without, array $harmless, ?int $heldBack): array
    {
        $chances = [];

        foreach (array_keys($this->chances) as $stream) {
            $list = $this->chancesOf($stream, $without, $harmless);
            // Chances all alike read the same in any order, which spares a
            // large audience most of the work at each new plan.
            $chances[$stream] = $list === [] || min($list) === max($list) ? $list : OrderPlan::placed($list);
        }

        $counts = array_map(count(...), $chances);
        $at = array_fill_keys(array_keys($chances), 0);
        $order = [];
        $marks = '';

        $kept = OrderPlan::plan($counts, $this->firstDay(), $heldBack, function (string $stream) use (&$order, &$at, &$marks, $chances): void {
            $order[] = $chances[$stream][$at[$stream]++];
            $marks .= $stream[0] === 'r' ? '1' : '0';
        });

        return ['order' => $order, 'marks' => $marks, 'kept' => $kept, 'chances' => $chances, 'counts' => $counts];
    }

    /**
     * The emails its first day sends, which the verified order gives the
     * safe alone.
     */
    protected function firstDay(): int
    {
        return Pace::dayMost($this->pace, 1);
    }

    /**
     * The hold back in the hundredths of a percent chances count in, or
     * null for none.
     */
    protected function heldBack(): ?int
    {
        return $this->holdBack === null ? null : (int) round($this->holdBack * static::CERTAIN);
    }

    /**
     * Whether a stretch's chances, added up, stay within the risk budget's
     * share of what pauses it, compared as whole numbers.
     */
    protected function fits(int $chances, int $pausesAt): bool
    {
        return $chances <= (int) round($this->riskBudget * $pausesAt * static::CERTAIN);
    }

    /**
     * The chances added up of everyone and of the rest in a stretch.
     *
     * @param  list<int>  $order
     * @param  array{emails: int, from: int, to: int, expected: float, pauses_at: int, day: int, limits: string}  $window
     * @return array{all: int, rest: int}
     */
    protected function split(array $order, string $marks, array $window): array
    {
        $split = ['all' => 0, 'rest' => 0];

        for ($at = $window['from'] - 1; $at < $window['to']; $at++) {
            $split['all'] += $order[$at];
            $split['rest'] += $marks[$at] === '1' ? $order[$at] : 0;
        }

        return $split;
    }

    /**
     * @param  array<int, true>  $without
     * @param  array<int, true>  $harmless
     * @return list<int>
     */
    protected function chancesOf(string $stream, array $without, array $harmless): array
    {
        $packed = $this->chances[$stream] ?? '';

        /** @var list<int> $chances */
        $chances = $packed === '' ? [] : array_values((array) unpack('v*', $packed));

        if ($without === [] && $harmless === []) {
            return $chances;
        }

        /** @var list<int> $groups */
        $groups = $packed === '' ? [] : array_values((array) unpack('v*', $this->codes[$stream]));
        $kept = [];

        foreach ($chances as $at => $chance) {
            if (! isset($without[$groups[$at]])) {
                $kept[] = isset($harmless[$groups[$at]]) ? 0 : $chance;
            }
        }

        return $kept;
    }

    /**
     * The day of the pace its nth email goes on, from 1.
     */
    protected function day(int $email): int
    {
        $sent = $this->dayEnds === [] ? 0 : $this->dayEnds[count($this->dayEnds) - 1];

        while ($sent < $email) {
            $this->dayEnds[] = $sent += max(1, Pace::dayMost($this->pace, count($this->dayEnds) + 1));
        }

        foreach ($this->dayEnds as $day => $end) {
            if ($end >= $email) {
                return $day + 1;
            }
        }

        return 1;
    }

    /**
     * What a campaign that may pause should have said about it, or null for
     * one that won't.
     *
     * @param  array{recipients: int, expected: float, pause: int, window: ?array{emails: int, from: int, to: int, expected: float, pauses_at: int, day: int, limits: string}, days: int}  $read
     * @param  bool  $guessed  whether only people no check has read bring it about
     * @param  bool  $advise  whether it may name the hold back that would fit
     */
    protected function warning(array $read, bool $guessed, int $unchecked, bool $advise = true): ?string
    {
        $window = $read['window'];

        if ($read['pause'] < static::MAY || $window === null) {
            return null;
        }

        $number = fn (int|float $value): string => number_format($value, is_float($value) && floor($value) !== $value ? 1 : 0);
        $where = "about {$number($window['expected'])} are expected among emails {$number($window['from'])} to {$number($window['to'])} (day {$number($window['day'])}), where {$number($window['pauses_at'])} pause it";

        return match (true) {
            $guessed => "Whether hard bounces would pause it can't be told: {$number($unchecked)} of its {$number($read['recipients'])} people have addresses no check has read. At the rates for such addresses {$where}. Ask for a check (check_addresses) first.",
            ! $this->heard => "Its hard bounces may pass the limits: {$where}. But the app's driver hears of few bounces after an email is sent, so it may go on without a pause.",
            $read['pause'] >= static::LIKELY => "Hard bounces are likely to pause it (a chance of about {$read['pause']}%): {$where}.".($advise ? $this->holdBackAdvice($read, $number) : ''),
            default => "Hard bounces may pause it (a chance of about {$read['pause']}%): {$where}.".($advise ? $this->holdBackAdvice($read, $number) : ''),
        };
    }

    /**
     * Under the verified order, when its worst stretch passes the risk
     * budget, about how many expected hard bounces of the people neither
     * proven nor likely would fit it. They are spread evenly, so carrying
     * fewer of them thins every stretch alike: the stretch the most is
     * expected of fits once their part of it shrinks to what the budget
     * leaves beside the safe's. The order is planned again with that hold
     * back, and again where its own worst stretch still passes (the days
     * and stretches fall differently), at most TRIES times, never played;
     * a hold back is named only once a plan with it fits. Nothing when the
     * safe alone pass the budget.
     *
     * @param  array{recipients: int, expected: float, pause: int, window: ?array{emails: int, from: int, to: int, expected: float, pauses_at: int, day: int, limits: string}, days: int}  $read
     * @param  Closure(int|float): string  $number
     */
    protected function holdBackAdvice(array $read, Closure $number): string
    {
        $window = $read['window'];

        if ($this->order !== SendOrder::Verified || $window === null || $this->fits($this->worst['all'], $window['pauses_at']) || $this->worst['rest'] === 0) {
            return '';
        }

        $carried = $this->restSum;
        $worst = $this->worst;

        for ($try = 0; $try < static::TRIES; $try++) {
            $room = (int) round($this->riskBudget * $window['pauses_at'] * static::CERTAIN) - ($worst['all'] - $worst['rest']);
            // In tenths of a bounce, and always fewer than carried now.
            $fits = min((int) floor($room / max(1, $worst['rest']) * $carried / 1000) * 1000, (intdiv($carried, 1000) - 1) * 1000);

            if ($room <= 0 || $fits <= 0) {
                return '';
            }

            ['order' => $order, 'marks' => $marks] = $this->plan([], [], $fits);
            $this->day(count($order));
            $window = $this->worstWindow($order);

            if ($window === null) {
                return static::holdBackWords($number, $fits, $this->restSum);
            }

            $worst = $this->split($order, $marks, $window);

            if ($this->fits($worst['all'], $window['pauses_at'])) {
                return static::holdBackWords($number, $fits, $this->restSum);
            }

            $carried = 0;

            foreach ($order as $at => $chance) {
                $carried += $marks[$at] === '1' ? $chance : 0;
            }
        }

        return '';
    }

    /**
     * The hold back the forecast names, in words: what would fit of what
     * the people neither proven nor likely bring, as chances added up.
     *
     * @param  Closure(int|float): string  $number
     */
    protected static function holdBackWords(Closure $number, int $fits, int $carried): string
    {
        return " Holding back all but about {$number($fits / static::CERTAIN)} of the others' {$number(static::bounces($carried))} (hold_back) would keep it within its risk budget.";
    }

    /**
     * The numbers of every group with this verdict.
     *
     * @return array<int, true>
     */
    protected function groupsOf(AddressVerdict $verdict): array
    {
        return array_fill_keys(array_keys(array_filter($this->groups, fn (Risk $risk): bool => $risk->verdict === $verdict)), true);
    }

    /**
     * A risk's group, a new one given the next number, and what each of its
     * people adds to a stream.
     *
     * @return array{group: int, chance: string, code: string}
     */
    protected function know(Risk $risk): array
    {
        $name = "{$risk->provider->value}|{$risk->verdict->value}|{$risk->reason}";

        if (! isset($this->numbers[$name])) {
            $this->numbers[$name] = count($this->groups);
            $this->groups[] = $risk;
            $this->people[] = 0;
            $this->expected[] = 0;
        }

        $group = $this->numbers[$name];

        return ['group' => $group, 'chance' => pack('v', $risk->chance ?? 0), 'code' => pack('v', $group)];
    }

    /**
     * Chances added up, as a number of bounces to one place.
     */
    protected static function bounces(int $chances): float
    {
        return round($chances / static::CERTAIN, 1);
    }
}
