<?php

namespace Zupolgec\BloodPdf;

use finfo;
use GuzzleHttp\Psr7\Exception\MalformedUriException;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Psr\Http\Message\StreamInterface;
use Throwable;
use Zupolgec\BloodPdf\Exceptions\BloodPdfException;

/**
 * BloodPDF reads neither the network nor the disk: stylesheets, images and
 * fonts must be inside the HTML it receives.
 */
class AssetInliner
{
    /** Comments, scripts, style blocks, then any other opening tag. */
    protected const HTML_PARTS = '~<!--[^-]*+(?:-(?!->)[^-]*+)*+-->|<script\b[^<]*+(?:<(?!/script)[^<]*+)*+</script\s*>|(?<open><style\b[^>]*+>)(?<css>[^<]*+(?:<(?!/style)[^<]*+)*+)(?<close></style\s*>)|<[a-z](?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+>~is';

    /** Reads whole attributes in order, so a value that looks like an attribute is never taken for one. */
    protected const ATTRIBUTES = '~(?<=[\s"\'/])(?<name>[^\s"\'>/=]++)\s*=\s*(?<value>"[^"]*+"|\'[^\']*+\'|[^\s>"\']++)~';

    protected const CSS_STRING = '"[^"\\\\\n]*+(?:\\\\.[^"\\\\\n]*+)*+"|\'[^\'\\\\\n]*+(?:\\\\.[^\'\\\\\n]*+)*+\'';

    protected const CSS_COMMENT = '/\*[^*]*+(?:\*(?!/)[^*]*+)*+(?:\*/|\z)';

    /** Put before a CSS pattern, it keeps that pattern from matching inside strings. */
    protected const NOT_IN_STRINGS = '(?:'.self::CSS_STRING.')(*SKIP)(*FAIL)|';

    protected const MAX_IMPORT_DEPTH = 5;

    /** Even tiny assets count this much, so their number is limited too. */
    protected const MIN_ASSET_SIZE = 1024;

    protected const TOO_LARGE = 'the assets of the document exceed bloodpdf.max_assets_size';

    /** @var array<string, string|null> Contents already read, null when unavailable. */
    protected array $contents = [];

    /** @var array<string, string> Why an asset is unavailable. */
    protected array $failures = [];

    /** Bytes added to the document so far. */
    protected int $embedded = 0;

    /** Bytes downloaded so far. */
    protected int $downloaded = 0;

    protected bool $limitReported = false;

    public function inline(string $html): string
    {
        $base = rtrim((string) config('app.url'), '/').'/';

        $this->downloadImages($html, $base);

        return $this->replace(static::HTML_PARTS, function (array $match) use ($base): string {
            if (($match['open'] ?? '') !== '') {
                return $match['open'].$this->inlineCss($match['css'], $base).$match['close'];
            }

            return preg_match('~^<(?:!--|script\b)~i', $match[0]) ? $match[0] : $this->inlineTag($match[0], $base);
        }, $html);
    }

    protected function inlineTag(string $tag, string $base): string
    {
        $name = strtolower(preg_match('~^<([a-z][\w:-]*)~i', $tag, $match) ? $match[1] : '');

        if ($name === 'link') {
            return $this->inlineLink($tag, $base);
        }

        if ($name === 'img' || $name === 'image') {
            $tag = $this->mapAttribute($tag, $name === 'img' ? 'src' : '(?:xlink:)?href', fn (string $url) => $this->dataUri($url, $base));
        }

        return stripos($tag, 'url(') === false
            ? $tag
            : $this->mapAttribute($tag, 'style', fn (string $css) => $this->inlineCss($css, $base));
    }

    protected function inlineLink(string $tag, string $base): string
    {
        $rel = preg_split('/\s+/', strtolower($this->attribute($tag, 'rel') ?? ''));
        $href = $this->attribute($tag, 'href');

        if (! in_array('stylesheet', $rel, true) || in_array('alternate', $rel, true) || ! $href) {
            return $tag;
        }

        $css = $this->stylesheet($href, $base);

        if ($css === null) {
            return $tag;
        }

        $media = $this->attribute($tag, 'media');

        return '<style'.($media ? ' media="'.e($media).'"' : '').'>'.$css.'</style>';
    }

