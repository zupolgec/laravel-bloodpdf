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
    /** Portrait sizes, except ledger, which is landscape by definition. */
    protected const FORMATS = [
        'letter' => [8.5, 11, 'in'],
        'legal' => [8.5, 14, 'in'],
        'tabloid' => [11, 17, 'in'],
        'ledger' => [17, 11, 'in'],
        'a0' => [841, 1189, 'mm'],
        'a1' => [594, 841, 'mm'],
        'a2' => [420, 594, 'mm'],
        'a3' => [297, 420, 'mm'],
        'a4' => [210, 297, 'mm'],
        'a5' => [148, 210, 'mm'],
        'a6' => [105, 148, 'mm'],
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

        if ($margins = $options->margins) {
            array_push($command, '--margin', implode(',', array_map(
                fn (string $side) => $margins[$side].$margins['unit'],
                ['top', 'right', 'bottom', 'left'],
            )));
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
     * The size goes through an @page rule because the command line only knows a
     * few formats, and Chrome rounds the paper up to whole points. Without a
     * size, the one of the document applies.
     *
     * @see https://github.com/ilyasakin/bloodpdf/issues/99
     * @see https://github.com/ilyasakin/bloodpdf/issues/100
     */
    protected function pageCss(PdfOptions $options): ?string
    {
        if (! $size = $this->pageSize($options)) {
            return null;
        }

        return '@page { size: '.implode(' ', array_map(fn (float $side) => ceil($side).'pt', $size)).' }';
    }

    protected function points(float $value, string $unit): float
    {
        $points = $value * match ($unit) {
            'px' => 72 / 96,
            'in' => 72,
            'cm' => 72 / 2.54,
            'mm' => 72 / 25.4,
            'pt' => 1,
            default => throw BloodPdfException::unsupportedOption("the [{$unit}] unit"),
        };

        return round($points, 6);
    }

    /** @return array{float, float}|null */
    protected function pageSize(PdfOptions $options): ?array
    {
        if ($options->paperSize) {
            ['width' => $width, 'height' => $height, 'unit' => $unit] = $options->paperSize;
        } elseif ($options->format || $options->orientation) {
            $format = strtolower($options->format ?? 'a4');
            [$width, $height, $unit] = static::FORMATS[$format] ?? throw BloodPdfException::unsupportedOption("the [{$format}] format");
        } else {
            return null;
        }

        $size = [$this->points($width, $unit), $this->points($height, $unit)];

        return strtolower((string) $options->orientation) === 'landscape' ? array_reverse($size) : $size;
    }
}
