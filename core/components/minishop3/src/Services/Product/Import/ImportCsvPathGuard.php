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

        $candidate = self::isAbsolutePath($file)
            ? $file
            : str_replace('//', '/', rtrim($basePath, '/\\') . '/' . ltrim($file, '/\\'));

        // Сравнение с разделителем: каталог-сосед site-backup не внутри site (#924).
        $realPath = PathBoundary::resolveInside($candidate, rtrim($basePath, '/\\') . DIRECTORY_SEPARATOR);
        if ($realPath === null || !is_file($realPath)) {
            return null;
        }

        return $realPath;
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

        $candidate = str_replace('//', '/', rtrim($basePath, '/\\') . '/' . ltrim($relativePath, '/\\'));

        // Сравнение с разделителем: каталог-сосед не считается «внутри» (#924).
        $realPath = PathBoundary::resolveInside($candidate, rtrim($basePath, '/\\') . DIRECTORY_SEPARATOR);
        if ($realPath === null || !is_file($realPath)) {
            return null;
        }

        return $realPath;
    }
}
