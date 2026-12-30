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
    public function __construct(protected Runtime $runtime) {}

    public function generatePdf(string $html, ?string $headerHtml, ?string $footerHtml, PdfOptions $options): string
    {
        $this->ensureSupported($options);

        $binary = $this->runtime->binary();
        $inliner = app(AssetInliner::class);
        $directory = sys_get_temp_dir().'/laravel-bloodpdf-'.bin2hex(random_bytes(8));
        $command = [$binary, '--stdin', '-o', '-', ...$this->pageSize($options)];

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
     * Without a size, the one of the document applies.
     *
     * @return list<string>
     */
    protected function pageSize(PdfOptions $options): array
    {
        $landscape = strtolower((string) $options->orientation) === 'landscape';

        if ($options->paperSize) {
            ['width' => $width, 'height' => $height, 'unit' => $unit] = $options->paperSize;

            // Chrome always swaps the sides, --landscape only when the paper is upright.
            $size = $landscape ? "{$height}{$unit},{$width}{$unit}" : "{$width}{$unit},{$height}{$unit}";

            return ['--page-size', $size, '--no-prefer-css-page-size'];
        }

        if ($options->format || $options->orientation) {
            return ['--page-size', $options->format ?? 'a4', '--no-prefer-css-page-size', ...($landscape ? ['--landscape'] : [])];
        }

        return [];
    }
}
