<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Audiences;

use Mozex\Campaigns\Actions\RecordFeedbackAction;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Content\LinkSources;
use Mozex\Campaigns\Content\TrackedLinks;
use Mozex\Campaigns\Models\Campaign;
use Mozex\Campaigns\Models\RevisionContent;
use Mozex\Campaigns\Support\Keys;
use Mozex\Campaigns\Support\ShownText;

/**
 * The links of an earlier campaign that a "campaigns" filter names, turned
 * into the addresses its clicks are stored under: by a label its email gives
 * them, or by an address as the campaign's report shows it. They are read
 * from the email the campaign sent each time the filter runs, so nothing
 * about them is stored.
 *
 * A name it can't tell for sure is refused with the reason, never read as
 * nobody or as too many: a link the email doesn't track, an address written
 * with a part its clicks are stored without (another link's may be stored
 * alike), and a campaign whose clicks say nothing or may be pruned. So
 * neither its refusals nor a link's name in a stored filter hold an email
 * address.
 */
class ClickedLinks
{
    /**
     * The most stored addresses one set of filters may compare clicks with:
     * a label can stand on every link of every language, each address is a
     * bound value, and SQLite takes 32,766 of those in a query.
     */
    public const MAX_ADDRESSES = 5000;

    /** How many of the campaign's links and labels a refusal names, and how much of an address. */
    public const NAMED = 10;

    public const NAMED_LENGTH = 100;

    protected function __construct(protected string $campaign, protected TrackedLinks $tracked) {}

    /**
     * @throws CampaignsException for a campaign whose links nobody can be found by
     */
    public static function of(Campaign $campaign): self
    {
        $name = '"'.$campaign->key.'"';

        if ($campaign->frozen_revision_id === null) {
            throw static::refused("the campaign {$name} hasn't started, so nobody has clicked its links");
        }

        if (! $campaign->track_clicks) {
            throw static::refused("the campaign {$name} didn't track clicks (track_clicks was off), so nobody knows who clicked its links");
        }

        // Asked apart: the report itself is large, and nothing else needs it.
        if (Campaign::query()->whereKey($campaign->id)->whereNotNull('report')->exists()) {
            $days = max(1, (int) config('campaigns.event_retention_days', 180));

            throw static::refused("the campaign {$name} is too old to find people by the link they clicked: clicks are kept for {$days} days (campaigns.event_retention_days), and its own are being deleted. Without links, clicked and not_clicked still work");
        }

        return new self($campaign->key, TrackedLinks::in(
            RevisionContent::query()->where('revision_id', $campaign->frozen_revision_id)->orderBy('id')->pluck('html')
                ->map(fn (mixed $html): string => (string) $html),
        ));
    }

    /**
     * The stored addresses the names stand for, each once.
     *
     * @param  list<string>  $names  labels and addresses
     * @return non-empty-list<string>
     *
     * @throws CampaignsException for a name that stands for none, or could be several
     */
    public function addresses(array $names): array
    {
        $addresses = [];

        foreach ($names as $name) {
            $addresses = [...$addresses, ...Keys::isValid($name, LinkSources::MAX_LABEL_LENGTH) ? $this->labelled($name) : [$this->address($name)]];
        }

        /** @var non-empty-list<string> */
        return array_values(array_unique($addresses));
    }

    public static function refused(string $reason): CampaignsException
    {
        return CampaignsException::invalidFilter('campaigns', $reason);
    }

    /**
     * @return non-empty-list<string>
     */
    protected function labelled(string $label): array
    {
        $addresses = array_keys($this->tracked->labels(), $label, true);

        if ($addresses !== []) {
            return $addresses;
        }

        if (in_array($label, $this->tracked->untracked, true)) {
            throw static::refused("the campaign \"{$this->campaign}\" has the label \"{$label}\" only on links whose clicks aren't tracked, so nobody knows who clicked them");
        }

        throw $this->unknown($label);
    }

    /**
     * The stored address a link's address names: as the report shows it,
     * whole or cut, which then ends in "...".
     */
    protected function address(string $given): string
    {
        if (isset($this->tracked->links[$given])) {
            return $given;
        }

        $stored = RecordFeedbackAction::storedUrl($given);

        // Its clicks are kept without a part it is written with, so under a
        // form that may be another link's. Shown whole, since a cut one may
        // be how several links start.
        if (isset($this->tracked->links[$stored])) {
            $shown = ShownText::of($stored);

            if (! isset($this->tracked->links[$stored][$given])) {
                throw static::refused("the campaign \"{$this->campaign}\" has no link to the address given; \"{$shown}\" is how it keeps clicks on another of its links");
            }

            throw static::refused("the campaign \"{$this->campaign}\" keeps clicks on that link as \"{$shown}\", since a part of an address holding an @ and anything past 2,000 characters isn't stored; "
                .(count($this->tracked->links[$stored]) === 1 ? 'name it so' : 'several of its links are kept as that one, so nobody knows which of them was clicked'));
        }

        if (str_ends_with($given, '...')) {
            $start = substr($given, 0, -3);
            $matches = array_values(array_filter(
                $this->tracked->addresses(),
                fn (string $address): bool => str_starts_with((string) ShownText::of($address), $start),
            ));

            if (count($matches) > 1) {
                throw static::refused("the campaign \"{$this->campaign}\" has ".count($matches).' links that start with "'.ShownText::of($start, static::NAMED_LENGTH).'"; give the whole address of the one you mean, or its label');
            }

            if ($matches !== []) {
                return $matches[0];
            }
        }

        throw $this->unknown($stored);
    }

    protected function unknown(string $name): CampaignsException
    {
        $labels = array_values(array_unique($this->tracked->labels()));
        $addresses = $this->tracked->addresses();

        // storedUrl() leaves an email address out of a link's address only,
        // and what was given may be no link.
        $name = (string) preg_replace('~[^\s/?&=#:]*(?:@|%40)[^\s/?&=#]*~i', '[address]', $name);

        $has = match (true) {
            $addresses === [] => 'its email tracks no link',
            $labels === [] => 'its links are '.static::named($addresses).', none with a label',
            default => 'its labels are '.static::named($labels).', and its links '.static::named($addresses),
        };

        return static::refused("the campaign \"{$this->campaign}\" has no tracked link with the label or address \"".ShownText::of($name, static::NAMED_LENGTH)."\"; {$has}");
    }

    /**
     * @param  list<string>  $names
     */
    protected static function named(array $names): string
    {
        $shown = array_map(fn (string $name): string => (string) ShownText::of($name, static::NAMED_LENGTH), array_slice($names, 0, static::NAMED));
        $more = count($names) - count($shown);

        return implode(', ', $shown).($more > 0 ? " and {$more} more" : '');
    }
}
