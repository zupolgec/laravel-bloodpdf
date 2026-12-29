<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Spatie\LaravelPdf\Facades\Pdf;
use Symfony\Component\Process\Process;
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

    // Not toBe(): on failure it would print megabytes of difference.
    expect(inline($html) === str_replace(str_repeat('/* x */', 300000), str_repeat(' ', 300000), $html))->toBeTrue();
});

it('never embeds hidden files, however they are referenced', function (string $html) {
    File::ensureDirectoryExists(public_path('.hidden'));
    File::put(public_path('.hidden/site.css'), '.secret{}');
    Log::spy();

    try {
        expect(inline($html))->not->toContain('.secret{}');
    } finally {
        File::deleteDirectory(public_path('.hidden'));
    }

    Log::shouldHaveReceived('warning')->once();
})->with(['<link rel="stylesheet" href="/.hidden/site.css">', '<style>@import "/.hidden/site.css";</style>']);

it('recognises private files on every platform', function (string $path, bool $public) {
    expect(AssetInliner::isPublicAsset($path))->toBe($public);
})->with([
    ['/css/app.css', true], ['\\css\\app.css', true], ['/build/a.b.js', true],
    ['/.env', false], ['\\.hidden\\site.css', false], ['/a/.git/config', false],
    ['/index.php', false], ['\\index.PHP', false], ['/a.phar', false],
]);

it('stops circular imports', function () {
    config(['bloodpdf.allowed_hosts' => ['cdn.test']]);
    Http::fake(['cdn.test/a.css' => Http::response('@import "a.css";@import "a.css";@import "b.css";.a{}'), 'cdn.test/b.css' => Http::response('@import "a.css";.b{}')]);

    $html = inline('<link rel="stylesheet" href="https://cdn.test/a.css">');

    expect(substr_count($html, '.a{}'))->toBe(1)->and(substr_count($html, '.b{}'))->toBe(1);
});

it('limits what repeated assets add to the document', function () {
    config(['bloodpdf.max_assets_size' => 0.1, 'bloodpdf.allowed_hosts' => ['cdn.test']]);
    Http::fake(fn ($request) => Http::response(str_repeat('@import "'.(1 + (int) basename($request->url())).'.css";', 1000).'.a{}'));
    Log::spy();

    expect(strlen(inline('<link rel="stylesheet" href="https://cdn.test/1.css">')))->toBeLessThan(200_000);
    Log::shouldHaveReceived('warning')->once()->withArgs(fn ($message) => str_contains($message, 'max_assets_size'));
});

it('does not embed files over the size limit', function (string $src) {
    config(['bloodpdf.max_assets_size' => 0.01, 'bloodpdf.allowed_hosts' => ['cdn.test']]);
    $image = file_get_contents(public_path('img/dot.png')).str_repeat('x', 20_000);
    Http::fake(['*' => Http::response($image)]);
    File::put(public_path('big.png'), $image);
    Log::spy();

    try {
        expect(inline("<img src=\"{$src}\">"))->not->toContain('base64');
    } finally {
        File::delete(public_path('big.png'));
    }

    Log::shouldHaveReceived('warning')->once();
})->with(['/big.png', 'https://cdn.test/big.png']);

it('stops a download as soon as it is too large', function () {
    // A real server, because faked responses skip the transport.
    $port = random_int(20000, 60000);
    $router = tempnam(sys_get_temp_dir(), 'router');
    file_put_contents($router, '<?php for ($i = 0; $i < 200; $i++) { echo str_repeat("x", 100000); flush(); usleep(20000); }');
    $server = new Process([PHP_BINARY, '-S', "127.0.0.1:{$port}", $router]);
    config(['bloodpdf.max_assets_size' => 0.2, 'bloodpdf.allowed_hosts' => ['127.0.0.1']]);
    Log::spy();

    try {
        $server->start();
        $server->waitUntil(fn ($type, $output) => str_contains($output, 'started'));
        $start = microtime(true);
        inline("<img src=\"http://127.0.0.1:{$port}/a.png\">");
    } finally {
        $server->stop(0);
        unlink($router);
    }

    // The whole file takes at least four seconds.
    expect(microtime(true) - $start)->toBeLessThan(3);
    Log::shouldHaveReceived('warning')->once()->withArgs(fn ($message) => str_contains($message, 'max_assets_size'));
});

it('is not confused by attributes that mention other attributes', function () {
    config(['bloodpdf.strict' => true]);

    expect(inline('<img alt="some src=foo text" data-src="/no.png" src=/img/dot.png>'))
        ->toStartWith('<img alt="some src=foo text" data-src="/no.png" src="'.PIXEL);
});

it('embeds imports in every valid form', function (string $import) {
    expect(inline("<style>{$import}</style>"))->toContain('.imported')->not->toContain('@import');
})->with([
    '@import"/css/more.css";', "@import '/css/more.css'", '@import url(/css/more.css);', '@import url( "/css/more.css" ) print;',
    '@import url("/css/more.css?family=A:wght@400;700");', '@import url(/css/more.css?family=A:wght@400;700);',
]);

it('reports fonts that are only woff2, declared or not', function (string $src) {
    config(['bloodpdf.strict' => true]);

    expect(fn () => inline("<style>@font-face{font-family:X;src:{$src}}</style>"))->toThrow(BloodPdfException::class, 'WOFF2');
})->with(['url(/f.woff2)', 'url("/f.woff2?v=1")', 'local("X"),url(/f.woff2) format("woff2")', 'url(/font) format(woff2)', 'url(data:font/woff2;base64,AA==)']);

it('ignores css directives inside strings and urls', function (string $css) {
    config(['bloodpdf.strict' => true]);

    expect(inline("<style>{$css}</style>"))->toBe("<style>{$css}</style>");
})->with([
    'a::before{content:\'@import"/missing.css"\'}',
    'a::before{content:"url(/missing.png) \\" @import \'/missing.css\';"}',
    'a::before{content:"/* not a comment */"}',
    'a{background:url(data:image/png;base64,AA/*AA)}b{content:"*/"}',
]);

it('ignores css directives inside comments', function () {
    config(['bloodpdf.strict' => true]);

    expect(inline('<style>/* @import "/missing.css"; url(/missing.png) */a{}</style>'))->toContain('a{}')
        ->and(inline('<style>@import/**/"/css/more.css";</style>'))->toContain('.imported');
});

it('does not take a commented source for an alternative to woff2', function () {
    config(['bloodpdf.strict' => true]);

    expect(fn () => inline('<style>@font-face{font-family:X;src:url(/f.woff2) /* url(/img/dot.png) */}</style>'))->toThrow(BloodPdfException::class, 'WOFF2');
});

it('reports each problem once, even with many remote assets', function (string $body, int $status, int $warnings) {
    config(['bloodpdf.max_assets_size' => 1 / 1024, 'bloodpdf.allowed_hosts' => ['cdn.test']]);
    Http::fake(['*' => Http::response($body, $status)]);
    Log::spy();

    inline('<style>@import "https://cdn.test/1.css";@import "https://cdn.test/2.css";@import "https://cdn.test/3.css";</style>');

    Log::shouldHaveReceived('warning')->times($warnings);
})->with([[str_repeat('a', 5000), 200, 1], ['', 404, 2]]);
