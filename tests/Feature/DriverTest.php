<?php

use Illuminate\Support\Facades\Storage;
use Spatie\LaravelPdf\Facades\Pdf;
use Zupolgec\BloodPdf\Exceptions\BloodPdfException;

beforeEach(fn () => $this->installRuntime());

function content($builder): string
{
    return $builder->generatePdfContent();
}

it('renders html to a pdf', function () {
    $pdf = content(Pdf::html('<h1>Perché no?</h1>'));

    expect($pdf)->toStartWith('%PDF-')
        ->and($this->poppler($pdf, 'pdftotext', '{pdf}', '-'))->toContain('Perché no?');
});

it('is available by name when another driver is the default', function () {
    config(['laravel-pdf.driver' => 'dompdf']);

    expect(content(Pdf::html('<p>Hi</p>')->driver('bloodpdf')))->toStartWith('%PDF-');
});

it('saves to a disk', function () {
    Storage::fake('local');

    Pdf::html('<p>Hi</p>')->disk('local')->save('a/b.pdf');

    expect(Storage::disk('local')->get('a/b.pdf'))->toStartWith('%PDF-');
});

it('sets the page size', function (Closure $configure, string $size) {
    $info = $this->poppler(content($configure(Pdf::html('<p>Hi</p>'))), 'pdfinfo', '{pdf}');
    preg_match('/Page size:\s+([\d.]+) x ([\d.]+)/', $info, $match);

    expect(round($match[1]).'x'.round($match[2]))->toBe($size);
})->with([
    'default' => [fn ($pdf) => $pdf, '596x842'],
    'landscape' => [fn ($pdf) => $pdf->landscape(), '842x596'],
    'a4 landscape' => [fn ($pdf) => $pdf->format('a4')->landscape(), '842x596'],
    'a4' => [fn ($pdf) => $pdf->format('a4'), '596x842'],
    'a6' => [fn ($pdf) => $pdf->format('a6'), '298x420'],
    'tabloid' => [fn ($pdf) => $pdf->format('Tabloid'), '792x1224'],
    'ledger' => [fn ($pdf) => $pdf->format('ledger'), '1224x792'],
    'custom' => [fn ($pdf) => $pdf->paperSize(4, 2, 'in'), '288x144'],
    'custom landscape' => [fn ($pdf) => $pdf->paperSize(2, 4, 'in')->landscape(), '288x144'],
    'landscape turns a wide paper upright' => [fn ($pdf) => $pdf->paperSize(4, 2, 'in')->landscape(), '144x288'],
    'pixels' => [fn ($pdf) => $pdf->paperSize(400, 300, 'px'), '300x225'],
    'millimeters' => [fn ($pdf) => $pdf->paperSize(57.5, 120.25), '163x341'],
]);

it('prefers the chosen size to the one of the document, but keeps its orientation like Chrome', function (string $size, string $expected) {
    $info = $this->poppler(content(Pdf::html("<style>@page { size: {$size} }</style><p>Hi</p>")->format('a5')), 'pdfinfo', '{pdf}');

    expect($info)->toMatch("/Page size:\s+{$expected} /");
})->with([['50mm 100mm', '420 x 595\.92'], ['100mm 50mm', '595\.92 x 420']]);

it('fits as much as Chrome on a landscape page', function (float $height, int $pages) {
    $html = "<!DOCTYPE html><style>body, p { margin: 0 } div { height: {$height}px } p { height: 10px; break-inside: avoid }</style><div></div><p></p>";

    expect($this->poppler(content(Pdf::html($html)->format('a4')->landscape()->margins(0, 0, 0, 0)), 'pdfinfo', '{pdf}'))->toMatch("/Pages:\s+{$pages}\n/");
})->with([[784.9, 1], [785.9, 2]]);

it('reports a format the engine does not know', function () {
    expect(fn () => content(Pdf::html('<p>Hi</p>')->format('b5')))->toThrow(BloodPdfException::class, 'b5');
});

it('keeps the page rules of the document when no option is set', function () {
    $info = $this->poppler(content(Pdf::html('<style>@page { size: 100mm 50mm }</style><p>Hi</p>')), 'pdfinfo', '{pdf}');

    expect($info)->toMatch('/Page size:\s+282\.96 x 142\.08/');
});

it('applies margins, unless the document sets its own like in Chrome', function (string $css, string $position) {
    $pdf = content(Pdf::html("<style>{$css} body, p { margin: 0 }</style><p>Hi</p>")->margins(1, 1, 1, 2, 'in'));

    expect($this->poppler($pdf, 'pdftotext', '-bbox', '{pdf}', '-'))->toMatch($position);
})->with([
    ['', '/xMin="14[34]\.\d+" yMin="7\d\.\d+"/'],
    ['@page { margin: 3in }', '/xMin="21[56]\.\d+" yMin="21\d\.\d+"/'],
]);

