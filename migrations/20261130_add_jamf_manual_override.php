<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
require __DIR__ . '/../db.php';
require __DIR__ . '/lib/jamf_override_migration.php';

try {
    $result = disown_migrate_jamf_manual_override($mysqli);
    echo 'Jamf-Override: ' . count($result['added_columns']) . " neue Spalten. Keine Anträge freigegeben.\n";
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
