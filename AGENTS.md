# Laravel BloodPDF

A driver for `spatie/laravel-pdf` that runs the official BloodPDF binary.

- Keep it thin: Laravel PDF owns the public API (formats, margins, saving, queues, fakes).
- Never bundle binaries or a copy of the engine. `resources/runtime.json` pins one release and its SHA-256; change it only with `php bin/update-runtime.php`.
- Never download the engine or a browser while rendering. Only `bloodpdf:install` downloads it.
- `AssetInliner` handles untrusted input: only the public folder and `allowed_hosts`, no redirects, no PHP or hidden files, no circular imports, `max_assets_size` for the whole document. Every change there needs a test.
- The CLI (1.4.0) has no scale, page ranges or tagged output: throw instead of ignoring them. Check `bloodpdf --help` on every new release.
- The CLI prints no warnings about missing glyphs or images.
- Tests run the real binary and need Poppler. No mocks except for HTTP failures.
- In the update workflow only the job without write access runs the new binary. Keep it that way.
