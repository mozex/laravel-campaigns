<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Uploads;

use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Content\Locales;
use ZipArchive;

/**
 * An uploaded email's files: one HTML file, or a zip holding email.html, an
 * optional email.txt, translations/<locale>.html (and .txt) and an images
 * folder. A zip is read in memory and never unpacked to disk, and it may
 * hold only those names: no path that climbs out (..), starts at the root
 * or is a link, no encrypted entry, and limits on its entries and unpacked
 * size, counted on the bytes read rather than on the sizes it declares.
 * Every HTML or text file must be UTF-8 text without a NUL, its byte order
 * mark dropped, so a binary file (a tar named email.zip) is refused before
 * anything reads it as HTML. Every problem is reported at once.
 */
readonly class EmailArchive
{
    public const MAX_ENTRIES = 200;

    public const MAX_UNPACKED = 50 * 1024 * 1024;

    /** An HTML or text file, far above the 90 KB an email may hold. */
    public const MAX_DOCUMENT = 1024 * 1024;

    /** What zip tools add on their own, skipped rather than refused. */
    protected const JUNK = '#(^|/)(__MACOSX/|\.DS_Store\z|Thumbs\.db\z)#';

    /**
     * The archives an upload is mistaken for, by where their signature sits
     * and what it is, only to name one in the refusal: every one of them is
     * refused as text that isn't UTF-8 or holds a NUL.
     */
    protected const ARCHIVES = [
        'tar' => [257, 'ustar'],
        'gzip' => [0, "\x1F\x8B"],
        '7z' => [0, "7z\xBC\xAF\x27\x1C"],
        'rar' => [0, "Rar!\x1A\x07"],
    ];

    /**
     * @param  array<string, string>  $documents  the HTML and text files by their path in the zip
     * @param  array<string, string>  $images  the images folder's files by their path in the zip
     */
    final public function __construct(
        public array $documents,
        public array $images = [],
    ) {}

    /**
     * @throws CampaignsException listing every problem
     */
    public static function fromBytes(string $bytes): static
    {
        if (str_starts_with($bytes, "PK\x03\x04") || str_starts_with($bytes, "PK\x05\x06")) {
            return static::fromZip($bytes);
        }

        $html = static::text($bytes) ?? throw CampaignsException::invalidUpload([static::notText($bytes)]);

        if (strlen($html) > static::MAX_DOCUMENT) {
            throw CampaignsException::invalidUpload(['The HTML is over 1 MB.']);
        }

        return new static(['email.html' => $html]);
    }

    /**
     * Each locale's HTML file and its text file, if any, the default locale
     * from email.html.
     *
     * @return array<string, array{html: string, text: ?string}>
     */
    public function locales(): array
    {
        $locales = [];

        foreach ($this->documents as $path => $content) {
            if (! str_ends_with($path, '.html')) {
                continue;
            }

            $locale = $path === 'email.html' ? Locales::default() : substr($path, strlen('translations/'), -strlen('.html'));
            $text = substr($path, 0, -strlen('.html')).'.txt';

            $locales[$locale] = ['html' => $path, 'text' => isset($this->documents[$text]) ? $text : null];
        }

        return $locales;
    }

    /**
     * A document's text without its UTF-8 byte order mark, or null when it
     * holds a NUL or isn't UTF-8.
     */
    protected static function text(string $bytes): ?string
    {
        if (str_starts_with($bytes, "\u{FEFF}")) {
            $bytes = substr($bytes, 3);
        }

        return str_contains($bytes, "\0") || ! mb_check_encoding($bytes, 'UTF-8') ? null : $bytes;
    }

    /**
     * Why bytes that are no zip aren't HTML either, with what to send
     * instead.
     */
    protected static function notText(string $bytes): string
    {
        foreach (static::ARCHIVES as $kind => [$offset, $signature]) {
            if (substr($bytes, $offset, strlen($signature)) === $signature) {
                return "The file is a {$kind} archive, not a zip: make a zip of the same files (zip -r, or python -m zipfile -c) and upload that.";
            }
        }

        if (str_starts_with($bytes, "\xFF\xFE") || str_starts_with($bytes, "\xFE\xFF")) {
            return 'The file is HTML saved as UTF-16: save it as UTF-8 and upload it again.';
        }

        return 'The file is neither a zip nor an HTML file in UTF-8: save the HTML as UTF-8, or upload a zip.';
    }

    /**
     * @throws CampaignsException
     */
    protected static function fromZip(string $bytes): static
    {
        $file = tempnam(sys_get_temp_dir(), 'campaigns-zip-');

        if ($file === false || file_put_contents($file, $bytes) === false) {
            throw CampaignsException::uploadNotStored();
        }

        $zip = new ZipArchive;

        try {
            if ($zip->open($file, ZipArchive::RDONLY) !== true) {
                throw CampaignsException::invalidUpload(['The file is neither HTML nor a zip that can be read.']);
            }

            try {
                return static::read($zip);
            } finally {
                $zip->close();
            }
        } finally {
            @unlink($file);
        }
    }

    /**
     * @throws CampaignsException
     */
    protected static function read(ZipArchive $zip): static
    {
        // The files zip tools add don't count against the limit, so a raw
        // count only stops a zip far past it before each entry is read.
        if ($zip->numFiles > static::MAX_ENTRIES * 5) {
            throw CampaignsException::invalidUpload(['The zip holds more than '.static::MAX_ENTRIES.' files.']);
        }

        [$entries, $problems] = static::entries($zip);

        if (count($entries) > static::MAX_ENTRIES) {
            throw CampaignsException::invalidUpload(['The zip holds more than '.static::MAX_ENTRIES.' files.']);
        }

        $prefix = static::commonFolder(array_map(strval(...), array_keys($entries)));
        $documents = [];
        $images = [];
        $seen = [];
        // The HTML and text files the zip names, read or refused, so one
        // refused file never reads as missing beside the other.
        $named = [];
        $unpacked = 0;

        foreach ($entries as $name => $index) {
            // A name of digits alone is an int key.
            $path = substr((string) $name, strlen($prefix));

            if (isset($seen[strtolower($path)])) {
                $problems[] = "{$path} is in the zip twice (names are compared without case).";

                continue;
            }

            $seen[strtolower($path)] = true;
            $kind = static::kind($path);

            if ($kind === null) {
                $problems[] = static::shown($path).' is not expected: a zip holds email.html, an optional email.txt, translations/<locale>.html and .txt, and an images folder.';

                continue;
            }

            if ($kind === 'document') {
                $named[$path] = true;
            }

            $limit = $kind === 'image' ? (int) config('campaigns.assets.max_size') : static::MAX_DOCUMENT;
            $declared = (int) ($zip->statIndex($index)['size'] ?? 0);

            if ($declared > $limit) {
                $problems[] = static::shown($path).' is over '.round($limit / 1024 / 1024, 1).' MB.';

                continue;
            }

            $unpacked += $declared;

            if ($unpacked > static::MAX_UNPACKED) {
                throw CampaignsException::invalidUpload([...$problems, 'The zip unpacks to more than '.(static::MAX_UNPACKED / 1024 / 1024).' MB.']);
            }

            // Read to the declared size, never to the limit: PHP reserves the
            // whole length asked for, so twenty small images read with a 5 MB
            // length each would hold 100 MB. A file whose bytes don't match
            // its declared size is refused, so the sizes above are the real
            // ones.
            $content = $zip->getFromIndex($index, $declared + 1);

            if ($content === false || strlen($content) !== $declared) {
                $problems[] = static::shown($path).' can\'t be read.';

                continue;
            }

            if ($kind === 'image') {
                $images[$path] = $content;
            } elseif (($text = static::text($content)) === null) {
                $problems[] = static::shown($path).' isn\'t UTF-8 text.';
            } else {
                $documents[$path] = $text;
            }
        }

        if (! isset($seen['email.html'])) {
            $problems[] = 'The zip has no email.html.';
        }

        $default = strtolower(str_replace('-', '_', Locales::default()));

        foreach (array_keys($named) as $path) {
            if (strtolower(str_replace('-', '_', $path)) === "translations/{$default}.html") {
                $problems[] = "{$path} is in ".Locales::default().', the language email.html is in: leave one of them out.';
            }

            // A text file goes with the HTML file of its name; alone, it
            // would be dropped without a word.
            if (str_ends_with($path, '.txt') && ! isset($named[substr($path, 0, -strlen('.txt')).'.html'])) {
                $problems[] = static::shown($path).' has no HTML file beside it of the same name.';
            }
        }

        if ($problems !== []) {
            throw CampaignsException::invalidUpload($problems);
        }

        return new static($documents, $images);
    }

    /**
     * The zip's files by name, every unsafe one reported instead: a name
     * that climbs out with .., starts at the root or a drive, holds a
     * backslash or a control character; a link; an encrypted file.
     * Folders and the files zip tools add on their own are skipped.
     *
     * @return array{0: array<array-key, int>, 1: list<string>} the entries' indexes by name (a name of digits alone an int key), and the problems
     */
    protected static function entries(ZipArchive $zip): array
    {
        $problems = [];
        $entries = [];

        for ($index = 0; $index < $zip->numFiles; $index++) {
            $stat = $zip->statIndex($index);

            if ($stat === false) {
                $problems[] = "File {$index} of the zip can't be read.";

                continue;
            }

            $name = $stat['name'];
            $shown = static::shown($name);

            if (preg_match('/[\x00-\x1F\x7F\\\\]/', $name) === 1 || ! mb_check_encoding($name, 'UTF-8')) {
                $problems[] = "{$shown} has a name with a backslash or a control character.";

                continue;
            }

            if (str_starts_with($name, '/') || preg_match('/^[A-Za-z]:/', $name) === 1) {
                $problems[] = "{$shown} is an absolute path.";

                continue;
            }

            if (in_array('..', explode('/', $name), true)) {
                $problems[] = "{$shown} climbs out of the zip with \"..\".";

                continue;
            }

            if ($zip->getExternalAttributesIndex($index, $system, $attributes)
                && $system === ZipArchive::OPSYS_UNIX
                && (($attributes >> 16) & 0xF000) === 0xA000) {
                $problems[] = "{$shown} is a link.";

                continue;
            }

            if ($stat['encryption_method'] !== ZipArchive::EM_NONE) {
                $problems[] = "{$shown} is encrypted.";

                continue;
            }

            if (str_ends_with($name, '/') || preg_match(static::JUNK, $name) === 1) {
                continue;
            }

            if (isset($entries[$name])) {
                $problems[] = "{$shown} is in the zip twice.";

                continue;
            }

            $entries[$name] = $index;
        }

        return [$entries, $problems];
    }

    /**
     * The one folder every file sits in, when the zip was made from a
     * folder rather than from its contents and email.html is inside it.
     *
     * @param  list<string>  $names
     */
    protected static function commonFolder(array $names): string
    {
        if ($names === [] || in_array('email.html', $names, true)) {
            return '';
        }

        $folder = strstr($names[0], '/', true);

        if ($folder === false || ! in_array("{$folder}/email.html", $names, true)) {
            return '';
        }

        foreach ($names as $name) {
            if (! str_starts_with($name, "{$folder}/")) {
                return '';
            }
        }

        return "{$folder}/";
    }

    /**
     * @return 'document'|'image'|null
     */
    protected static function kind(string $path): ?string
    {
        if ($path === 'email.html' || $path === 'email.txt') {
            return 'document';
        }

        if (preg_match('#^translations/([^/]+)\.(html|txt)\z#', $path, $match) === 1) {
            return Locales::isValid($match[1]) ? 'document' : null;
        }

        if (preg_match('#^images/(?:[^/]+/)*[^/]+\z#', $path) === 1) {
            return 'image';
        }

        return null;
    }

    protected static function shown(string $name): string
    {
        return '"'.mb_strimwidth(mb_check_encoding($name, 'UTF-8') ? $name : mb_convert_encoding($name, 'UTF-8', 'UTF-8'), 0, 120, '...').'"';
    }
}
