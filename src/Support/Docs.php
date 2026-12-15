<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Support;

use Illuminate\Support\Str;

/**
 * Where the package's docs explain a setting an answer says is missing: the
 * page on mozex.dev, under this major's docs, which follow its newest
 * release.
 */
class Docs
{
    public const REPOSITORY = 'https://github.com/mozex/laravel-campaigns';

    /**
     * A new major moves this to its own docs, with the README's links.
     */
    public const SITE = 'https://mozex.dev/docs/laravel-campaigns/v1';

    /**
     * The pages answers point to, by their file under docs/ (a built-in
     * driver's is DriverManager::page()'s).
     */
    public const AGENTS = 'getting-started/connecting-agents.md';

    public const INSTALLATION = 'getting-started/installation.md';

    public const CHECKS = 'campaigns/emails.md';

    public const FEEDBACK = 'campaigns/feedback.md';

    public const EVENTS = 'reference/events.md';

    public const ENGAGEMENT = 'lists-and-subscribers/engagement.md';

    public const ADDRESSES = 'lists-and-subscribers/address-checks.md';

    /** What is off until set up. */
    public const EXTRAS = 'getting-started/optional-extras.md';

    /**
     * A page's address.
     */
    public static function url(string $page): string
    {
        return static::SITE.'/'.Str::beforeLast($page, '.md');
    }

    /**
     * " See <address>." for the end of a note, or '' without a page.
     */
    public static function see(?string $page): string
    {
        return $page === null ? '' : ' See '.static::url($page).'.';
    }
}
