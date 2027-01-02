<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Adds combo_config column to ms3_extra_fields.
 *
 * Stores select/combo source configuration (e.g. model-backed options) as JSON.
 * Kept separate from select_options, which remains the legacy static "value==label"
 * format consumed by DynamicField.
 */
final class AddComboConfigToExtraFields extends AbstractMigration
{
    public function up(): void
    {
        $table = $this->table('ms3_extra_fields');

        if (!$table->hasColumn('combo_config')) {
            $table->addColumn('combo_config', 'text', [
                'null' => true,
                'after' => 'select_options',
                'comment' => 'JSON combo source config (source.type=model|static) for ms3-combo-select',
            ]);
            $table->update();
        }
    }

    public function down(): void
    {
        $table = $this->table('ms3_extra_fields');

        if ($table->hasColumn('combo_config')) {
            $table->removeColumn('combo_config');
            $table->update();
        }
    }
}
