<?php

declare(strict_types=1);

namespace MiniShop3\Tests\Unit\Services\Product\Import;

use MiniShop3\Services\Product\Import\ImportCsvContext;
use MiniShop3\Services\Product\Import\ImportCsvReader;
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

    public function testReadSampleOfShortUtf8FileIsUntouched(): void
    {
        $path = $this->tempBase . '/short.csv';
        $content = "pagetitle;parent\nКорзинка;3\n";
        file_put_contents($path, $content);

        $this->assertSame($content, ImportCsvReader::readSample($path));
        $this->assertSame('UTF-8', ImportCsvReader::detectEncoding(ImportCsvReader::readSample($path)));
    }

    public function testReadSampleOfMissingFileIsEmpty(): void
    {
        $this->assertSame('', ImportCsvReader::readSample($this->tempBase . '/absent.csv'));
    }

    public function testDetectEncodingRepairsExternallyTruncatedUtf8(): void
    {
        $content = 'pagetitle;content;' . str_repeat('а', 100) . 'я';
        $truncated = substr($content, 0, -1);

        $this->assertTrue(mb_check_encoding($content, 'UTF-8'));
        $this->assertFalse(mb_check_encoding($truncated, 'UTF-8'));
        $this->assertSame('UTF-8', ImportCsvReader::detectEncoding($truncated));
    }

    public function testDetectEncodingKeepsWindows1251(): void
    {
        $content = mb_convert_encoding(
            "pagetitle;parent;article;content\nКорзинка;3;UTF8-TEST;" . str_repeat('я', 2000) . "\n",
            'Windows-1251',
            'UTF-8'
        );
        $path = $this->tempBase . '/win1251.csv';
        file_put_contents($path, $content);

        $this->assertSame('Windows-1251', ImportCsvReader::detectEncoding(ImportCsvReader::readSample($path)));
    }

    public function testPrepareFileReturnsOriginalPathForUtf8WithoutBom(): void
    {
        $path = $this->tempBase . '/plain.csv';
        file_put_contents($path, $this->csvWithCharacterAtBoundary('я', 'UTF8-TEST'));
        $ctx = $this->context();

        $prepared = (new ImportCsvReader(new \MODX\Revolution\modX()))->prepareFile($path, $ctx);

        $this->assertSame($path, $prepared);
        $this->assertSame('UTF-8', $ctx->detectedEncoding);
    }

    public function testPrepareFileStripsUtf8Bom(): void
    {
        $path = $this->tempBase . '/bom.csv';
        file_put_contents($path, "\xEF\xBB\xBF" . "pagetitle;parent\nКорзинка;3\n");
        $ctx = $this->context();

        $prepared = (new ImportCsvReader(new \MODX\Revolution\modX()))->prepareFile($path, $ctx);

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

        $prepared = (new ImportCsvReader(new \MODX\Revolution\modX()))->prepareFile($path, $ctx);

        $this->assertSame('Windows-1251', $ctx->detectedEncoding);
        $this->assertSame($source, file_get_contents($prepared));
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
