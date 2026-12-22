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

    private function __construct()
    {
    }

    /**
     * Разрешённые расширения для источника.
     *
     * Пустой allowedFileTypes больше не означает «любое расширение»:
     * берутся imageExtensions источника, а если и их нет — безопасный
     * набор изображений.
     *
     * @param array<string, mixed> $properties
     * @return list<string>
     */
    public static function allowedExtensions(array $properties): array
    {
        $allowed = self::normalizeList($properties['allowedFileTypes'] ?? '');
        if ($allowed !== []) {
            return $allowed;
        }

        $images = self::normalizeList($properties['imageExtensions'] ?? '');

        return $images !== [] ? $images : self::DEFAULT_IMAGE_EXTENSIONS;
    }

    /**
     * Расширения, которые считаются изображениями.
     *
     * @param array<string, mixed> $properties
     * @return list<string>
     */
    public static function imageExtensions(array $properties): array
    {
        return self::normalizeList($properties['imageExtensions'] ?? '');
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
        if (is_array($value)) {
            $value = implode(',', $value);
        }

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
