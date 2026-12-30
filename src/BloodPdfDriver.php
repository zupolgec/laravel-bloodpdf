<?php

namespace Zupolgec\BloodPdf;

use Illuminate\Support\Facades\File;
use Spatie\LaravelPdf\Drivers\PdfDriver;
use Spatie\LaravelPdf\PdfOptions;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use Zupolgec\BloodPdf\Exceptions\BloodPdfException;

class BloodPdfDriver implements PdfDriver
{
    /** Portrait sizes as CSS lengths, except ledger, which is landscape by definition. */
    protected const FORMATS = [
        'letter' => ['8.5in', '11in'],
        'legal' => ['8.5in', '14in'],
        'tabloid' => ['11in', '17in'],
        'ledger' => ['17in', '11in'],
        'a0' => ['841mm', '1189mm'],
        'a1' => ['594mm', '841mm'],
        'a2' => ['420mm', '594mm'],
        'a3' => ['297mm', '420mm'],
        'a4' => ['210mm', '297mm'],
        'a5' => ['148mm', '210mm'],
        'a6' => ['105mm', '148mm'],
    ];

    public function __construct(protected Runtime $runtime) {}

    public function generatePdf(string $html, ?string $headerHtml, ?string $footerHtml, PdfOptions $options): string
    {
        $this->ensureSupported($options);

        $binary = $this->runtime->binary();
        $inliner = app(AssetInliner::class);
        $directory = sys_get_temp_dir().'/laravel-bloodpdf-'.bin2hex(random_bytes(8));
        $command = [$binary, '--stdin', '-o', '-'];

        if ($options->scale !== null) {
            array_push($command, '--scale', (string) $options->scale);
        }

        if ($options->tagged) {
            $command[] = '--tagged';
        }

        File::makeDirectory($directory, 0700);

        try {
            $files = [
                '--css' => $this->pageCss($options),
                '--header-template' => $headerHtml ? $inliner->inline($headerHtml) : null,
                '--footer-template' => $footerHtml ? $inliner->inline($footerHtml) : null,
            ];

            foreach (array_filter($files) as $option => $contents) {
                $path = $directory.'/'.trim($option, '-');
                File::put($path, $contents);
                array_push($command, $option, $path);
            }

            return $this->run(new Process($command, input: $inliner->inline($html), timeout: (float) config('bloodpdf.timeout')));
        } finally {
            File::deleteDirectory($directory);
        }
    }

    public function savePdf(string $html, ?string $headerHtml, ?string $footerHtml, PdfOptions $options, string $path): void
    {
        File::put($path, $this->generatePdf($html, $headerHtml, $footerHtml, $options));
    }

    protected function run(Process $process): string
    {
        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            throw BloodPdfException::renderFailed("it took longer than {$process->getTimeout()} seconds.");
        }

        if (! $process->isSuccessful() || ! str_starts_with($process->getOutput(), '%PDF-')) {
            throw BloodPdfException::renderFailed(trim($process->getErrorOutput()) ?: "exit code {$process->getExitCode()}.");
        }

        return $process->getOutput();
    }

    protected function ensureSupported(PdfOptions $options): void
    {
        $unsupported = array_keys(array_filter([
            'page ranges' => $options->pageRanges !== null,
        ]));

        if ($unsupported !== []) {
            throw BloodPdfException::unsupportedOption(implode(', ', $unsupported));
        }
    }

    /**
     * Size and margins go through an @page rule because the command line only
     * knows a few formats. Without options, the rules of the document apply.
     */
    protected function pageCss(PdfOptions $options): ?string
    {
        $rules = [];

        if ($size = $this->pageSize($options)) {
            $rules[] = 'size: '.implode(' ', $size);
        }

        if ($margins = $options->margins) {
            $rules[] = 'margin: '.implode(' ', array_map(
                fn (string $side) => $margins[$side].$margins['unit'],
                ['top', 'right', 'bottom', 'left'],
            ));
        }

        return $rules === [] ? null : '@page { '.implode('; ', $rules).' }';
    }

    /** @return array{string, string}|null */
    protected function pageSize(PdfOptions $options): ?array
    {
        if ($options->paperSize) {
            ['width' => $width, 'height' => $height, 'unit' => $unit] = $options->paperSize;
            $size = [$width.$unit, $height.$unit];
        } elseif ($options->format || $options->orientation) {
            $format = strtolower($options->format ?? 'a4');
            $size = static::FORMATS[$format] ?? throw BloodPdfException::unsupportedOption("the [{$format}] format");
        } else {
            return null;
        }

        return strtolower((string) $options->orientation) === 'landscape' ? array_reverse($size) : $size;
    }
}
