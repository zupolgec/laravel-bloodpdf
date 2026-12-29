<?php

namespace Zupolgec\BloodPdf\Tests;

use Orchestra\Testbench\TestCase as Orchestra;
use Spatie\LaravelPdf\PdfFactory;
use Spatie\LaravelPdf\PdfServiceProvider;
use Symfony\Component\Process\Process;
use Zupolgec\BloodPdf\BloodPdfServiceProvider;

abstract class TestCase extends Orchestra
{
    protected function setUp(): void
    {
        parent::setUp();

        PdfFactory::resetDefaultBuilder();
    }

    protected function getPackageProviders($app): array
    {
        return [PdfServiceProvider::class, BloodPdfServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.url', 'https://app.test');
        $app['config']->set('laravel-pdf.driver', 'bloodpdf');
        $app['config']->set('bloodpdf.install_path', dirname(__DIR__).'/build/runtime');
        $app->usePublicPath(__DIR__.'/fixtures/public');
    }

    /** The official binary, downloaded once per version and kept in build/. */
    public function installRuntime(): void
    {
        $this->artisan('bloodpdf:install')->assertSuccessful();
    }

    /** Runs a Poppler tool on the PDF. */
    public function poppler(string $pdf, string $tool, string ...$arguments): string
    {
        $path = tempnam(sys_get_temp_dir(), 'bloodpdf-test');
        file_put_contents($path, $pdf);

        try {
            return (new Process([$tool, ...array_map(fn ($argument) => $argument === '{pdf}' ? $path : $argument, $arguments)]))->mustRun()->getOutput();
        } finally {
            unlink($path);
        }
    }
}
