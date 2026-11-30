<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

// Load only the pure helper from admin.php; no database, Jamf, Apple or mail.
$source = (string) file_get_contents(__DIR__ . '/../admin.php');
$start = strpos($source, 'function admin_mail_failure_reason(');
$end = strpos($source, 'function request_mail_recipients(', $start ?: 0);
if ($start === false || $end === false) {
    fwrite(STDERR, "admin_mail_failure_reason nicht gefunden.\n");
    exit(1);
}
eval(substr($source, $start, $end - $start));

$assertions = 0;
$check = static function (bool $condition, string $message) use (&$assertions): void {
    $assertions++;
    if (!$condition) {
        fwrite(STDERR, 'FEHLER: ' . $message . "\n");
        exit(1);
    }
};

$noRecipient = 'Am Antrag ist keine E-Mail-Adresse hinterlegt; die Abschlussmail geht nur an Adressen aus dem Antrag.';
$check(admin_mail_failure_reason([], [], '', 'S', 'B') === 'Kein Empfänger angegeben.', 'Leerer Empfänger');
$check(str_starts_with(admin_mail_failure_reason(['a@b'], ['a@b'], '', 'S', 'B'), 'E-Mail-Adresse ungültig: a@b'), 'Formatfehler wird benannt');
$check(admin_mail_failure_reason(['x@example.org'], [], $noRecipient, 'S', 'B') === $noRecipient, 'Fehlende Antragsadresse wird benannt');
$check(admin_mail_failure_reason(['x@example.org'], ['bad'], $noRecipient, 'S', 'B') === 'E-Mail-Adresse ungültig: bad.', 'Formatfehler hat Vorrang');
$check(admin_mail_failure_reason(['x@example.org'], [], '', ' ', 'B') === 'Betreff oder Nachricht ist leer.', 'Leerer Betreff');
$check(admin_mail_failure_reason(['x@example.org'], [], '', 'S', '') === 'Betreff oder Nachricht ist leer.', 'Leere Nachricht');

$check(str_contains($source, 'Jamf liefert keine E-Mail-Adresse.'), 'Hinweis bei fehlender Jamf-Adresse vorhanden');
$check(!str_contains($source, "'Empfänger, Betreff oder Nachricht ungültig.'\n                );"), 'Pauschale Meldung wird nicht mehr direkt protokolliert');

echo "OK: {$assertions} Mail-Begründungs-Assertions; no database or external operations.\n";
