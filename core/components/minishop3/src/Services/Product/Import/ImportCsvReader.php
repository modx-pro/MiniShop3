<?php

declare(strict_types=1);

namespace MiniShop3\Services\Product\Import;

use MODX\Revolution\modX;

/**
 * CSV encoding detection, normalization, preview and row counting.
 */
final class ImportCsvReader
{
    private const SAMPLE_BYTES = 8192;

    /** UTF-8 characters occupy at most 4 bytes, so a cut sample needs at most 3 more. */
    private const UTF8_TAIL_BYTES = 3;

    public function __construct(
        private modX $modx,
    ) {
    }

    /**
     * Prepare file for import: detect encoding, remove BOM, convert to UTF-8.
     *
     * @return string Path to prepared file (may be same as original if already UTF-8)
     */
    public function prepareFile(string $filePath, ImportCsvContext $ctx): string
    {
        if (!is_readable($filePath)) {
            $this->modx->log(modX::LOG_LEVEL_ERROR, "[Import] CSV file is not readable: {$filePath}");
            throw new \RuntimeException("CSV file is not readable: {$filePath}");
        }

        $sample = self::readSample($filePath);
        $sampleClean = self::removeBom($sample);
        // Detect on raw bytes: the BOM must be accounted for before it is stripped.
        $encoding = self::detectEncoding($sample);
        $ctx->detectedEncoding = $encoding;

        $this->modx->log(modX::LOG_LEVEL_INFO, "[Import] Detected encoding: {$encoding}");

        $hasBom = $sample !== $sampleClean;

        if (strtoupper($encoding) === 'UTF-8' && !$hasBom) {
            return $filePath;
        }

        $tempPath = sys_get_temp_dir() . '/ms3_import_' . uniqid() . '.csv';

        $this->modx->log(
            modX::LOG_LEVEL_INFO,
            "[Import] Converting file from {$encoding} to UTF-8" . ($hasBom ? ' (removing BOM)' : '')
        );

        $sourceHandle = fopen($filePath, 'r');
        $destHandle = fopen($tempPath, 'w');

        $isFirstChunk = true;
        while (!feof($sourceHandle)) {
            $chunk = fread($sourceHandle, 65536);

            if ($isFirstChunk) {
                $chunk = self::removeBom($chunk);
                $isFirstChunk = false;
            }

            if (strtoupper($encoding) !== 'UTF-8') {
                $chunk = self::convertToUtf8($chunk, $encoding);
            }

            fwrite($destHandle, $chunk);
        }

        fclose($sourceHandle);
        fclose($destHandle);

        register_shutdown_function(static function () use ($tempPath): void {
            if (file_exists($tempPath)) {
                @unlink($tempPath);
            }
        });

        return $tempPath;
    }

    /**
     * Read a fixed-size sample that never ends inside a UTF-8 character.
     *
     * A byte limit can split a multibyte sequence. Strict encoding detection
     * would then reject UTF-8 and pick a single-byte encoding, which corrupts
     * the file during conversion. Finish the trailing character by reading at
     * most three additional bytes. BOM is kept in the sample so callers can
     * detect it before stripping it.
     */
    public static function readSample(string $filePath): string
    {
        $handle = @fopen($filePath, 'rb');
        if ($handle === false) {
            return '';
        }

        $sample = (string) fread($handle, self::SAMPLE_BYTES);

        for ($i = 0; $i < self::UTF8_TAIL_BYTES && $sample !== '' && !mb_check_encoding($sample, 'UTF-8'); $i++) {
            $next = fgetc($handle);
            if ($next === false) {
                break;
            }
            $sample .= $next;
        }

        fclose($handle);

        return $sample;
    }

    public static function countRows(string $filePath, string $delimiter = ';'): int
    {
        if (!file_exists($filePath)) {
            return 0;
        }

        $count = 0;
        $handle = fopen($filePath, 'r');
        while (fgetcsv($handle, 0, $delimiter) !== false) {
            $count++;
        }
        fclose($handle);

        return $count;
    }

    /**
     * @return array{rows: list<list<string>>, encoding: string|null}
     */
    public static function getPreview(
        string $filePath,
        string $delimiter = ';',
        int $rows = 5,
        bool $skipHeader = false,
    ): array {
        if (!file_exists($filePath)) {
            return ['rows' => [], 'encoding' => null];
        }

        $content = file_get_contents($filePath);
        $originalEncoding = self::detectEncoding($content);

        $content = self::removeBom($content);
        if (strtoupper($originalEncoding) !== 'UTF-8') {
            $content = self::convertToUtf8($content, $originalEncoding);
        }

        $preview = [];
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $content);
        rewind($handle);

        $headerSkipped = false;

