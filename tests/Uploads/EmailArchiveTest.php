<?php

declare(strict_types=1);

use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Uploads\EmailArchive;

readonly class SmallEmailArchive extends EmailArchive
{
    public const MAX_UNPACKED = 100;
}

it('reads a zip\'s email, translations and images, from inside a folder too, skipping what zip tools add', function (): void {
    $archive = EmailArchive::fromBytes(zipOf([
        'newsletter/email.html' => '<p>Hello</p>',
        'newsletter/email.txt' => 'Hello',
        'newsletter/translations/pt-BR.html' => '<p>Olá</p>',
        'newsletter/images/icons/a.png' => testImage(),
        'newsletter/.DS_Store' => 'junk',
        '__MACOSX/newsletter/._email.html' => 'junk',
    ]));

    expect($archive->documents)->toBe([
        'email.html' => '<p>Hello</p>',
        'email.txt' => 'Hello',
        'translations/pt-BR.html' => '<p>Olá</p>',
    ])
        ->and(array_keys($archive->images))->toBe(['images/icons/a.png'])
        ->and($archive->locales())->toBe([
            'en' => ['html' => 'email.html', 'text' => 'email.txt'],
            'pt-BR' => ['html' => 'translations/pt-BR.html', 'text' => null],
        ])
        ->and(EmailArchive::fromBytes('<p>Just HTML</p>')->documents)->toBe(['email.html' => '<p>Just HTML</p>']);
});

it('refuses a zip holding anything unsafe or unexpected, naming every problem', function (Closure $zip, string $problem): void {
    config()->set('campaigns.assets.max_size', 1000);

    expect(fn () => EmailArchive::fromBytes($zip()))->toThrow(CampaignsException::class, $problem);
})->with([
    'a path that climbs out' => [fn (): string => zipOf(['email.html' => 'x', '../evil.html' => 'x']), '"../evil.html" climbs out of the zip'],
    'an absolute path' => [fn (): string => zipOf(['email.html' => 'x', '/etc/cron.d/evil' => 'x']), 'is an absolute path'],
    'a drive' => [fn (): string => zipOf(['email.html' => 'x', 'C:/evil.html' => 'x']), 'is an absolute path'],
    'a backslash' => [fn (): string => zipOf(['email.html' => 'x', 'images\\..\\evil.png' => 'x']), 'backslash or a control character'],
    'a link' => [fn (): string => zipOf(['email.html' => 'x', 'images/a.png' => '/etc/passwd'], links: ['images/a.png']), '"images/a.png" is a link'],
    'an encrypted file' => [fn (): string => zipOf(['email.html' => 'x'], encrypted: ['email.html']), '"email.html" is encrypted'],
    'an unexpected name' => [fn (): string => zipOf(['email.html' => 'x', 'script.js' => 'x']), '"script.js" is not expected'],
    // PHP keeps a name of digits alone as an int key.
    'a name of digits' => [fn (): string => zipOf(['email.html' => 'x', '123' => 'x']), '"123" is not expected'],
    'a negative number' => [fn (): string => zipOf(['email.html' => 'x', '-1' => 'x']), '"-1" is not expected'],
    'a number beside a folder' => [fn (): string => zipOf(['7' => 'x', 'f/email.html' => 'x']), '"7" is not expected'],
    'an unknown locale' => [fn (): string => zipOf(['email.html' => 'x', 'translations/not a locale.html' => 'x']), 'is not expected'],
    'one name twice' => [fn (): string => zipOf(['email.html' => 'x', 'images/a.png' => 'x', 'images/A.png' => 'x']), 'is in the zip twice'],
    'no email' => [fn (): string => zipOf(['email.txt' => 'x']), 'The zip has no email.html.'],
    'a text file alone' => [fn (): string => zipOf(['email.html' => 'x', 'translations/fr.txt' => 'x']), '"translations/fr.txt" has no HTML file beside it'],
    'an image over the limit' => [fn (): string => zipOf(['email.html' => 'x', 'images/a.png' => str_repeat('x', 1001)]), '"images/a.png" is over'],
    'an HTML file over the limit' => [fn (): string => zipOf(['email.html' => str_repeat('x', EmailArchive::MAX_DOCUMENT + 1)]), '"email.html" is over 1 MB'],
    'too many files' => [fn (): string => zipOf(['email.html' => 'x', ...array_fill_keys(array_map(fn (int $i): string => "images/{$i}.png", range(1, EmailArchive::MAX_ENTRIES)), 'x')]), 'more than 200 files'],
    'the default language twice' => [fn (): string => zipOf(['email.html' => 'x', 'translations/EN.html' => 'y']), 'translations/EN.html is in en, the language email.html is in'],
    'a broken zip' => [fn (): string => "PK\x03\x04broken", 'neither HTML nor a zip'],
]);

