<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Content;

use Mozex\Campaigns\Actions\RecordFeedbackAction;

/**
 * The links an email tracks, read from its HTML as written in the languages
 * given, by the address a click on each is stored under
 * (RecordFeedbackAction::storedUrl()) and by the label its
 * data-campaigns-label gives it. Links to one address are one link, whose
 * clicks nobody can tell apart, and so are addresses that differ only in
 * what a stored click leaves out. One label may stand on several addresses
 * (a button, a text link, each language's own page), which makes them one
 * group.
 *
 * ContentRules refuses an email where a stored address would carry two
 * labels, or one for only some of its links, so an address has one label or
 * none here.
 */
readonly class TrackedLinks
{
    /**
     * @param  array<string, array<string, list<string>>>  $links  by stored address, then by each address as written, the labels it carries
     * @param  list<string>  $untracked  the labels found only on links whose clicks aren't tracked
     */
    protected function __construct(public array $links, public array $untracked) {}

    /**
     * @param  iterable<array-key, string>  $htmls  each language's HTML as written
     */
    public static function in(iterable $htmls): self
    {
        $links = $tracked = $untracked = [];

        foreach ($htmls as $html) {
            foreach (LinkSources::in($html) as $link) {
                // As values too, since a label of digits is an int key.
                $label = $link->hasLabel() ? (string) $link->label : null;

                if (Tracking::untracked($link) !== null) {
                    $untracked += $label === null ? [] : [$label => $label];

                    continue;
                }

                $address = RecordFeedbackAction::storedUrl($link->url);
                $links[$address][$link->url] ??= [];

                if ($label !== null) {
                    $tracked[$label] = $label;

                    if (! in_array($label, $links[$address][$link->url], true)) {
                        $links[$address][$link->url][] = $label;
                    }
                }
            }
        }

        return new self($links, array_values(array_diff_key($untracked, $tracked)));
    }

    public static function none(): self
    {
        return new self([], []);
    }

    /**
     * @return list<string> the addresses clicks are stored under, each once
     */
    public function addresses(): array
    {
        return array_keys($this->links);
    }

    /**
     * Each stored address that has a label, with it.
     *
     * @return array<string, string>
     */
    public function labels(): array
    {
        return array_filter(array_map(
            fn (array $written): ?string => array_merge(...array_values($written))[0] ?? null,
            $this->links,
        ), fn (?string $label): bool => $label !== null);
    }
}
