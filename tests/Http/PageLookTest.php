<?php

declare(strict_types=1);

use Mozex\Campaigns\Support\PageLook;

it('shows the app\'s name with none of the look\'s settings', function (): void {
    config()->set('campaigns.name', 'Acme News');
    [, $token] = sentMessage();

    $html = $this->get("/campaigns/u/{$token}")->assertOk()->getContent();

    expect($html)->toContain('Acme News')
        ->not->toContain('<img')
        ->not->toContain('<link rel="stylesheet"')
        ->not->toContain('button:not(.secondary) {')
        ->and(PageLook::current())->toBe(['logo' => null, 'stylesheet' => null, 'accent' => null, 'accent_text' => null, 'home_url' => null])
        ->and(PageLook::invalid())->toBe([]);
});

it('puts the app\'s logo, stylesheet, accent and home link on every page', function (): void {
    config()->set('campaigns.name', 'Acme News');
    config()->set('campaigns.pages', [
        'logo' => 'https://cdn.example.com/logo.png',
        'stylesheet' => 'https://cdn.example.com/pages.css',
        'accent' => '#4F46E5',
        'home_url' => 'https://example.com',
    ]);
    [, $token] = sentMessage();

    foreach (["/campaigns/u/{$token}", '/campaigns/u/'.str_repeat('a', 40)] as $page) {
        $html = (string) $this->get($page)->getContent();

        expect($html)->toContain('<a href="https://example.com">')
            ->toContain('<img src="https://cdn.example.com/logo.png" alt="Acme News">')
            ->toContain('<link rel="stylesheet" href="https://cdn.example.com/pages.css">')
            ->toContain('button:not(.secondary) { background: #4f46e5; color: #ffffff; }');
    }
});

it('gives a light accent dark text', function (string $accent, string $text): void {
    config()->set('campaigns.pages.accent', $accent);

    expect(PageLook::current()['accent_text'])->toBe($text);
})->with([
    'black' => ['#000', '#ffffff'],
    'indigo' => ['#4f46e5', '#ffffff'],
    'yellow' => ['#facc15', '#18181b'],
    'white' => ['#FFFFFF', '#18181b'],
]);

it('leaves out a setting the pages can\'t use and names it', function (string $key, string $value): void {
    config()->set("campaigns.pages.{$key}", $value);
    [, $token] = sentMessage();

    $html = (string) $this->get("/campaigns/u/{$token}")->getContent();

    expect(PageLook::current()[$key])->toBeNull()
        ->and(PageLook::invalid())->toBe([$key => PageLook::SETTINGS[$key]])
        ->and($html)->not->toContain('<img')
        ->not->toContain('<link rel="stylesheet"')
        ->not->toContain('button:not(.secondary) {')
        ->not->toContain('<a href=');
})->with([
    'a logo on http' => ['logo', 'http://cdn.example.com/logo.png'],
    'a logo as a data address' => ['logo', 'data:image/png;base64,AAAA'],
    'a logo on another host without a scheme' => ['logo', '//evil.example/logo.png'],
    'a logo on a relative path' => ['logo', 'images/logo.png'],
    'a stylesheet path with a quote' => ['stylesheet', '/a.css" onload="x'],
    'a stylesheet on http' => ['stylesheet', 'http://cdn.example.com/pages.css'],
    'a stylesheet with a quote' => ['stylesheet', 'https://cdn.example.com/a.css" onload="x'],
    'an accent with a semicolon' => ['accent', '#fff; } body { display: none'],
    'an accent by name' => ['accent', 'red'],
    'an accent of four digits' => ['accent', '#ffff'],
    'a home link to a script' => ['home_url', 'javascript:alert(1)'],
    'a home link with a backslash' => ['home_url', 'https://example.com\\@evil.example'],
    'a home link with a space' => ['home_url', 'https://example .com'],
]);

it('takes a logo and stylesheet on the app\'s own host', function (): void {
    config()->set('campaigns.pages.logo', '/images/logo.png');
    config()->set('campaigns.pages.stylesheet', '/css/pages.css');

    expect(PageLook::current())->toMatchArray(['logo' => '/images/logo.png', 'stylesheet' => '/css/pages.css'])
        ->and(PageLook::invalid())->toBe([]);
});

it('takes an http home link', function (): void {
    config()->set('campaigns.pages.home_url', 'http://localhost:8000');

    expect(PageLook::current()['home_url'])->toBe('http://localhost:8000');
});

it('styles the sign-in\'s approval page too', function (): void {
    expect((string) file_get_contents(__DIR__.'/../../resources/views/authorize.blade.php'))->toContain("@extends('campaigns::layout')");
});
