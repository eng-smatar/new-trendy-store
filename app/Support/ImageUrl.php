<?php

namespace App\Support;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ImageUrl
{
    /** The own-products/... path when this URL points at the store's own uploads, else null. */
    public static function ownPath(string $url): ?string
    {
        $prefix = Storage::disk('public')->url('own-products/');
        $url = trim($url);

        return str_starts_with($url, $prefix) ? 'own-products/'.substr($url, strlen($prefix)) : null;
    }

    /**
     * An absolute, crawlable image URL.
     *
     * Social crawlers are strict: they need an absolute URL, they may not follow
     * the Mart sandbox redirect, and some fail on the raw Arabic filenames that
     * Mart uses. Point at the CDN and percent-encode the path.
     */
    public static function absolute(?string $url): ?string
    {
        if (! $url = trim((string) $url)) {
            return null;
        }

        if (Str::startsWith($url, 'https://sandbox.mart.ps/')) {
            $url = 'https://cdn.mart.ps/'.Str::after($url, 'https://sandbox.mart.ps/');
        } elseif (Str::startsWith($url, 'own-products/')) {
            $url = Storage::disk('public')->url($url);
        } elseif (! preg_match('#^https?://#i', $url)) {
            $url = url($url);
        }

        $parts = parse_url($url);

        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            return $url;
        }

        // Keep existing %XX escapes, encode everything else that is not URL-safe.
        $path = preg_replace_callback(
            '/%[0-9A-Fa-f]{2}|[^A-Za-z0-9\-._~!$&\'()*+,;=:@\/]/u',
            fn (array $match) => str_starts_with($match[0], '%') ? $match[0] : rawurlencode($match[0]),
            $parts['path'] ?? '',
        );

        return $parts['scheme'].'://'.$parts['host']
            .(isset($parts['port']) ? ':'.$parts['port'] : '')
            .$path
            .(isset($parts['query']) ? '?'.$parts['query'] : '')
            .(isset($parts['fragment']) ? '#'.$parts['fragment'] : '');
    }
}
