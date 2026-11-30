<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

// PUBLIC has no credential-bearing db.php; allow an explicit local test bootstrap.
require (getenv('DISOWN_TEST_DB_BOOTSTRAP') ?: __DIR__ . '/../db.php');
require __DIR__ . '/../jamf_override.php';
require __DIR__ . '/../jamf.php';
require __DIR__ . '/../workflow_store.php';
require __DIR__ . '/../migrations/lib/jamf_override_migration.php';

$assertions = 0;
function override_assert(bool $condition, string $message): void
{
    global $assertions;
    $assertions++;
    if (!$condition) {
        throw new RuntimeException($message);
    }
}
function override_row(mysqli $mysqli, int $id): array
{
    return $mysqli->query('SELECT * FROM requests WHERE id = ' . $id)->fetch_assoc() ?: [];
}
function override_audit_count(mysqli $mysqli, int $id, string $action): int
{
    $stmt = $mysqli->prepare('SELECT COUNT(*) FROM request_audit_log WHERE request_id = ? AND action = ?');
    $stmt->bind_param('is', $id, $action);
    $stmt->execute();
    $count = (int) $stmt->get_result()->fetch_row()[0];
    $stmt->close();
    return $count;
}
function override_observation(bool $active, bool $trash, bool $lookupOk = true): array
{
    return ['active_lookup_ok' => $lookupOk, 'trash_lookup_ok' => $lookupOk,
        'active' => ['found' => $active, 'is_managed' => $active ? true : null],
        'trash' => ['found' => $trash, 'is_managed' => true, 'last_checkin' => '2026-11-20 08:00:00']];
}

$reason = 'Gerät defekt, manuell in Jamf entfernt';
$observeCalls = 0;
$trashOnly = static function (string $serial) use (&$observeCalls): array {
    $observeCalls++;
    return override_observation(false, true);
};
$noObserve = static function (string $serial): array {
    throw new RuntimeException('Jamf darf hier nicht gelesen werden.');
};

