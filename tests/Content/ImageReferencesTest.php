<?php

declare(strict_types=1);

use Mozex\Campaigns\Content\ImageReferences;

// PHP keeps an attribute named in digits alone as an int key, which the
// image reader was handed as a name and threw on.
it('reads an element whose attribute names are only digits', function (string $html, array $relative): void {
    expect(ImageReferences::relative($html))->toBe($relative);
})->with([
    'beside an image' => ['<img 123="x" src="images/a.png">', ['images/a.png']],
    'with an empty value' => ['<td 0="">x</td>', []],
    'with no value' => ['<p 7>hi</p>', []],
]);

it('finds relative image paths and swaps them in place, leaving everything else byte for byte', function (): void {
    $html = <<<'HTML'
        <html><head><style>.hero { background: url('images/bg.png'); } .icon { background: url(https://cdn.example.com/i.png); }</style></head>
        <body>
        <a href="{{web_version_url}}?a=1&amp;b={{email}}">View</a>
        <img src="images/a.png" alt="A">
        <img src='./images/a.png' alt="B" data-src="images/a.png">
        <img src=images/a.png alt=C>
        <img srcset="images/a.png 1x, https://cdn.example.com/w_400,h_300/b.png 2x" src="https://cdn.example.com/b.png" alt="D">
        <table><tr><td background="images/bg.png" style="background-image: url(&quot;images/bg.png&quot;)">x</td></tr></table>
        <img src="#top" alt=""><img src="data:image/gif;base64,R0lGOD" alt=""><img src="//cdn.example.com/c.png" alt="">
        </body></html>
        HTML;

    $urls = [
        'images/a.png' => 'https://assets.example.com/a.png',
        './images/a.png' => 'https://assets.example.com/a.png',
        'images/bg.png' => 'https://assets.example.com/bg.png',
    ];

    expect(ImageReferences::relative($html))->toEqualCanonicalizing(['images/a.png', './images/a.png', 'images/bg.png'])
        ->and(ImageReferences::rewrite($html, fn (string $reference): ?string => $urls[$reference] ?? null))->toBe(<<<'HTML'
            <html><head><style>.hero { background: url('https://assets.example.com/bg.png'); } .icon { background: url(https://cdn.example.com/i.png); }</style></head>
            <body>
            <a href="{{web_version_url}}?a=1&amp;b={{email}}">View</a>
            <img src="https://assets.example.com/a.png" alt="A">
            <img src='https://assets.example.com/a.png' alt="B" data-src="images/a.png">
            <img src=https://assets.example.com/a.png alt=C>
            <img srcset="https://assets.example.com/a.png 1x, https://cdn.example.com/w_400,h_300/b.png 2x" src="https://cdn.example.com/b.png" alt="D">
            <table><tr><td background="https://assets.example.com/bg.png" style="background-image: url(&quot;https://assets.example.com/bg.png&quot;)">x</td></tr></table>
            <img src="#top" alt=""><img src="data:image/gif;base64,R0lGOD" alt=""><img src="//cdn.example.com/c.png" alt="">
            </body></html>
            HTML)
        // An img without a src names no address to replace.
        ->and(ImageReferences::rewrite('<img alt="A">', fn (string $reference): string => 'https://assets.example.com/a.png'))->toBe('<img alt="A">')
        // The space a bare &quot needs to be read stays.
        ->and(ImageReferences::rewrite('<td style="background:url(&quot images/a.png &quot)">x</td>', fn (string $reference): ?string => $urls[$reference] ?? null))
        ->toBe('<td style="background:url(&quot https://assets.example.com/a.png &quot)">x</td>');
});
