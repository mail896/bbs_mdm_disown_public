<?php

declare(strict_types=1);

require_once __DIR__ . '/jamf_state_migration.php';

/** Additive, repeatable migration; existing requests keep their state and gain no release basis. */
function disown_migrate_jamf_manual_override(mysqli $mysqli, string $table = 'requests'): array
{
    $tableSql = disown_migration_identifier($table);
    $columns = [
        'jamf_manual_override_at' => 'DATETIME NULL',
        'jamf_manual_override_by' => 'VARCHAR(190) NULL',
        'jamf_manual_override_reason' => 'VARCHAR(500) NULL',
    ];
    $added = [];
    foreach ($columns as $column => $definition) {
        if (!disown_migration_column_exists($mysqli, $table, $column)) {
            $columnSql = disown_migration_identifier($column);
            if (!$mysqli->query("ALTER TABLE {$tableSql} ADD COLUMN {$columnSql} {$definition}")) {
                throw new RuntimeException('Jamf-Override: Spalte konnte nicht angelegt werden.');
            }
            $added[] = $column;
        }
    }
    return ['added_columns' => $added];
}
