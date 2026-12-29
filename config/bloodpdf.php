<?php

return [
    /*
     * Path to a BloodPDF binary you manage yourself. Leave null to use the one
     * installed by `php artisan bloodpdf:install`.
     */
    'binary' => env('BLOODPDF_BINARY'),

    /*
     * Where `php artisan bloodpdf:install` puts the binary.
     */
    'install_path' => env('BLOODPDF_INSTALL_PATH', storage_path('bloodpdf')),

    /*
     * Seconds before rendering is stopped.
     */
    'timeout' => env('BLOODPDF_TIMEOUT', 60),

    /*
     * Images, stylesheets and fonts in the public folder are always embedded.
     * List here the other hosts they may be downloaded from, for example
     * 'cdn.example.com' or '*.example.com'. Anything else is never contacted.
     */
    'allowed_hosts' => [],

    /*
     * Seconds before the download of a single asset is stopped.
     */
    'asset_timeout' => 15,

    /*
     * Megabytes of assets a single document can embed. An asset used more than
     * once counts every time. What goes over the limit is left out.
     */
    'max_assets_size' => 50,

    /*
     * Throw an exception when an asset can't be embedded, instead of writing
     * a warning to the log and rendering without it.
     */
    'strict' => env('BLOODPDF_STRICT', false),
];
