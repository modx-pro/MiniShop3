<?php

declare(strict_types=1);

namespace MiniShop3\Tests\Unit\Services\Product;

use MiniShop3\Model\msProductData;
use MiniShop3\Model\msProductOption;
use MiniShop3\Services\Product\ProductOptionsWriter;
use MODX\Revolution\modX;
use PHPUnit\Framework\TestCase;

final class ProductOptionsWriterSyncTest extends TestCase
{
    /**
     * @param array<string,mixed> $fields
     * @param array<string,array<string,mixed>> $fieldMeta
     * @return array{0:ProductOptionsWriter,1:msProductData,2:object,3:object}
     */
    private function makeWriter(array $fields, array $fieldMeta): array
    {
        $optionStub = new class extends msProductOption {
            /** @var list<array{productId:int,options:array,removeOther:bool}> */
            public array $calls = [];

            public function __construct()
            {
            }

            public function saveProductOptions($product_id, $options, $removeOther = true)
            {
                $this->calls[] = [
                    'productId' => (int) $product_id,
                    'options' => $options,
                    'removeOther' => $removeOther,
                ];
                return true;
            }
        };

        $modx = new class extends modX {
            /** @var list<array{sql:string,params:array<mixed>}> */
            public array $queries = [];
            public ?msProductOption $optionStub = null;

            public function __construct()
            {
            }

            public function newObject($className = '', $properties = [])
            {
                if ($className === msProductOption::class && $this->optionStub !== null) {
                    return $this->optionStub;
                }

                return null;
            }

            public function getTableName($className = '', $includeDb = false)
            {
                return 'modx_ms3_product_data';
            }

            public function escape($field)
            {
                return '`' . $field . '`';
            }

            public function prepare($sql, $options = array())
            {
                $queries = &$this->queries;

                return new class($sql, $queries) {
                    private string $sql;
                    /** @var list<array{sql:string,params:array<mixed>}> */
                    private array $queriesRef;

                    /**
                     * @param list<array{sql:string,params:array<mixed>}> $queries
                     */
                    public function __construct(string $sql, array &$queries)
                    {
                        $this->sql = $sql;
                        $this->queriesRef = &$queries;
                    }

                    /**
                     * @param array<mixed>|null $input_parameters
                     */
                    public function execute($input_parameters = null): bool
                    {
                        $this->queriesRef[] = [
                            'sql' => $this->sql,
                            'params' => is_array($input_parameters) ? $input_parameters : [],
                        ];

                        return true;
                    }
                };
            }
        };

        $modx->optionStub = $optionStub;

        $productData = new class($fields, $fieldMeta) extends msProductData {
            /** @var array<string,mixed> */
            private array $data;
            /** @var array<string,mixed> */
            public $_fieldMeta = [];
            /** @var array<string,mixed> */
            protected $_fields = [];

            /**
             * @param array<string,mixed> $fields
             * @param array<string,array<string,mixed>> $fieldMeta
             */
            public function __construct(array $fields, array $fieldMeta)
            {
                $this->data = $fields;
                $this->_fieldMeta = $fieldMeta;
                $this->_fields = $fields;
            }

            public function get($k, $format = null, $formatTemplate = null)
            {
                if (is_string($k)) {
                    return $this->data[$k] ?? null;
                }

                return [];
            }

            public function set($k, $v = null, $vType = '')
            {
                if (is_array($k)) {
                    foreach ($k as $key => $value) {
                        $this->set($key, $value);
                    }
                    return $this;
                }

                $this->data[(string) $k] = $v;
                $this->_fields[(string) $k] = $v;
                return $this;
            }
        };

        return [new ProductOptionsWriter($modx), $productData, $modx, $optionStub];
    }

    public function testExplicitOptionsSyncJsonColumnAndPersist(): void
    {
        [$writer, $productData, $modx, $optionStub] = $this->makeWriter(
            ['id' => 10, 'color' => null, 'size' => null, 'tags' => null],
            ['id' => ['phptype' => 'integer'], 'color' => ['phptype' => 'json'], 'size' => ['phptype' => 'json'], 'tags' => ['phptype' => 'json']]
        );

        $writer->saveOptions($productData, ['color' => ['red']], true);

        self::assertCount(1, $optionStub->calls);
        self::assertSame(['color' => ['red']], $optionStub->calls[0]['options']);
        self::assertSame(['red'], $productData->get('color'));
        self::assertCount(1, $modx->queries);
        self::assertStringContainsString('`color` = ?', $modx->queries[0]['sql']);
        self::assertSame(['["red"]', 10], $modx->queries[0]['params']);
    }

