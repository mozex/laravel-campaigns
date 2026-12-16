<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Addresses;

use Illuminate\Database\Eloquent\Builder;
use Mozex\Campaigns\Audiences\AudienceDefinition;
use Mozex\Campaigns\Audiences\CampaignAudience;
use Mozex\Campaigns\Audiences\SubscriberFilters;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Models\AddressRun;
use Mozex\Campaigns\Models\CampaignList;
use Mozex\Campaigns\Models\SavedAudience;
use Mozex\Campaigns\Models\Subscriber;

/**
 * Whom an address check or a list's health is about: everyone, the people
 * on one list, one subscriber, or an audience (people on some lists, in a
 * stored audience, or both). It holds ids and settings, never an address,
 * so a run asked for now can keep it until the run starts.
 */
readonly class AddressScope
{
    /**
     * @param  value-of<AddressRun::SCOPES>|null  $kind  null for one subscriber, whose run leaves no row
     * @param  list<int>  $listIds
     * @param  ?array<string, mixed>  $audience  as a campaign stores it
     */
    protected function __construct(
        public ?string $kind,
        public array $listIds = [],
        public ?array $audience = null,
        public ?int $subscriberId = null,
    ) {}

    public static function everyone(): self
    {
        return new self(AddressRun::EVERYONE);
    }

    public static function list(CampaignList $list): self
    {
        return new self(AddressRun::ONE_LIST, [$list->id]);
    }

    public static function subscriber(int $id): self
    {
        return new self(null, subscriberId: $id);
    }

    /**
     * The people subscribed on any of the lists and in the audience, each
     * left out when empty.
     *
     * @param  list<int>  $listIds
     * @param  ?array<string, mixed>  $audience  as a campaign stores it
     */
    public static function audience(array $listIds, ?array $audience): self
    {
        return match (true) {
            $listIds === [] && ! $audience => static::everyone(),
            count($listIds) === 1 && ! $audience => new self(AddressRun::ONE_LIST, $listIds),
            default => new self(AddressRun::AUDIENCE, $listIds, $audience ?: null),
        };
    }

    /**
     * The scope as a run asked for keeps it (AddressRun::$audience), and
     * back; one subscriber as an audience of one.
     *
     * @return array{lists: list<int>, audience: ?array<string, mixed>}
     */
    public function toArray(): array
    {
        return [
            'lists' => $this->listIds,
            'audience' => $this->subscriberId === null ? $this->audience : ['subscribers' => [$this->subscriberId]],
        ];
    }

    /**
     * @param  array{lists: list<int>, audience: ?array<string, mixed>}  $stored
     */
    public static function fromArray(array $stored): self
    {
        return static::audience($stored['lists'], $stored['audience']);
    }

    /**
     * The scope with a saved audience's filters copied in, for what is
     * approved now and done later (a block by filter, a paid validation), so
     * editing that audience changes nothing there. Of one subscriber, an
     * audience of one.
     *
     * @return array{lists: list<int>, audience: ?array<string, mixed>, saved_filters: ?array<string, mixed>}
     *
     * @throws CampaignsException for a saved audience that no longer exists
     */
    public function copy(): array
    {
        ['lists' => $lists, 'audience' => $audience] = $this->toArray();
        $saved = null;

        if (isset($audience['saved_audience'])) {
            $saved = SavedAudience::query()->where('key', $audience['saved_audience'])->value('filters')
                ?? throw CampaignsException::invalidAudience('saved_audience', "no saved audience has the key \"{$audience['saved_audience']}\" any more");
            unset($audience['saved_audience']);
        }

        return ['lists' => $lists, 'audience' => $audience ?: null, 'saved_filters' => $saved];
    }

    /**
     * Everyone a copy is about, as query() gives them.
     *
     * @param  array{lists: list<int>, audience: ?array<string, mixed>, saved_filters?: ?array<string, mixed>}  $copy
     * @return Builder<Subscriber>
     *
     * @throws CampaignsException for a part of the audience that no longer exists
     */
    public static function copied(array $copy): Builder
    {
        $query = static::audience($copy['lists'], $copy['audience'])->query();

        if (! empty($copy['saved_filters'])) {
            SubscriberFilters::fromArray($copy['saved_filters'])->apply($query);
        }

        return $query;
    }

    /**
     * Everyone it is about, whether or not they may be mailed.
     *
     * @return Builder<Subscriber>
     *
     * @throws CampaignsException for a part of the audience that no longer exists
     */
    public function query(): Builder
    {
        if ($this->subscriberId !== null) {
            return Subscriber::query()->whereKey($this->subscriberId);
        }

        $audience = AudienceDefinition::fromStored($this->audience);

        return $this->listIds === []
            ? $audience->apply(Subscriber::query())
            : (new CampaignAudience($this->listIds, $audience))->targeted();
    }

    /**
     * The lists whose own numbers a run over this scope can tell, whole:
     * the default lists for everyone, the list itself for one.
     *
     * @return array<int, string> their keys by id
     */
    public function lists(): array
    {
        $lists = match ($this->kind) {
            AddressRun::EVERYONE => CampaignList::query()->active()->where('is_default', true),
            AddressRun::ONE_LIST => CampaignList::query()->whereKey($this->listIds),
            default => null,
        };

        return $lists === null ? [] : $lists->orderBy('key')->pluck('key', 'id')->map(fn (mixed $key): string => (string) $key)->all();
    }
}
