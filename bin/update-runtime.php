<?php

/*
 * Points resources/runtime.json to the latest BloodPDF release. Checksums come
 * from the files themselves and must match the ones published with the release.
 */

$get = function (string $url): string {
    $token = getenv('GITHUB_TOKEN');
    $headers = ['User-Agent: laravel-bloodpdf'];

    if ($token && str_starts_with($url, 'https://api.github.com/')) {
        $headers[] = "Authorization: Bearer {$token}";
    }

    $body = file_get_contents($url, false, stream_context_create(['http' => ['header' => $headers, 'timeout' => 60]]));

    return $body !== false ? $body : throw new RuntimeException("Could not download {$url}");
};

$path = dirname(__DIR__).'/resources/runtime.json';
$manifest = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
$tag = json_decode($get('https://api.github.com/repos/ilyasakin/bloodpdf/releases/latest'), true, flags: JSON_THROW_ON_ERROR)['tag_name'];

if (! preg_match('/^v(\d+\.\d+\.\d+)$/', $tag, $match)) {
    throw new RuntimeException("Unexpected release name: {$tag}");
}

$version = $match[1];

if (! version_compare($version, $manifest['version'], '>')) {
    exit("Already on the latest release, {$manifest['version']}\n");
}

$release = "https://github.com/ilyasakin/bloodpdf/releases/download/{$tag}";

foreach ($manifest['assets'] as &$asset) {
    $asset['file'] = str_replace($manifest['version'], $version, $asset['file']);
    $asset['sha256'] = hash('sha256', $get("{$release}/{$asset['file']}"));

    if (! str_starts_with($get("{$release}/{$asset['file']}.sha256"), $asset['sha256'])) {
        fwrite(STDERR, "The checksum of {$asset['file']} is not the published one\n");
        exit(1);
    }
}

$manifest['version'] = $version;
file_put_contents($path, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");

echo "Updated to {$version}\n";