it('truncates margins to whole points like Chrome', function (float $centimeters, float $left) {
    $pdf = content(Pdf::html('<style>body, p { margin: 0 }</style><p>Hi</p>')->margins($centimeters, $centimeters, $centimeters, $centimeters, 'cm'));

    preg_match('/<word xMin="([\d.]+)"/', $this->poppler($pdf, 'pdftotext', '-bbox', '{pdf}', '-'), $match);

    expect((float) $match[1])->toEqualWithDelta($left, 0.01);
})->with([[1, 27.75], [1.5, 42], [2, 56.25], [2.54, 72]]);

it('prints header and footer with page numbers', function () {
    $pdf = content(Pdf::html('<p>One</p><p style="break-before: page">Two</p>')
        ->headerHtml('<div style="font-size: 10px">Top</div>')
        ->footerHtml('<div style="font-size: 10px">Page <span class="pageNumber"></span> of <span class="totalPages"></span></div>')
        ->margins(20, 20, 20, 20));

    expect($this->poppler($pdf, 'pdftotext', '-f', '2', '-l', '2', '{pdf}', '-'))
        ->toContain('Top')->toContain('Two')->toContain('Page 2 of 2');
});

it('handles documents larger than a pipe buffer', function () {
    $pdf = content(Pdf::html(str_repeat('<p>Lorem ipsum dolor sit amet</p>', 20000)));

    expect($pdf)->toStartWith('%PDF-');
});

it('refuses options the engine cannot honour', function (Closure $configure, string $option) {
    expect(fn () => content($configure(Pdf::html('<p>Hi</p>'))))->toThrow(BloodPdfException::class, $option);
})->with([
    [fn ($pdf) => $pdf->pageRanges('1-2'), 'page ranges'],
]);

it('scales the content but not the page and its margins', function () {
    $html = '<style>body { margin: 0 } div { width: 200pt; height: 100pt } span { font-size: 100pt; line-height: 1 }</style><div><span>H</span></div>';
    $word = function ($builder): array {
        $pdf = content($builder->paperSize(400, 400, 'pt')->margins(50, 50, 50, 50, 'pt'));
        preg_match('/<page width="([\d.]+)".*?<word xMin="([\d.]+)" yMin="[-\d.]+" xMax="([\d.]+)"/s', $this->poppler($pdf, 'pdftotext', '-bbox', '{pdf}', '-'), $match);

        return ['page' => (float) $match[1], 'left' => (float) $match[2], 'width' => $match[3] - $match[2]];
    };

    $normal = $word(Pdf::html($html));
    $scaled = $word(Pdf::html($html)->scale(0.5));

    expect($scaled['page'])->toBe($normal['page'])
        ->and($scaled['left'])->toEqualWithDelta($normal['left'], 0.5)
        ->and($scaled['width'])->toEqualWithDelta($normal['width'] / 2, 0.5);
});

it('reports a scale the engine refuses', function () {
    expect(fn () => content(Pdf::html('<p>Hi</p>')->scale(5)))->toThrow(BloodPdfException::class);
});

it('adds the structure tags', function () {
    expect($this->poppler(content(Pdf::html('<p>Hi</p>')), 'pdfinfo', '{pdf}'))->toMatch('/Tagged:\s+no/')
        ->and($this->poppler(content(Pdf::html('<p>Hi</p>')->tagged()), 'pdfinfo', '{pdf}'))->toMatch('/Tagged:\s+yes/');
});

// The daily update relies on the tests below: both broke in BloodPDF 1.5.0.
it('prints positioned content in headers and footers', function () {
    $pdf = content(Pdf::html('<p>Body</p>')
        ->headerHtml('<div style="position: absolute; top: 5mm; right: 1cm">Top</div>')
        ->footerHtml('<div style="position: absolute; bottom: 5mm; left: 1cm">Bottom</div>')
        ->margins(20, 20, 20, 20));

    expect($this->poppler($pdf, 'pdftotext', '{pdf}', '-'))->toContain('Top')->toContain('Bottom');
});

it('starts a new page at a table row that asks for it', function () {
    $pdf = content(Pdf::html('<table><tbody><tr><td>One</td></tr></tbody><tbody><tr style="break-before: page"></tr><tr><td>Two</td></tr></tbody></table>'));

    expect($this->poppler($pdf, 'pdfinfo', '{pdf}'))->toMatch('/Pages:\s+2/');
});

it('leaves no temporary files behind', function () {
    $before = glob(sys_get_temp_dir().'/laravel-bloodpdf-*');
    content(Pdf::html('<p>Hi</p>')->headerHtml('<p>H</p>'));

    expect(glob(sys_get_temp_dir().'/laravel-bloodpdf-*'))->toBe($before);
});

it('reports what the engine printed when it fails', function () {
    $binary = tempnam(sys_get_temp_dir(), 'fake');
    file_put_contents($binary, "#!/bin/sh\necho 'boom' >&2\nexit 3\n");
    chmod($binary, 0755);
    config(['bloodpdf.binary' => $binary]);

    try {
        expect(fn () => content(Pdf::html('<p>Hi</p>')))->toThrow(BloodPdfException::class, 'boom');
    } finally {
        unlink($binary);
    }
});