// A tar named email.zip (GNU tar ignores -a) was read as one HTML file and
// failed in the HTML reader rather than being refused.
it('refuses bytes that are neither a zip nor HTML in UTF-8 before reading them', function (Closure $bytes, string $problem): void {
    expect(fn () => EmailArchive::fromBytes($bytes()))->toThrow(CampaignsException::class, $problem);
})->with([
    'a tar' => [fn (): string => tarOf(['email.html' => '<title>Hi</title>{{footer}}', 'images/a.png' => testImage()]), 'The file is a tar archive, not a zip'],
    'a tar over 1 MB' => [fn (): string => tarOf(['email.html' => 'x', 'images/a.png' => str_repeat('x', EmailArchive::MAX_DOCUMENT)]), 'The file is a tar archive, not a zip'],
    'a gzip' => [fn (): string => (string) gzencode('<title>Hi</title>{{footer}}'), 'The file is a gzip archive, not a zip'],
    'a 7z' => [fn (): string => "7z\xBC\xAF\x27\x1C\x00\x04".str_repeat('x', 30), 'The file is a 7z archive, not a zip'],
    'a rar' => [fn (): string => "Rar!\x1A\x07\x01\x00".str_repeat('x', 30), 'The file is a rar archive, not a zip'],
    'HTML saved as UTF-16' => [fn (): string => "\xFF\xFE".mb_convert_encoding('<title>Hi</title>{{footer}}', 'UTF-16LE', 'UTF-8'), 'The file is HTML saved as UTF-16'],
    'HTML saved as UTF-16 with no mark' => [fn (): string => (string) mb_convert_encoding('<title>Hi</title>{{footer}}', 'UTF-16BE', 'UTF-8'), 'The file is neither a zip nor an HTML file in UTF-8'],
    'HTML in another encoding' => [fn (): string => "<title>Caf\xE9</title>{{footer}}", 'The file is neither a zip nor an HTML file in UTF-8'],
    'a zip whose email isn\'t UTF-8' => [fn (): string => zipOf(['email.html' => "<title>Caf\xE9</title>", 'email.txt' => "a\0b"]), '"email.html" isn\'t UTF-8 text'],
]);

it('names only the refused file, never its text file as alone', function (): void {
    try {
        EmailArchive::fromBytes(zipOf(['email.html' => "<p>Caf\xE9</p>", 'email.txt' => 'Hi', 'translations/fr.html' => str_repeat('x', EmailArchive::MAX_DOCUMENT + 1), 'translations/fr.txt' => 'Salut']));
    } catch (CampaignsException $exception) {
        expect($exception->getMessage())
            ->toContain('"email.html" isn\'t UTF-8 text.')
            ->toContain('"translations/fr.html" is over 1 MB.')
            ->not->toContain('has no HTML file beside it');

        return;
    }

    $this->fail('The zip was not refused.');
});

it('reads HTML without its byte order mark, and HTML holding "ustar" where a tar has it', function (): void {
    $ustar = str_repeat('<!-- -->', 32).'mustard<p>Hi</p>';

    expect(EmailArchive::fromBytes("\u{FEFF}<title>Hi</title>")->documents)->toBe(['email.html' => '<title>Hi</title>'])
        ->and(EmailArchive::fromBytes(zipOf(['email.html' => "\u{FEFF}<p>Hi</p>", 'email.txt' => "\u{FEFF}Hi"]))->documents)->toBe(['email.html' => '<p>Hi</p>', 'email.txt' => 'Hi'])
        ->and(substr($ustar, 257, 5))->toBe('ustar')
        ->and(EmailArchive::fromBytes($ustar)->documents)->toBe(['email.html' => $ustar]);
});

it('stops reading once the zip unpacks past its limit, counting what zip tools add against nothing', function (): void {
    $junk = array_fill_keys(array_map(fn (int $i): string => "__MACOSX/images/._{$i}.png", range(1, EmailArchive::MAX_ENTRIES)), 'x');

    expect(EmailArchive::fromBytes(zipOf(['email.html' => 'x', ...$junk]))->documents)->toBe(['email.html' => 'x'])
        ->and(fn () => SmallEmailArchive::fromBytes(zipOf(['email.html' => str_repeat('x', 60), 'images/a.png' => str_repeat('y', 60)])))
        ->toThrow(CampaignsException::class, 'The zip unpacks to more than');
});

it('reads small files without reserving the size limit for each', function (): void {
    $images = array_fill_keys(array_map(fn (int $i): string => "images/{$i}.png", range(1, 30)), str_repeat('x', 100));
    $zip = zipOf(['email.html' => 'x', ...$images]);

    memory_reset_peak_usage();
    $before = memory_get_usage();
    $archive = EmailArchive::fromBytes($zip);

    expect(memory_get_peak_usage() - $before)->toBeLessThan(20 * 1024 * 1024)
        ->and($archive->images)->toHaveCount(30);
});

it('lists every problem at once', function (): void {
    try {
        EmailArchive::fromBytes(zipOf(['../a' => 'x', 'b.js' => 'x']));
    } catch (CampaignsException $exception) {
        expect($exception->getMessage())
            ->toContain('"../a" climbs out')
            ->toContain('"b.js" is not expected')
            ->toContain('The zip has no email.html.')
            ->and($exception->getCode())->toBe(422);

        return;
    }

    $this->fail('The zip was not refused.');
});
