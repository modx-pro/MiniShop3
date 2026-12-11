<?php

declare(strict_types=1);

namespace MiniShop3\Tests\Unit\Services\Product\Import;

use MiniShop3\Services\Product\Import\ImportCsvContext;
use MiniShop3\Services\Product\Import\ImportCsvReader;
use MODX\Revolution\modX;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

require_once dirname(__DIR__, 4) . '/stubs/ModxStub.php';

/**
 * Regression tests for #1130: a byte-cut sample must not corrupt UTF-8.
 */
final class ImportCsvEncodingBoundaryTest extends TestCase
{
    private const SAMPLE_BYTES = 8192;

    private string $tempBase;

    protected function setUp(): void
    {
        $this->tempBase = sys_get_temp_dir() . '/ms3_import_encoding_' . uniqid('', true);
        mkdir($this->tempBase, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tempBase);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function multibyteCharacterProvider(): array
    {
        return [
            '2-byte (я)' => ['я', 'UTF8-TEST'],
            '3-byte (€)' => ['€', 'UTF8-TEST'],
            '4-byte (😀)' => ['😀', 'UTF8-TEST'],
        ];
    }

    #[DataProvider('multibyteCharacterProvider')]
    public function testReadSampleDoesNotCutMultibyteCharacter(string $char, string $article): void
    {
        $path = $this->tempBase . '/boundary.csv';
        file_put_contents($path, $this->csvWithCharacterAtBoundary($char, $article));

        $sample = ImportCsvReader::readSample($path);

        $this->assertTrue(mb_check_encoding($sample, 'UTF-8'), 'Sample must be valid UTF-8');
        $this->assertSame('UTF-8', ImportCsvReader::detectEncoding($sample));
        $this->assertStringEndsWith($char, $sample);
    }

    #[DataProvider('multibyteCharacterProvider')]
    public function testDetectHeadersKeepsMultibyteCharacterAtBoundary(string $char, string $article): void
    {
        $path = $this->tempBase . '/headers.csv';
        $headerPrefix = 'pagetitle;parent;article;content;';
        $padding = str_repeat('a', self::SAMPLE_BYTES - 1 - strlen($headerPrefix));
        $header = $headerPrefix . $padding . $char . ';tail';

        file_put_contents($path, $header . "\n" . "Корзинка;3;{$article};Описание;x;y\n");

        $headers = ImportCsvReader::detectHeaders($path);

        $this->assertSame('pagetitle', $headers[0]);
        $this->assertSame('parent', $headers[1]);
        $this->assertSame('article', $headers[2]);
        $this->assertSame('content', $headers[3]);
        $this->assertSame($padding . $char, $headers[4], 'Header cut at the boundary must keep the whole character');
    }

    public function testReadSampleWithBomAndCharacterAtBoundary(): void
    {
        $path = $this->tempBase . '/bom-boundary.csv';
        $prefix = "\xEF\xBB\xBF" . "pagetitle;parent;article;content\nКорзинка;3;UTF8-TEST;";
        $padding = str_repeat('a', self::SAMPLE_BYTES - 1 - strlen($prefix));
        file_put_contents($path, $prefix . $padding . 'я' . "\n");

        $sample = ImportCsvReader::readSample($path);

        $this->assertTrue(str_starts_with($sample, "\xEF\xBB\xBF"));
        $this->assertTrue(mb_check_encoding($sample, 'UTF-8'), 'Sample must be valid UTF-8');
        $this->assertSame('UTF-8', ImportCsvReader::detectEncoding($sample));
        $this->assertStringEndsWith('я', $sample);
    }

    public function testReadSampleOfShortUtf8FileIsUntouched(): void
    {
        $path = $this->tempBase . '/short.csv';
        $content = "pagetitle;parent\nКорзинка;3\n";
        file_put_contents($path, $content);

        $this->assertSame($content, ImportCsvReader::readSample($path));
        $this->assertSame('UTF-8', ImportCsvReader::detectEncoding(ImportCsvReader::readSample($path)));
    }

    public function testReadSampleOfFileExactlySampleSize(): void
    {
        $path = $this->tempBase . '/exact.csv';
        $content = str_repeat('a', self::SAMPLE_BYTES - 2) . 'я';
        file_put_contents($path, $content);

        $sample = ImportCsvReader::readSample($path);

        $this->assertSame($content, $sample);
        $this->assertTrue(mb_check_encoding($sample, 'UTF-8'));
        $this->assertSame('UTF-8', ImportCsvReader::detectEncoding($sample));
    }

    public function testReadSampleOfMissingFileIsEmpty(): void
    {
        $this->assertSame('', ImportCsvReader::readSample($this->tempBase . '/absent.csv'));
    }

    public function testReadSampleAndDetectHeadersOfEmptyFile(): void
    {
        $path = $this->tempBase . '/empty.csv';
        file_put_contents($path, '');

        $this->assertSame('', ImportCsvReader::readSample($path));
        $this->assertSame([], ImportCsvReader::detectHeaders($path));
    }

    /**
     * @return array<string, array{0: string, 1: int}>
     */
    public static function truncatedTailProvider(): array
    {
        return [
            '2-byte cut 1' => ['я', 1],
            '3-byte cut 1' => ['€', 1],
            '3-byte cut 2' => ['€', 2],
            '4-byte cut 1' => ['😀', 1],
            '4-byte cut 2' => ['😀', 2],
            '4-byte cut 3' => ['😀', 3],
        ];
    }

    #[DataProvider('truncatedTailProvider')]
    public function testDetectEncodingRepairsExternallyTruncatedUtf8(string $char, int $cut): void
    {
        $content = 'pagetitle;content;' . str_repeat('а', 100) . $char;
        $truncated = substr($content, 0, -$cut);

        $this->assertTrue(mb_check_encoding($content, 'UTF-8'));
        $this->assertFalse(mb_check_encoding($truncated, 'UTF-8'));
        $this->assertSame('UTF-8', ImportCsvReader::detectEncoding($truncated));
    }

    public function testDetectEncodingHandlesAsciiPrefixedTruncatedTail(): void
    {
        $this->assertSame('UTF-8', ImportCsvReader::detectEncoding("a\xD0"));
    }

    public function testDetectEncodingKeepsWindows1251(): void
    {
        $content = mb_convert_encoding(
            "pagetitle;parent;article;content\nКорзинка;3;UTF8-TEST;" . str_repeat('я', 9000) . "\n",
            'Windows-1251',
            'UTF-8'
        );
        $path = $this->tempBase . '/win1251.csv';
        file_put_contents($path, $content);

        $this->assertSame('Windows-1251', ImportCsvReader::detectEncoding(ImportCsvReader::readSample($path)));
    }

    public function testDetectHeadersConvertsWindows1251(): void
    {
        $path = $this->tempBase . '/win1251-headers.csv';
        file_put_contents($path, mb_convert_encoding(
            "название;parent;article;content\nКорзинка;3;UTF8-TEST;Описание\n",
            'Windows-1251',
            'UTF-8'
        ));

        $this->assertSame(['название', 'parent', 'article', 'content'], ImportCsvReader::detectHeaders($path));
    }

    public function testDetectHeadersStripsUtf8Bom(): void
    {
        $path = $this->tempBase . '/bom-headers.csv';
        file_put_contents($path, "\xEF\xBB\xBF" . "pagetitle;parent;article;content\nКорзинка;3;UTF8-TEST;Описание\n");

        $this->assertSame(['pagetitle', 'parent', 'article', 'content'], ImportCsvReader::detectHeaders($path));
    }

    public function testGetPreviewReportsUtf8Bom(): void
    {
        $path = $this->tempBase . '/bom-preview.csv';
        file_put_contents($path, "\xEF\xBB\xBF" . "pagetitle;parent\nКорзинка;3\n");

        $preview = ImportCsvReader::getPreview($path, ';', 1);

        $this->assertSame('UTF-8', $preview['encoding']);
        $this->assertSame('pagetitle', $preview['rows'][0][0]);
    }

    public function testGetPreviewConvertsWindows1251(): void
    {
        $path = $this->tempBase . '/win1251-preview.csv';
        file_put_contents($path, mb_convert_encoding(
            "pagetitle;parent\nКорзинка;3\n",
            'Windows-1251',
            'UTF-8'
        ));

        $preview = ImportCsvReader::getPreview($path, ';', 2);

        $this->assertSame('Windows-1251', $preview['encoding']);
        $this->assertSame('pagetitle', $preview['rows'][0][0] ?? null);
        $this->assertSame('Корзинка', $preview['rows'][1][0] ?? null);
    }

    public function testUtf16LeFileIsDetectedAndConverted(): void
    {
        $source = "pagetitle;parent;article;content\nКорзинка;3;UTF8-TEST;Описание\n";
        $path = $this->tempBase . '/utf16le.csv';
        file_put_contents($path, "\xFF\xFE" . mb_convert_encoding($source, 'UTF-16LE', 'UTF-8'));
        $ctx = $this->context();

        $this->assertSame('UTF-16LE', ImportCsvReader::detectEncoding(ImportCsvReader::readSample($path)));
        $this->assertSame(['pagetitle', 'parent', 'article', 'content'], ImportCsvReader::detectHeaders($path));

        $prepared = (new ImportCsvReader(new modX()))->prepareFile($path, $ctx);

        $this->assertSame('UTF-16LE', $ctx->detectedEncoding);
        $this->assertSame($source, file_get_contents($prepared));
    }

    public function testPrepareFileReturnsOriginalPathForUtf8WithoutBom(): void
    {
        $path = $this->tempBase . '/plain.csv';
        file_put_contents($path, $this->csvWithCharacterAtBoundary('я', 'UTF8-TEST'));
        $ctx = $this->context();

        $prepared = (new ImportCsvReader(new modX()))->prepareFile($path, $ctx);

        $this->assertSame($path, $prepared);
        $this->assertSame('UTF-8', $ctx->detectedEncoding);
    }

    public function testPrepareFileStripsUtf8Bom(): void
    {
        $path = $this->tempBase . '/bom.csv';
        file_put_contents($path, "\xEF\xBB\xBF" . "pagetitle;parent\nКорзинка;3\n");
        $ctx = $this->context();

        $prepared = (new ImportCsvReader(new modX()))->prepareFile($path, $ctx);

        $this->assertNotSame($path, $prepared);
        $this->assertSame('UTF-8', $ctx->detectedEncoding);
        $this->assertStringStartsWith("pagetitle;parent\n", file_get_contents($prepared));
    }

    public function testPrepareFileConvertsWindows1251(): void
    {
        $source = "pagetitle;parent;article;content\nКорзинка;3;UTF8-TEST;Описание\n";
        $path = $this->tempBase . '/win1251.csv';
        file_put_contents($path, mb_convert_encoding($source, 'Windows-1251', 'UTF-8'));
        $ctx = $this->context();

        $prepared = (new ImportCsvReader(new modX()))->prepareFile($path, $ctx);

        $this->assertSame('Windows-1251', $ctx->detectedEncoding);
        $this->assertSame($source, file_get_contents($prepared));
    }

    public function testPrepareFileThrowsForMissingFile(): void
    {
        $this->expectException(\RuntimeException::class);

        (new ImportCsvReader(new modX()))->prepareFile($this->tempBase . '/absent.csv', $this->context());
    }

    private function csvWithCharacterAtBoundary(string $char, string $article): string
    {
        $prefix = "pagetitle;parent;article;content\nКорзинка;3;{$article};";
        $padding = str_repeat('a', self::SAMPLE_BYTES - 1 - strlen($prefix));

        return $prefix . $padding . $char . "\n";
    }

    private function context(): ImportCsvContext
    {
        // prepareFile() only touches detectedEncoding, so constructor promotion is not needed.
        $reflection = new ReflectionClass(ImportCsvContext::class);

        return $reflection->newInstanceWithoutConstructor();
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            is_dir($path) ? $this->removeDir($path) : @unlink($path);
        }

        @rmdir($dir);
    }
}
