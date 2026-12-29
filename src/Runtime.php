<?php

namespace Zupolgec\BloodPdf;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use PharData;
use Zupolgec\BloodPdf\Exceptions\BloodPdfException;

/**
 * The official BloodPDF binary: which version we use, where it is, how to get it.
 */
class Runtime
{
    protected const RELEASES = 'https://github.com/ilyasakin/bloodpdf/releases/download';

    /** @var array{version: string, assets: array<string, array{file: string, sha256: string}>} */
    protected array $manifest;

    public function __construct()
    {
        $this->manifest = json_decode(File::get(__DIR__.'/../resources/runtime.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    public function version(): string
    {
        return $this->manifest['version'];
    }

    public function binary(): string
    {
        $binary = config('bloodpdf.binary') ?: $this->installedBinary();

        if (! is_file($binary) || ! is_executable($binary)) {
            throw BloodPdfException::notInstalled($binary);
        }

        return $binary;
    }

    public function isInstalled(): bool
    {
        return is_file($this->installedBinary()) && is_executable($this->installedBinary());
    }

    /** One folder per version and platform, because servers may share the storage folder. */
    public function installedBinary(): string
    {
        $platform = static::platform(PHP_OS_FAMILY, php_uname('m'));

        return config('bloodpdf.install_path')."/{$this->version()}/{$platform}/{$this->binaryName()}";
    }

    public function install(): void
    {
        $platform = static::platform(PHP_OS_FAMILY, php_uname('m'));
        $asset = $this->manifest['assets'][$platform] ?? throw BloodPdfException::unsupportedPlatform($platform);

        $archive = $this->download($asset);
        $target = dirname($this->installedBinary());
        $staging = config('bloodpdf.install_path').'/.install-'.bin2hex(random_bytes(6));

        static::ensureDirectory($staging);

        try {
            File::put("{$staging}/{$asset['file']}", $archive);
            (new PharData("{$staging}/{$asset['file']}"))->extractTo($staging, $this->binaryName());
            File::chmod("{$staging}/{$this->binaryName()}", 0755);

            // A rename is atomic, so a PDF being rendered never sees half a binary.
            static::ensureDirectory($target);
            File::move("{$staging}/{$this->binaryName()}", $this->installedBinary());
        } finally {
            File::deleteDirectory($staging);
        }
    }

    /** Unlike File::ensureDirectoryExists(), it copes with another process creating it meanwhile. */
    public static function ensureDirectory(string $path): void
    {
        for ($attempt = 1; ! is_dir($path); $attempt++) {
            if (! @mkdir($path, 0755, true) && ! is_dir($path) && $attempt === 5) {
                throw BloodPdfException::directoryNotCreated($path);
            }

            clearstatcache(true, $path);
        }
    }

    public static function platform(string $osFamily, string $machine): string
    {
        $architecture = match (strtolower($machine)) {
            'arm64', 'aarch64' => 'arm64',
            'x86_64', 'amd64' => 'x86_64',
            default => strtolower($machine),
        };
        $platform = strtolower($osFamily).'-'.$architecture;

        if (! in_array($platform, ['darwin-arm64', 'linux-arm64', 'linux-x86_64', 'windows-x86_64'], true)) {
            throw BloodPdfException::unsupportedPlatform($platform);
        }

        return $platform;
    }

    /** @param array{file: string, sha256: string} $asset */
    protected function download(array $asset): string
    {
        $url = static::RELEASES."/v{$this->version()}/{$asset['file']}";

        try {
            $response = Http::timeout(120)->get($url);
        } catch (ConnectionException $exception) {
            throw BloodPdfException::downloadFailed($url, $exception->getMessage());
        }

        if (! $response->successful()) {
            throw BloodPdfException::downloadFailed($url, "HTTP {$response->status()}");
        }

        $checksum = hash('sha256', $response->body());

        if (! hash_equals($asset['sha256'], $checksum)) {
            throw BloodPdfException::wrongChecksum($asset['file'], $asset['sha256'], $checksum);
        }

        return $response->body();
    }

    protected function binaryName(): string
    {
        return PHP_OS_FAMILY === 'Windows' ? 'bloodpdf.exe' : 'bloodpdf';
    }
}
