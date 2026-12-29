<?php
// Beiträge lesen, Auswahl und Bearbeitungen der Prüfenden anwenden, geprüfte ZIP bauen (Prüfseite und Export).
// Contribution helpers shared by the review page and the export endpoint.
declare(strict_types=1);
require_once __DIR__ . '/gemeinsam.php';
require_once __DIR__ . '/pruefen.php';
require_once __DIR__ . '/vergleich.php';
require_once __DIR__ . '/genres.php';

function beitrag(int $id): ?array
{
    $st = db()->prepare('SELECT * FROM beitraege WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

// Teilweise angenommen: Liste der übernommenen Spiele (SHA-1) neben der ZIP-Datei, sonst null (= alle).
function auswahl_pfad(array $c, array $b): string
{
    return $c['daten_dir'] . '/' . $b['datei'] . '.auswahl.json';
}

function auswahl(array $c, array $b): ?array
{
    $p = auswahl_pfad($c, $b);
    if (!is_file($p)) {
        return null;
    }
    $a = json_decode((string)file_get_contents($p), true);
    return is_array($a) ? $a : null;
}

// Feld in der geprüften ZIP mit den Bearbeitenden eines Spiels (immer ["Breadbin"], tools/uebernehmen.py → history).
const EDITED_BY_FELD = 'edited_by';

// Bearbeitungen der Prüfenden neben der ZIP-Datei: [sha1 => Felder]. Die eingegangene Datei bleibt unverändert.
const EDIT_FELDER = ['title' => 200, 'year' => 20, 'publisher' => 200, 'developer' => 200, 'players' => 50, 'synopsis' => 20000,
    'synopsis_en' => 20000, 'group' => 200, 'party' => 200];
// Art (Feld kind, leer/„game“ = Spiel) und Platzierung (1–999) – wie die App, docs/Austauschformat.md
const EDIT_ARTEN = ['game', 'demo', 'intro', 'music', 'diskmag', 'tool', 'graphics'];

function edits_pfad(array $c, array $b): string
{
    return $c['daten_dir'] . '/' . $b['datei'] . '.edits.json';
}

function edits(array $c, array $b): array
{
    $p = edits_pfad($c, $b);
    $e = is_file($p) ? json_decode((string)file_get_contents($p), true) : null;
    return is_array($e) ? $e : [];
}

// Spiel mit den Bearbeitungen: leere Felder fallen weg, abgewählte Bilder ebenso.
function mit_edits(array $g, ?array $e): array
{
    // Fremde Genre-Namen (z. B. „Puzzler“ älterer App-Fassungen) immer auf die feste Liste abbilden – gilt für Prüfseite,
    // Vorprüfung und die geprüfte ZIP, die ins Daten-Repository geht.
    if (isset($g['genres']) && is_array($g['genres'])) {
        $g['genres'] = bb_genres_angleichen($g['genres']);
    }
    if (!$e) {
        return $g;
    }
    // Beschreibungen: „synopsis“ = Deutsch, „synopsis_en“ = Englisch; zurück ins Format über setze_texte().
    if (array_key_exists('synopsis', $e) || array_key_exists('synopsis_en', $e)) {
        [$de, $en] = texte($g);
        $g = setze_texte($g, array_key_exists('synopsis', $e) ? (string)$e['synopsis'] : $de,
            array_key_exists('synopsis_en', $e) ? (string)$e['synopsis_en'] : $en);
    }
    foreach (array_diff(array_keys(EDIT_FELDER), ['synopsis', 'synopsis_en']) as $f) {
        if (array_key_exists($f, $e)) {
            if ($e[$f] === '') {
                unset($g[$f]);
            } else {
                $g[$f] = $e[$f];
            }
        }
    }
    if (array_key_exists('kind', $e)) {
        if ($e['kind'] === '' || $e['kind'] === 'game') {
            unset($g['kind']);
        } else {
            $g['kind'] = (string)$e['kind'];
        }
    }
    if (array_key_exists('place', $e)) {
        if ($e['place'] === '' || $e['place'] === null) {
            unset($g['place']);
        } else {
            $g['place'] = (int)$e['place'];
        }
    }
    if (array_key_exists('genres', $e)) {
        if ($e['genres']) {
            $g['genres'] = $e['genres'];
        } else {
            unset($g['genres']);
        }
    }
    // Zusatzhardware: leere Liste = keine nötig (Feld fehlt dann, wie in der App); ältere Bearbeitungen kennen es nicht.
    if (array_key_exists('requires', $e)) {
        if ($e['requires']) {
            $g['requires'] = $e['requires'];
        } else {
            unset($g['requires']);
        }
    }
    // System und Modell gehören zusammen: Das Formular setzt immer beide.
    if (array_key_exists('platform', $e)) {
        unset($g['platform'], $g['model']);
        foreach (['platform', 'model'] as $f) {
            if ((string)($e[$f] ?? '') !== '') {
                $g[$f] = (string)$e[$f];
            }
        }
        $g = system_aufraeumen($g);
    }
    foreach (($e['drop_images'] ?? []) as $art) {
        unset($g['images'][$art], $g['more_images'][$art]);
    }
    foreach (['images', 'more_images'] as $feld) {
        if (isset($g[$feld]) && !$g[$feld]) {
            unset($g[$feld]);
        }
    }
    return $g;
}

// Bestand behalten (Nutzer 2026-12-04): Ein Spiel, das schon im veröffentlichten Stand liegt, behält dort jedes Feld
// (Texte, Genres, Jahr, Bilder …), das der Beitrag anders angibt oder leer lässt. Eingereichtes füllt nur, was im Stand
// leer ist. Nur Felder, die der Betreiber in der Unterschiedstabelle anhakt („eingereicht übernehmen“), ersetzen den
// Bestand. Liste: <beitrag>.ersetzen.json = {sha1: [feld, …]}, Felder wie VG_FELDER, Bilder als „bild:<art>“.
function ersetzen_pfad(array $c, array $b): string
{
    return $c['daten_dir'] . '/' . basename((string)$b['datei']) . '.ersetzen.json';
}

function ersetzen(array $c, array $b): array
{
    $p = ersetzen_pfad($c, $b);
    $a = is_file($p) ? json_decode((string)file_get_contents($p), true) : null;
    $aus = [];
    foreach (is_array($a) ? $a : [] as $sha1 => $felder) {
        if (preg_match('/^[0-9a-f]{40}$/', (string)$sha1) && is_array($felder)) {
            $aus[(string)$sha1] = array_values(array_filter($felder, fn($f) => is_string($f) && ersetzen_feld_ok($f)));
        }
    }
    return array_filter($aus);
}

function ersetzen_feld_ok(string $f): bool
{
    return isset(VG_FELDER[$f]) || (str_starts_with($f, 'bild:') && isset(VG_BILDARTEN[substr($f, 5)]));
}

function ersetzen_speichern(array $c, array $b, array $liste): void
{
    $liste = array_filter(array_map(fn($x) => array_values(array_unique($x)), $liste));
    if ($liste) {
        file_put_contents(ersetzen_pfad($c, $b), json_encode($liste));
    } elseif (is_file(ersetzen_pfad($c, $b))) {
        unlink(ersetzen_pfad($c, $b));
    }
}

// Felder einer Spieldatei (wie SharedGame in der App, docs/Austauschformat.md). Alles andere – etwa ein von einem
// veränderten Programm mitgeschicktes „homepage“ – fällt weg: Die Prüfseite zeigt es nicht, also darf es nicht hinein.
const BB_SPIEL_FELDER = ['version', 'sha1', 'md5', 'crc32', 'size', 'format', 'files', 'screenscraper_id', 'title', 'year',
    'publisher', 'developer', 'genres', 'players', 'synopsis', 'texts', 'images', 'more_images', 'history', 'kind', 'group',
    'party', 'place', 'platform', 'model', 'requires'];
// Kennwerte der Datei: Sie beschreiben dieselbe Datei (gleiche SHA-1) und bleiben bei vorhandenen Spielen immer im Bestand.
const BB_DATEI_FELDER = ['md5', 'crc32', 'size', 'format'];
const BB_MAX_DATEINAMEN = 10;

function nur_bekannte_felder(array $g): array
{
    return array_intersect_key($g, array_flip(BB_SPIEL_FELDER));
}

/** C64 ohne Feld platform; Modell nur, wenn es das beim System gibt (wie tools/uebernehmen.py). */
function system_aufraeumen(array $g): array
{
    $s = bb_system($g);
    if ($s === 'c64') {
        unset($g['platform']);
    }
    if (isset($g['model']) && !(is_string($g['model']) && isset(BB_SYSTEME[$s]['modelle'][$g['model']]))) {
        unset($g['model']);
    }
    return $g;
}

/** Art zum Vergleichen: leer = „game“ (ein Spiel ohne Feld kind ist ein Spiel, kein leeres Feld). */
function vg_art(array $g): string
{
    $k = strtolower(trim((string)($g['kind'] ?? '')));
    return $k === '' ? 'game' : $k;
}

/**
 * Felder, die der Betreiber über „Bearbeiten“ gegenüber der Einsendung geändert hat. Sie gelten wie angehakt – aber nur,
 * solange die Bearbeitung besteht: „Änderungen verwerfen“ oder das Zurückstellen auf den eingereichten Wert nimmt sie
 * wieder heraus (früher blieben sie in <datei>.ersetzen.json stehen und die Einsendung ersetzte dann den Bestand).
 * Hängt nicht vom Stand ab, wirkt also auch, wenn der Stand beim Bearbeiten nicht lesbar war.
 */
function betreiber_felder(array $orig, ?array $edit): array
{
    if (!$edit) {
        return [];
    }
    $vorher = mit_edits($orig, null);
    $nachher = mit_edits($orig, $edit);
    $claude = claude_werte($edit);
    $aus = [];
    foreach (array_keys(VG_FELDER) as $f) {
        if ($f === 'kind' ? vg_art($vorher) !== vg_art($nachher) : vg_wert($vorher, $f) !== vg_wert($nachher, $f)) {
            // Von Claude ergänzt und vom Betreiber nicht mehr geändert: kein Haken – Claude füllt nur Lücken und ersetzt
            // nie den Bestand (Fehler bei #47: 39 Bestandstexte durch ältere Claude-Texte ersetzt, 2026-12-05).
            if (array_key_exists($f, $claude)
                && ($claude[$f] === null || $claude[$f] === ($f === 'kind' ? vg_art($nachher) : vg_wert($nachher, $f)))) {
                continue;
            }
            $aus[] = $f;
        }
    }
    return $aus;
}

/**
 * Von Claude ergänzte Felder einer Bearbeitung: [feld => geschriebener Wert wie vg_wert()], null = Wert unbekannt
 * (ältere Einträge ohne `werte`; dann gilt das Feld immer als Claudes).
 */
function claude_werte(array $edit): array
{
    $aus = [];
    $ct = is_array($edit['claude_texte'] ?? null) ? $edit['claude_texte'] : [];
    foreach (['de' => 'text_de', 'en' => 'text_en'] as $sp => $f) {
        if (($ct[$sp] ?? '') !== '') {
            $aus[$f] = isset($ct['werte'][$f]) ? (string)$ct['werte'][$f] : null;
        }
    }
    $cf = is_array($edit['claude_felder'] ?? null) ? $edit['claude_felder'] : [];
    $namen = ['Art' => ['kind', 'genres', 'players'], 'Gruppe' => ['group'], 'Party' => ['party'], 'Jahr' => ['year'],
        'Mitwirkende' => ['developer'], 'Platz' => ['place']];
    foreach ((array)($cf['felder'] ?? []) as $name) {
        foreach ($namen[$name] ?? [] as $f) {
            $aus[$f] = isset($cf['werte'][$f]) ? (string)$cf['werte'][$f] : null;
        }
    }
    return $aus;
}

// Gesehener Bestandswert je Haken (Audit M4): <beitrag>.gesehen.json = {sha1: {feld: Wert}}. tools/uebernehmen.py
// ersetzt nur, wenn der Bestand beim Übernehmen noch so aussieht; sonst bleibt der Bestand und das Feld wird gemeldet.
function gesehen_pfad(array $c, array $b): string
{
    return $c['daten_dir'] . '/' . basename((string)$b['datei']) . '.gesehen.json';
}

function gesehen(array $c, array $b): array
{
    $p = gesehen_pfad($c, $b);
    $a = is_file($p) ? json_decode((string)file_get_contents($p), true) : null;
    return is_array($a) ? $a : [];
}

/** Gesehene Werte eines Spiels setzen (Feld => Wert) bzw. mit null entfernen; leere Spiele fallen weg. */
function gesehen_setzen(array $c, array $b, string $sha1, array $werte): void
{
    $g = gesehen($c, $b);
    foreach ($werte as $f => $w) {
        if ($w === null) {
            unset($g[$sha1][$f]);
        } else {
            $g[$sha1][$f] = (string)$w;
        }
    }
    $g = array_filter($g);
    if ($g) {
        file_put_contents(gesehen_pfad($c, $b), json_encode($g, JSON_UNESCAPED_UNICODE));
    } elseif (is_file(gesehen_pfad($c, $b))) {
        unlink(gesehen_pfad($c, $b));
    }
}

/** Wert eines Feldes im Bestand wie in der Unterschiedstabelle (Bilder als Pfad, Art und System nie leer). */
function bestandswert(?array $alt, string $f): string
{
    if ($alt === null) {
        return '';
    }
    if (str_starts_with($f, 'bild:')) {
        return (string)(bb_alle_bilder($alt)[substr($f, 5)] ?? '');
    }
    if ($f === 'platform') {
        return bb_system($alt);
    }
    return $f === 'kind' ? vg_art($alt) : vg_wert($alt, $f);
}

/**
 * Spiel (schon mit Bearbeitungen) mit dem Bestand zusammenführen: Felder und Bilder, die im Stand einen Wert haben und
 * sich unterscheiden, kommen aus dem Stand – außer sie stehen in $ersetzen. $alt = Spiel im Stand (null = neu).
 * Die Art gilt nie als leer (fehlt sie, ist es ein Spiel); Kennwerte der Datei bleiben, Dateinamen werden ergänzt.
 */
function mit_bestand(array $g, ?array $alt, array $ersetzen = []): array
{
    $g = nur_bekannte_felder($g);
    if ($alt === null) {
        return $g;
    }
    foreach (BB_DATEI_FELDER as $f) {
        if (isset($alt[$f])) {
            $g[$f] = $alt[$f];
        }
    }
    $namen = array_values(array_unique(array_merge(array_map('strval', (array)($alt['files'] ?? [])),
        array_map('strval', (array)($g['files'] ?? [])))));
    if ($namen) {
        $g['files'] = array_slice($namen, 0, max(BB_MAX_DATEINAMEN, count((array)($alt['files'] ?? []))));
    }
    if (vg_art($alt) !== vg_art($g) && !in_array('kind', $ersetzen, true)) {
        unset($g['kind']);
        if (vg_art($alt) !== 'game') {
            $g['kind'] = $alt['kind'];
        }
    }
    // System wie die Art: Fehlt es, ist es der C64 – kein leeres Feld, das ein Beitrag still füllen dürfte. Bleibt das
    // System des Bestands, gehört auch dessen Modell dazu; gilt das eingereichte, gilt das alte Modell nicht mehr.
    $anderesSystem = bb_system($alt) !== bb_system($g);
    if ($anderesSystem && !in_array('platform', $ersetzen, true)) {
        unset($g['platform'], $g['model']);
        $g += array_intersect_key($alt, ['platform' => 1, 'model' => 1]);
    }
    [$de, $en] = texte($g);
    $texte = false;
    foreach (array_keys(VG_FELDER) as $f) {
        $a = vg_wert($alt, $f);
        if ($f === 'kind' || $f === 'platform' || ($f === 'model' && $anderesSystem) || $a === '' || $a === vg_wert($g, $f) || in_array($f, $ersetzen, true)) {
            continue;
        }
        if ($f === 'text_de') {
            $de = $a;
            $texte = true;
        } elseif ($f === 'text_en') {
            $en = $a;
            $texte = true;
        } else {
            $g[$f] = $alt[$f];
        }
    }
    if ($texte) {
        $g = setze_texte($g, $de, $en);
    }
    $altB = bb_alle_bilder($alt);
    $neuB = bb_alle_bilder($g);
    foreach (['images' => BB_KINDS, 'more_images' => BB_EXTRA_KINDS] as $feld => $arten) {
        foreach ($arten as $art) {
            $a = (string)($altB[$art] ?? '');
            if ($a === '' || $a === (string)($neuB[$art] ?? '') || in_array('bild:' . $art, $ersetzen, true)) {
                continue;
            }
            $g[$feld] = (is_array($g[$feld] ?? null) ? $g[$feld] : []);
            $g[$feld][$art] = $a;
        }
    }
    // Andere Arten als Spiele haben keine Genres und keine Spielerzahl (wie die App beim Speichern).
    if (vg_art($g) !== 'game') {
        unset($g['genres'], $g['players']);
    }
    return system_aufraeumen($g);
}

/**
 * Felder, die der Betreiber ersetzen kann: Bestand hat einen Wert, die eingereichte Fassung ($roh, schon mit
 * Bearbeitungen) weicht ab. [feld => [Bezeichnung, bisher, eingereicht]], Bilder als „bild:<art>“ (Werte = Pfade).
 */
function ersetzbare_felder(array $roh, ?array $alt): array
{
    if ($alt === null) {
        return [];
    }
    $aus = [];
    // Nur echte Änderungen: Fehlt die Angabe in der Einsendung (leer, Bild fällt weg), ist das keine „Änderung“, die der
    // Sammelhaken übernehmen darf – sonst löscht ein Klick Texte und Bilder des Bestands (Audit 2026-12-05). Löschen geht
    // nur einzeln in der Unterschiedstabelle. Die Art gilt nie als leer (fehlt sie, ist es ein Spiel).
    foreach (vergleiche($roh, $alt)['felder'] as $f => [$a, $n]) {
        if ($f === 'kind') {
            [$a, $n] = [vg_art($alt), vg_art($roh)];
        }
        if ($f === 'platform') {
            [$a, $n] = [bb_system($alt), bb_system($roh)];
        }
        if ($a !== '' && $n !== '') {
            $aus[$f] = [VG_FELDER[$f], $a, $n];
        }
    }
    foreach (vergleiche($roh, $alt)['bilder'] as $art => [$a, $n]) {
        if ($a !== '' && $n !== '') {
            $aus['bild:' . $art] = [VG_BILDARTEN[$art], $a, $n];
        }
    }
    return $aus;
}

/** Wirksame Liste „eingereicht übernehmen“: Haken in der Unterschiedstabelle plus Felder, die der Betreiber bearbeitet hat. */
function ersetzen_wirksam(array $orig, ?array $edit, array $ersetzen = []): array
{
    return array_values(array_unique(array_merge($ersetzen, betreiber_felder($orig, $edit))));
}

/** Bearbeitete und mit dem Bestand zusammengeführte Fassung eines Spiels – so, wie „Annehmen“ es übernimmt. */
function fassung(array $orig, ?array $edit, ?array $alt, array $ersetzen = []): array
{
    return mit_bestand(mit_edits($orig, $edit), $alt, ersetzen_wirksam($orig, $edit, $ersetzen));
}

// ZIP nur mit den gewählten Spielen (null = alle), in der bearbeiteten Fassung, mit den noch benutzten Bildern
// (Kopf bleibt). Gibt den Pfad einer Temp-Datei zurück.
function zip_auswahl(string $quelle, array $erg, ?array $sha1s, array $edits = [], ?array $stand = null, array $ers = [],
    array $gesehen = []): string
{
    $praefix = $erg['praefix'] ?? '';
    $sha1s ??= array_keys($erg['spiele']);
    $bilder = [];
    foreach ($sha1s as $sha1) {
        $g = fassung($erg['spiele'][$sha1] ?? [], $edits[$sha1] ?? null, $stand[$sha1] ?? null, $ers[$sha1] ?? []);
        foreach (bb_alle_bilder($g) as $bild) {
            $bilder[$bild] = true;
        }
    }
    $ziel = tempnam(sys_get_temp_dir(), 'bb');
    $ein = new ZipArchive();
    $ein->open($quelle, ZipArchive::RDONLY);
    $aus = new ZipArchive();
    $aus->open($ziel, ZipArchive::OVERWRITE);
    for ($i = 0; $i < $ein->numFiles; $i++) {
        $name = (string)$ein->getNameIndex($i);
        if (str_ends_with($name, '/') || ($praefix !== '' && !str_starts_with($name, $praefix))) {
            continue;
        }
        $rel = substr($name, strlen($praefix));
        $t = [];
        $nimm = $rel === 'breadbin-share.json'
            || (preg_match('#^games/[0-9a-f]{2}/([0-9a-f]{40})\.json$#', $rel, $t) && in_array($t[1], $sha1s, true))
            || isset($bilder[$rel]);
        if ($nimm) {
            $daten = (string)$ein->getFromIndex($i);
            if (!empty($t[1]) && str_starts_with($rel, 'games/')) {
                // Vom Einsender mitgeschickte Herkunft und „bearbeitet von“ immer entfernen; edited_by setzt nur die
                // Prüfseite (Bearbeitungen des Betreibers und von Claude, in den Daten immer „Breadbin“).
                // Bilder aus dem Bestand liegen nicht im Beitrag, aber schon im Daten-Repository.
                $g = fassung((array)json_decode($daten, true), $edits[$t[1]] ?? null, $stand[$t[1]] ?? null, $ers[$t[1]] ?? []);
                unset($g['history'], $g[EDITED_BY_FELD]);
                // tools/uebernehmen.py führt noch einmal gegen das Repository zusammen (der Stand hier kann veraltet sein):
                // dafür die Felder, bei denen die eingereichte Angabe gelten soll. Kommt nicht in die Spieldatei.
                if ($stand !== null) {
                    $g['_ersetzen'] = ersetzen_wirksam((array)json_decode($daten, true), $edits[$t[1]] ?? null, $ers[$t[1]] ?? []);
                    $ges = array_intersect_key((array)($gesehen[$t[1]] ?? []), array_flip($g['_ersetzen']));
                    if ($ges) {
                        $g['_gesehen'] = $ges;
                    }
                }
                // „bearbeitet von“ nur, wenn von der Bearbeitung nach dem Zusammenführen etwas übrig bleibt (Texte von Claude
                // für ein Spiel mit Bestandstext fallen z. B. weg – dann soll die Herkunft keine Bearbeitung behaupten).
                $ohneEdit = fassung((array)json_decode($daten, true), null, $stand[$t[1]] ?? null, $ers[$t[1]] ?? []);
                $mitEdit = $g;
                unset($mitEdit['_ersetzen'], $mitEdit['_gesehen'], $ohneEdit['history']);
                if (!empty($edits[$t[1]]['bearbeitet_von']) && $mitEdit != $ohneEdit) {
                    $g[EDITED_BY_FELD] = array_values(array_unique(array_map('strval', (array)$edits[$t[1]]['bearbeitet_von'])));
                }
                $daten = json_encode($g, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
            }
            $aus->addFromString($rel, $daten);
        }
    }
    $aus->close();
    $ein->close();
    return $ziel;
}

/** Spalte „uebernommen“ (ins Daten-Repository übernommen) bei Bedarf anlegen – ältere Datenbanken haben sie nicht. */
function sorge_fuer_uebernommen(): void
{
    static $fertig = false;
    if ($fertig) {
        return;
    }
    $da = db()->query("SHOW COLUMNS FROM beitraege LIKE 'uebernommen'")->fetch();
    if (!$da) {
        db()->exec('ALTER TABLE beitraege ADD COLUMN uebernommen DATETIME NULL');
    }
    $fertig = true;
}

/**
 * Spalten für die Rückmeldung an Einsender (Abrufschlüssel, Nachricht, Zahl übernommener Spiele) bei Bedarf anlegen –
 * ältere Datenbanken haben sie nicht. Columns for the submitter status, added on demand.
 */
function sorge_fuer_rueckmeldung_spalten(): void
{
    static $fertig = false;
    if ($fertig) {
        return;
    }
    $da = array_column(db()->query('SHOW COLUMNS FROM beitraege')->fetchAll(), 'Field');
    if (!in_array('schluessel', $da, true)) {
        db()->exec("ALTER TABLE beitraege ADD COLUMN schluessel CHAR(64) NOT NULL DEFAULT ''");
    }
    if (!in_array('nachricht', $da, true)) {
        db()->exec('ALTER TABLE beitraege ADD COLUMN nachricht TEXT NULL');
    }
    if (!in_array('angenommen_spiele', $da, true)) {
        db()->exec('ALTER TABLE beitraege ADD COLUMN angenommen_spiele INT UNSIGNED NULL');
    }
    $fertig = true;
}

// Aufräumen: Dateien erledigter Beiträge (abgelehnt oder ins Daten-Repository übernommen) werden nicht mehr gebraucht.
// Die Zeile in der Datenbank bleibt (Statistik, Liste); die Prüfseite zeigt dann „Datei gelöscht“.
function beitrag_dateien(array $c, array $b): array
{
    $basis = $c['daten_dir'] . '/' . basename((string)$b['datei']);
    return array_values(array_filter([$basis, $basis . '.auswahl.json', $basis . '.edits.json', $basis . '.bilder.json',
        $basis . '.claude.json', $basis . '.auftraege.json', $basis . '.rueckmeldung.json',
        $basis . '.ersetzen.json', $basis . '.gesehen.json'], 'is_file'));
}

/** Erledigte Beiträge, deren Dateien noch auf dem Webspace liegen: [Anzahl, Bytes, Beiträge]. */
function erledigte_mit_dateien(array $c): array
{
    sorge_fuer_uebernommen();
    $rows = db()->query("SELECT * FROM beitraege WHERE status = 'abgelehnt'
        OR (status = 'angenommen' AND uebernommen IS NOT NULL)")->fetchAll();
    $treffer = [];
    $bytes = 0;
    foreach ($rows as $b) {
        $dateien = beitrag_dateien($c, $b);
        if ($dateien) {
            $treffer[] = $b;
            foreach ($dateien as $d) {
                $bytes += (int)filesize($d);
            }
        }
    }
    return [count($treffer), $bytes, $treffer];
}

/** Löscht die Dateien aller erledigten Beiträge. [aufgeräumte Beiträge, freigegebene Bytes, Beiträge mit Fehler] */
function erledigte_aufraeumen(array $c): array
{
    [, , $liste] = erledigte_mit_dateien($c);
    $n = 0;
    $bytes = 0;
    $fehler = 0;
    foreach ($liste as $b) {
        $ok = true;
        foreach (beitrag_dateien($c, $b) as $d) {
            $groesse = (int)filesize($d);
            if (@unlink($d)) {
                $bytes += $groesse;
            } else {
                $ok = false;
            }
        }
        $ok ? $n++ : $fehler++;
    }
    return [$n, $bytes, $fehler];
}

/**
 * Geprüfte Fassung eines Beitrags als Datei: immer neu gebaut (Auswahl, Bearbeitungen, mitgeschickte `history`/
 * `edited_by` entfernt). [Pfad, temporär?]
 */
function geprueftes_zip(array $c, array $b): array
{
    $quelle = $c['daten_dir'] . '/' . $b['datei'];
    $stand = stand_spiele($c);
    if ($stand === null) {
        // Ohne Stand ließe sich der Bestand nicht schützen – lieber gar keine geprüfte Fassung.
        throw new RuntimeException('Stand der Gemeinschaftsdaten nicht lesbar – geprüfte Fassung nicht gebaut');
    }
    return [zip_auswahl($quelle, pruefe_beitrag($quelle), auswahl($c, $b), edits($c, $b), $stand, ersetzen($c, $b),
        gesehen($c, $b)), true];
}

