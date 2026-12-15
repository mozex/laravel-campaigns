<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Addresses;

use Closure;
use Mozex\Campaigns\Enums\AddressVerdict;
use Mozex\Campaigns\Enums\EngagementTier;
use Mozex\Campaigns\Enums\MailboxProvider;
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
 * in the order the freeze gives them (the engagement tiers one after
 * another, the mailbox providers in turn within each) and the whole campaign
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
     * Each recipient's chance, packed, by tier and the provider whose turns
     * they take, in the order they were added; and their group's number
     * beside it.
     *
     * @var array<string, array<string, string>>
     */
    protected array $chances = [];

    /** @var array<string, array<string, string>> */
    protected array $codes = [];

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
     */
    public function __construct(
        protected BounceRates $rates,
        protected array $limits,
        protected array $domainLimits,
        protected array $pace,
        protected bool $heard = true,
    ) {
        /** @var WeakMap<Risk, array{group: int, chance: string, code: string}> $known */
        $known = new WeakMap;
        $this->known = $known;
    }

    /**
     * @param  Risk  $risk  one shared by everyone it fits, as Risks gives it
     */
    public function add(EngagementTier $tier, Risk $risk): void
    {
        ['group' => $group, 'chance' => $chance, 'code' => $code] = $this->known[$risk] ??= $this->know($risk);

        $turn = $risk->provider->value;
        $this->chances[$tier->value][$turn] ??= '';
        $this->codes[$tier->value][$turn] ??= '';

        // Added in place: put together anew, the whole stream would be
        // copied for every person.
        $this->chances[$tier->value][$turn] .= $chance;
        $this->codes[$tier->value][$turn] .= $code;
        $this->everyone = null;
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

    public function forecast(): Forecast
    {
        $read = $this->everyone ??= $this->read();
        $unchecked = $this->byVerdict()[AddressVerdict::Unchecked->value];
        $guessed = $this->isGuessed($read['pause']);
        $low = $high = 0.0;
        $dead = 0;
        $own = [];

        foreach ($this->groups as $number => $risk) {
            $rate = $this->rates->of($risk);
            $low += $this->people[$number] * ($rate['low'] ?? 0.0) / 100;
            $high += $this->people[$number] * ($rate['high'] ?? 0.0) / 100;
            $dead += $rate === null ? $this->people[$number] : 0;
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
            warning: $this->warning($read, $guessed, $unchecked),
        );
    }

    /**
     * The recipients by verdict, every verdict named.
     *
     * @return array<value-of<AddressVerdict>, int>
     */
    public function byVerdict(): array
    {
        $verdicts = array_fill_keys(array_column(AddressVerdict::cases(), 'value'), 0);

        foreach ($this->groups as $number => $risk) {
            $verdicts[$risk->verdict->value] += $this->people[$number];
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
        $groups = [];

        foreach ($this->groups as $number => $risk) {
            $name = $risk->group();
            $rate = $this->rates->of($risk);
            $groups[$name] ??= [...Risk::named($name), 'people' => 0, 'expected' => 0, 'rate' => $rate];
            $groups[$name]['people'] += $this->people[$number];
            $groups[$name]['expected'] += $this->expected[$number];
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

        $unknown = array_intersect_key($this->expected, $this->groupsOf(AddressVerdict::Unknown));

        if ($unknown !== []) {
            $worst = (int) array_search(max($unknown), $unknown, true);
            $choices[] = ['named' => [['provider' => $this->groups[$worst]->provider->value, 'verdict' => AddressVerdict::Unknown->value]], 'groups' => [$worst => true]];
        }

        $choices = array_values(array_filter($choices, fn (array $choice): bool => $choice['groups'] !== []));

        if (count($choices) > 1) {
            $choices[] = ['named' => array_merge(...array_column($choices, 'named')), 'groups' => array_replace(...array_column($choices, 'groups'))];
        }

        return array_map(function (array $choice): array {
            $read = $this->read(without: $choice['groups']);

            return [
                'leave_out' => $choice['named'],
                'people' => array_sum(array_intersect_key($this->people, $choice['groups'])),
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

        return [
            'recipients' => $recipients,
            'expected' => static::bounces(array_sum($order)),
            'pause' => $this->pauseChance($order),
            'window' => $this->worstWindow($order),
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
        $order = [];

        foreach (EngagementTier::cases() as $tier) {
            $turns = [];

            foreach (MailboxProvider::cases() as $provider) {
                $turns[] = $this->chancesOf($tier, $provider, $without, $harmless);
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
     * @param  array<int, true>  $without
     * @param  array<int, true>  $harmless
     * @return list<int>
     */
    protected function chancesOf(EngagementTier $tier, MailboxProvider $provider, array $without, array $harmless): array
    {
        $packed = $this->chances[$tier->value][$provider->value] ?? '';

        /** @var list<int> $chances */
        $chances = $packed === '' ? [] : array_values((array) unpack('v*', $packed));

        if ($without === [] && $harmless === []) {
            return $chances;
        }

        /** @var list<int> $groups */
        $groups = $packed === '' ? [] : array_values((array) unpack('v*', $this->codes[$tier->value][$provider->value]));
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
     */
    protected function warning(array $read, bool $guessed, int $unchecked): ?string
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
            $read['pause'] >= static::LIKELY => "Hard bounces are likely to pause it (a chance of about {$read['pause']}%): {$where}.",
            default => "Hard bounces may pause it (a chance of about {$read['pause']}%): {$where}.",
        };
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
