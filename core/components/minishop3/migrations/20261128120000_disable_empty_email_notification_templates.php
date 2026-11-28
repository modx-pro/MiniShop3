<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * #846: before the UI hint change, an empty email template disabled that
 * notification. Preserve that intent instead of silently switching existing
 * configs to the new tpl.msEmail fallback.
 */
final class DisableEmptyEmailNotificationTemplates extends AbstractMigration
{
    public function up(): void
    {
        $prefix = $this->getAdapter()->getOption('table_prefix');
        $table = $prefix . 'ms3_notification_configs';
        $pdo = $this->getAdapter()->getConnection();

        $stmt = $pdo->prepare(
            "UPDATE `{$table}` SET `enabled` = 0"
            . " WHERE `channel` = 'email' AND `enabled` = 1"
            . " AND (`template` IS NULL OR TRIM(`template`) = '')"
        );
        $stmt->execute();
    }

    public function down(): void
    {
        // Intentionally empty: do not re-enable notifications that were
        // deliberately silent before the default chunk fallback existed.
    }
}
