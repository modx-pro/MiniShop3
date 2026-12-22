<?php

declare(strict_types=1);

namespace MiniShop3\Services\Gallery;

/**
 * Политика расширений и имён файлов при загрузке в галерею.
 *
 * Проверки вынесены из процессора, чтобы их можно было покрыть тестом
 * без MODX: источник может не задавать allowedFileTypes, а клиентское имя
 * файла может содержать точку и служебные символы.
 */
final class UploadFilePolicy
{
    /**
     * Безопасный набор изображений, если источник не настроен вовсе.
     *
     * @var list<string>
     */
    public const DEFAULT_IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp'];

    /**
     * Расширения, которые не принимаются никогда, даже если source их разрешил.
     *
     * Файлы галереи лежат в публичном каталоге того же origin: PHP/HTML/SVG
     * там означают исполнение или XSS, а не «просто файл».
     *
     * @var list<string>
     */
    public const NEVER_ALLOWED_EXTENSIONS = [
        'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'phar', 'inc',
        'html', 'htm', 'xhtml', 'shtml', 'svg', 'js', 'mjs',
    ];

    private function __construct()
    {
    }

    /**
     * Разрешённые расширения для источника.
     *
     * Пустой allowedFileTypes не означает «любое расширение»: берутся
     * imageExtensions источника, а если и их нет — безопасный набор
     * изображений. Исполняемые и разметочные расширения вычитаются всегда.
     *
     * @param array<string, mixed> $properties
     * @return list<string>
     */
    public static function allowedExtensions(array $properties): array
    {
        $allowed = self::normalizeList($properties['allowedFileTypes'] ?? '');
        if ($allowed === []) {
            $allowed = self::normalizeList($properties['imageExtensions'] ?? '');
        }
        if ($allowed === []) {
            $allowed = self::DEFAULT_IMAGE_EXTENSIONS;
        }

        return array_values(array_diff($allowed, self::NEVER_ALLOWED_EXTENSIONS));
    }

    /**
     * Расширения, которые считаются изображениями.
     *
     * Пустой список у источника не должен отключать проверку размеров и
     * превью: считаем изображениями безопасный набор по умолчанию.
     *
     * @param array<string, mixed> $properties
     * @return list<string>
     */
    public static function imageExtensions(array $properties): array
    {
        $images = self::normalizeList($properties['imageExtensions'] ?? '');

        return $images !== [] ? $images : self::DEFAULT_IMAGE_EXTENSIONS;
    }

    /**
     * Безопасное базовое имя файла: только [a-z0-9_-], без точек.
     *
     * Точка в имени и есть причина двойного расширения (shell.php.jpg):
     * последнее расширение проверено allowlist'ом, а всё до него
     * веб-сервер может исполнять как часть имени.
     */
    public static function safeBaseName(string $name, string $fallback): string
    {
        $name = self::sanitize($name);
        if ($name !== '') {
            return $name;
        }

        $fallback = self::sanitize($fallback);

        return $fallback !== '' ? $fallback : 'file';
    }

    private static function sanitize(string $value): string
    {
        $value = preg_replace('/[^a-z0-9_-]+/', '-', strtolower($value)) ?? '';

        return trim($value, '-_');
    }

    /**
     * @return list<string>
     */
    private static function normalizeList(mixed $value): array
    {
        $parts = array_map(
            static fn (string $part): string => strtolower(trim($part)),
            explode(',', (string) $value)
        );

        return array_values(array_unique(array_filter(
            $parts,
            static fn (string $part): bool => $part !== ''
        )));
    }
}
