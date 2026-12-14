<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Content;

/**
 * Every element that carries a data-campaigns-label, a link or not, so
 * ContentRules can refuse one that names nothing: LinkSources reads a label
 * only from a link, and Tracking takes out only that one, so a label on a
 * cell or an image inside the link would go out to every recipient while
 * the report and the filters never heard of it. Read from an email whose
 * links' labels are already taken out, it also finds the second label on a
 * link, which a parser ignores.
 */
class LabelMarks extends LinkSources
{
    /**
     * @param  array<array-key, array{0: int, 1: int, 2: int, 3: int}>  $attributes
     * @param  list<object>  $found
     */
    protected static function element(string $html, string $name, array $attributes, int $end, int $base, array &$found): void
    {
        $label = $attributes[static::LABEL] ?? null;

        if ($label !== null) {
            $found[] = new LinkSource(
                offset: $base + $label[0],
                length: $label[1],
                url: '',
                element: $name,
                label: static::value($html, $label),
                labelAt: [$base + $label[2], $base + $label[3]],
            );
        }
    }
}