        while (($csv = fgetcsv($handle, 0, $delimiter)) !== false) {
            if ($skipHeader && !$headerSkipped) {
                $headerSkipped = true;
                continue;
            }

            $preview[] = $csv;

            if (count($preview) >= $rows) {
                break;
            }
        }
        fclose($handle);

        return [
            'rows' => $preview,
            'encoding' => $originalEncoding,
        ];
    }

    /**
     * @return list<string>
     */
    public static function detectHeaders(string $filePath, string $delimiter = ';'): array
    {
        if (!file_exists($filePath)) {
            return [];
        }

        $sample = self::readSample($filePath);
        $encoding = self::detectEncoding($sample);
        $content = self::removeBom($sample);
        $content = self::convertToUtf8($content, $encoding);

        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $content);
        rewind($handle);
        $headers = fgetcsv($handle, 0, $delimiter);
        fclose($handle);

        return $headers ?: [];
    }

    public static function detectEncoding(string $content): string
    {
        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            return 'UTF-8';
        }

        if (str_starts_with($content, "\xFF\xFE")) {
            return 'UTF-16LE';
        }

        if (str_starts_with($content, "\xFE\xFF")) {
            return 'UTF-16BE';
        }

        // A string can also be truncated by a caller other than readSample().
        $probe = self::trimIncompleteUtf8Tail($content);

        // mb_detect_encoding() is unreliable for mostly-ASCII UTF-8 samples on
        // some PHP versions: a single multibyte character may still be
        // classified as a single-byte encoding. Validate UTF-8 explicitly.
        if (mb_check_encoding($probe, 'UTF-8')) {
            return 'UTF-8';
        }

        $encodings = ['Windows-1251', 'KOI8-R', 'ISO-8859-5', 'ASCII'];
        $detected = mb_detect_encoding($probe, $encodings, true);

        if ($detected) {
            return $detected;
        }

        // Byte-wise patterns: raw byte escapes are invalid in PCRE's UTF-8 mode.
        $hasUtf8Cyrillic = preg_match('/[\xD0-\xD1][\x80-\xBF]/', $probe);
        $hasWin1251Cyrillic = preg_match('/[\xC0-\xFF]/', $probe) && !$hasUtf8Cyrillic;

        if ($hasWin1251Cyrillic) {
            return 'Windows-1251';
        }

        if ($hasUtf8Cyrillic) {
            return 'UTF-8';
        }

        return 'UTF-8';
    }

    /**
     * Drop an incomplete trailing UTF-8 sequence that a byte-cut sample may end with.
     *
     * A cut is accepted only when the removed bytes look like the beginning of
     * a UTF-8 sequence (a lead byte C2-F4 followed by continuation bytes, and
     * shorter than the full sequence). Single-byte content such as
     * Windows-1251, whose last bytes are arbitrary, is left untouched.
     */
    private static function trimIncompleteUtf8Tail(string $content): string
    {
        if (mb_check_encoding($content, 'UTF-8')) {
            return $content;
        }

        for ($cut = 1; $cut <= self::UTF8_TAIL_BYTES; $cut++) {
            $candidate = substr($content, 0, -$cut);
            if ($candidate === '' || !mb_check_encoding($candidate, 'UTF-8')) {
                continue;
            }
            if (self::looksLikeIncompleteUtf8Tail(substr($content, -$cut))) {
                return $candidate;
            }
        }

        return $content;
    }

    private static function looksLikeIncompleteUtf8Tail(string $tail): bool
    {
        $lead = ord($tail[0]);
        if ($lead < 0xC2 || $lead > 0xF4) {
            return false;
        }

        $sequenceLength = $lead < 0xE0 ? 2 : ($lead < 0xF0 ? 3 : 4);
        if (strlen($tail) >= $sequenceLength) {
            return false;
        }

        for ($i = 1, $len = strlen($tail); $i < $len; $i++) {
            $byte = ord($tail[$i]);
            if ($byte < 0x80 || $byte > 0xBF) {
                return false;
            }
        }

        return true;
    }

    public static function removeBom(string $content): string
    {
        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            return substr($content, 3);
        }

        if (str_starts_with($content, "\xFF\xFE")) {
            return substr($content, 2);
        }

        if (str_starts_with($content, "\xFE\xFF")) {
            return substr($content, 2);
        }

        return $content;
    }

    public static function convertToUtf8(string $content, ?string $fromEncoding = null): string
    {
        if ($fromEncoding === null) {
            $fromEncoding = self::detectEncoding($content);
        }

        if (strtoupper($fromEncoding) === 'UTF-8') {
            return $content;
        }

        if (function_exists('iconv')) {
            $converted = @iconv($fromEncoding, 'UTF-8//TRANSLIT//IGNORE', $content);
            if ($converted !== false) {
                return $converted;
            }
        }

        if (function_exists('mb_convert_encoding')) {
            return mb_convert_encoding($content, 'UTF-8', $fromEncoding);
        }

        return $content;
    }
}
