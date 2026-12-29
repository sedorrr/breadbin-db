<?php
// Prüft einen Beitrag (Breadbin-Austauschdatei als ZIP) nach denselben Regeln wie tools/pruefen.py.
// Checks a contribution (Breadbin exchange file as ZIP) by the same rules as tools/pruefen.py.
declare(strict_types=1);

const BB_KINDS = ['sstitle', 'ss', 'box-2D'];
// Weitere Spielszenen (ab Breadbin 0.9.4) stehen im eigenen Feld more_images – ältere Fassungen überlesen es.
const BB_EXTRA_KINDS = ['ss2', 'ss3', 'ss4'];
// Systeme (Feld platform, fehlt beim C64) und ihre Modelle (Feld model, fehlt ohne Angabe), seit Breadbin 0.10.0.
// Gleiche Werte wie tools/plattformen.py und PLATFORMS in der App; `ab` = frühestes plausibles Jahr einer Veröffentlichung.
const BB_SYSTEME = [
    'c64' => ['name' => 'C64', 'ab' => 1982, 'modelle' => []],
    'c16' => ['name' => 'C16/Plus4', 'ab' => 1984, 'modelle' => ['plus4' => 'Plus/4', 'c16' => 'C16']],
    'vc20' => ['name' => 'VC20', 'ab' => 1980, 'modelle' => ['none' => '5K', '3k' => '+3K', '8k' => '+8K', '16k' => '+16K',
        '24k' => '+24K', '32k' => '+32K', '35k' => '+35K', 'b5' => '+8K ($A000)']],
    'amiga' => ['name' => 'Amiga', 'ab' => 1985, 'modelle' => ['a500' => 'Amiga 500', 'a500plus' => 'Amiga 500 Plus',
        'a600' => 'Amiga 600', 'a1000' => 'Amiga 1000', 'a1200' => 'Amiga 1200', 'a2000' => 'Amiga 2000',
        'a4000' => 'Amiga 4000', 'cd32' => 'Amiga CD32']],
];

/** System eines Spiels; ohne Angabe C64. */
function bb_system(array $g): string
{
    $s = $g['platform'] ?? '';
    $s = is_string($s) ? strtolower(trim($s)) : '';
    return $s === '' ? 'c64' : $s;
}

/** Name des Systems samt Modell zur Anzeige, etwa „VC20 +8K“. */
function bb_system_name(array $g): string
{
    $s = BB_SYSTEME[bb_system($g)] ?? null;
    if ($s === null) {
        return bb_system($g);
    }
    $m = $s['modelle'][is_string($g['model'] ?? null) ? $g['model'] : ''] ?? '';
    return $m === '' ? $s['name'] : (str_starts_with($m, $s['name']) ? $m : $s['name'] . ' ' . $m);
}
// Zusatzhardware (Feld requires, fehlt, wenn keine nötig ist; seit Breadbin 0.9.10).
const BB_REQUIRES = ['ultimate', 'ultimate_audio', 'upic', 'reu', 'reu16m'];
// Bezeichnungen wie in der App (REQ_NAMES in ui/app.js)
const BB_REQUIRES_NAMEN = ['ultimate' => 'Ultimate', 'ultimate_audio' => 'Ultimate Audio', 'upic' => 'UPIC', 'reu' => 'REU',
    'reu16m' => 'REU 16 MB'];

/** Alle Bilder eines Spiels (images und more_images) als Bildart => Pfad. */
function bb_alle_bilder(array $g): array
{
    $a = is_array($g['images'] ?? null) ? $g['images'] : [];
    $b = is_array($g['more_images'] ?? null) ? $g['more_images'] : [];
    return $a + $b;
}
const BB_MAGIC = ['png' => "\x89PNG", 'jpg' => "\xFF\xD8\xFF", 'gif' => 'GIF8', 'webp' => 'RIFF'];
const BB_MAX_JSON = 262144;
const BB_MAX_IMAGE = 8388608;
const BB_MAX_GAMES = 500;

function ist_hex(mixed $s, int $n): bool
{
    return is_string($s) && strlen($s) === $n && ctype_xdigit($s) && strtolower($s) === $s;
}

