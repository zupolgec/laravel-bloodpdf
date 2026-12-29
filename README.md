# Laravel BloodPDF

A [BloodPDF](https://github.com/ilyasakin/bloodpdf) driver for [Spatie Laravel PDF](https://spatie.be/docs/laravel-pdf). It turns Blade views into PDFs in milliseconds, without Node.js or Chrome.

```php
use Spatie\LaravelPdf\Facades\Pdf;

Pdf::view('invoice', ['invoice' => $invoice])
    ->driver('bloodpdf')
    ->format('a4')
    ->save('invoice.pdf');
```

- **Official binary.** `bloodpdf:install` downloads the release published by the BloodPDF author. There is no binary and no copy of the engine in this package.
- **Pinned and verified.** Each version of this package names one BloodPDF version and the SHA-256 of its files. A download that doesn't match is not installed.
- **No surprises at runtime.** Rendering never downloads the engine or a browser. If the binary is missing you get an error that tells you what to run.
- **Assets are embedded for you.** Stylesheets, images and fonts in your public folder just work. Other hosts are contacted only if you allow them.

## Install

Requires PHP 8.2+ and Laravel 12 or 13.

```sh
composer require zupolgec/laravel-bloodpdf
php artisan bloodpdf:install
```

Run `bloodpdf:install` in every deploy too: it does nothing when the right version is already there. The binary goes in `storage/bloodpdf`, in one folder per version and platform.

There are official binaries for Linux with glibc (x86-64 and ARM64), macOS on Apple silicon and Windows (x86-64). On other systems, such as Alpine, build BloodPDF yourself and set `BLOODPDF_BINARY` to its path.

To use BloodPDF for every PDF, set it as the default driver:

```dotenv
LARAVEL_PDF_DRIVER=bloodpdf
```

## Stylesheets, images and fonts

BloodPDF doesn't read files or the network, so this package puts everything inside the HTML first. Files in the public folder need no setup. That includes `<link rel="stylesheet">` (Vite builds too), `<img>`, `@import`, `@font-face` and CSS backgrounds.

To load assets from other hosts, publish the configuration and list them:

```sh
php artisan vendor:publish --tag=bloodpdf-config
```

```php
'allowed_hosts' => ['cdn.example.com', '*.my-bucket.example.com'],
```

Redirects are not followed. When something can't be embedded you get a warning in the log. Set `BLOODPDF_STRICT=true` to get an exception instead.

A document can embed up to 50 MB of assets, including everything it downloads. Change it with `max_assets_size` in the configuration.

Fonts must be available as WOFF, TTF or OTF. BloodPDF can't decode WOFF2 on its own, so add one of those next to it.

## What it can't do

- **JavaScript** doesn't run. Draw charts as SVG in Blade.
- **`scale()`, `pageRanges()` and `tagged()`** throw an exception, because the engine has no such options.
- **`waitUntilReady()`** and `withBrowsershot()` only apply to browser drivers.

BloodPDF supports a large part of CSS but it isn't a browser. Compare your documents before you switch. You can choose the driver for each PDF, so you can move one template at a time.

## Security

BloodPDF is a separate program and receives the HTML you pass to it. Only files in the public folder can be embedded, and never PHP or hidden files. If users can write part of your HTML, keep `allowed_hosts` as short as possible.

## Development

```sh
composer install
composer test   # needs Poppler (pdftotext, pdfinfo, pdfimages)
```

The tests run on Linux and macOS. Windows is not tested yet.

`php bin/update-runtime.php` moves the package to the latest BloodPDF release. A daily workflow does the same, runs the tests and opens a pull request.

## License

[MIT](LICENSE). BloodPDF is © İlyas Akın, also under the MIT license. This package is not affiliated with it.
