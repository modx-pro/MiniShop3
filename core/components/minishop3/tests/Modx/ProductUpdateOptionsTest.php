<?php

declare(strict_types=1);

namespace MiniShop3\Tests\Modx;

use MiniShop3\Model\msCategory;
use MiniShop3\Model\msCategoryOption;
use MiniShop3\Model\msOption;
use MiniShop3\Model\msProduct;
use MiniShop3\Model\msProductData;
use MiniShop3\Model\msProductOption;
use MiniShop3\Processors\Product\Update;
use MiniShop3\Tests\Modx\Support\ExtraTestCase;

/**
 * Product\Update used to save form options with removeOther=true, which wiped
 * values of options the form never showed (they are not bound to the product's
 * categories) even when the user changed nothing (#1125).
 */
final class ProductUpdateOptionsTest extends ExtraTestCase
{
    private int $productId;

    private int $categoryId;

    private string $boundKey;

    private string $orphanKey;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAsSudo();
        $suffix = bin2hex(random_bytes(3));

        $category = $this->modx->newObject(msCategory::class);
        $category->fromArray([
            'pagetitle' => 'TB Options Category ' . $suffix,
            'alias' => 'tb-options-cat-' . $suffix,
            'published' => true,
            'class_key' => msCategory::class,
            'context_key' => 'web',
            'parent' => 0,
            'template' => 0,
        ]);
        self::assertTrue($category->save(), 'Failed to save msCategory resource');
        $this->categoryId = (int)$category->get('id');

        $product = $this->modx->newObject(msProduct::class);
        $product->fromArray([
            'pagetitle' => 'TB Options Product ' . $suffix,
            'alias' => 'tb-options-prod-' . $suffix,
            'published' => true,
            'class_key' => msProduct::class,
            'context_key' => 'web',
            'parent' => $this->categoryId,
            'template' => 0,
        ]);
        self::assertTrue($product->save(), 'Failed to save msProduct resource');
        $this->productId = (int)$product->get('id');

        $data = $this->modx->getObject(msProductData::class, ['id' => $this->productId]);
        if ($data === null) {
            $data = $this->modx->newObject(msProductData::class);
            $data->fromArray(['id' => $this->productId, 'price' => 10.0], '', true);
            self::assertTrue($data->save(), 'Failed to save msProductData with resource id');
        }

        // Bound to the product's category: the manager form renders this option.
        $this->boundKey = 'opt_bound_' . $suffix;
        $bound = $this->persistObject(msOption::class, [
            'key' => $this->boundKey,
            'caption' => 'Bound',
            'type' => 'textfield',
        ]);
        $this->persistObject(msCategoryOption::class, [
            'option_id' => $bound->get('id'),
            'category_id' => $this->categoryId,
            'active' => 1,
        ]);

        // Not bound to the category: the form never renders it.
        $this->orphanKey = 'opt_orphan_' . $suffix;
        $this->persistObject(msOption::class, [
            'key' => $this->orphanKey,
            'caption' => 'Orphan',
            'type' => 'textfield',
        ]);

        $this->persistObject(msProductOption::class, [
            'product_id' => $this->productId,
            'key' => $this->boundKey,
            'value' => 'a',
        ]);
        $this->persistObject(msProductOption::class, [
            'product_id' => $this->productId,
            'key' => $this->orphanKey,
            'value' => 'b',
        ]);
    }

    public function testSavingFormKeepsValuesOfOptionsItDidNotShow(): void
    {
        $this->modx->error->reset();
        $response = $this->runExtraProcessor(Update::class, $this->formProperties([
            $this->boundKey => '["a2"]',
        ]));
        $this->assertProcessorSuccess($response);

        $this->assertObjectExists(msProductOption::class, [
            'product_id' => $this->productId,
            'key' => $this->boundKey,
            'value' => 'a2',
        ]);
        $this->assertObjectExists(msProductOption::class, [
            'product_id' => $this->productId,
            'key' => $this->orphanKey,
            'value' => 'b',
        ]);
    }

    public function testClearingShownOptionStillDeletesItsValues(): void
    {
        $this->modx->error->reset();
        $response = $this->runExtraProcessor(Update::class, $this->formProperties([
            $this->boundKey => '[]',
        ]));
        $this->assertProcessorSuccess($response);

        self::assertSame(0, $this->modx->getCount(msProductOption::class, [
            'product_id' => $this->productId,
            'key' => $this->boundKey,
        ]));
        $this->assertObjectExists(msProductOption::class, [
            'product_id' => $this->productId,
            'key' => $this->orphanKey,
            'value' => 'b',
        ]);
    }

    /**
     * Request properties the manager product form sends, with options-* fields on top.
     *
     * @param array<string, string> $optionPayloads option key => raw options-* value
     * @return array<string, mixed>
     */
    private function formProperties(array $optionPayloads): array
    {
        $properties = [
            'id' => $this->productId,
            'pagetitle' => 'TB Options Product updated',
            'parent' => $this->categoryId,
            'context_key' => 'web',
            'class_key' => msProduct::class,
            'template' => 0,
        ];
        foreach ($optionPayloads as $key => $payload) {
            $properties['options-' . $key] = $payload;
        }

        return $properties;
    }
}