/**
 * Prüft die ZIP-Datei. Gibt ['probleme' => [...], 'spiele' => [sha1 => Spiel-Array], 'bilder' => [Pfad, ...]] zurück.
 */
function pruefe_beitrag(string $zipPfad): array
{
    $probleme = [];
    $spiele = [];
    $bilder = [];
    $zip = new ZipArchive();
    if ($zip->open($zipPfad, ZipArchive::RDONLY) !== true) {
        return ['probleme' => ['Kein gültiges ZIP / not a valid ZIP'], 'spiele' => [], 'bilder' => []];
    }
    // Äußerer Ordner wie beim Herunterladen eines Repositorys als ZIP
    $praefix = '';
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $n = (string)$zip->getNameIndex($i);
        if (preg_match('#^([^/]+/)?breadbin-share\.json$#', $n, $m)) {
            $kandidat = $m[1] ?? '';
            if ($praefix === '' || strlen($kandidat) < strlen($praefix)) {
                $praefix = $kandidat;
            }
        }
    }
    $kopf = $zip->getFromName($praefix . 'breadbin-share.json');
    $m = $kopf === false ? null : json_decode($kopf, true);
    if (!is_array($m) || ($m['format'] ?? '') !== 'breadbin-share' || ($m['version'] ?? 0) !== 1) {
        $probleme[] = 'breadbin-share.json fehlt oder ist ungültig / missing or invalid';
    }

    $benutzt = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $stat = $zip->statIndex($i);
        $name = (string)$stat['name'];
        if (str_ends_with($name, '/') || $name === $praefix . 'breadbin-share.json') {
            continue;
        }
        if ($praefix !== '' && !str_starts_with($name, $praefix)) {
            $probleme[] = "$name: außerhalb des Datenordners / outside the data folder";
            continue;
        }
        $rel = substr($name, strlen($praefix));
        if (preg_match('#^games/([0-9a-f]{2})/([0-9a-f]{40})\.json$#', $rel, $t)) {
            if ($stat['size'] > BB_MAX_JSON) {
                $probleme[] = "$rel: größer als 256 KB / larger than 256 KB";
                continue;
            }
            $g = json_decode((string)$zip->getFromIndex($i), true);
            if (!is_array($g)) {
                $probleme[] = "$rel: kein gültiges JSON / invalid JSON";
                continue;
            }
            $fehler = pruefe_spiel($rel, $g, $t[2]);
            array_push($probleme, ...$fehler);
            foreach (bb_alle_bilder($g) as $bild) {
                if (is_string($bild)) {
                    $benutzt[$bild] = true;
                }
            }
            if (!$fehler) {
                $spiele[$t[2]] = $g;
            }
        } elseif (preg_match('#^images/([0-9a-f]{2})/([0-9a-f]{40})\.(png|jpg|gif|webp)$#', $rel, $t)) {
            if ($stat['size'] > BB_MAX_IMAGE) {
                $probleme[] = "$rel: größer als 8 MB / larger than 8 MB";
                continue;
            }
            $daten = (string)$zip->getFromIndex($i);
            if (!str_starts_with($daten, BB_MAGIC[$t[3]]) || ($t[3] === 'webp' && substr($daten, 8, 4) !== 'WEBP')) {
                $probleme[] = "$rel: Inhalt passt nicht zur Endung / content does not match the extension";
            }
            if (sha1($daten) !== $t[2] || substr($t[2], 0, 2) !== $t[1]) {
                $probleme[] = "$rel: Name muss die SHA-1 des Inhalts sein / name must be the SHA-1 of the content";
            }
            $bilder[] = $rel;
        } else {
            $probleme[] = "$rel: unerwartete Datei / unexpected file";
        }
    }
    foreach (array_keys($benutzt) as $b) {
        if (!in_array($b, $bilder, true)) {
            $probleme[] = "$b: Bild fehlt / picture missing";
        }
    }
    foreach ($bilder as $b) {
        if (!isset($benutzt[$b])) {
            $probleme[] = "$b: wird von keinem Spiel benutzt / not used by any game";
        }
    }
    if (count($spiele) > BB_MAX_GAMES) {
        $probleme[] = 'Zu viele Spiele in einem Beitrag / too many games in one contribution';
    }
    if (!$spiele && !$probleme) {
        $probleme[] = 'Keine Spiele im Beitrag / no games in the contribution';
    }
    $zip->close();
    return ['probleme' => $probleme, 'spiele' => $spiele, 'bilder' => $bilder, 'praefix' => $praefix];
}