    public function testExplicitOptionsUpdateStaleJsonColumn(): void
    {
        [$writer, $productData, $modx] = $this->makeWriter(
            ['id' => 11, 'color' => ['red'], 'size' => null, 'tags' => null],
            ['id' => ['phptype' => 'integer'], 'color' => ['phptype' => 'json'], 'size' => ['phptype' => 'json'], 'tags' => ['phptype' => 'json']]
        );

        $writer->saveOptions($productData, ['color' => ['blue']], true);

        self::assertSame(['blue'], $productData->get('color'));
        self::assertCount(1, $modx->queries);
        self::assertSame(['["blue"]', 11], $modx->queries[0]['params']);
    }

    public function testExplicitOptionsClearMissingJsonColumnsWhenRemoveOther(): void
    {
        [$writer, $productData, $modx] = $this->makeWriter(
            ['id' => 12, 'color' => ['red'], 'size' => ['XL'], 'tags' => ['old']],
            ['id' => ['phptype' => 'integer'], 'color' => ['phptype' => 'json'], 'size' => ['phptype' => 'json'], 'tags' => ['phptype' => 'json']]
        );

        $writer->saveOptions($productData, ['color' => ['blue']], true);

        self::assertSame(['blue'], $productData->get('color'));
        self::assertNull($productData->get('size'));
        self::assertNull($productData->get('tags'));
        self::assertCount(1, $modx->queries);
        self::assertStringContainsString('`color` = ?', $modx->queries[0]['sql']);
        self::assertStringContainsString('`size` = ?', $modx->queries[0]['sql']);
        self::assertStringContainsString('`tags` = ?', $modx->queries[0]['sql']);
        self::assertSame(['["blue"]', null, null, 12], $modx->queries[0]['params']);
    }

    public function testNoUpdateWhenJsonColumnAlreadyMatches(): void
    {
        [$writer, $productData, $modx, $optionStub] = $this->makeWriter(
            ['id' => 13, 'color' => ['blue'], 'size' => null, 'tags' => null],
            ['id' => ['phptype' => 'integer'], 'color' => ['phptype' => 'json'], 'size' => ['phptype' => 'json'], 'tags' => ['phptype' => 'json']]
        );

        $writer->saveOptions($productData, ['color' => ['blue']], true);

        self::assertSame([], $modx->queries);
        self::assertCount(1, $optionStub->calls);
    }

    public function testImplicitNullOptionsPathDoesNotRunJsonColumnMirror(): void
    {
        [$writer, $productData, $modx] = $this->makeWriter(
            ['id' => 14, 'color' => ['red'], 'size' => null, 'tags' => null],
            ['id' => ['phptype' => 'integer'], 'color' => ['phptype' => 'json']]
        );

        $writer->saveOptions($productData, null, true);

        self::assertSame([], $modx->queries);
    }

    public function testExplicitOptionsSkipRepeaterJsonFields(): void
    {
        [$writer, $productData, $modx] = $this->makeWriter(
            ['id' => 16, 'color' => ['red'], 'attributes' => [['k' => 'v']]],
            [
                'id' => ['phptype' => 'integer'],
                'color' => ['phptype' => 'json'],
                'attributes' => ['phptype' => 'json'],
            ]
        );

        $writer->saveOptions($productData, ['color' => ['blue']], true, ['attributes']);

        self::assertSame(['blue'], $productData->get('color'));
        self::assertSame([['k' => 'v']], $productData->get('attributes'));
        self::assertCount(1, $modx->queries);
        self::assertStringContainsString('`color` = ?', $modx->queries[0]['sql']);
        self::assertStringNotContainsString('`attributes`', $modx->queries[0]['sql']);
    }

    public function testRemoveOtherFalseDoesNotClearMissingJsonColumns(): void
    {
        [$writer, $productData, $modx] = $this->makeWriter(
            ['id' => 15, 'color' => ['red'], 'size' => ['XL'], 'tags' => null],
            ['id' => ['phptype' => 'integer'], 'color' => ['phptype' => 'json'], 'size' => ['phptype' => 'json'], 'tags' => ['phptype' => 'json']]
        );

        $writer->saveOptions($productData, ['color' => ['blue']], false);

        self::assertSame(['blue'], $productData->get('color'));
        self::assertSame(['XL'], $productData->get('size'));
        self::assertCount(1, $modx->queries);
        self::assertSame(['["blue"]', 15], $modx->queries[0]['params']);
    }
}