    /** @param array<string> $parents The stylesheets that led to this one. */
    protected function stylesheet(string $url, string $base, array $parents = []): ?string
    {
        $url = $this->resolve($url, $base);

        if (in_array($url, $parents, true) || count($parents) > static::MAX_IMPORT_DEPTH) {
            return null;
        }

        $css = $this->read($url);

        if ($css === null) {
            return null;
        }

        // "</style" can't appear in an HTML style block, not even in a comment.
        return str_ireplace('</style', '<\/style', $this->inlineCss($css, $url, [...$parents, $url]));
    }

    /** @param array<string> $parents The stylesheets that led to this one, itself included. */
    protected function inlineCss(string $css, string $base, array $parents = []): string
    {
        // Comments go first, so they can't hide or imitate anything. Strings and unquoted URLs may contain "/*".
        $css = $this->replace('~(?:'.static::CSS_STRING.'|url\(\s*+[^"\'\s)][^)]*+\))(*SKIP)(*FAIL)|'.static::CSS_COMMENT.'~is', fn () => ' ', $css);

        $css = $this->replace('~'.static::NOT_IN_STRINGS.'@import\s*(?<url>url\(\s*(?:"[^"]*+"|\'[^\']*+\'|[^"\')\s]++)\s*\)|"[^"]*+"|\'[^\']*+\')(?<media>[^;]*+)(?:;|\z)~is', function (array $match) use ($base, $parents): string {
            $url = trim(preg_replace('~^url\(\s*|\s*\)$~i', '', $match['url']), '"\'');
            $imported = $this->stylesheet($url, $base, $parents);
            $media = trim($match['media']);

            return $imported !== null && $media !== '' ? "@media {$media} {{$imported}}" : (string) $imported;
        }, $css);

        $css = $this->replace('~'.static::NOT_IN_STRINGS.'@font-face\s*\{[^}]*+\}~is', fn (array $match) => $this->withoutWoff2($match[0]), $css);

        return $this->replace('~'.static::NOT_IN_STRINGS.'url\(\s*(?:"(?<double>[^"]*+)"|\'(?<single>[^\']*+)\'|(?<bare>[^"\')\s]++))\s*\)~is', function (array $match) use ($base): string {
            $url = ($match['bare'] ?? '') ?: (($match['single'] ?? '') ?: ($match['double'] ?? ''));

            if ($url === '' || preg_match('~^(?:data:|#)|\.woff2(?:$|[?#])~i', $url)) {
                return $match[0];
            }

            $data = $this->dataUri($url, $base);

            return $data === $url ? $match[0] : "url({$data})";
        }, $css);
    }

    /**
     * The engine can't decode WOFF2, so that source is only dead weight when
     * the same font is also there in another format.
     */
    protected function withoutWoff2(string $fontFace): string
    {
        $source = '~url\(\s*(?<url>"[^"]*+"|\'[^\']*+\'|[^)]*+)\s*\)(?<format>\s*format\([^)]*+\))?\s*,?\s*~i';
        $others = $this->replace($source, function (array $match): string {
            $isWoff2 = stripos($match['format'] ?? '', 'woff2') !== false
                || preg_match('~\.woff2(?:$|[?#])|^data:[^,]*woff2~i', trim($match['url'], "\"' \n\r\t"));

            return $isWoff2 ? '' : $match[0];
        }, $fontFace);

        if ($others === $fontFace) {
            return $fontFace;
        }

        if (stripos($others, 'url(') !== false) {
            return $this->replace('~,\s*(?=[;}])~', fn () => '', $others);
        }

        $family = preg_match('~font-family\s*:\s*([^;}]+)~i', $fontFace, $match) ? trim($match[1]) : '@font-face';
        $this->report($family, 'the font is only available as WOFF2, add a WOFF or TTF source');

        return $fontFace;
    }

    /** The asset as a data URI, or the URL itself when it can't be embedded. */
    protected function dataUri(string $url, string $base): string
    {
        $url = trim($url);

        if ($url === '' || preg_match('~^(?:data:|#)~i', $url)) {
            return $url;
        }

        $resolved = $this->resolve($url, $base);
        $contents = $this->read($resolved);

        if ($contents === null) {
            return $url;
        }

        $mime = $this->mimeType($contents);

        if ($mime === null) {
            $this->report($resolved, 'it is neither an image nor a font');

            return $url;
        }

        return "data:{$mime};base64,".base64_encode($contents);
    }

