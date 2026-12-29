<?php

namespace Zupolgec\BloodPdf\Exceptions;

use RuntimeException;

class BloodPdfException extends RuntimeException
{
    public static function notInstalled(string $path): self
    {
        return new self("BloodPDF is not installed at [{$path}]. Run `php artisan bloodpdf:install`.");
    }

    public static function unsupportedPlatform(string $platform): self
    {
        return new self("There is no official BloodPDF binary for [{$platform}]. Build one and set BLOODPDF_BINARY.");
    }

    public static function unsupportedOption(string $option): self
    {
        return new self("BloodPDF does not support {$option}. Use another driver for this document.");
    }

    public static function downloadFailed(string $url, string $reason): self
    {
        return new self("Could not download [{$url}]: {$reason}.");
    }

    public static function directoryNotCreated(string $path): self
    {
        return new self("Could not create the folder [{$path}]. Check that it is writable.");
    }

    public static function wrongChecksum(string $file, string $expected, string $actual): self
    {
        return new self("The checksum of [{$file}] is wrong, nothing was installed. Expected {$expected}, got {$actual}.");
    }

    public static function renderFailed(string $reason): self
    {
        return new self("BloodPDF could not render the document: {$reason}");
    }

    public static function assetNotEmbedded(string $url, string $reason): self
    {
        return new self("Could not embed [{$url}] in the PDF: {$reason}.");
    }
}
