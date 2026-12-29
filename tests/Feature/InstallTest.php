<?php

use Illuminate\Support\Facades\Http;
use Spatie\LaravelPdf\Facades\Pdf;
use Zupolgec\BloodPdf\Exceptions\BloodPdfException;
use Zupolgec\BloodPdf\Runtime;

function emptyInstallPath(): string
{
    $path = sys_get_temp_dir().'/bloodpdf-install-'.bin2hex(random_bytes(4));
    config(['bloodpdf.install_path' => $path]);

    return $path;
}

it('installs the official binary and is idempotent', function () {
    $path = emptyInstallPath();

    $this->artisan('bloodpdf:install')->assertSuccessful();
    $runtime = app(Runtime::class);
    expect($runtime->binary())->toStartWith($path)->and(is_executable($runtime->binary()))->toBeTrue();

    Http::preventStrayRequests();
    $this->artisan('bloodpdf:install')->expectsOutputToContain('already installed')->assertSuccessful();
});

it('refuses a download with the wrong checksum', function () {
    $path = emptyInstallPath();
    Http::fake(['github.com/*' => Http::response('tampered')]);

    $this->artisan('bloodpdf:install')->expectsOutputToContain('checksum')->assertFailed();

    expect(glob($path.'/*/*'))->toBe([]);
});

it('fails clearly when the download fails', function () {
    emptyInstallPath();
    Http::fake(['github.com/*' => Http::response('', 503)]);

    $this->artisan('bloodpdf:install')->expectsOutputToContain('503')->assertFailed();
});

it('never downloads anything while rendering', function () {
    emptyInstallPath();
    Http::fake();

    expect(fn () => Pdf::html('<p>Hi</p>')->generatePdfContent())
        ->toThrow(BloodPdfException::class, 'php artisan bloodpdf:install');
    Http::assertNothingSent();
});

it('names the platform it does not support', function () {
    expect(fn () => Runtime::platform('Darwin', 'x86_64'))->toThrow(BloodPdfException::class, 'darwin-x86_64')
        ->and(Runtime::platform('Linux', 'aarch64'))->toBe('linux-arm64')
        ->and(Runtime::platform('Windows', 'AMD64'))->toBe('windows-x86_64');
});
