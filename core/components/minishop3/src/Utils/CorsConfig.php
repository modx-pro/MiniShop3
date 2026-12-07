<?php

namespace MiniShop3\Utils;

/**
 * Pure CORS config normalization (no MODX). Issue #335.
 */
final class CorsConfig
{
    /**
     * Normalize CORS middleware config. Wildcard origins cannot be combined with credentials.
     *
     * @param array<string, mixed> $config
     * @return array{
     *     allowed_origins: string[],
     *     allowed_methods: string[],
     *     allowed_headers: string[],
     *     allow_credentials: bool,
     *     max_age: int
     * }
     */
    public static function normalizeCorsConfig(array $config): array
    {
        $allowedOrigins = self::normalizeOriginsList($config['allowed_origins'] ?? '');
        $allowCredentials = (bool) ($config['allow_credentials'] ?? true);

        if (self::hasWildcardOrigin($allowedOrigins) && $allowCredentials) {
            $allowCredentials = false;
        }

        return [
            'allowed_origins' => $allowedOrigins,
            'allowed_methods' => self::normalizeStringList(
                $config['allowed_methods'] ?? ['GET', 'POST', 'PUT', 'DELETE', 'OPTIONS']
            ),
            'allowed_headers' => self::normalizeStringList(
                $config['allowed_headers'] ?? ['Content-Type', 'Authorization', 'X-Requested-With', 'MS3TOKEN']
            ),
            'allow_credentials' => $allowCredentials,
            'max_age' => max(0, (int) ($config['max_age'] ?? 86400)),
        ];
    }

    /**
     * @return string[]
     */
    public static function normalizeOriginsList(mixed $value): array
    {
        return self::normalizeStringList($value);
    }

    public static function hasWildcardOrigin(array $origins): bool
    {
        return in_array('*', $origins, true);
    }

    /**
     * Whether $origin is allowed by an exact entry or a single-label host wildcard (#576).
     *
     * Pattern `https://*.example.com` matches `https://shop.example.com` and rejects
     * `https://shop.exampleXcom` (dots are literal after preg_quote).
     */
    public static function isOriginAllowed(string $origin, array $allowedOrigins): bool
    {
        if ($origin === '' || $allowedOrigins === []) {
            return false;
        }

        if (self::hasWildcardOrigin($allowedOrigins)) {
            return true;
        }

        if (in_array($origin, $allowedOrigins, true)) {
            return true;
        }

        foreach ($allowedOrigins as $allowedOrigin) {
            if (
                is_string($allowedOrigin)
                && str_contains($allowedOrigin, '*')
                && self::originMatchesWildcardPattern($origin, $allowedOrigin)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Match origin against a pattern where `*` is one DNS label, not `.*`.
     *
     * `*` must occupy a WHOLE label: at the start of the host or right after a dot,
     * and followed by a dot plus a non-empty suffix. A star glued to the host
     * (`https://example.com*`) or terminating it (`https://example.com.*`) is an
     * invalid pattern and matches nothing: the first would allow
     * `https://example.com-evil`, the second `https://example.com.evil` — neither
     * is a subdomain of example.com (#1111).
     */
    public static function originMatchesWildcardPattern(string $origin, string $pattern): bool
    {
        if ($origin === '' || $pattern === '' || !str_contains($pattern, '*')) {
            return false;
        }

        if (!self::hasOnlyLabelWildcards($pattern)) {
            return false;
        }

        $quoted = preg_quote($pattern, '#');
        $regex = str_replace('\*', '[A-Za-z0-9_-]+', $quoted);

        return preg_match('#^' . $regex . '$#', $origin) === 1;
    }

    /**
     * Every `*` must be a whole DNS label with a real suffix (#1111).
     *
     * Allowed: `https://*.example.com`, `https://api.*.example.com`.
     * Rejected: `https://example.com*`, `https://shop*.example.com`,
     * `https://example.com.*`, `https://*`.
     */
    private static function hasOnlyLabelWildcards(string $pattern): bool
    {
        $offset = 0;

        while (($position = strpos($pattern, '*', $offset)) !== false) {
            $prefix = substr($pattern, 0, $position);
            $suffix = substr($pattern, $position + 1);

            $labelStart = $prefix === '' || str_ends_with($prefix, '.') || str_ends_with($prefix, '://');
            // A trailing star appends a label to the RIGHT of the configured host,
            // i.e. matches a parent domain, not a subdomain.
            $labelEnd = strlen($suffix) > 1 && str_starts_with($suffix, '.');

            if (!$labelStart || !$labelEnd) {
                return false;
            }

            $offset = $position + 1;
        }

        return true;
    }

    /**
     * @return string[]
     */
    public static function normalizeStringList(mixed $value): array
    {
        if (is_array($value)) {
            $items = $value;
        } elseif (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed === '') {
                return [];
            }

            $decoded = json_decode($trimmed, true);
            if (is_array($decoded)) {
                $items = $decoded;
            } elseif (str_contains($trimmed, ',')) {
                $items = explode(',', $trimmed);
            } else {
                $items = [$trimmed];
            }
        } else {
            return [];
        }

        $result = [];
        foreach ($items as $item) {
            if (!is_string($item) && !is_numeric($item)) {
                continue;
            }
            $item = trim((string) $item);
            if ($item !== '') {
                $result[] = $item;
            }
        }

        return $result;
    }
}
