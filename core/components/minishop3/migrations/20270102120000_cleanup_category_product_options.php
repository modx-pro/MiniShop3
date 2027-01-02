<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Delete option values written for categories instead of products (#1192).
 *
 * Before the class_key fix in OptionCategoryService::getProductsInCategory(),
 * manual xPDO queries selected all child resources of a category, including
 * nested msCategory records and plain modResource documents, and inserted them
 * into ms3_product_options with empty values (22% of the table on the reported
 * catalog). Legitimate category option bindings live in ms3_category_options
 * and are untouched.
 *
 * Deletes rows whose product_id references a non-product resource (category or
 * other MODX document class). LOWER() makes the product check case-safe on
 * case-sensitive/case-acute MySQL collations, where a bare LIKE '%msProduct'
 * would delete every legitimate product row. Both FQCN 'MiniShop3\Model\msProduct'
 * and legacy 'msProduct' are kept. Rows with a missing resource are left alone.
 */
final class CleanupCategoryProductOptions extends AbstractMigration
{
    public function up(): void
    {
        if (!$this->hasTable('ms3_product_options') || !$this->hasTable('site_content')) {
            return;
        }

        $prefix = (string) $this->getAdapter()->getOption('table_prefix');
        $this->execute(self::cleanupSql($prefix));
    }

    public function down(): void
    {
        $this->output->writeln(
            '<comment>CleanupCategoryProductOptions::down: deleted option rows cannot be restored.</comment>'
        );
    }

    /**
     * Portable cleanup statement (MySQL and SQLite once backticks are normalized).
     */
    private static function cleanupSql(string $prefix): string
    {
        $options = '`' . $prefix . 'ms3_product_options`';
        $resources = '`' . $prefix . 'site_content`';

        return "DELETE FROM {$options} "
            . "WHERE `product_id` IN (SELECT `id` FROM {$resources} "
            . "WHERE `class_key` IS NULL OR LOWER(`class_key`) NOT LIKE '%msproduct')";
    }
}