    protected function mimeType(string $contents): ?string
    {
        $font = match (substr($contents, 0, 4)) {
            'wOFF' => 'font/woff',
            "\x00\x01\x00\x00", 'true' => 'font/ttf',
            'OTTO' => 'font/otf',
            default => null,
        };

        if ($font) {
            return $font;
        }

        if (preg_match('~^\s*(?:<\?xml[^>]*>\s*)?(?:<!--.*?-->\s*|<!DOCTYPE[^>]*>\s*)*<svg\b~is', substr($contents, 0, 4096))) {
            return 'image/svg+xml';
        }

        $mime = (string) (new finfo(FILEINFO_MIME_TYPE))->buffer($contents);

        return str_starts_with($mime, 'image/') ? $mime : null;
    }

    protected function read(string $url): ?string
    {
        if (! array_key_exists($url, $this->contents)) {
            $path = $this->localPath($url);

            if ($path !== null && filesize($path) > $this->limit() - $this->embedded) {
                return $this->overLimit($url);
            } elseif ($path === null && $this->isAllowed($url)) {
                $this->download([$url]);
            } else {
                $this->contents[$url] = $path === null ? null : (file_get_contents($path) ?: null);

                if ($this->contents[$url] === null) {
                    $this->report($url, $path === null ? 'it is not in the public folder and its host is not in bloodpdf.allowed_hosts' : 'the file is empty');
                }
            }
        }

        if ($this->contents[$url] === null) {
            return null;
        }

        $size = max(strlen($this->contents[$url]), static::MIN_ASSET_SIZE);

        if ($size > $this->limit() - $this->embedded) {
            return $this->overLimit($url);
        }

        $this->embedded += $size;

        return $this->contents[$url];
    }

    protected function limit(): int
    {
        return (int) (config('bloodpdf.max_assets_size') * 1024 * 1024);
    }

    /** Reported once: after the first asset there may be thousands. */
    protected function overLimit(string $url): null
    {
        if (! $this->limitReported) {
            $this->limitReported = true;
            $this->report($url, static::TOO_LARGE);
        }

        return null;
    }

    /** The file behind a URL of this application, only if it is in the public folder. */
    protected function localPath(string $url): ?string
    {
        $public = realpath(public_path());

        foreach (array_filter([config('app.url'), config('app.asset_url'), url('/')]) as $root) {
            $rootParts = parse_url($root);
            $parts = parse_url($url);
            $prefix = rtrim($rootParts['path'] ?? '', '/');

            if (! $public || strcasecmp($parts['host'] ?? '', $rootParts['host'] ?? '-') !== 0 || ! str_starts_with($parts['path'] ?? '', $prefix.'/')) {
                continue;
            }

            $relative = rawurldecode(substr($parts['path'], strlen($prefix)));
            $file = str_contains($relative, "\0") ? false : realpath($public.$relative);

            // Only what a browser would get as an asset: never the source of a PHP file.
            if ($file && is_file($file) && str_starts_with($file, $public.DIRECTORY_SEPARATOR) && static::isPublicAsset(substr($file, strlen($public)))) {
                return $file;
            }
        }

        return null;
    }

    /** False for PHP sources and for anything inside a hidden folder. Takes a path relative to the public folder. */
    public static function isPublicAsset(string $path): bool
    {
        return ! preg_match('~\.(?:php\d?|phtml|phar)$|[/\\\\]\.~i', $path);
    }

