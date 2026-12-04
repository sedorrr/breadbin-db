<?php
// Nimmt einen Beitrag an: POST (multipart/form-data) mit „datei“ = Breadbin-Austauschdatei (ZIP),
// freiwillig „name“ (für die Namensnennung) und „hinweis“. Antwort JSON.
// Accepts a contribution: POST with “datei” = Breadbin exchange file (ZIP), optional “name”, “hinweis”.
declare(strict_types=1);
require __DIR__ . '/../../lib/gemeinsam.php';
require __DIR__ . '/../../lib/pruefen.php';
require __DIR__ . '/../../lib/benachrichtigung.php';
require_once __DIR__ . '/../../lib/beitrag.php';

$c = konfig();
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    json_antwort(200, [
        'dienst' => 'breadbin-beitrag',
        'version' => 1,
        'max_bytes' => $c['max_bytes'],
        'feld' => 'datei',
    ]);
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_antwort(405, ['ok' => false, 'fehler' => 'Nur POST / POST only']);
}

$ipHash = hash('sha256', $c['salt'] . ($_SERVER['REMOTE_ADDR'] ?? ''));
$st = db()->prepare('SELECT COUNT(*) FROM beitraege WHERE ip_hash = ? AND eingang > (NOW() - INTERVAL 1 HOUR)');
$st->execute([$ipHash]);
if ((int)$st->fetchColumn() >= $c['max_pro_stunde']) {
    json_antwort(429, ['ok' => false, 'fehler' => 'Zu viele Beiträge, bitte später erneut / too many contributions, try again later']);
}

// Reservierte Einsendernamen (Audit F6, Nutzer 2026-12-04): „Breadbin“ und „Emwee“ erscheinen in der Herkunft als
// „Breadbin“ (tools/einsender.json) und sind dem Betreiber vorbehalten. Er sendet als „Emwee#<geheim>“; in config.php
// steht nur die SHA-256 des Geheimnisses ('betreiber_geheim_sha256'). Gespeichert wird der Name ohne Geheimnis.
$einsender = mb_substr(trim((string)($_POST['name'] ?? '')), 0, 200);
$geheim = '';
if (($pos = mb_strpos($einsender, '#')) !== false) {
    $geheim = trim(mb_substr($einsender, $pos + 1));
    $einsender = trim(mb_substr($einsender, 0, $pos));
}
$einsender = mb_substr($einsender, 0, 100);
$reserviert = array_map('mb_strtolower', (array)($c['reservierte_namen'] ?? ['breadbin', 'emwee']));
if (in_array(mb_strtolower(preg_replace('/\s+/u', ' ', $einsender)), $reserviert, true)) {
    $soll = strtolower(trim((string)($c['betreiber_geheim_sha256'] ?? '')));
    if (!preg_match('/^[0-9a-f]{64}$/', $soll) || $geheim === '' || !hash_equals($soll, hash('sha256', $geheim))) {
        json_antwort(422, ['ok' => false, 'fehler' => 'Dieser Name ist vergeben, bitte einen anderen Namen eintragen / '
            . 'this name is reserved, please choose another one']);
    }
}

$f = $_FILES['datei'] ?? null;
if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
    json_antwort(400, ['ok' => false, 'fehler' => 'Datei „datei“ fehlt oder Hochladen gescheitert / file missing or upload failed']);
}
if ($f['size'] > $c['max_bytes']) {
    json_antwort(413, ['ok' => false, 'fehler' => 'Beitrag zu groß / contribution too large']);
}

if (!is_dir($c['daten_dir'])) {
    @mkdir($c['daten_dir'], 0700, true);
}
$name = gmdate('Ymd-His') . '-' . bin2hex(random_bytes(6)) . '.zip';
$ziel = $c['daten_dir'] . '/' . $name;
if (!@move_uploaded_file($f['tmp_name'], $ziel)) {
    // Grund ohne Serverpfade nennen, damit sich die Einrichtung prüfen lässt.
    $grund = !is_dir($c['daten_dir']) ? 'Ordner daten/ fehlt / folder daten/ missing'
        : (!is_writable($c['daten_dir']) ? 'Ordner daten/ nicht beschreibbar / folder daten/ not writable'
        : (!is_uploaded_file($f['tmp_name']) ? 'Hochgeladene Datei fehlt (upload_tmp_dir?) / uploaded file missing'
        : 'Verschieben gescheitert / move failed'));
    json_antwort(500, ['ok' => false, 'fehler' => 'Speichern gescheitert: ' . $grund]);
}

$ergebnis = pruefe_beitrag($ziel);
if ($ergebnis['probleme']) {
    unlink($ziel);
    json_antwort(422, ['ok' => false, 'fehler' => 'Beitrag nicht gültig / contribution not valid', 'probleme' => array_slice($ergebnis['probleme'], 0, 50)]);
}

$wartetenVorher = (int)db()->query("SELECT COUNT(*) FROM beitraege WHERE status = 'neu'")->fetchColumn();
$titel = implode(', ', array_slice(array_unique(array_map(fn($g) => (string)$g['title'], $ergebnis['spiele'])), 0, 30));
// Abrufschlüssel: Mit Nummer und Schlüssel fragt die App später den Stand ab (status.php); gespeichert wird nur die SHA-256.
sorge_fuer_rueckmeldung_spalten();
$schluessel = bin2hex(random_bytes(16));
$ins = db()->prepare('INSERT INTO beitraege (eingang, datei, groesse, spiele, titel, name, hinweis, ip_hash, notiz, schluessel)
                      VALUES (NOW(), ?, ?, ?, ?, ?, ?, ?, \'\', ?)');
$ins->execute([
    $name,
    (int)$f['size'],
    count($ergebnis['spiele']),
    $titel,
    $einsender,
    mb_substr(trim((string)($_POST['hinweis'] ?? '')), 0, 2000),
    $ipHash,
    hash('sha256', $schluessel),
]);
$id = (int)db()->lastInsertId();
// Nachricht an die Prüfenden (nur wenn in config.php eine Adresse steht); Fehler dabei sind egal.
try {
    melde_neuen_beitrag($c, $wartetenVorher, $id, count($ergebnis['spiele']), $titel, $einsender);
} catch (Throwable $e) {
    // Annahme bleibt gültig.
}
json_antwort(201, ['ok' => true, 'id' => $id, 'spiele' => count($ergebnis['spiele']), 'schluessel' => $schluessel]);
