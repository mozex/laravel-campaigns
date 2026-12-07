<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Support;

/**
 * The app's look on the package's pages (campaigns.pages): a logo, a
 * stylesheet, an accent colour for the buttons and a home link on the app's
 * name. Each value reaches the page only when it is one the pages can use:
 * the logo and the stylesheet on https or a path on the app itself, since
 * the pages' policy loads nothing else, the accent as "#rgb" or "#rrggbb", since
 * it is written into the page's own styles, and the home link on http or
 * https. Anything else is left out, as if unset; campaigns:check names it.
 */
class PageLook
{
    /** The settings, by key under campaigns.pages, and what each takes. */
    public const SETTINGS = [
        'logo' => 'an https address or a path on the app starting with /',
        'stylesheet' => 'an https address or a path on the app starting with /',
        'accent' => 'a colour written as #rgb or #rrggbb',
        'home_url' => 'an http or https address',
    ];

    /**
     * What the layout shows, each null while unset or unusable.
     *
     * @return array{logo: ?string, stylesheet: ?string, accent: ?string, accent_text: ?string, home_url: ?string}
     */
    public static function current(): array
    {
        $accent = static::value('accent');

        return [
            'logo' => static::value('logo'),
            'stylesheet' => static::value('stylesheet'),
            'accent' => $accent,
            'accent_text' => $accent === null ? null : static::textOn($accent),
            'home_url' => static::value('home_url'),
        ];
    }

    /**
     * The settings that are set but can't be used, each with what it takes.
     *
     * @return array<string, string>
     */
    public static function invalid(): array
    {
        $invalid = [];

        foreach (static::SETTINGS as $key => $takes) {
            $set = config("campaigns.pages.{$key}");

            if (is_string($set) && trim($set) !== '' && static::value($key) === null) {
                $invalid[$key] = $takes;
            }
        }

        return $invalid;
    }

    /**
     * The setting's value when the pages can use it, else null.
     */
    protected static function value(string $key): ?string
    {
        $value = config("campaigns.pages.{$key}");

        if (! is_string($value) || ($value = trim($value)) === '') {
            return null;
        }

        return match ($key) {
            'accent' => preg_match('/\A#(?:[0-9a-f]{3}|[0-9a-f]{6})\z/i', $value) === 1 ? strtolower($value) : null,
            'home_url' => static::address($value, ['http', 'https']),
            default => static::path($value) ?? static::address($value, ['https']),
        };
    }

    /**
     * An absolute address on one of the schemes, with a host and nothing a
     * browser would read differently than PHP does (spaces, control
     * characters, backslashes).
     *
     * @param  list<string>  $schemes
     */
    protected static function address(string $value, array $schemes): ?string
    {
        if (preg_match('/[\s\x00-\x1f\x7f\\\\]/', $value) === 1 || filter_var($value, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        $scheme = strtolower((string) parse_url($value, PHP_URL_SCHEME));
        $host = parse_url($value, PHP_URL_HOST);

        return in_array($scheme, $schemes, true) && is_string($host) && $host !== '' ? $value : null;
    }

    /**
     * A path on the app's own host ("/images/logo.png"), which the pages'
     * policy loads as 'self'; never "//host", which names another host.
     */
    protected static function path(string $value): ?string
    {
        if (! str_starts_with($value, '/') || str_starts_with($value, '//') || str_starts_with($value, '/\\')) {
            return null;
        }

        return preg_match('/[\s\x00-\x1f\x7f\\\\"\'<>]/', $value) === 1 ? null : $value;
    }

    /**
     * Dark text on a light accent, white on a dark one, by the colour's
     * relative luminance (WCAG's formula).
     */
    protected static function textOn(string $accent): string
    {
        $hex = ltrim($accent, '#');

        if (strlen($hex) === 3) {
            $hex = $hex[0].$hex[0].$hex[1].$hex[1].$hex[2].$hex[2];
        }

        $channels = array_map(function (string $pair): float {
            $value = hexdec($pair) / 255;

            return $value <= 0.03928 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
        }, str_split($hex, 2));

        $luminance = 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];

        // The luminance where black and white text contrast equally.
        return $luminance > 0.179 ? '#18181b' : '#ffffff';
    }
}