function pruefe_spiel(string $rel, array $g, string $sha1Pfad): array
{
    $p = [];
    if (!ist_hex($g['sha1'] ?? null, 40) || $g['sha1'] !== $sha1Pfad) {
        $p[] = "$rel: sha1 passt nicht zum Dateinamen / sha1 does not match the file name";
    }
    if (($g['version'] ?? null) !== 1) {
        $p[] = "$rel: version muss 1 sein / must be 1";
    }
    if (!ist_hex($g['md5'] ?? null, 32)) {
        $p[] = "$rel: md5 fehlt oder ungültig / md5 missing or invalid";
    }
    if (!ist_hex($g['crc32'] ?? null, 8)) {
        $p[] = "$rel: crc32 fehlt oder ungültig / crc32 missing or invalid";
    }
    if (!is_int($g['size'] ?? null) || $g['size'] <= 0) {
        $p[] = "$rel: size muss eine positive Zahl sein / size must be a positive number";
    }
    if (!is_string($g['title'] ?? null) || trim($g['title']) === '') {
        $p[] = "$rel: title fehlt / title missing";
    }
    foreach (['year', 'publisher', 'developer', 'players', 'synopsis'] as $f) {
        if (isset($g[$f]) && !is_string($g[$f])) {
            $p[] = "$rel: $f muss Text sein / must be a string";
        }
    }
    if (isset($g['texts'])) {
        $ok = is_array($g['texts']);
        foreach ($ok ? $g['texts'] : [] as $k => $v) {
            $ok = $ok && in_array($k, ['de', 'en'], true) && is_string($v) && mb_strlen($v) <= 20000;
        }
        if (!$ok) {
            $p[] = "$rel: texts: nur de/en mit Text (höchstens 20 000 Zeichen) / only de/en with text (max. 20,000 characters)";
        }
    }
    if (isset($g['genres']) && (!is_array($g['genres']) || array_filter($g['genres'], fn($x) => !is_string($x)))) {
        $p[] = "$rel: genres muss eine Liste von Texten sein / must be a list of strings";
    }
    if (array_key_exists('platform', $g) && !(is_string($g['platform']) && isset(BB_SYSTEME[$g['platform']]))) {
        $p[] = "$rel: unbekanntes System (erlaubt: " . implode(', ', array_keys(BB_SYSTEME)) . ') / unknown platform';
    } elseif (array_key_exists('model', $g)
        && !(is_string($g['model']) && isset(BB_SYSTEME[bb_system($g)]['modelle'][$g['model']]))) {
        $p[] = "$rel: Modell gibt es bei diesem System nicht / unknown model for this platform";
    }
    if (array_key_exists('requires', $g)) {
        $r = $g['requires'];
        if (!is_array($r) || !$r || array_diff($r, BB_REQUIRES) || count(array_unique($r)) !== count($r)) {
            $p[] = "$rel: requires: Liste aus " . implode(', ', BB_REQUIRES) . ", leer weglassen / list of known values";
        }
    }
    $sid = $g['screenscraper_id'] ?? '';
    if ($sid !== '' && !(is_string($sid) && ctype_digit($sid))) {
        $p[] = "$rel: screenscraper_id nur Ziffern / digits only";
    }
    foreach (['images' => BB_KINDS, 'more_images' => BB_EXTRA_KINDS] as $feld => $arten) {
        if (!isset($g[$feld])) {
            continue;
        }
        if (!is_array($g[$feld])) {
            $p[] = "$rel: $feld muss ein Objekt sein / must be an object";
            continue;
        }
        foreach ($g[$feld] as $art => $bild) {
            if (!in_array($art, $arten, true)) {
                $p[] = "$rel: unbekannte Bildart $art / unknown picture type";
            }
            if (!is_string($bild) || !preg_match('#^images/([0-9a-f]{2})/\1[0-9a-f]{38}\.(png|jpg|gif|webp)$#', $bild)) {
                $p[] = "$rel: ungültiger Bildpfad / invalid picture path";
            }
        }
    }
    return $p;
}
