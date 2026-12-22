<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Support\Flare;

use Closure;
use Illuminate\Support\Str;
use Mozex\Campaigns\Support\SensitiveData;
use Spatie\FlareClient\FlareMiddleware\FlareMiddleware;
use Spatie\FlareClient\ReportFactory;
use Spatie\FlareClient\Spans\Span;
use Spatie\FlareClient\Spans\SpanEvent;
use Throwable;

/**
 * Censors what SensitiveData describes in what Flare sends, for an app that
 * switches it on itself: as a report middleware (listed last under
 * flare_middleware in config/flare.php, after the middleware that add the
 * request and the command line) and as the span function the tracer runs
 * as each sampled span ends (span(), given to configureSpansUsing()).
 * Loaded only when the app names it, so an app without Flare loads none of
 * this.
 *
 * Flare's own censoring matches a body field's name at any depth and never
 * per route, and can't reach an address at all, so this censors by the
 * request's address: the address and path and query (url.*), the entry
 * point (a request's address, or the command line), a matched route's
 * parameters, the request's body and headers and the answer's headers, and
 * the command line's arguments. A report also carries the spans its
 * recorders kept (an outgoing request, a command), which the tracer never
 * hands the span function unless the trace is sampled, so the middleware
 * censors those too; censoring twice changes nothing. A report run from a
 * command line naming the package's command gets its censored arguments
 * even when no middleware added them, since Flare would otherwise send the
 * process's raw ones. What it can't censor goes whole.
 */
class CensorSensitiveData implements FlareMiddleware
{
    /**
     * The attributes that can carry what SensitiveData describes, censored
     * whole when censoring them fails.
     */
    protected const ATTRIBUTES = [
        'url.full',
        'url.path',
        'url.query',
        'flare.entry_point.value',
        'process.command_args',
        'http.request.body.contents',
        'http.request.headers',
        'http.response.headers',
        'laravel.route.parameters',
    ];

    /**
     * What the name of an attribute holding one header starts with, and
     * whether it is the answer's: flare-client-php 3.7 writes an attribute
     * for each header, where earlier versions write one for all of them
     * (http.request.headers).
     */
    protected const HEADERS = [
        'http.request.header.' => false,
        'http.response.header.' => true,
    ];

    public function handle(ReportFactory $report, Closure $next): ReportFactory
    {
        $report->attributes = static::attributes($report->attributes);

        foreach ($report->events as $event) {
            $event instanceof Span ? static::span($event) : static::event($event);
        }

        $arguments = $_SERVER['argv'] ?? null;

        if (is_array($arguments) && ! array_key_exists('process.command_args', $report->attributes)) {
            $arguments = array_values($arguments);
            $censored = SensitiveData::commandLine($arguments);

            if ($censored !== $arguments) {
                $report->attributes['process.command_args'] = $censored;
            }
        }

        return $next($report);
    }

    /**
     * Censors a span, its name (a request's raw path until its route is
     * known) and its events: the function an app gives the tracer's
     * configureSpansUsing(), or calls from its own.
     */
    public static function span(Span $span): void
    {
        $span->name = SensitiveData::url($span->name);
        $span->attributes = static::attributes($span->attributes);

        foreach ($span->events as $event) {
            static::event($event);
        }
    }

    protected static function event(SpanEvent $event): void
    {
        $event->attributes = static::attributes($event->attributes);
    }

    /**
     * @param  array<array-key, mixed>  $attributes
     * @return array<array-key, mixed>
     */
    protected static function attributes(array $attributes): array
    {
        try {
            return static::censor($attributes);
        } catch (Throwable) {
            foreach (array_keys($attributes) as $key) {
                if (in_array($key, static::ATTRIBUTES, true)) {
                    $attributes[$key] = SensitiveData::CENSORED;
                } elseif (Str::startsWith((string) $key, array_keys(static::HEADERS))) {
                    $attributes[$key] = [SensitiveData::CENSORED];
                }
            }

            return $attributes;
        }
    }

    /**
     * @param  array<array-key, mixed>  $attributes
     * @return array<array-key, mixed>
     */
    protected static function censor(array $attributes): array
    {
        $host = static::text($attributes, 'server.address');
        $full = static::text($attributes, 'url.full');
        $path = static::text($attributes, 'url.path');
        $query = static::text($attributes, 'url.query');
        $authority = $host === null ? '' : '//'.$host;
        $request = $full ?? ($path === null ? null : $authority.$path);

        if ($full !== null) {
            $attributes['url.full'] = SensitiveData::url($full);
        }

        if ($path !== null) {
            $attributes['url.path'] = static::path($authority, $path);
        }

        if ($query !== null) {
            $attributes['url.query'] = SensitiveData::query($request ?? $authority, $query);
        }

        $entry = static::text($attributes, 'flare.entry_point.value');

        if ($entry !== null) {
            $attributes['flare.entry_point.value'] = match ($attributes['flare.entry_point.type'] ?? null) {
                'cli' => SensitiveData::commandLine($entry),
                'web' => SensitiveData::url($entry),
                default => $entry,
            };
        }

        if (is_array($attributes['process.command_args'] ?? null)) {
            // A command span names its command apart from its arguments.
            $attributes['process.command_args'] = SensitiveData::commandLine(array_values($attributes['process.command_args']), static::text($attributes, 'process.command'));
        }

        if (is_array($attributes['laravel.route.parameters'] ?? null)) {
            $attributes['laravel.route.parameters'] = SensitiveData::parameters(static::text($attributes, 'laravel.route.name'), $attributes['laravel.route.parameters']);
        }

        if ($request === null) {
            return $attributes;
        }

        if (array_key_exists('http.request.body.contents', $attributes)) {
            $attributes['http.request.body.contents'] = SensitiveData::body($request, $attributes['http.request.body.contents']);
        }

        foreach (['http.request.headers' => false, 'http.response.headers' => true] as $key => $response) {
            if (is_array($attributes[$key] ?? null)) {
                $attributes[$key] = SensitiveData::headers($request, $attributes[$key], $response);
            }
        }

        foreach (static::HEADERS as $prefix => $response) {
            $attributes = static::headerAttributes($request, $attributes, $prefix, $response);
        }

        return $attributes;
    }

    /**
     * Censors the headers that have an attribute each.
     *
     * @param  array<array-key, mixed>  $attributes
     * @return array<array-key, mixed>
     */
    protected static function headerAttributes(string $request, array $attributes, string $prefix, bool $response): array
    {
        $headers = [];

        foreach ($attributes as $key => $value) {
            if (str_starts_with((string) $key, $prefix)) {
                $headers[substr((string) $key, strlen($prefix))] = $value;
            }
        }

        foreach (SensitiveData::headers($request, $headers, $response) as $name => $value) {
            $attributes[$prefix.$name] = $value;
        }

        return $attributes;
    }

    /**
     * A path censored as its request's, read with its host, since the
     * requests the app makes are told apart by their host.
     */
    protected static function path(string $authority, string $path): string
    {
        $censored = SensitiveData::url($authority.$path);

        return str_starts_with($censored, $authority) ? substr($censored, strlen($authority)) : SensitiveData::CENSORED;
    }

    /**
     * @param  array<array-key, mixed>  $attributes
     */
    protected static function text(array $attributes, string $key): ?string
    {
        return is_string($attributes[$key] ?? null) ? $attributes[$key] : null;
    }
}
