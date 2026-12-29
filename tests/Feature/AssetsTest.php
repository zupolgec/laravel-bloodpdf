<?php

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Spatie\LaravelPdf\Facades\Pdf;
use Zupolgec\BloodPdf\AssetInliner;
use Zupolgec\BloodPdf\Exceptions\BloodPdfException;

const PIXEL = 'data:image/png;base64,';

function inline(string $html): string
{
    return app(AssetInliner::class)->inline($html);
}

it('embeds images from the public folder', function (string $src) {
    expect(inline("<img alt=\"a\" src=\"{$src}\" class=\"b\">"))->toStartWith('<img alt="a" src="'.PIXEL)->toEndWith('" class="b">');
})->with(['/img/dot.png', 'img/dot.png', 'https://app.test/img/dot.png?v=1', '//app.test/img/dot.png', '/img/dot%2Epng']);

it('embeds stylesheets with their fonts and imports', function () {
    $html = inline('<link rel="stylesheet" media="print" href="/css/app.css">');

    expect($html)->toStartWith('<style media="print">')
        ->toContain('.imported')
        ->toContain('url('.PIXEL)
        ->not->toContain('<link')->not->toContain('@import');
});

it('embeds urls in style blocks and attributes', function () {
    $html = inline("<style>a{background:url('/img/dot.png')}</style><div style=\"background:url(/img/dot.png)\"></div>");

    expect(substr_count($html, PIXEL))->toBe(2)->and($html)->not->toContain('/img/dot.png');
});

it('leaves scripts, comments, data uris and fragments alone', function () {
    $html = '<script>var a = \'<img src="/img/dot.png">\'</script><!-- <img src="/img/dot.png"> --><img src="data:image/gif;base64,AA=="><svg><use href="#a"/><rect fill="url(#g)"/></svg>';

    expect(inline($html))->toBe($html);
});

it('never reads outside the public folder', function (string $src) {
    Log::spy();

    expect(inline("<img src=\"{$src}\">"))->not->toContain('base64');
    Log::shouldHaveReceived('warning')->once();
})->with(['/../secret.txt', '/%2e%2e/secret.txt', 'file:///etc/passwd', '/img/../../secret.txt', 'php://filter/resource=/etc/passwd', '/index.php']);

it('does not contact hosts that are not allowed', function () {
    Http::fake();
    Log::spy();

    inline('<img src="https://169.254.169.254/latest"><img src="https://evil.test/a.png">');

    Http::assertNothingSent();
    Log::shouldHaveReceived('warning')->twice();
});

it('embeds images from allowed hosts, once each', function () {
    config(['bloodpdf.allowed_hosts' => ['cdn.test', '*.photos.test']]);
    Http::fake(['*' => Http::response(file_get_contents(public_path('img/dot.png')))]);

    $html = inline('<img src="https://cdn.test/a.png?x=1&amp;y=2"><img src="https://cdn.test/a.png?x=1&amp;y=2"><img src="https://eu.photos.test/b.png">');

    expect(substr_count($html, PIXEL))->toBe(3);
    Http::assertSentCount(2);
    Http::assertSent(fn ($request) => $request->url() === 'https://cdn.test/a.png?x=1&y=2');
});

it('does not follow redirects', function () {
    config(['bloodpdf.allowed_hosts' => ['cdn.test']]);
    Http::fake(['cdn.test/*' => Http::response('', 302, ['Location' => 'http://169.254.169.254/'])]);
    Log::spy();

    expect(inline('<img src="https://cdn.test/a.png">'))->not->toContain('base64');
    Http::assertSentCount(1);
});

it('can fail on missing assets', function () {
    config(['bloodpdf.strict' => true]);

    expect(fn () => inline('<img src="/img/missing.png">'))->toThrow(BloodPdfException::class, '/img/missing.png');
});

it('shows embedded images in the pdf', function () {
    $this->installRuntime();
    $pdf = Pdf::html('<img src="/img/dot.png" width="50" height="50">')->headerHtml('<img src="/img/dot.png" width="20" height="20">')->margins(20, 20, 20, 20)->generatePdfContent();

    expect(substr_count($this->poppler($pdf, 'pdfimages', '-list', '{pdf}'), 'image'))->toBeGreaterThanOrEqual(1);
});

it('embeds only font formats the engine can read', function () {
    file_put_contents(public_path('f.woff'), 'wOFFfake');
    Log::spy();

    try {
        $html = inline('<style>@font-face{font-family:A;src:url(/f.woff2) format("woff2"),url(/f.woff) format("woff")}@font-face{font-family:B;src:url(/f.woff2) format("woff2")}</style>');
    } finally {
        unlink(public_path('f.woff'));
    }

    expect($html)->toContain('url(data:font/woff;base64,')->and(substr_count($html, 'woff2'))->toBe(2);
    Log::shouldHaveReceived('warning')->once()->withArgs(fn ($message) => str_contains($message, 'WOFF2'));
});

it('copes with documents that already embed large images', function () {
    $html = '<style>a{}'.str_repeat('/* x */', 300000).'</style><img src="data:image/png;base64,'.str_repeat('A', 8_000_000).'"><p>end</p>';

    expect(inline($html))->toBe($html);
});
