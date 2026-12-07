<?php

declare(strict_types=1);

use Mozex\Campaigns\OAuth\Redirects;

it('allows https on a host name and http only on the loopback hosts', function (string $uri): void {
    expect(Redirects::allowed($uri))->toBeTrue();
})->with([
    'claude.ai' => 'https://claude.ai/api/mcp/auth_callback',
    'ChatGPT' => 'https://chatgpt.com/connector_platform_oauth_redirect',
    'Cursor' => 'https://www.cursor.com/agents/mcp/oauth/callback',
    'a port' => 'https://app.example.com:8443/callback',
    'a query' => 'https://app.example.com/callback?client=7',
    'a host in another script, in its xn-- form' => 'https://xn--bcher-kva.example/callback',
    'Claude Code on localhost' => 'http://localhost/callback',
    'Claude Code on 127.0.0.1' => 'http://127.0.0.1:53682/callback',
    'Codex\'s per-callback path' => 'http://127.0.0.1:1455/callback/abc123',
    'a loopback root' => 'http://localhost:8787',
]);

it('refuses every redirect a browser could read differently, or that leaves the rule', function (string $uri): void {
    expect(Redirects::allowed($uri))->toBeFalse();
})->with([
    'empty' => '',
    'a custom scheme' => 'cursor://anysphere.cursor-retrieval/oauth/callback',
    'javascript' => 'javascript:alert(1)',
    'http on a public host' => 'http://claude.ai/callback',
    'http on a name that starts like localhost' => 'http://localhost.evil.example/callback',
    'http on 127.0.0.1 under a name' => 'http://127.0.0.1.nip.io/callback',
    'IPv6 loopback' => 'http://[::1]:8080/callback',
    'https on an IP address' => 'https://93.184.216.34/callback',
    'https on a number curl reads as an address' => 'https://2130706433/callback',
    'https on a single label' => 'https://intranet/callback',
    'user details' => 'https://claude.ai@evil.example/callback',
    'a password' => 'https://user:pass@claude.ai/callback',
    'a backslash' => 'https://evil.example\@claude.ai/callback',
    'a fragment' => 'https://claude.ai/callback#x',
    'a space' => 'https://claude.ai/call back',
    'a control character' => "https://claude.ai/callback\n",
    'a tab in the host' => "https://claude\t.ai/callback",
    'non-ASCII' => 'https://bücher.example/callback',
    'an upper-case scheme' => 'HTTPS://claude.ai/callback',
    'an upper-case host' => 'https://Claude.ai/callback',
    'a trailing dot' => 'https://claude.ai./callback',
    'a percent-encoded host' => 'https://%63laude.ai/callback',
    'port zero' => 'https://claude.ai:0/callback',
    'a port past 65535' => 'https://claude.ai:70000/callback',
    'a port with a leading zero' => 'https://claude.ai:0443/callback',
    'an empty port' => 'https://claude.ai:/callback',
    'a port that isn\'t a number' => 'http://localhost:abc/callback',
    'one slash' => 'https:/claude.ai/callback',
    'no slashes' => 'https:claude.ai/callback',
    'a semicolon in the host' => 'https://claude.ai;evil.example/callback',
    'too long' => 'https://claude.ai/'.str_repeat('a', Redirects::MAX_LENGTH),
]);

it('matches a requested redirect exactly, except a loopback redirect\'s port', function (string $requested, string $registered, bool $matches): void {
    expect(Redirects::matches($requested, $registered))->toBe($matches);
})->with([
    ['https://claude.ai/api/mcp/auth_callback', 'https://claude.ai/api/mcp/auth_callback', true],
    ['https://claude.ai/api/mcp/auth_callback/', 'https://claude.ai/api/mcp/auth_callback', false],
    ['https://claude.ai:443/api/mcp/auth_callback', 'https://claude.ai/api/mcp/auth_callback', false],
    ['https://claude.ai/api/mcp/auth_callback?x=1', 'https://claude.ai/api/mcp/auth_callback', false],
    ['http://localhost:53682/callback', 'http://localhost/callback', true],
    ['http://localhost/callback', 'http://localhost:8787/callback', true],
    ['http://127.0.0.1:1455/callback', 'http://127.0.0.1/callback', true],
    ['http://127.0.0.1:1455/callback', 'http://localhost/callback', false],
    ['http://localhost:53682/callback/other', 'http://localhost/callback', false],
    ['http://localhost:53682/callback?x=1', 'http://localhost/callback', false],
    ['https://localhost:53682/callback', 'https://localhost/callback', false],
]);

it('accepts a requested redirect only when it passes the rule and one registered matches it', function (): void {
    $registered = ['https://www.cursor.com/agents/mcp/oauth/callback', 'http://localhost:8787/callback'];

    expect(Redirects::matchesAny('http://localhost:61000/callback', $registered))->toBeTrue()
        ->and(Redirects::matchesAny('https://www.cursor.com/agents/mcp/oauth/callback', $registered))->toBeTrue()
        ->and(Redirects::matchesAny('https://www.cursor.com/other', $registered))->toBeFalse()
        ->and(Redirects::matchesAny('http://localhost:61000/callback#x', ['http://localhost:61000/callback#x']))->toBeFalse();
});

it('keeps the redirects that pass, each once, and names a redirect\'s origin with its port', function (): void {
    expect(Redirects::kept([
        'https://www.cursor.com/agents/mcp/oauth/callback',
        'cursor://anysphere.cursor-retrieval/oauth/callback',
        'http://localhost:8787/callback',
        'https://www.cursor.com/agents/mcp/oauth/callback',
        42,
    ]))->toBe(['https://www.cursor.com/agents/mcp/oauth/callback', 'http://localhost:8787/callback'])
        ->and(Redirects::origin('http://127.0.0.1:53682/callback?x=1'))->toBe('http://127.0.0.1:53682')
        ->and(Redirects::origin('https://claude.ai/api/mcp/auth_callback'))->toBe('https://claude.ai')
        ->and(Redirects::isLoopback('http://127.0.0.1:53682/callback'))->toBeTrue()
        ->and(Redirects::isLoopback('https://claude.ai/api/mcp/auth_callback'))->toBeFalse();
});
