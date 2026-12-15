<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Mozex\Campaigns\Actions\RefreshThrowawayDomainsAction;
use Mozex\Campaigns\Addresses\ThrowawayList;

/**
 * The list in use before the refresh, a hundred domains, and what its
 * address answers now.
 *
 * @param  list<string>  $fetched
 */
function throwawaySource(array $fetched, int $status = 200): void
{
    Cache::forever(ThrowawayList::CACHE_KEY, ['date' => '2999-01-01', 'text' => implode("\n", numbered(100))]);
    resolveHosts(['raw.githubusercontent.com' => ['185.199.108.133']]);
    Http::preventStrayRequests();
    Http::fake([RefreshThrowawayDomainsAction::SOURCE => Http::response(implode("\r\n", $fetched), $status)]);
}

/**
 * @return list<string>
 */
function numbered(int $count): array
{
    return array_map(fn (int $n): string => "throw{$n}.io", range(1, $count));
}

it('keeps the fetched list with --force, and only says what it holds without', function (): void {
    throwawaySource(['# new ones daily', '', ...numbered(110), 'THROW1.io', 'not a domain']);

    $this->artisan('campaigns:refresh-throwaway-domains')
        ->expectsOutputToContain('Dry run')
        ->expectsOutputToContain('held 100 domains, the fetched one holds 110.')
        ->assertSuccessful();

    expect(count((new ThrowawayList)->current()['domains']))->toBe(100);

    $this->travelTo('2026-03-01 12:00:00Z');
    $this->artisan('campaigns:refresh-throwaway-domains', ['--force' => true])
        ->expectsOutputToContain('held 100 domains, the fetched one holds 110.')
        ->assertSuccessful();

    $kept = Cache::get(ThrowawayList::CACHE_KEY);

    expect($kept['date'])->toBe('2026-03-01')
        ->and(explode("\n", $kept['text']))->toBe(numbered(110));

    Http::assertSent(fn (Request $request): bool => $request->url() === RefreshThrowawayDomainsAction::SOURCE);
});

it('refuses a list that would mark ordinary people, or that moved too far, and keeps the one in use', function (array $fetched, string $words, int $status = 200): void {
    throwawaySource($fetched, $status);
    $before = Cache::get(ThrowawayList::CACHE_KEY);

    $this->artisan('campaigns:refresh-throwaway-domains', ['--force' => true])
        ->expectsOutputToContain($words)
        ->assertFailed();

    expect(Cache::get(ThrowawayList::CACHE_KEY))->toBe($before);
})->with([
    'a big provider' => [fn (): array => [...numbered(100), 'hotmail.com'], 'it names hotmail.com, which ordinary people\'s addresses use'],
    'a domain above one' => [fn (): array => [...numbered(100), 'co.uk'], 'it names co.uk'],
    'a mail server many share' => [fn (): array => [...numbered(100), 'google.com'], 'it names google.com'],
    'far more' => [fn (): array => numbered(121), 'it holds 121 domains where the copy in use holds 100'],
    'far fewer' => [fn (): array => numbered(79), 'it holds 79 domains where the copy in use holds 100'],
    'a web page' => [fn (): array => ['<html>', '<p>Moved</p>'], 'it holds 0 domains'],
    'an error' => [fn (): array => ['Not Found'], 'its address answered 404', 404],
]);

it('takes a list that moved as far as it may', function (int $count): void {
    throwawaySource(numbered($count));

    $this->artisan('campaigns:refresh-throwaway-domains', ['--force' => true])->assertSuccessful();

    expect(count((new ThrowawayList)->current()['domains']))->toBe($count);
})->with([80, 120]);
