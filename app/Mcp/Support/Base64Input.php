<?php

namespace App\Mcp\Support;

use Illuminate\Validation\ValidationException;

class Base64Input
{
    /**
     * Decode base64 data (optionally wrapped in a data URI) with a size limit.
     *
     * @throws ValidationException
     */
    public static function decode(string $encoded, int $maxBytes, string $field): string
    {
        $payload = preg_replace('/^data:[^,]*,/i', '', trim($encoded)) ?? trim($encoded);
        $payload = preg_replace('/\s+/', '', $payload) ?? $payload;
        $payload = strtr($payload, '-_', '+/');

        if ($payload === '') {
            throw ValidationException::withMessages([
                $field => 'The content must be valid, non-empty base64 data.',
            ]);
        }

        if (strlen($payload) > 4 * (int) ceil($maxBytes / 3)) {
            throw ValidationException::withMessages([
                $field => 'The encoded content is too large (maximum '.self::megabytes($maxBytes).').',
            ]);
        }

        $bytes = base64_decode($payload, true);

        if ($bytes === false || $bytes === '') {
            throw ValidationException::withMessages([
                $field => 'The content must be valid, non-empty base64 data.',
            ]);
        }

        if (strlen($bytes) > $maxBytes) {
            throw ValidationException::withMessages([
                $field => 'The decoded file is too large (maximum '.self::megabytes($maxBytes).').',
            ]);
        }

        return $bytes;
    }

    private static function megabytes(int $bytes): string
    {
        $mb = $bytes / (1024 * 1024);

        return rtrim(rtrim(number_format($mb, 2, '.', ''), '0'), '.').' MB';
    }
}