    protected function isAllowed(string $url): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        return $host !== ''
            && in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true)
            && Str::is(array_map(strtolower(...), config('bloodpdf.allowed_hosts')), $host);
    }

    /** Downloads all remote images of the document together, they are the slow part. */
    protected function downloadImages(string $html, string $base): void
    {
        $urls = [];

        $this->replace(static::HTML_PARTS, function (array $match) use (&$urls, $base): string {
            $source = preg_match('~^<img\b~i', $match[0]) ? trim((string) $this->attribute($match[0], 'src')) : '';

            if ($source !== '' && ! preg_match('~^data:~i', $source)) {
                $urls[] = $this->resolve($source, $base);
            }

            return '';
        }, $html);

        $this->download(array_filter(
            array_unique($urls),
            fn (string $url) => ! array_key_exists($url, $this->contents) && $this->isAllowed($url) && $this->localPath($url) === null,
        ));
    }

    /** @param array<string> $urls */
    protected function download(array $urls): void
    {
        foreach (array_chunk($urls, 10) as $chunk) {
            if ($this->downloaded >= $this->limit()) {
                foreach ($chunk as $url) {
                    $this->contents[$url] = null;
                    $this->failures[$url] = static::TOO_LARGE;
                }

                continue;
            }

            $this->downloaded += count($chunk) * static::MIN_ASSET_SIZE;

            // Redirects could lead to hosts that are not allowed.
            $responses = Http::pool(fn (Pool $pool) => array_map(
                fn (string $url) => $pool->as($url)->withoutRedirecting()->timeout((int) config('bloodpdf.asset_timeout'))->sink($this->limitedSink($url))->get($url),
                $chunk,
            ));

            foreach ($chunk as $url) {
                $response = $responses[$url] ?? null;
                // An interrupted transfer still gives a response, with only part of the file.
                $successful = ! isset($this->failures[$url]) && $response instanceof Response && $response->successful();

                $this->contents[$url] = $successful ? ($response->body() ?: null) : null;

                if (! $successful) {
                    $this->failures[$url] ??= $response instanceof Throwable ? $response->getMessage() : 'HTTP '.$response?->status();
                }
            }
        }

        foreach ($urls as $url) {
            if (($this->failures[$url] ?? null) === static::TOO_LARGE) {
                $this->overLimit($url);
            } elseif ($this->contents[$url] === null) {
                $this->report($url, $this->failures[$url] ?? 'the file is empty');
            }
        }
    }

    /** Refusing to write makes the transfer stop, whatever size the server declares. */
    protected function limitedSink(string $url): StreamInterface
    {
        $stream = Utils::streamFor(Utils::tryFopen('php://temp', 'w+'));

        return FnStream::decorate($stream, ['write' => function (string $chunk) use ($stream, $url): int {
            $this->downloaded += strlen($chunk);

            if ($this->downloaded > $this->limit()) {
                $this->failures[$url] = static::TOO_LARGE;

                return 0;
            }

            return $stream->write($chunk);
        }]);
    }

    protected function resolve(string $url, string $base): string
    {
        try {
            return (string) UriResolver::resolve(new Uri($base), new Uri($url));
        } catch (MalformedUriException) {
            return $url;
        }
    }

    protected function attribute(string $tag, string $name): ?string
    {
        $found = null;

        $this->replace(static::ATTRIBUTES, function (array $match) use ($name, &$found): string {
            if ($found === null && preg_match("~^{$name}$~i", $match['name'])) {
                $value = $match['value'];
                $found = html_entity_decode(in_array($value[0], ['"', "'"], true) ? substr($value, 1, -1) : $value, ENT_QUOTES | ENT_HTML5);
            }

            return '';
        }, $tag);

        return $found;
    }

    protected function mapAttribute(string $tag, string $name, callable $callback): string
    {
        $value = $this->attribute($tag, $name);
        $mapped = $value === null ? null : $callback($value);

        if ($mapped === $value) {
            return $tag;
        }

        $done = false;

        return $this->replace(static::ATTRIBUTES, function (array $match) use ($name, $mapped, &$done): string {
            if ($done || ! preg_match("~^{$name}$~i", $match['name'])) {
                return $match[0];
            }

            $done = true;

            return $match['name'].'="'.e($mapped).'"';
        }, $tag);
    }

    protected function report(string $url, string $reason): void
    {
        $exception = BloodPdfException::assetNotEmbedded(Str::limit($url, 200), $reason);

        if (config('bloodpdf.strict')) {
            throw $exception;
        }

        Log::warning($exception->getMessage());
    }

    protected function replace(string $pattern, callable $callback, string $subject): string
    {
        return preg_replace_callback($pattern, $callback, $subject)
            ?? throw BloodPdfException::renderFailed('the HTML could not be parsed: '.preg_last_error_msg());
    }
}
