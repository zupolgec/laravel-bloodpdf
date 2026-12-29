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
    'default' => [fn ($pdf) => $pdf, '595x842'],
    'landscape' => [fn ($pdf) => $pdf->landscape(), '842x595'],
    'a4 landscape' => [fn ($pdf) => $pdf->format('a4')->landscape(), '842x595'],
    'a6' => [fn ($pdf) => $pdf->format('a6'), '298x420'],
    'tabloid' => [fn ($pdf) => $pdf->format('Tabloid'), '792x1224'],
    'ledger' => [fn ($pdf) => $pdf->format('ledger'), '1224x792'],
    'custom' => [fn ($pdf) => $pdf->paperSize(4, 2, 'in'), '288x144'],
    'custom landscape' => [fn ($pdf) => $pdf->paperSize(2, 4, 'in')->landscape(), '288x144'],
]);

it('keeps the page rules of the document when no option is set', function () {
    $info = $this->poppler(content(Pdf::html('<style>@page { size: 100mm 50mm }</style><p>Hi</p>')), 'pdfinfo', '{pdf}');

    expect($info)->toMatch('/Page size:\s+283\.\d+ x 141\.\d+/');
});

it('applies margins over the ones in the document', function () {
    $pdf = content(Pdf::html('<style>@page { margin: 0 } body, p { margin: 0 }</style><p>Hi</p>')->margins(1, 1, 1, 2, 'in'));

    expect($this->poppler($pdf, 'pdftotext', '-bbox', '{pdf}', '-'))->toMatch('/xMin="14[34]\.\d+" yMin="7\d\.\d+"/');
});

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
    [fn ($pdf) => $pdf->scale(0.9), 'scale'],
    [fn ($pdf) => $pdf->pageRanges('1-2'), 'page ranges'],
    [fn ($pdf) => $pdf->tagged(), 'tagged'],
]);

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
