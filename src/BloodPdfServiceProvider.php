<?php

namespace Zupolgec\BloodPdf;

use Illuminate\Support\ServiceProvider;
use Spatie\LaravelPdf\Drivers\PdfDriver;
use Zupolgec\BloodPdf\Commands\InstallCommand;

class BloodPdfServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/bloodpdf.php', 'bloodpdf');

        $this->app->singleton('laravel-pdf.driver.bloodpdf', BloodPdfDriver::class);
    }

    public function boot(): void
    {
        // Laravel PDF only knows its own drivers by name when picking the default.
        if (config('laravel-pdf.driver') === 'bloodpdf') {
            $this->app->singleton(PdfDriver::class, fn () => $this->app->make('laravel-pdf.driver.bloodpdf'));
        }

        if ($this->app->runningInConsole()) {
            $this->commands([InstallCommand::class]);
            $this->publishes([__DIR__.'/../config/bloodpdf.php' => config_path('bloodpdf.php')], 'bloodpdf-config');
        }
    }
}
