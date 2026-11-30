<?php
// Stand eingesandter Beiträge für die App: POST (JSON) {"beitraege": [{"id": 37, "schluessel": "…"}, …]}, höchstens 100.
// Nummer und Abrufschlüssel bekommt die App beim Einsenden (beitrag.php). Antwort je Beitrag:
//   {id, status: neu|angenommen|abgelehnt|unbekannt, spiele, angenommen (Zahl übernommener Spiele oder null),
//    nachricht (Nachricht der Prüfenden an den Einsender), entschieden (UTC, ISO), im_bestand (ins Daten-Repository geholt)}
// Falscher Schlüssel oder unbekannte Nummer → „unbekannt“ (ohne zu verraten, ob es die Nummer gibt).
// Status of submitted contributions for the app; the key is returned by beitrag.php on submission.
declare(strict_types=1);
require __DIR__ . '/../../lib/gemeinsam.php';
require_once __DIR__ . '/../../lib/beitrag.php';

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    json_antwort(200, ['dienst' => 'breadbin-status', 'version' => 1]);
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_antwort(405, ['ok' => false, 'fehler' => 'Nur POST / POST only']);
}
$daten = json_decode((string)file_get_contents('php://input', false, null, 0, 65536), true);
$liste = is_array($daten) && is_array($daten['beitraege'] ?? null) ? array_slice($daten['beitraege'], 0, 100) : null;
if ($liste === null) {
    json_antwort(400, ['ok' => false, 'fehler' => 'JSON {beitraege: [{id, schluessel}]} erwartet / expected']);
}

sorge_fuer_rueckmeldung_spalten();
sorge_fuer_uebernommen();
$st = db()->prepare('SELECT id, status, spiele, entschieden, uebernommen, schluessel, nachricht, angenommen_spiele
                     FROM beitraege WHERE id = ?');
$aus = [];
foreach ($liste as $e) {
    $id = (int)($e['id'] ?? 0);
    $schluessel = (string)($e['schluessel'] ?? '');
    if ($id <= 0) {
        continue;
    }
    $st->execute([$id]);
    $b = $st->fetch();
    if (!$b || $b['schluessel'] === '' || !preg_match('/^[0-9a-f]{32}$/', $schluessel)
        || !hash_equals($b['schluessel'], hash('sha256', $schluessel))) {
        $aus[] = ['id' => $id, 'status' => 'unbekannt'];
        continue;
    }
    $erledigt = $b['status'] !== 'neu';
    $aus[] = [
        'id' => $id,
        'status' => $b['status'],
        'spiele' => (int)$b['spiele'],
        'angenommen' => $b['status'] === 'angenommen' ? (int)($b['angenommen_spiele'] ?? $b['spiele']) : null,
        'nachricht' => $erledigt ? (string)($b['nachricht'] ?? '') : '',
        'entschieden' => $erledigt && $b['entschieden'] ? gmdate('Y-m-d\TH:i:s\Z', strtotime((string)$b['entschieden'])) : null,
        'im_bestand' => !empty($b['uebernommen']),
    ];
}
json_antwort(200, ['ok' => true, 'beitraege' => $aus]);
