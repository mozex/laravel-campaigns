<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Reports;

use Mozex\Campaigns\Support\ShownText;

/**
 * A campaign's report (CampaignReport::for()) as an agent's answer shows
 * it: the parts that grow with the campaign are cut, each with its total,
 * so the answer stays under CampaignsTool::RESULT_LIMIT: the links and the
 * labels the most people clicked, the largest lists and languages, and the
 * latest days. The report kept on the campaign stays whole.
 */
class ReportSummary
{
    /** How many links (and labels), lists, languages and days, and how much of a link. */
    public const LINKS = 20;

    public const URL_LENGTH = 200;

    public const BREAKDOWN = 20;

    public const DAYS = 31;

    /**
     * @param  array<string, mixed>  $report
     * @return array<string, mixed>
     */
    public static function of(array $report): array
    {
        $links = is_array($report['links'] ?? null) ? $report['links'] : [];
        $labels = is_array($report['labels'] ?? null) ? $report['labels'] : null;
        $timeline = is_array($report['timeline'] ?? null) ? $report['timeline'] : [];
        $campaign = is_array($report['campaign'] ?? null) ? $report['campaign'] : [];
        $groups = is_array($report['bounces_by_group'] ?? null) ? $report['bounces_by_group'] : null;

        return [
            ...$report,
            'campaign' => [...$campaign, 'name' => ShownText::of(is_string($campaign['name'] ?? null) ? $campaign['name'] : null)],
            'failures' => (object) ($report['failures'] ?? []),
            'links' => array_map(fn (mixed $link): array => [
                ...(array) $link,
                'url' => (string) ShownText::of((string) (((array) $link)['url'] ?? ''), static::URL_LENGTH),
                'label' => ((array) $link)['label'] ?? null,
            ], array_slice($links, 0, static::LINKS)),
            // The report keeps the links the most people clicked and their
            // total; one kept before it counted them has only its list, and
            // one kept before it listed the links nobody clicked counts only
            // the clicked ones.
            'links_total' => is_int($report['links_total'] ?? null) ? $report['links_total'] : count($links),
            // Null for a report kept before links had labels: unknown, not
            // none.
            'labels' => $labels === null ? null : array_slice($labels, 0, static::LINKS),
            'labels_total' => is_int($report['labels_total'] ?? null) ? $report['labels_total'] : null,
            ...static::largest($report, 'by_list', 'lists_total'),
            ...static::largest($report, 'by_locale', 'locales_total'),
            // Null where nothing was estimated: a campaign that started
            // before its emails were, or a report kept before then.
            'bounces_by_group' => $groups === null ? null : array_slice($groups, 0, static::BREAKDOWN),
            'bounce_groups_total' => $groups === null ? null : count($groups),
            'timeline' => (object) array_slice($timeline, -static::DAYS, preserve_keys: true),
            'days_total' => count($timeline),
        ];
    }

    /**
     * A breakdown by custom field (CampaignReport::byCustomField()) as the
     * answer shows it: the values most emails went to, the rest added into
     * one row, so the rows still add up.
     *
     * @param  array{field: string, values: list<array<string, mixed>>, without: array<string, int>, gone: array<string, int>}  $breakdown
     * @return array<string, mixed>
     */
    public static function customField(array $breakdown): array
    {
        $values = $breakdown['values'];

        usort($values, fn (array $a, array $b): int => [$b['messages'], json_encode($a['value'])] <=> [$a['messages'], json_encode($b['value'])]);

        $others = array_fill_keys(array_keys($breakdown['without']), 0);

        foreach (array_slice($values, static::BREAKDOWN) as $row) {
            foreach ($others as $count => $total) {
                $others[$count] = $total + $row[$count];
            }
        }

        return [
            'field' => $breakdown['field'],
            'values' => array_map(fn (array $row): array => [
                ...$row,
                'value' => is_string($row['value']) ? ShownText::of($row['value'], SubscriberSummary::FIELD_LENGTH) : $row['value'],
            ], array_slice($values, 0, static::BREAKDOWN)),
            'values_total' => count($values),
            'other_values' => $others,
            'without' => $breakdown['without'],
            'gone' => $breakdown['gone'],
        ];
    }

    /**
     * A breakdown's largest rows by messages (then by name), with how many
     * there are.
     *
     * @param  array<string, mixed>  $report
     * @return array<string, mixed>
     */
    protected static function largest(array $report, string $part, string $total): array
    {
        $rows = is_array($report[$part] ?? null) ? $report[$part] : [];
        $entries = [];

        // Sorted as pairs, since PHP turns a key like "2024" into a number
        // that a sort of the array itself would renumber.
        foreach ($rows as $name => $row) {
            $entries[] = [(string) $name, $row, (int) (((array) $row)['messages'] ?? 0)];
        }

        usort($entries, fn (array $a, array $b): int => [$b[2], $a[0]] <=> [$a[2], $b[0]]);

        $shown = [];

        foreach (array_slice($entries, 0, static::BREAKDOWN) as [$name, $row]) {
            $shown[(string) ShownText::of($name)] = $row;
        }

        return [$part => (object) $shown, $total => count($rows)];
    }
}
