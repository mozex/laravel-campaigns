<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Tests\Support;

use Illuminate\Filesystem\Filesystem;

use function Orchestra\Testbench\default_skeleton_path;

/**
 * Testbench's Laravel app, copied for this test process alone. Every
 * process boots the one in vendor otherwise, writing the same cached
 * services and compiled views, and an install test's published config would
 * be loaded by tests running beside it. The copy goes when the process ends.
 */
final class TestbenchApp
{
    /**
     * What the app writes as it runs, left behind by earlier runs, and the
     * vendor folder Testbench's own commands link.
     */
    protected const LEFT_OUT = ['vendor', 'storage/framework/views', 'storage/framework/testing', 'bootstrap/cache'];

    protected static ?string $path = null;

    public static function path(): string
    {
        return self::$path ??= self::copy();
    }

    protected static function copy(): string
    {
        $files = new Filesystem;
        $from = (string) default_skeleton_path();
        $to = sys_get_temp_dir().DIRECTORY_SEPARATOR.'laravel-campaigns-tests-'.getmypid();

        $files->deleteDirectory($to);
        self::copyFolder($files, $from, $to, '');

        foreach (array_diff(self::LEFT_OUT, ['vendor']) as $folder) {
            $files->ensureDirectoryExists($to.'/'.$folder);
        }

        $process = getmypid();
        register_shutdown_function(function () use ($files, $to, $process): void {
            if (getmypid() === $process) {
                $files->deleteDirectory($to);
            }
        });

        return $to;
    }

    protected static function copyFolder(Filesystem $files, string $from, string $to, string $within): void
    {
        $files->ensureDirectoryExists($to);

        foreach (array_diff(scandir($from) ?: [], ['.', '..']) as $name) {
            $path = ltrim($within.'/'.$name, '/');

            if (in_array($path, self::LEFT_OUT, true)) {
                continue;
            }

            is_dir($from.'/'.$name)
                ? self::copyFolder($files, $from.'/'.$name, $to.'/'.$name, $path)
                : copy($from.'/'.$name, $to.'/'.$name);
        }
    }
}
