<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Spatie\LaravelPdf\Facades\Pdf;
use Symfony\Component\Process\Process;
use Zupolgec\BloodPdf\Exceptions\BloodPdfException;
use Zupolgec\BloodPdf\Runtime;

function emptyInstallPath(): string
{
    $path = sys_get_temp_dir().'/bloodpdf-install-'.bin2hex(random_bytes(4));
    config(['bloodpdf.install_path' => $path]);

    return $path;
}

afterEach(function () {
    if (str_starts_with(config('bloodpdf.install_path'), sys_get_temp_dir().'/bloodpdf-install-')) {
        File::deleteDirectory(config('bloodpdf.install_path'));
    }
});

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

    expect(File::isDirectory($path) ? File::allFiles($path, true) : [])->toBe([]);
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

it('keeps the binaries of different platforms apart', function () {
    $path = emptyInstallPath();
    $runtime = app(Runtime::class);
    $other = Runtime::platform(PHP_OS_FAMILY, php_uname('m')) === 'linux-arm64' ? 'linux-x86_64' : 'linux-arm64';

    foreach (["{$path}/{$runtime->version()}", "{$path}/{$runtime->version()}/{$other}"] as $directory) {
        File::ensureDirectoryExists($directory);
        File::put("{$directory}/bloodpdf", 'for another machine');
        chmod("{$directory}/bloodpdf", 0755);
    }

    expect($runtime->isInstalled())->toBeFalse();
});

it('does not take a directory for the binary', function () {
    emptyInstallPath();
    $runtime = app(Runtime::class);
    File::ensureDirectoryExists($runtime->installedBinary());

    expect($runtime->isInstalled())->toBeFalse();
});

it('can be installed by several processes at the same time', function () {
    $path = emptyInstallPath();
    $code = 'require $argv[1]; while (microtime(true) < (float) $argv[3]); foreach (range(1, 200) as $i) { Zupolgec\BloodPdf\Runtime::ensureDirectory("$argv[2]/$i/a/b"); }';
    $start = microtime(true) + 0.7;
    $processes = array_map(function () use ($code, $path, $start) {
        $process = new Process([PHP_BINARY, '-r', $code, dirname(__DIR__, 2).'/vendor/autoload.php', $path, (string) $start]);
        $process->start();

        return $process;
    }, range(1, 6));

    foreach ($processes as $process) {
        expect($process->wait())->toBe(0, $process->getErrorOutput().$process->getOutput());
    }
});