try {
    // Shadow real tables on this connection. No real request or audit can change.
    $mysqli->query("CREATE TEMPORARY TABLE requests (
        id INT PRIMARY KEY, serial VARCHAR(190) NOT NULL,
        jamf_unenroll_state VARCHAR(32) NOT NULL DEFAULT 'not_started',
        jamf_unenrolled TINYINT NOT NULL DEFAULT 0, jamf_unenroll_error TEXT NULL,
        jamf_command_accepted_at DATETIME NULL, jamf_command_status VARCHAR(32) NULL,
        jamf_last_checked_at DATETIME NULL, jamf_observed_location VARCHAR(16) NULL,
        jamf_active_absent_at DATETIME NULL, jamf_trash_observed_at DATETIME NULL,
        jamf_reenrollment_detected_at DATETIME NULL,
        jamf_unenrolled_at DATETIME NULL, jamf_verified_unmanaged_at DATETIME NULL,
        jamf_next_check_at DATETIME NULL, jamf_check_attempts INT UNSIGNED NOT NULL DEFAULT 0,
        jamf_last_http_status SMALLINT UNSIGNED NULL, jamf_response_class VARCHAR(64) NULL,
        jamf_command_id VARCHAR(128) NULL, jamf_command_status_checked_at DATETIME NULL,
        jamf_observed_is_managed TINYINT(1) NULL,
        asm_disowned TINYINT NOT NULL DEFAULT 0, asm_manual_done TINYINT NOT NULL DEFAULT 0,
        mail_sent TINYINT NOT NULL DEFAULT 0, completed_by VARCHAR(100) NULL
    ) ENGINE=InnoDB");
    $mysqli->query('CREATE TEMPORARY TABLE request_audit_log (
        id INT AUTO_INCREMENT PRIMARY KEY, request_id INT, action VARCHAR(100),
        admin_user VARCHAR(100), details TEXT
    ) ENGINE=InnoDB');

    $first = disown_migrate_jamf_manual_override($mysqli);
    $second = disown_migrate_jamf_manual_override($mysqli);
    override_assert(count($first['added_columns']) === 3, 'Migration adds three columns.');
    override_assert($second['added_columns'] === [], 'Migration is repeatable.');

    // 900001 mirrors the stuck production case: admin special release, device already in trash,
    // no DISOWN command, last recheck failed.
    $stuck = "'failed', 0, 'Jamf-Abmeldung ist fehlgeschlagen oder nicht bestätigt.', NULL, NULL, 'trash', NOW(), NOW(), NULL, 0, 0, 0, NULL";
    $mysqli->query("INSERT INTO requests (id, serial, jamf_unenroll_state, jamf_unenrolled, jamf_unenroll_error,
        jamf_command_accepted_at, jamf_command_status, jamf_observed_location, jamf_active_absent_at,
        jamf_trash_observed_at, jamf_reenrollment_detected_at, asm_disowned, asm_manual_done, mail_sent, completed_by) VALUES
        (900001, 'TESTOVR01', {$stuck}),
        (900002, 'TESTOVR02', 'manual_intervention_required', 0, NULL, NULL, NULL, 'trash', NOW(), NOW(), NULL, 0, 0, 0, NULL),
        (900003, 'TESTOVR03', 'pending_device', 0, NULL, NOW(), NULL, 'trash', NOW(), NOW(), NULL, 0, 0, 0, NULL),
        (900004, 'TESTOVR04', {$stuck}),
        (900005, 'TESTOVR05', 'failed', 0, 'x', NULL, NULL, 'trash', NOW(), NOW(), NOW(), 0, 0, 0, NULL),
        (900006, 'TESTOVR06', 'failed', 0, 'x', NULL, NULL, 'trash', NOW(), NOW(), NULL, 0, 0, 0, 'history-import'),
        (900007, 'TESTOVR07', 'not_started', 0, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 0, 0, 0, NULL),
        (900008, 'TESTOVR08', 'failed', 0, 'x', NULL, NULL, 'active', NULL, NULL, NULL, 0, 0, 0, NULL),
        (900009, 'TESTOVR09', 'failed', 0, 'x', NULL, NULL, 'trash', NOW(), NOW(), NULL, 0, 0, 1, NULL),
        (900010, 'TESTOVR10', {$stuck}),
        (900011, 'TESTOVR11', {$stuck})");

    // Before: the stuck case has no release basis and is eligible for an override.
    $row = override_row($mysqli, 900001);
    override_assert(!disown_request_has_release_basis($row), 'Stuck case has no release basis before override.');
    override_assert(!disown_request_allows_asm($row), 'Stuck case blocks ASM before override.');
    override_assert(disown_jamf_manual_override_block_reason($row) === null, 'Stuck case is eligible.');
    override_assert(!disown_request_has_jamf_manual_override($row), 'No override before applying.');

    // Apply.
    $applied = disown_apply_jamf_manual_override($mysqli, 900001, 'admin@test', "  {$reason}\n ", $trashOnly);
    override_assert($applied['ok'] === true, 'Override succeeds: ' . $applied['message']);
    override_assert($observeCalls === 1, 'Jamf is re-read exactly once, read-only.');
    $row = override_row($mysqli, 900001);
    override_assert($row['jamf_manual_override_by'] === 'admin@test', 'Override stores the admin.');
    override_assert($row['jamf_manual_override_reason'] === $reason, 'Override stores the normalized reason.');
    override_assert($row['jamf_manual_override_at'] !== null, 'Override stores the timestamp.');
    override_assert($row['jamf_unenroll_state'] === 'failed', 'Override does not fake a Jamf state.');
    override_assert(disown_request_has_jamf_manual_override($row), 'Override is recognized.');
    override_assert(disown_request_has_release_basis($row), 'Override creates a release basis.');
    override_assert(disown_request_allows_asm($row), 'Override allows ASM/ADE.');
    override_assert(override_audit_count($mysqli, 900001, 'JAMF_MANUAL_OVERRIDE') === 1, 'Override is audited once.');
    $details = (string) $mysqli->query('SELECT details FROM request_audit_log WHERE request_id = 900001')->fetch_row()[0];
    override_assert(str_contains($details, $reason) && str_contains($details, 'kein Jamf-Schreibzugriff'), 'Audit names reason and no Jamf write.');

    // A later state change by the normal recheck keeps the override while the device stays in the trash.
    $mysqli->query("UPDATE requests SET jamf_unenroll_state = 'manual_intervention_required' WHERE id = 900001");
    override_assert(disown_request_allows_asm(override_row($mysqli, 900001)), 'Override survives manual-intervention state.');
    // If Jamf later sees the device active again, the override no longer authorizes ASM.
    $mysqli->query("UPDATE requests SET jamf_observed_location = 'active' WHERE id = 900001");
    override_assert(!disown_request_has_release_basis(override_row($mysqli, 900001)), 'Override is void once the device is active.');
    $mysqli->query("UPDATE requests SET jamf_observed_location = 'trash', jamf_reenrollment_detected_at = NOW() WHERE id = 900001");
    override_assert(!disown_request_has_release_basis(override_row($mysqli, 900001)), 'Override is void after re-enrollment.');

    // Second override is refused.
    $again = disown_apply_jamf_manual_override($mysqli, 900004, 'admin@test', $reason, $trashOnly);
    override_assert($again['ok'] === true, 'Independent stuck case can be overridden.');
    // End to end: after the override, "Freigabe fortsetzen" runs the normal unenroll path.
    // Jamf (simulated, no network) still shows the device only in the trash and sends no command.
    $jamfRequests = [];
    $trashTransport = static function (array $request) use (&$jamfRequests): array {
        $jamfRequests[] = strtoupper((string) ($request['method'] ?? 'GET')) . ' ' . (string) ($request['url'] ?? '');
        $isTrash = stripos((string) ($request['url'] ?? ''), 'inTrash=true') !== false;
        $devices = $isTrash ? [['serialNumber' => 'TESTOVR04', 'UDID' => 'TEST-UDID-OVR04', 'isManaged' => true,
            'name' => 'Test-iPad', 'modified' => '2026-11-25 12:30:00', 'lastCheckin' => '2026-11-20 08:00:00']] : [];
        return ['http_status' => 200, 'body' => json_encode(['devices' => $devices], JSON_THROW_ON_ERROR), 'transport_error' => ''];
    };
    $testConfig = ['JAMF_URL' => 'https://jamf.invalid', 'JAMF_NETWORK_ID' => 'test-network', 'JAMF_API_KEY' => 'test-key'];
    $continue = jamf_unenroll_by_serial('TESTOVR04', true, $trashTransport, $testConfig);
    override_assert($continue['response_class'] === 'already_in_trash_unverified', 'Continue path classifies the trash record.');
    override_assert(($continue['observed_location'] ?? '') === 'trash', 'Continue path reports the observed trash location.');
    override_assert(!empty($jamfRequests) && array_filter($jamfRequests, static fn(string $r): bool => !str_starts_with($r, 'GET ')) === [],
        'Continue path only reads from Jamf: ' . implode(', ', $jamfRequests));
    persist_jamf_workflow_result($mysqli, 900004, $continue);
    $row = override_row($mysqli, 900004);
    override_assert($row['jamf_observed_location'] === 'trash', 'Persisted location stays trash.');
    override_assert($row['jamf_unenroll_state'] === 'manual_intervention_required', 'Persisted state stays unverified.');
    override_assert(disown_request_allows_asm($row), 'After continue, ASM/ADE is allowed via the override.');

    $twice = disown_apply_jamf_manual_override($mysqli, 900004, 'admin@test', $reason, $noObserve);
    override_assert($twice['ok'] === false && str_contains($twice['message'], 'bereits ein Override'), 'Second override is refused.');
    override_assert(override_audit_count($mysqli, 900004, 'JAMF_MANUAL_OVERRIDE') === 1, 'Refused override adds no audit.');

    // Input validation happens before Jamf is read.
    foreach ([[900002, 'zu kurz'], [900002, str_repeat('x', 501)], [0, $reason], [900099, $reason]] as [$id, $text]) {
        $res = disown_apply_jamf_manual_override($mysqli, $id, 'admin@test', $text, $id === 900099 ? $noObserve : $noObserve);
        override_assert($res['ok'] === false, 'Invalid input is refused for #' . $id . '.');
    }
    $res = disown_apply_jamf_manual_override($mysqli, 900002, '  ', $reason, $noObserve);
    override_assert($res['ok'] === false, 'Missing admin is refused.');
    override_assert(override_row($mysqli, 900002)['jamf_manual_override_at'] === null, 'Refused input changes nothing.');

    // Eligibility rules (Jamf is never read for ineligible requests).
    $blocked = [
        900003 => 'reguläre Freigabegrundlage',
        900005 => 'erneute Jamf-Anmeldung',
        900006 => 'Historische Importe',
        900007 => 'manuell prüfen',
        900008 => 'nicht im Jamf-Trash',
        900009 => 'über den Jamf-Schritt hinaus',
    ];
    foreach ($blocked as $id => $needle) {
        $res = disown_apply_jamf_manual_override($mysqli, $id, 'admin@test', $reason, $noObserve);
        override_assert($res['ok'] === false && str_contains($res['message'], $needle), "#{$id} is refused ({$needle}): " . $res['message']);
        override_assert(override_row($mysqli, $id)['jamf_manual_override_at'] === null, "#{$id} stays unchanged.");
    }

    // Live Jamf re-read must still show the device only in the trash.
    $active = disown_apply_jamf_manual_override($mysqli, 900010, 'admin@test', $reason,
        static fn(string $s): array => override_observation(true, false));
    override_assert($active['ok'] === false && str_contains($active['message'], 'wieder aktiv'), 'Active device is refused.');
    $gone = disown_apply_jamf_manual_override($mysqli, 900010, 'admin@test', $reason,
        static fn(string $s): array => override_observation(false, false));
    override_assert($gone['ok'] === false && str_contains($gone['message'], 'nicht mehr im Jamf-Trash'), 'Missing trash record is refused.');
    $unreadable = disown_apply_jamf_manual_override($mysqli, 900010, 'admin@test', $reason,
        static fn(string $s): array => override_observation(false, true, false));
    override_assert($unreadable['ok'] === false && str_contains($unreadable['message'], 'nicht sicher gelesen'), 'Unreadable Jamf is refused.');
    $throws = disown_apply_jamf_manual_override($mysqli, 900011, 'admin@test', $reason,
        static function (string $s): array { throw new RuntimeException('Jamf-Timeout'); });
    override_assert($throws['ok'] === false && $throws['message'] === 'Jamf-Timeout', 'Jamf errors are reported.');
    foreach ([900010, 900011] as $id) {
        override_assert(override_row($mysqli, $id)['jamf_manual_override_at'] === null, "#{$id} rolled back.");
        override_assert(override_audit_count($mysqli, $id, 'JAMF_MANUAL_OVERRIDE') === 0, "#{$id} has no override audit.");
    }

    // Every explicit column list that feeds the workflow rules must carry the override fields,
    // otherwise the admin portal silently ignores a documented override.
    foreach (['admin.php', 'asm_release.php', 'jamf_cleanup.php', 'settings.php'] as $sourceFile) {
        $source = (string) file_get_contents(__DIR__ . '/../' . $sourceFile);
        preg_match_all('/SELECT\s+(?:(?!\bFROM\b).)*?\bjamf_observed_location\b(?:(?!\bFROM\b).)*?\bFROM\b/si', $source, $selects);
        foreach ($selects[0] as $index => $select) {
            foreach (['jamf_manual_override_at', 'jamf_manual_override_by', 'jamf_manual_override_reason', 'jamf_reenrollment_detected_at'] as $column) {
                override_assert(str_contains($select, $column), "{$sourceFile}: SELECT #" . ($index + 1) . " lädt {$column} nicht.");
            }
        }
    }

    echo "Jamf-Override-Tests erfolgreich: {$assertions} Assertions.\n";
    echo "Alle Jamf-Beobachtungen waren injizierte Fixtures; nur verbindungsgebundene temporäre Tabellen.\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'FEHLER: ' . $e->getMessage() . "\n");
    exit(1);
}
