<?php

declare(strict_types=1);

require_once __DIR__ . '/workflow_state.php';

const DISOWN_JAMF_OVERRIDE_REASON_MIN = 10;
const DISOWN_JAMF_OVERRIDE_REASON_MAX = 500;

/**
 * Documents that an admin manually removed a device from Jamf (e.g. defective device moved
 * to the Jamf trash before DISOWN could send its own command). Never writes to Jamf.
 * The caller must enforce Critical Mode, CSRF and the explicit confirmation.
 *
 * @param callable(string): array<string, mixed> $observe read-only Jamf observation by serial
 * @return array{ok: bool, message: string}
 */
function disown_apply_jamf_manual_override(
    mysqli $mysqli,
    int $requestId,
    string $adminUser,
    string $reason,
    callable $observe
): array {
    $reason = trim(preg_replace('/\s+/u', ' ', $reason) ?? '');
    $adminUser = trim($adminUser);
    if ($requestId <= 0) {
        return ['ok' => false, 'message' => 'Bitte gib eine gültige Antrag-ID ein.'];
    }
    if ($adminUser === '') {
        return ['ok' => false, 'message' => 'Angemeldeter Admin konnte nicht ermittelt werden.'];
    }
    $reasonLength = mb_strlen($reason);
    if ($reasonLength < DISOWN_JAMF_OVERRIDE_REASON_MIN || $reasonLength > DISOWN_JAMF_OVERRIDE_REASON_MAX) {
        return ['ok' => false, 'message' => 'Die Begründung muss zwischen '
            . DISOWN_JAMF_OVERRIDE_REASON_MIN . ' und ' . DISOWN_JAMF_OVERRIDE_REASON_MAX . ' Zeichen lang sein.'];
    }

    $mysqli->begin_transaction();
    try {
        $stmt = $mysqli->prepare('SELECT * FROM requests WHERE id = ? FOR UPDATE');
        if (!$stmt) {
            throw new RuntimeException('Antrag konnte nicht geladen werden.');
        }
        $stmt->bind_param('i', $requestId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc() ?: null;
        $stmt->close();
        if (!$row) {
            throw new RuntimeException('Antrag #' . $requestId . ' wurde nicht gefunden.');
        }
        $blockReason = disown_jamf_manual_override_block_reason($row);
        if ($blockReason !== null) {
            throw new RuntimeException('Antrag #' . $requestId . ': ' . $blockReason);
        }

        $serial = strtoupper(trim((string) ($row['serial'] ?? '')));
        if ($serial === '') {
            throw new RuntimeException('Antrag #' . $requestId . ' hat keine Seriennummer.');
        }
        $observation = $observe($serial);
        $active = is_array($observation['active'] ?? null) ? $observation['active'] : [];
        $trash = is_array($observation['trash'] ?? null) ? $observation['trash'] : [];
        if (empty($observation['active_lookup_ok']) || empty($observation['trash_lookup_ok'])) {
            throw new RuntimeException('Jamf konnte gerade nicht sicher gelesen werden; kein Override gespeichert.');
        }
        if (!empty($active['found'])) {
            throw new RuntimeException('Das Gerät ist in Jamf wieder aktiv; kein Override möglich.');
        }
        if (empty($trash['found'])) {
            throw new RuntimeException('Das Gerät liegt nicht mehr im Jamf-Trash; kein Override möglich.');
        }

        $update = $mysqli->prepare(
            "UPDATE requests SET jamf_manual_override_at = NOW(), jamf_manual_override_by = ?,
                jamf_manual_override_reason = ?, jamf_observed_location = 'trash', jamf_last_checked_at = NOW()
             WHERE id = ? AND jamf_manual_override_at IS NULL"
        );
        if (!$update) {
            throw new RuntimeException('Override konnte nicht vorbereitet werden.');
        }
        $update->bind_param('ssi', $adminUser, $reason, $requestId);
        if (!$update->execute() || $update->affected_rows !== 1) {
            $update->close();
            throw new RuntimeException('Override konnte nicht gespeichert werden.');
        }
        $update->close();

        $trashManaged = array_key_exists('is_managed', $trash)
            ? ($trash['is_managed'] === true ? 'ja' : ($trash['is_managed'] === false ? 'nein' : 'unbekannt'))
            : 'unbekannt';
        $details = 'Seriennummer: ' . $serial
            . '; Begründung: ' . $reason
            . '; Jamf read-only: aktiv nicht gefunden, Trash gefunden, Trash verwaltet: ' . $trashManaged
            . (trim((string) ($trash['last_checkin'] ?? '')) !== '' ? ', letzter Check-in: ' . trim((string) $trash['last_checkin']) : '')
            . '; Profilentfernung nicht verifiziert; kein Jamf-Schreibzugriff ausgeführt.';
        $action = 'JAMF_MANUAL_OVERRIDE';
        $audit = $mysqli->prepare('INSERT INTO request_audit_log (request_id, action, admin_user, details) VALUES (?, ?, ?, ?)');
        if (!$audit) {
            throw new RuntimeException('Audit-Eintrag konnte nicht vorbereitet werden.');
        }
        $audit->bind_param('isss', $requestId, $action, $adminUser, $details);
        if (!$audit->execute()) {
            $audit->close();
            throw new RuntimeException('Audit-Eintrag konnte nicht gespeichert werden.');
        }
        $audit->close();

        $mysqli->commit();
        return ['ok' => true, 'message' => 'Override für Antrag #' . $requestId . ' (' . $serial
            . ') dokumentiert. Im Adminportal kann jetzt „Freigabe fortsetzen“ ASM/ADE ausführen; Mail bleibt manuell.'];
    } catch (Throwable $e) {
        $mysqli->rollback();
        return ['ok' => false, 'message' => $e->getMessage()];
    }
}
