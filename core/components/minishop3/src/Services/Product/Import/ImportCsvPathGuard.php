<?php

declare(strict_types=1);

namespace MiniShop3\Services\Product\Import;

use MiniShop3\Utils\PathBoundary;

/**
 * Resolves import CSV and gallery asset paths under MODX base (path traversal guard).
 */
final class ImportCsvPathGuard
{
    public static function isAbsolutePath(string $path): bool
    {
        if ($path === '') {
            return false;
        }

        if (str_starts_with($path, '/')) {
            return true;
        }

        return PHP_OS_FAMILY === 'Windows' && (bool) preg_match('/^[A-Za-z]:[\\\\\\/]/', $path);
    }

    /**
     * Resolve a CSV file path (relative to base or already absolute) under base directory.
     */
    public static function resolveCsvFileUnderBase(string $file, string $basePath): ?string
    {
        if ($file === '' || !preg_match('/\.csv$/i', $file)) {
            return null;
        }

        return self::resolveUnderBase($file, $basePath);
    }

    /**
     * Resolve a relative asset path (gallery image) under base directory.
     */
    public static function resolveAssetUnderBase(string $relativePath, string $basePath): ?string
    {
        if ($relativePath === '' || self::isAbsolutePath($relativePath)) {
            return null;
        }

        if (str_contains($relativePath, '..')) {
            return null;
        }

        return self::resolveUnderBase($relativePath, $basePath);
    }

    /**
     * Существующий файл под base: сравнение с разделителем, иначе соседний
     * каталог с общим префиксом считался бы «внутри» (#924).
     */
    private static function resolveUnderBase(string $path, string $basePath): ?string
    {
        $candidate = self::isAbsolutePath($path)
            ? $path
            : str_replace('//', '/', rtrim($basePath, '/\\') . '/' . ltrim($path, '/\\'));

        $resolved = PathBoundary::resolveInside($candidate, rtrim($basePath, '/\\') . DIRECTORY_SEPARATOR);

        return $resolved !== null && is_file($resolved) ? $resolved : null;
    }
}
