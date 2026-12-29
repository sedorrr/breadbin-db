<?php
// Vergleich eingereichter Spiele mit dem veröffentlichten Stand der Gemeinschaftsdatenbank (breadbin-db.zip).
// Compares submitted games with the published state of the community database.
declare(strict_types=1);

// Felder, die verglichen werden (Dateinamen und Prüfsummen außer SHA-1 nicht: sie beschreiben dieselbe Datei).
const VG_FELDER = [
    'title' => 'Titel', 'year' => 'Jahr', 'publisher' => 'Herausgeber', 'developer' => 'Entwickler',
    'genres' => 'Genres', 'players' => 'Spieler', 'text_de' => 'Beschreibung (DE)', 'text_en' => 'Beschreibung (EN)',
    'screenscraper_id' => 'ScreenScraper-Nr.', 'kind' => 'Art', 'group' => 'Gruppe', 'party' => 'Party', 'place' => 'Platz', 'platform' => 'System', 'model' => 'Modell',
    'requires' => 'Benötigt',
];
const VG_BILDARTEN = ['sstitle' => 'Titelbild', 'ss' => 'Spielszene', 'ss2' => 'Spielszene 2', 'ss3' => 'Spielszene 3',
    'ss4' => 'Spielszene 4', 'box-2D' => 'Verpackung'];

/** Pfad des Stands: `stand_zip` aus config.php, sonst der Spiegel neben dem Annahme-Ordner. */
function stand_pfad(array $c): string
{
    // Aufbau auf dem Webspace: <web>/breadbin/annahme/{lib,public,daten} und <web>/breadbindb/breadbin-db.zip
    return (string)($c['stand_zip'] ?? (__DIR__ . '/../../../breadbindb/breadbin-db.zip'));
}

/**
 * Alle Dateien des Stands: die C64-Datei und daneben je weiterem System `breadbin-db-<system>.zip`, soweit vorhanden
 * (tools/paket.py). Die C64-Datei steht immer in der Liste, auch wenn sie fehlt.
 */
function stand_pfade(array $c): array
{
    $c64 = stand_pfad($c);
    $aus = [$c64];
    foreach (array_diff(array_keys(BB_SYSTEME), ['c64']) as $s) {
        $p = preg_replace('/\.zip$/', "-$s.zip", $c64);
        if ($p !== $c64 && is_file($p)) {
            $aus[] = $p;
        }
    }
    return $aus;
}

/**
 * Spiele des Stands (alle Systeme): [sha1 => Spiel-Array] oder null, wenn der Stand nicht lesbar ist.
 * Zwischengespeichert in daten/stand-cache.json, solange sich die ZIP-Dateien nicht ändern.
 */
function stand_spiele(array $c): ?array
{
    static $spiele = false;
    if ($spiele !== false) {
        return $spiele;
    }
    $pfad = stand_pfad($c);
    if (!is_file($pfad)) {
        return $spiele = null;
    }
    $pfade = stand_pfade($c);
    $schluessel = implode('|', array_map(fn($p) => basename($p) . '-' . filemtime($p) . '-' . filesize($p), $pfade));
    $cache = $c['daten_dir'] . '/stand-cache.json';
    if (is_file($cache)) {
        $d = json_decode((string)file_get_contents($cache), true);
        if (is_array($d) && ($d['schluessel'] ?? '') === $schluessel && is_array($d['spiele'] ?? null)) {
            return $spiele = $d['spiele'];
        }
    }
    $spiele = [];
    foreach ($pfade as $p) {
        $zip = new ZipArchive();
        // Auch eine kaputte Zusatzdatei heißt „nicht lesbar“: sonst gälten deren Spiele als neu.
        if ($zip->open($p, ZipArchive::RDONLY) !== true) {
            return $spiele = null;
        }
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string)$zip->getNameIndex($i);
            if (preg_match('#(?:^|/)games/[0-9a-f]{2}/([0-9a-f]{40})\.json$#', $name, $t)) {
                $g = json_decode((string)$zip->getFromIndex($i), true);
                if (is_array($g)) {
                    $spiele[$t[1]] = $g;
                }
            }
        }
        $zip->close();
    }
    @file_put_contents($cache, json_encode(['schluessel' => $schluessel, 'spiele' => $spiele], JSON_UNESCAPED_UNICODE));
    return $spiele;
}

/** Wert eines Feldes zum Vergleichen und Anzeigen (Genres als Text, fehlend = ''). */
/** Deutsche und englische Beschreibung wie in der App: `texts` vor `synopsis` (Einträge vor 0.8.0 haben nur `synopsis`). */
function texte(array $g): array
{
    $t = is_array($g['texts'] ?? null) ? $g['texts'] : [];
    $en = trim((string)($t['en'] ?? ''));
    $de = trim((string)($t['de'] ?? ''));
    if ($de === '') {
        $s = trim((string)($g['synopsis'] ?? ''));
        $de = $s !== $en ? $s : '';
    }
    return [$de, $en];
}

/** Schreibt beide Beschreibungen zurück wie die App: `texts` nur mit Englisch, `synopsis` = Deutsch bzw. Englisch. */
function setze_texte(array $g, string $de, string $en): array
{
    unset($g['texts'], $g['synopsis']);
    if ($en === '') {
        if ($de !== '') { $g['synopsis'] = $de; }
        return $g;
    }
    $g['texts'] = $de !== '' ? ['de' => $de, 'en' => $en] : ['en' => $en];
    $g['synopsis'] = $de !== '' ? $de : $en;
    return $g;
}

function vg_wert(array $g, string $feld): string
{
    if ($feld === 'text_de' || $feld === 'text_en') {
        return str_replace("\r", '', texte($g)[$feld === 'text_de' ? 0 : 1]);
    }
    $v = $g[$feld] ?? '';
    if ($feld === 'platform' && bb_system($g) === 'c64') {
        return ''; // „c64“ und fehlend sind dasselbe
    }
    if (is_array($v)) {
        $v = implode(', ', $v);
    }
    return trim(str_replace("\r", '', (string)$v));
}

/** Feldwert für die Anzeige: System, Modell und Zusatzhardware mit den Bezeichnungen der App, sonst wie vg_wert(). */
function vg_anzeige(string $feld, string $wert): string
{
    if ($feld === 'platform') {
        return BB_SYSTEME[$wert === '' ? 'c64' : $wert]['name'] ?? $wert;
    }
    if ($feld === 'model') {
        return array_merge(...array_values(array_map(fn($s) => $s['modelle'], BB_SYSTEME)))[$wert] ?? $wert;
    }
    if ($feld !== 'requires' || $wert === '') {
        return $wert;
    }
    return implode(', ', array_map(fn($x) => BB_REQUIRES_NAMEN[$x] ?? $x, explode(', ', $wert)));
}

/**
 * Vergleicht ein eingereichtes Spiel mit dem Stand.
 * Rückgabe: ['art' => 'neu'|'gleich'|'geaendert', 'felder' => [feld => [alt, neu]], 'bilder' => [art => [alt, neu]]]
 * Bilder heißen nach ihrem Inhalt (Prüfsumme) – gleicher Pfad = gleiches Bild.
 */
function vergleiche(array $neu, ?array $alt): array
{
    if ($alt === null) {
        return ['art' => 'neu', 'felder' => [], 'bilder' => []];
    }
    $felder = [];
    foreach (array_keys(VG_FELDER) as $f) {
        $a = vg_wert($alt, $f);
        $n = vg_wert($neu, $f);
        if ($a !== $n) {
            $felder[$f] = [$a, $n];
        }
    }
    $bilder = [];
    foreach (array_keys(VG_BILDARTEN) as $art) {
        $a = (string)(bb_alle_bilder($alt)[$art] ?? '');
        $n = (string)(bb_alle_bilder($neu)[$art] ?? '');
        if ($a !== $n) {
            $bilder[$art] = [$a, $n];
        }
    }
    return ['art' => ($felder || $bilder) ? 'geaendert' : 'gleich', 'felder' => $felder, 'bilder' => $bilder];
}

/** Herkunft eines Eintrags im Stand als Text: „aufgenommen am … von …, zuletzt geändert am … von …“ ('' ohne Angabe). */
function herkunft_text(?array $g): string
{
    $h = is_array($g['history'] ?? null) ? array_values($g['history']) : [];
    if (!$h) {
        return '';
    }
    $teil = function (array $e): string {
        $d = preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', (string)($e['date'] ?? ''), $m) ? "$m[3].$m[2].$m[1]" : '?';
        $nr = isset($e['contribution']) ? ' (Beitrag ' . (int)$e['contribution'] . ')' : '';
        $ed = !empty($e['edited_by']) && is_array($e['edited_by']) ? ' (bearbeitet von ' . implode(', ', $e['edited_by']) . ')' : '';
        return 'am ' . $d . ' von ' . (string)($e['by'] ?? '?') . $nr . $ed;
    };
    $text = 'aufgenommen ' . $teil($h[0]);
    if (count($h) > 1) {
        $text .= ', zuletzt geändert ' . $teil($h[count($h) - 1]);
    }
    return $text;
}

/** Bild aus dem Stand lesen (für die Gegenüberstellung alt/neu); null, wenn nicht vorhanden. */
function stand_bild(array $c, string $bild): ?string
{
    if (!preg_match('#^images/[0-9a-f]{2}/[0-9a-f]{40}\.(png|jpg|gif|webp)$#', $bild)) {
        return null;
    }
    foreach (stand_pfade($c) as $pfad) {
        $zip = new ZipArchive();
        if ($zip->open($pfad, ZipArchive::RDONLY) !== true) {
            continue;
        }
        $daten = null;
        for ($i = 0; $i < $zip->numFiles && $daten === null; $i++) {
            $n = (string)$zip->getNameIndex($i);
            if ($n === $bild || str_ends_with($n, '/' . $bild)) {
                $daten = (string)$zip->getFromIndex($i);
            }
        }
        $zip->close();
        if ($daten !== null) {
            return $daten;
        }
    }
    return null;
}
