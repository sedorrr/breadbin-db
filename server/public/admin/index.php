<?php
// Prüfseite: eingegangene Beiträge ansehen, annehmen oder ablehnen.
// Review page: look at incoming contributions, accept or reject them.
declare(strict_types=1);
require __DIR__ . '/../../lib/gemeinsam.php';
require __DIR__ . '/../../lib/pruefen.php';
require __DIR__ . '/../../lib/vergleich.php';
require __DIR__ . '/../../lib/beitrag.php';
require __DIR__ . '/../../lib/vorpruefung.php';

session_set_cookie_params(['httponly' => true, 'samesite' => 'Strict', 'secure' => !empty($_SERVER['HTTPS'])]);
session_start();
$c = konfig();
$token = $_SESSION['token'] ??= bin2hex(random_bytes(16));

// Anmelden / abmelden
if (isset($_POST['passwort'])) {
    if ($c['admin_hash'] !== '' && password_verify((string)$_POST['passwort'], $c['admin_hash'])) {
        session_regenerate_id(true);
        $_SESSION['admin'] = true;
    } else {
        sleep(2);
        $fehler = 'Passwort falsch';
    }
}
if (isset($_GET['abmelden'])) {
    $_SESSION = [];
    session_destroy();
    header('Location: ./');
    exit;
}
$admin = !empty($_SESSION['admin']);
if ($admin) {
    sorge_fuer_rueckmeldung_spalten();
}

if ($admin) {
    // Bild oder ZIP aus einem Beitrag ausliefern
    if (isset($_GET['bild'], $_GET['id'])) {
        $b = beitrag((int)$_GET['id']);
        $pfad = (string)$_GET['bild'];
        if (!$b || !preg_match('#^images/[0-9a-f]{2}/[0-9a-f]{40}\.(png|jpg|gif|webp)$#', $pfad, $m)
            || !is_file($c['daten_dir'] . '/' . $b['datei'])) {
            http_response_code(404);
            exit;
        }
        $zip = new ZipArchive();
        $zip->open($c['daten_dir'] . '/' . $b['datei'], ZipArchive::RDONLY);
        $daten = false;
        for ($i = 0; $i < $zip->numFiles && $daten === false; $i++) {
            $n = (string)$zip->getNameIndex($i);
            if ($n === $pfad || str_ends_with($n, '/' . $pfad)) {
                $daten = $zip->getFromIndex($i);
            }
        }
        if ($daten === false) {
            http_response_code(404);
            exit;
        }
        $typ = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'gif' => 'image/gif', 'webp' => 'image/webp'][$m[1]];
        header("Content-Type: $typ");
        header('X-Content-Type-Options: nosniff');
        echo $daten;
        exit;
    }
    // Bild aus dem veröffentlichten Stand (Gegenüberstellung bisher/neu)
    if (isset($_GET['standbild'])) {
        $pfad = (string)$_GET['standbild'];
        $daten = preg_match('#\.(png|jpg|gif|webp)$#', $pfad, $m) ? stand_bild($c, $pfad) : null;
        if ($daten === null) {
            http_response_code(404);
            exit;
        }
        header('Content-Type: ' . ['png' => 'image/png', 'jpg' => 'image/jpeg', 'gif' => 'image/gif', 'webp' => 'image/webp'][$m[1]]);
        header('X-Content-Type-Options: nosniff');
        echo $daten;
        exit;
    }
    if (isset($_GET['zip'])) {
        $b = beitrag((int)$_GET['zip']);
        if (!$b || !is_file($c['daten_dir'] . '/' . $b['datei'])) {
            http_response_code(404);
            header('Content-Type: text/plain; charset=utf-8');
            echo $b ? 'Die Datei dieses Beitrags wurde beim Aufräumen gelöscht.' : 'Beitrag nicht gefunden.';
            exit;
        }
        [$pfad, $temp] = geprueftes_zip($c, $b);
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="beitrag-' . (int)$b['id'] . ($temp ? '-geprueft' : '') . '.zip"');
        readfile($pfad);
        if ($temp) {
            unlink($pfad);
        }
        exit;
    }
    // Bearbeitung eines Spiels speichern bzw. verwerfen (nur solange der Beitrag neu ist)
    if ((isset($_POST['bearbeiten']) || isset($_POST['verwerfen'])) && isset($_POST['id'], $_POST['sha1'])
        && hash_equals($token, (string)($_POST['token'] ?? ''))) {
        $b = beitrag((int)$_POST['id']);
        $sha1 = (string)$_POST['sha1'];
        if ($b && $b['status'] === 'neu' && preg_match('/^[0-9a-f]{40}$/', $sha1)) {
            $ed = edits($c, $b);
            if (isset($_POST['verwerfen'])) {
                unset($ed[$sha1]);
            } else {
                $e = [];
                foreach (EDIT_FELDER as $f => $max) {
                    $e[$f] = mb_substr(trim(str_replace("\r", '', (string)($_POST[$f] ?? ''))), 0, $max);
                }
                if ($e['title'] === '') {
                    $_SESSION['meldung'] = 'Der Titel darf nicht leer sein – nichts gespeichert.';
                    header('Location: ./?beitrag=' . (int)$b['id'] . '#s' . $sha1);
                    exit;
                }
                $art = (string)($_POST['kind'] ?? 'game');
                $e['kind'] = in_array($art, EDIT_ARTEN, true) && $art !== 'game' ? $art : '';
                $platz = trim((string)($_POST['place'] ?? ''));
                $e['place'] = ctype_digit($platz) && (int)$platz >= 1 && (int)$platz <= 999 ? (int)$platz : '';
                $genres = array_values(array_filter(array_map(fn($x) => mb_substr(trim($x), 0, 60), explode(',', (string)($_POST['genres'] ?? '')))));
                $e['genres'] = array_slice($genres, 0, 20);
                $e['drop_images'] = array_values(array_intersect(array_merge(BB_KINDS, BB_EXTRA_KINDS), (array)($_POST['drop'] ?? [])));
                // „bearbeitet von“: bisherige Bearbeitende behalten, den Betreiber nur bei echter Änderung eintragen
                $alt = $ed[$sha1] ?? [];
                $erg0 = pruefe_beitrag($c['daten_dir'] . '/' . $b['datei']);
                // Benötigte Zusatzhardware; gleiche Auswahl in anderer Reihenfolge ist keine Änderung
                $e['requires'] = array_values(array_intersect(BB_REQUIRES, (array)($_POST['requires'] ?? [])));
                if (in_array('reu16m', $e['requires'], true)) { // 16 MB schließt REU ein (wie normalize_requires() in der App)
                    $e['requires'] = array_values(array_diff($e['requires'], ['reu']));
                }
                // System und Modell in einem Feld „system:modell“ (Modell leer = ohne Angabe)
                [$sys, $modell] = explode(':', (string)($_POST['system'] ?? '')) + ['', ''];
                if (isset(BB_SYSTEME[$sys])) {
                    $e['platform'] = $sys === 'c64' ? '' : $sys;
                    $e['model'] = isset(BB_SYSTEME[$sys]['modelle'][$modell]) ? $modell : '';
                }
                $rOrig = (array)($erg0['spiele'][$sha1]['requires'] ?? []);
                if (!array_diff($rOrig, $e['requires']) && !array_diff($e['requires'], $rOrig)) {
                    $e['requires'] = array_values($rOrig);
                }
                $vorher = mit_edits($erg0['spiele'][$sha1] ?? [], $alt ?: null);
                $nachher = mit_edits($erg0['spiele'][$sha1] ?? [], $e);
                foreach (['bearbeitet_von', 'claude_texte', 'claude_felder'] as $k) {
                    if (isset($alt[$k])) { $e[$k] = $alt[$k]; }
                }
                if ($vorher != $nachher) {
                    $e = bearbeitet_von($e, vp_bearbeiter($c));
                }
                $ed[$sha1] = $e;
                // Was der Betreiber selbst ändert, gilt (betreiber_felder() in lib/beitrag.php) – solange die Bearbeitung
                // besteht; nichts mehr in <datei>.ersetzen.json vormerken. Den dabei gesehenen Bestandswert merken (M4).
                $alt0 = (stand_spiele($c) ?? [])[$sha1] ?? null;
                if ($alt0 !== null && isset($erg0['spiele'][$sha1])) {
                    $schon = gesehen($c, $b)[$sha1] ?? [];
                    $neuG = [];
                    foreach (betreiber_felder($erg0['spiele'][$sha1], $e) as $f) {
                        if (!isset($schon[$f]) && bestandswert($alt0, $f) !== '') {
                            $neuG[$f] = bestandswert($alt0, $f);
                        }
                    }
                    if ($neuG) {
                        gesehen_setzen($c, $b, $sha1, $neuG);
                    }
                }
            }
            file_put_contents(edits_pfad($c, $b), json_encode($ed, JSON_UNESCAPED_UNICODE));
        }
        header('Location: ./?beitrag=' . (int)$_POST['id'] . '#s' . $sha1);
        exit;
    }
    // Haken „eingereicht übernehmen“ in der Unterschiedstabelle: Feld des Bestands durch die eingereichte Angabe ersetzen
    if (isset($_POST['ersetzen'], $_POST['id'], $_POST['sha1'], $_POST['feld']) && hash_equals($token, (string)($_POST['token'] ?? ''))) {
        $b = beitrag((int)$_POST['id']);
        $sha1 = (string)$_POST['sha1'];
        $feld = (string)$_POST['feld'];
        $ok = false;
        if ($b && $b['status'] === 'neu' && preg_match('/^[0-9a-f]{40}$/', $sha1) && ersetzen_feld_ok($feld)) {
            $ers = ersetzen($c, $b);
            $liste = array_values(array_diff($ers[$sha1] ?? [], [$feld]));
            if ($_POST['ersetzen'] === 'ja') {
                $liste[] = $feld;
            }
            $ers[$sha1] = $liste;
            ersetzen_speichern($c, $b, $ers);
            // Gesehenen Bestandswert merken: ersetzt wird beim Übernehmen nur, wenn der Bestand dann noch so aussieht (M4)
            gesehen_setzen($c, $b, $sha1, [$feld => $_POST['ersetzen'] === 'ja'
                ? bestandswert((stand_spiele($c) ?? [])[$sha1] ?? null, $feld) : null]);
            $ok = true;
        }
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => $ok]);
        exit;
    }
    // Haken „Änderungen übernehmen“ in der Spielzeile: alle ersetzbaren Felder eines Spiels auf einmal (an/aus)
    if (isset($_POST['ersetzen_alle'], $_POST['id'], $_POST['sha1']) && hash_equals($token, (string)($_POST['token'] ?? ''))) {
        $b = beitrag((int)$_POST['id']);
        $sha1 = (string)$_POST['sha1'];
        $ok = false;
        $felder = [];
        if ($b && $b['status'] === 'neu' && preg_match('/^[0-9a-f]{40}$/', $sha1) && is_file($c['daten_dir'] . '/' . $b['datei'])) {
            $erg0 = pruefe_beitrag($c['daten_dir'] . '/' . $b['datei']);
            if (isset($erg0['spiele'][$sha1])) {
                $felder = array_keys(ersetzbare_felder(mit_edits($erg0['spiele'][$sha1], edits($c, $b)[$sha1] ?? null),
                    (stand_spiele($c) ?? [])[$sha1] ?? null));
                $ers = ersetzen($c, $b);
                $vorherFelder = $ers[$sha1] ?? [];
                $ers[$sha1] = $_POST['ersetzen_alle'] === 'ja' ? $felder : [];
                ersetzen_speichern($c, $b, $ers);
                $alt0 = (stand_spiele($c) ?? [])[$sha1] ?? null;
                $werte = array_fill_keys($vorherFelder, null);
                foreach ($ers[$sha1] as $f) {
                    $werte[$f] = bestandswert($alt0, $f);
                }
                gesehen_setzen($c, $b, $sha1, $werte);
                $ok = true;
            }
        }
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => $ok, 'felder' => $_POST['ersetzen_alle'] === 'ja' ? $felder : []]);
        exit;
    }
    // „Texte für alle ohne Beschreibung“: Aufträge für alle Spiele eines Beitrags ohne deutschen und englischen Text
    if (isset($_POST['textauftrag_alle'], $_POST['id']) && hash_equals($token, (string)($_POST['token'] ?? ''))) {
        $b = beitrag((int)$_POST['id']);
        if ($b && $b['status'] === 'neu' && is_file($c['daten_dir'] . '/' . $b['datei'])) {
            $erg0 = pruefe_beitrag($c['daten_dir'] . '/' . $b['datei']);
            $ed0 = edits($c, $b);
            $st0 = stand_spiele($c) ?? [];
            $ers0 = ersetzen($c, $b);
            $neuAuf = [];
            foreach ($erg0['spiele'] as $s => $orig) {
                if (texte(fassung($orig, $ed0[$s] ?? null, $st0[$s] ?? null, $ers0[$s] ?? [])) === ['', '']) {
                    $neuAuf[] = (string)$s;
                }
            }
            auftraege_speichern($c, $b, array_merge(auftraege($c, $b), $neuAuf));
            $_SESSION['info'] = count($neuAuf) . ' Textaufträge erteilt – Claude schreibt sie beim nächsten Lauf (Durchsicht läuft alle 3 Stunden).';
        }
        header('Location: ./?beitrag=' . (int)$_POST['id']);
        exit;
    }
    // „Texte/Übersetzung von Claude“: Auftrag für den nächsten Lauf der Durchsicht. Fehlen beide Sprachen, schreibt
    // Claude DE und EN neu; fehlt eine, übersetzt Claude die vorhandene. Haken in der Spielzeile (fetch, ajax=1 → JSON)
    // oder „Sichtbare: Claude-Texte“ (mehrere sha1[]).
    if (isset($_POST['textauftrag'], $_POST['id']) && (isset($_POST['sha1']) || isset($_POST['sha1s']) || isset($_POST['alle']))
        && hash_equals($token, (string)($_POST['token'] ?? ''))) {
        $b = beitrag((int)$_POST['id']);
        $liste = isset($_POST['sha1s']) ? array_map('strval', (array)$_POST['sha1s']) : [(string)($_POST['sha1'] ?? '')];
        $liste = array_values(array_filter($liste, fn($x) => preg_match('/^[0-9a-f]{40}$/', $x)));
        $ok = false;
        $auf = [];
        if ($b && $b['status'] === 'neu' && ($liste || isset($_POST['alle'])) && is_file($c['daten_dir'] . '/' . $b['datei'])) {
            // Nur Spiele des Beitrags, denen mindestens eine Sprache fehlt (alle=1: alle solchen)
            $erg0 = pruefe_beitrag($c['daten_dir'] . '/' . $b['datei']);
            $ed0 = edits($c, $b);
            $st0 = stand_spiele($c) ?? [];
            $ers0 = ersetzen($c, $b);
            if (isset($_POST['alle'])) {
                $liste = array_map('strval', array_keys($erg0['spiele']));
            }
            $liste = array_values(array_filter($liste, fn($s) => isset($erg0['spiele'][$s])
                && in_array('', texte(fassung($erg0['spiele'][$s], $ed0[$s] ?? null, $st0[$s] ?? null, $ers0[$s] ?? [])), true)));
            $auf = auftraege($c, $b);
            $auf = $_POST['textauftrag'] === 'weg' ? array_diff($auf, $liste) : array_merge($auf, $liste);
            auftraege_speichern($c, $b, $auf);
            $auf = auftraege($c, $b);
            $ok = true;
        }
        if (!empty($_POST['ajax'])) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => $ok, 'auftraege' => count($auf), 'gesetzt' => $ok ? $liste : [], 'moeglich' => count($liste)]);
            exit;
        }
        header('Location: ./?beitrag=' . (int)$_POST['id'] . (count($liste) === 1 ? '#s' . $liste[0] : ''));
        exit;
    }
    // Aufräumen: Dateien abgelehnter und ins Daten-Repository übernommener Beiträge löschen
    if (isset($_POST['aufraeumen']) && hash_equals($token, (string)($_POST['token'] ?? ''))) {
        [$n, $bytes, $fehler] = erledigte_aufraeumen($c);
        $_SESSION['info'] = sprintf('Aufgeräumt: Dateien von %d Beiträgen gelöscht, %s MB frei.', $n,
            number_format($bytes / 1048576, 1, ',', '.'));
        if ($fehler) {
            $_SESSION['meldung'] = "Bei $fehler Beiträgen ließ sich nicht alles löschen (Schreibrechte im Ordner daten/?).";
        }
        header('Location: ./');
        exit;
    }
    // Nachricht an den Einsender nachträglich ändern (auch nach der Entscheidung)
    if (isset($_POST['nachricht_aendern'], $_POST['id']) && hash_equals($token, (string)($_POST['token'] ?? ''))) {
        sorge_fuer_rueckmeldung_spalten();
        $st = db()->prepare('UPDATE beitraege SET nachricht = ? WHERE id = ?');
        $st->execute([mb_substr(trim(str_replace("\r", '', (string)($_POST['nachricht'] ?? ''))), 0, 2000), (int)$_POST['id']]);
        $_SESSION['info'] = 'Nachricht an den Einsender gespeichert.';
        header('Location: ./?beitrag=' . (int)$_POST['id']);
        exit;
    }
    // Entscheidung speichern
    if (isset($_POST['entscheidung'], $_POST['id']) && hash_equals($token, (string)($_POST['token'] ?? ''))) {
        $b = beitrag((int)$_POST['id']);
        $status = $_POST['entscheidung'] === 'angenommen' ? 'angenommen' : 'abgelehnt';
        $notiz = mb_substr(trim((string)($_POST['notiz'] ?? '')), 0, 2000);
        $nachricht = mb_substr(trim(str_replace("\r", '', (string)($_POST['nachricht'] ?? ''))), 0, 2000);
        $angenommen = null;
        if ($b && $status === 'angenommen') {
            // Nur die angehakten Spiele übernehmen; alle angehakt = ganzer Beitrag.
            $erg = pruefe_beitrag($c['daten_dir'] . '/' . $b['datei']);
            $alle = array_keys($erg['spiele']);
            $gewaehlt = array_values(array_intersect($alle, array_map('strval', (array)($_POST['spiele'] ?? []))));
            $angenommen = count($gewaehlt);
            if (!$gewaehlt) {
                $status = 'abgelehnt';
                $angenommen = null;
            } elseif (count($gewaehlt) < count($alle)) {
                file_put_contents(auswahl_pfad($c, $b), json_encode($gewaehlt));
                $notiz = trim(count($gewaehlt) . ' von ' . count($alle) . ' Spielen übernommen. ' . $notiz);
            }
        }
        sorge_fuer_rueckmeldung_spalten();
        $st = db()->prepare('UPDATE beitraege SET status = ?, entschieden = NOW(), notiz = ?, nachricht = ?, angenommen_spiele = ? WHERE id = ?');
        $st->execute([$status, $notiz, $nachricht, $angenommen, (int)$_POST['id']]);
        header('Location: ./');
        exit;
    }
}

// Alles, was die Seite zu einem Beitrag braucht (Prüfung, Vergleich, Vorprüfung, Durchsicht, Rückmeldung).
// $voll = false: nur die Zählung für die Übersicht der erledigten Beiträge (ohne Vorprüfung).
function beitrag_daten(array $c, array $b, ?array $stand, bool $voll): array
{
    $pfad = $c['daten_dir'] . '/' . $b['datei'];
    $da = is_file($pfad);
    $neu = $b['status'] === 'neu';
    $erg = $da ? pruefe_beitrag($pfad) : ['probleme' => $neu ? ['Datei fehlt'] : [], 'spiele' => []];
    $ed = $da ? edits($c, $b) : [];
    $vg = [];
    if ($stand !== null) {
        foreach ($erg['spiele'] as $sha1 => $orig) {
            $vg[$sha1] = vergleiche(mit_edits($orig, $ed[$sha1] ?? null), $stand[$sha1] ?? null);
        }
    }
    $vp = $voll && $da && $erg['spiele'] ? vorpruefe_beitrag($c, $b, $erg, $ed, $stand) : null;
    $ds = $da ? durchsicht($c, $b) : null;
    $auf = $da ? auftraege($c, $b) : [];
    $rm = $da ? rueckmeldung($c, $b) : ['spiele' => []];
    $wahl = auswahl($c, $b);
    $ers = $da ? ersetzen($c, $b) : [];
    // Je Spiel die Merkmale für Zeile, Filter und Zählung. g = Fassung, die „Annehmen“ übernimmt (Bestand behalten),
    // roh = eingereicht samt Bearbeitungen (für Vergleich und Bearbeiten-Formular).
    $info = [];
    foreach ($erg['spiele'] as $sha1 => $orig) {
        $roh = mit_edits($orig, $ed[$sha1] ?? null);
        $g = fassung($orig, $ed[$sha1] ?? null, $stand[$sha1] ?? null, $ers[$sha1] ?? []);
        $art = $vg[$sha1]['art'] ?? '';
        $hw = $vp['spiele'][$sha1] ?? [];
        $stufen = array_count_values(array_column($hw, 'stufe'));
        $em = $ds['spiele'][$sha1]['empfehlung'] ?? '';
        $rs = $rm['spiele'][$sha1] ?? null;
        $info[$sha1] = [
            'g' => $g, 'roh' => $roh, 'art' => $art, 'hw' => $hw,
            'ersetzbar' => ersetzbare_felder($roh, $stand[$sha1] ?? null),
            'rot' => (int)($stufen['rot'] ?? 0), 'gelb' => (int)($stufen['gelb'] ?? 0),
            'em' => $em, 'rs' => $rs,
            'ohne_text' => texte($g) === ['', ''],
            'luecke' => in_array('', texte($g), true) && texte($g) !== ['', ''],
            'auftrag' => in_array((string)$sha1, $auf, true),
            'haken' => $art !== 'gleich' && $em !== 'ablehnen' && empty($rs['ablehnen']),
        ];
        $info[$sha1]['auff'] = $info[$sha1]['rot'] || $info[$sha1]['gelb'] || ($em !== '' && $em !== 'uebernehmen') || !empty($rs['ablehnen']);
    }
    $z = ['neu' => 0, 'geaendert' => 0, 'gleich' => 0, 'auff' => 0, 'rot' => 0, 'gelb' => 0, 'ablehnen' => 0, 'nachbessern' => 0, 'ohne_text' => 0, 'luecke' => 0, 'auftrag' => 0, 'haken' => 0];
    foreach ($info as $i) {
        if ($i['art'] !== '') { $z[$i['art']]++; }
        $z['auff'] += (int)$i['auff'];
        $z['rot'] += $i['rot'] ? 1 : 0;
        $z['gelb'] += $i['gelb'] && !$i['rot'] ? 1 : 0;
        if (isset($z[$i['em']])) { $z[$i['em']]++; }
        $z['ohne_text'] += (int)$i['ohne_text'];
        $z['luecke'] += (int)$i['luecke'];
        $z['auftrag'] += (int)$i['auftrag'];
        $z['haken'] += (int)$i['haken'];
    }
    return compact('da', 'neu', 'erg', 'ed', 'ers', 'vg', 'vp', 'ds', 'auf', 'rm', 'wahl', 'info', 'z');
}

/**
 * Wie weit ist ein offener Beitrag? [Schlüssel, Text, Erklärung]: 'claude' = Durchsicht steht aus, 'texte' = Claude
 * schreibt noch Texte (Aufträge offen), 'du' = Claude ist fertig, jetzt bist du dran (sichten, annehmen/ablehnen).
 */
function bearbeitungsstand(array $d): array
{
    if (!$d['da']) {
        return ['', '', ''];
    }
    if (!$d['ds']) {
        return ['claude', 'Wartet auf Claude', 'Die Durchsicht durch Claude steht noch aus (läuft alle 3 Stunden).'];
    }
    $auf = count($d['auf']);
    if ($auf) {
        return ['texte', "Claude schreibt noch $auf Texte",
            "Durchgesehen; $auf Textaufträge sind offen und werden beim nächsten Lauf (alle 3 Stunden) erledigt."];
    }
    $sichten = 0;
    foreach ($d['info'] as $sha1 => $i) {
        $ct = $d['ed'][$sha1]['claude_texte'] ?? null;
        if ($ct && in_array('neu', [$ct['de'] ?? '', $ct['en'] ?? ''], true) && texte($i['g']) === texte($i['roh'])) {
            $sichten++;
        }
    }
    return ['du', 'Bereit für dich' . ($sichten ? " · $sichten Claude-Texte sichten" : ''),
        'Claude ist fertig. Jetzt bist du dran: Empfehlungen ansehen' . ($sichten ? ', neu geschriebene Texte sichten' : '')
        . ', dann annehmen oder ablehnen.'];
}

function erstes_bild(array $g): string
{
    $alle = bb_alle_bilder($g);
    foreach (['sstitle', 'ss', 'box-2D'] as $k) {
        if (!empty($alle[$k])) { return $alle[$k]; }
    }
    return $alle ? (string)reset($alle) : '';
}

$ansicht = 'liste';
if ($admin) {
    $zeige = (string)($_GET['status'] ?? 'neu');
    if ($zeige === 'statistik') {
        $ansicht = 'statistik';
    }
    $zeige = in_array($zeige, ['neu', 'angenommen', 'abgelehnt'], true) ? $zeige : 'neu';
    $offen = isset($_GET['beitrag']) ? beitrag((int)$_GET['beitrag']) : null;
    if ($offen) {
        $ansicht = 'beitrag';
        $zeige = $offen['status'];
    }
    $anzahl = ['neu' => 0, 'angenommen' => 0, 'abgelehnt' => 0];
    foreach (db()->query("SELECT status, COUNT(*) n FROM beitraege GROUP BY status")->fetchAll() as $r) {
        $anzahl[$r['status']] = (int)$r['n'];
    }
    // Genau ein neuer Beitrag: gleich öffnen
    if ($ansicht === 'liste' && $zeige === 'neu' && $anzahl['neu'] === 1 && !isset($_GET['status'])) {
        $offen = db()->query("SELECT * FROM beitraege WHERE status = 'neu' LIMIT 1")->fetch() ?: null;
        if ($offen) { $ansicht = 'beitrag'; }
    }
    $stand = stand_spiele($c);
}
?><!doctype html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Breadbin – Beiträge prüfen</title>
<style>
  :root { --bg: #f6f5f2; --panel: #fff; --text: #1d1c22; --muted: #6b6977; --line: #e2e0e8; --accent: #4b3fa0; --ok: #2c7a4c; --bad: #b3261e; --warn: #9a6c00; --hover: #f1eff8; }
  @media (prefers-color-scheme: dark) { :root { --bg: #17161c; --panel: #201f27; --text: #e8e6ef; --muted: #9a97a8; --line: #34323e; --accent: #8b7ff0; --ok: #72cc97; --bad: #ff8a80; --warn: #e6b84a; --hover: #2a2933; } }
  * { box-sizing: border-box; }
  body { background: var(--bg); color: var(--text); font: 15px/1.5 system-ui, sans-serif; margin: 0; padding: 0 16px 16px; }
  main { max-width: 1040px; margin: 0 auto; display: grid; gap: 14px; }
  h1 { font-size: 20px; margin: 14px 0 0; }
  h2 { font-size: 17px; margin: 0; }
  .karte { background: var(--panel); border: 1px solid var(--line); border-radius: 10px; padding: 14px; }
  .meta { color: var(--muted); font-size: 13px; }
  button, input, textarea, select { font: inherit; }
  .ok { color: var(--ok); } .bad { color: var(--bad); }
  a { color: var(--accent); }
  textarea { width: 100%; }
  /* Reiter */
  .reiter { display: flex; flex-wrap: wrap; gap: 4px; border-bottom: 1px solid var(--line); }
  .reiter a { padding: 6px 12px; border-radius: 8px 8px 0 0; text-decoration: none; color: var(--muted); border: 1px solid transparent; border-bottom: none; margin-bottom: -1px; }
  .reiter a.an { background: var(--panel); color: var(--text); border-color: var(--line); font-weight: 600; }
  .reiter .rechts { margin-left: auto; }
  .reiter b { font-weight: 600; font-variant-numeric: tabular-nums; color: var(--accent); }
  /* Chips */
  .chip { font-size: 12px; padding: 1px 7px; border-radius: 9px; background: var(--line); color: var(--muted); white-space: nowrap; }
  .chip.system { background: color-mix(in srgb, #7a4fd0 22%, transparent); color: color-mix(in srgb, #7a4fd0 60%, var(--fg, CanvasText)); font-weight: 600; }
  .chip.neu { background: color-mix(in srgb, var(--ok) 20%, transparent); color: var(--ok); }
  .chip.geaendert { background: color-mix(in srgb, var(--accent) 22%, transparent); color: var(--accent); }
  .chip.rot, .chip.ablehnen { background: color-mix(in srgb, var(--bad) 18%, transparent); color: var(--bad); }
  .chip.gelb, .chip.nachbessern { background: color-mix(in srgb, #e0a800 22%, transparent); color: var(--warn); }
  .chip.stand-claude, .stand.stand-claude { background: color-mix(in srgb, var(--muted) 18%, transparent); color: var(--muted); }
  .chip.stand-texte, .stand.stand-texte { background: color-mix(in srgb, #e0a800 22%, transparent); color: var(--warn); }
  .chip.stand-du, .stand.stand-du { background: color-mix(in srgb, var(--accent) 18%, transparent); color: var(--accent); font-weight: 600; }
  .stand { padding: 8px 12px; border-radius: 8px; }
  .chip.sauber, .chip.uebernehmen { background: color-mix(in srgb, var(--ok) 18%, transparent); color: var(--ok); }
  /* Übersicht */
  .uebersicht { width: 100%; border-collapse: collapse; }
  .uebersicht th { text-align: left; font-weight: 500; color: var(--muted); font-size: 13px; padding: 4px 8px; }
  .uebersicht td { border-top: 1px solid var(--line); padding: 8px; vertical-align: top; }
  .uebersicht tr.klick { cursor: pointer; }
  .uebersicht tr.klick:hover td { background: var(--hover); }
  .uebersicht .chips { display: flex; flex-wrap: wrap; gap: 4px; }
  .tabelle { overflow-x: auto; }
  /* Kopf eines Beitrags */
  .kopfzeile { display: flex; flex-wrap: wrap; gap: 6px 12px; align-items: baseline; }
  .claude { font-size: 13px; border-left: 3px solid var(--accent); padding-left: 8px; }
  .claude.ablehnen { border-color: var(--bad); } .claude.nachbessern { border-color: #e0a800; } .claude.uebernehmen { border-color: var(--ok); }
  .hinweise { list-style: none; margin: 0; padding: 0; display: grid; gap: 2px; font-size: 13px; }
  .hinweise li::before { content: "●"; margin-right: 6px; }
  .hinweise .rot::before { color: var(--bad); } .hinweise .gelb::before { color: #e0a800; }
  .hinweise .info { color: var(--muted); } .hinweise .info::before { color: var(--line); }
  details > summary { cursor: pointer; }
  /* Werkzeugleiste */
  .leiste { position: sticky; top: 0; z-index: 5; background: var(--bg); padding: 8px 0; display: grid; gap: 8px; border-bottom: 1px solid var(--line); }
  .filter { display: flex; flex-wrap: wrap; gap: 4px; }
  .filter button { border: 1px solid var(--line); background: var(--panel); color: var(--text); border-radius: 16px; padding: 3px 11px; font-size: 13px; cursor: pointer; }
  .filter button.an { background: var(--accent); border-color: var(--accent); color: #fff; }
  .filter button b { font-weight: 600; font-variant-numeric: tabular-nums; }
  .werkzeug { display: flex; flex-wrap: wrap; gap: 6px; align-items: center; }
  .werkzeug input[type=search] { flex: 1 1 200px; min-width: 0; padding: 4px 8px; border: 1px solid var(--line); border-radius: 6px; background: var(--panel); color: var(--text); }
  .werkzeug button, .werkzeug select { font-size: 13px; }
  /* Spielzeilen */
  .spiele { display: grid; gap: 0; background: var(--panel); border: 1px solid var(--line); border-radius: 10px; overflow: hidden; }
  .zeile { display: grid; grid-template-columns: auto minmax(0, 1fr) auto; border-top: 1px solid var(--line); }
  .zeile > .ctext { padding: 10px 12px 0 0; font-size: 12px; }
  .ctext label { display: inline-flex; gap: 5px; align-items: center; white-space: nowrap; cursor: pointer; padding: 2px 8px; border: 1px solid var(--line); border-radius: 12px; color: var(--muted); }
  .ctext label:has(input:checked) { border-color: var(--accent); color: var(--accent); background: color-mix(in srgb, var(--accent) 10%, transparent); }
  .ctext input { margin: 0; }
  .ctext .st { display: block; text-align: right; min-height: 1em; color: var(--muted); }
  .ctext .st.bad { color: var(--bad); }
  .ctext.gesamt { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; font-size: 13px; }
  .ctext.gesamt label { white-space: normal; padding: 4px 10px; }
  .ctext.gesamt .st { display: inline; }
  .zeile:first-child { border-top: none; }
  .zeile.weg { opacity: .55; }
  .zeile > .haken { padding: 12px 4px 0 12px; }
  .zeile > .haken input { width: 18px; height: 18px; }
  .zeile details { min-width: 0; }
  .zeile summary { list-style: none; display: grid; grid-template-columns: 64px minmax(0, 1fr) auto; gap: 10px; align-items: center; padding: 8px 12px 8px 6px; }
  .zeile summary::-webkit-details-marker { display: none; }
  .zeile summary:hover { background: var(--hover); }
  .zeile summary .vorschau { width: 64px; height: 40px; object-fit: cover; image-rendering: pixelated; border: 1px solid var(--line); border-radius: 3px; background: var(--line); }
  .zeile summary .titel { min-width: 0; }
  .zeile summary .titel strong { overflow-wrap: anywhere; }
  .zeile summary .titel .meta { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
  .zeile summary .zeichen { display: flex; flex-wrap: wrap; gap: 4px; justify-content: flex-end; max-width: 300px; }
  .zeile summary::after { content: "▸"; color: var(--muted); grid-column: 3; justify-self: end; display: none; }
  .zeile details[open] > summary { background: var(--hover); }
  .inhalt { padding: 6px 14px 14px 80px; display: grid; gap: 8px; }
  .bilder { display: flex; flex-wrap: wrap; gap: 6px; }
  .bilder img { max-width: 240px; width: 100%; image-rendering: pixelated; border: 1px solid var(--line); }
  .vergleich { border-collapse: collapse; width: 100%; font-size: 13px; }
  .vergleich th, .vergleich td { border-top: 1px solid var(--line); padding: 4px 6px; text-align: left; vertical-align: top; }
  .vergleich td { white-space: pre-wrap; width: 40%; }
  .vergleich td.ersetzen, .vergleich td.meta:last-child { width: 10%; white-space: nowrap; }
  .vergleich th { width: 10%; color: var(--muted); font-weight: 500; }
  .vergleich del { color: var(--bad); text-decoration: none; } .vergleich ins { color: var(--ok); text-decoration: none; }
  .vergleich img { max-width: 160px; image-rendering: pixelated; border: 1px solid var(--line); }
  .bearbeiten form { display: grid; gap: 6px; margin-top: 6px; }
  .bearbeiten label { display: grid; gap: 2px; font-size: 13px; color: var(--muted); }
  .bearbeiten .reihe { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; }
  .bearbeiten .meta label { display: inline-flex; gap: 4px; margin-right: 10px; }
  .bearbeiten input:not([type=checkbox]) { width: 100%; }
  .bearbeiten summary { color: var(--accent); }
  .leer { padding: 14px; }
  /* Entscheidung */
  .entscheidung { position: sticky; bottom: 0; z-index: 5; background: var(--panel); border: 1px solid var(--line); border-radius: 10px; padding: 10px 14px; display: grid; gap: 6px; box-shadow: 0 -4px 14px rgba(0,0,0,.08); }
  .entscheidung .reihe { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
  .entscheidung .feld { flex: 1 1 260px; min-width: 0; }
  .feld { display: grid; gap: 2px; font-weight: 600; font-size: .9em; }
  .feld .wer { font-weight: normal; color: var(--muted); font-size: .9em; }
  .feld.intern textarea { border-left: 4px solid var(--line); }
  .feld.aussen textarea { border-left: 4px solid var(--ok); }
  .entscheidung button { padding: 6px 14px; }
  /* Statistik */
  .zahlen { display: grid; grid-template-columns: repeat(auto-fit, minmax(130px, 1fr)); gap: 10px; }
  .zahl { border: 1px solid var(--line); border-radius: 8px; padding: 8px 10px; }
  .zahl b { display: block; font-size: 22px; color: var(--accent); font-variant-numeric: tabular-nums; }
  .zahl span { font-size: 12px; color: var(--muted); }
  .balken { display: grid; grid-template-columns: 60px 1fr 50px; gap: 6px; align-items: center; font-size: 13px; }
  .balken > span:first-child { overflow-wrap: anywhere; }
  .balken.breit { grid-template-columns: minmax(0, 290px) 1fr 60px; }
  .balken i { display: block; height: 8px; border-radius: 3px; background: var(--accent); min-width: 2px; }
  .statistik summary { font-weight: 600; }
  @media (max-width: 640px) {
    .zeile summary { grid-template-columns: 48px minmax(0, 1fr); }
    .zeile summary .vorschau { width: 48px; height: 30px; }
    .zeile summary .zeichen { grid-column: 1 / -1; justify-content: flex-start; max-width: none; }
    .zeile { grid-template-columns: auto minmax(0, 1fr); }
    .zeile > .ctext { grid-column: 2; padding: 0 12px 8px 6px; }
    .ctext .st { display: inline; margin-left: 6px; }
    .inhalt { padding-left: 14px; }
    .bearbeiten .reihe { grid-template-columns: 1fr; }
  }
</style>
</head>
<body><main>
<h1>Breadbin – Beiträge prüfen</h1>
<?php if (!$admin): ?>
  <form method="post" class="karte">
    <?php if (!empty($fehler)): ?><p class="bad"><?= h($fehler) ?></p><?php endif ?>
    <label>Passwort <input type="password" name="passwort" autofocus></label>
    <button>Anmelden</button>
  </form>
<?php else:
    if (!empty($_SESSION['meldung'])): ?><p class="bad"><?= h($_SESSION['meldung']) ?></p><?php unset($_SESSION['meldung']); endif;
    if (!empty($_SESSION['info'])): ?><p class="ok"><?= h($_SESSION['info']) ?></p><?php unset($_SESSION['info']); endif; ?>
  <nav class="reiter">
    <?php foreach (['neu' => 'Neu', 'angenommen' => 'Angenommen', 'abgelehnt' => 'Abgelehnt'] as $k => $name): ?>
      <a href="?status=<?= $k ?>" class="<?= $ansicht !== 'statistik' && $zeige === $k ? 'an' : '' ?>"><?= $name ?> <b><?= $anzahl[$k] ?></b></a>
    <?php endforeach ?>
    <a href="?status=statistik" class="<?= $ansicht === 'statistik' ? 'an' : '' ?>">Statistik</a>
    <a href="?abmelden=1" class="rechts">Abmelden</a>
  </nav>
  <?php if ($stand === null): ?><p class="meta bad">Vergleich mit dem Datenbestand nicht möglich: Stand nicht gefunden
    (<?= h(stand_pfad($c)) ?>; in config.php mit 'stand_zip' einstellbar).</p><?php endif ?>

<?php if ($ansicht === 'statistik'):
    // Statistik: Eingang und veröffentlichter Stand.
    $z = db()->query("SELECT status, COUNT(*) n, COALESCE(SUM(spiele),0) s FROM beitraege GROUP BY status")->fetchAll();
    $nach = ['neu' => [0, 0], 'angenommen' => [0, 0], 'abgelehnt' => [0, 0]];
    foreach ($z as $r) { $nach[$r['status']] = [(int)$r['n'], (int)$r['s']]; }
    $info = db()->query("SELECT COUNT(DISTINCT ip_hash) leute, MAX(eingang) zuletzt,
        SUM(eingang >= NOW() - INTERVAL 30 DAY) monat FROM beitraege")->fetch();
    $fmt = []; $mitbild = 0; $titel = [];
    foreach ($stand ?? [] as $sp) {
        $f = (string)($sp['format'] ?? '?'); $fmt[$f] = ($fmt[$f] ?? 0) + 1;
        if (!empty($sp['images'])) { $mitbild++; }
        $titel[mb_strtolower(preg_replace('/\s*\[[^\]]*\]/u', '', (string)($sp['title'] ?? '')))] = true;
    }
    arsort($fmt);
    $max = $fmt ? max($fmt) : 1;
    $standzeit = is_file(stand_pfad($c)) ? date('d.m.Y H:i', (int)filemtime(stand_pfad($c))) : '–';
  ?>
  <details class="karte statistik" open>
    <summary>Statistik</summary>
    <p class="meta">Eingang</p>
    <div class="zahlen">
      <div class="zahl"><b><?= $nach['neu'][0] ?></b><span>neu (<?= $nach['neu'][1] ?> Spiele)</span></div>
      <div class="zahl"><b><?= $nach['angenommen'][0] ?></b><span>angenommen (<?= $nach['angenommen'][1] ?> Spiele)</span></div>
      <div class="zahl"><b><?= $nach['abgelehnt'][0] ?></b><span>abgelehnt</span></div>
      <div class="zahl"><b><?= (int)$info['monat'] ?></b><span>Beiträge in 30 Tagen</span></div>
      <div class="zahl"><b><?= (int)$info['leute'] ?></b><span>verschiedene Einsender</span></div>
      <div class="zahl"><b><?= $info['zuletzt'] ? h(date('d.m.', strtotime((string)$info['zuletzt']))) : '–' ?></b><span>letzter Eingang</span></div>
    </div>
    <?php if ($stand !== null): ?>
    <p class="meta">Veröffentlichter Stand vom <?= h($standzeit) ?></p>
    <div class="zahlen">
      <div class="zahl"><b><?= count($titel) ?></b><span>Spiele</span></div>
      <div class="zahl"><b><?= count($stand) ?></b><span>Dateien</span></div>
      <div class="zahl"><b><?= $mitbild ?></b><span>Dateien mit Bild</span></div>
    </div>
    <div style="margin-top:8px; display:grid; gap:4px">
      <?php foreach ($fmt as $f => $n): ?>
        <div class="balken"><span><?= h($f) ?></span><i style="width:<?= round($n / $max * 100) ?>%"></i><span><?= $n ?></span></div>
      <?php endforeach ?>
    </div>
    <?php endif ?>
    <?php [$erl, $erlBytes] = erledigte_mit_dateien($c); ?>
    <form method="post" class="meta" style="margin-top:8px">
      <input type="hidden" name="token" value="<?= h($token) ?>">
      <?php if ($erl): ?>
        Erledigte Beiträge (abgelehnt oder ins Daten-Repository übernommen) mit Dateien auf dem Webspace:
        <?= $erl ?> (<?= h(number_format($erlBytes / 1048576, 1, ',', '.')) ?> MB).
        <button name="aufraeumen" value="1">Erledigte ZIPs löschen</button>
      <?php else: ?>
        Keine erledigten Beiträge mit Dateien auf dem Webspace – nichts aufzuräumen.
      <?php endif ?>
    </form>
    <p class="meta">Öffentliche Übersicht mit Suche: <a href="https://breadbindb.8bitcavern.de/">breadbindb.8bitcavern.de</a></p>
  </details>
  <?php
    // Nutzung (anonyme Tageszahlen aus lib/zaehler.php; Tabellen entstehen beim ersten Abruf)
    $nz = null;
    try {
        $q = db()->query("SELECT tag, art, schluessel, aufrufe, eindeutig FROM nutzung_tag
                           WHERE tag >= CURDATE() - INTERVAL 30 DAY ORDER BY tag DESC");
        $nz = $q->fetchAll();
        $gesamt = db()->query("SELECT art, schluessel, SUM(aufrufe) a FROM nutzung_tag WHERE art = 'download'
                               GROUP BY art, schluessel ORDER BY a DESC")->fetchAll();
    } catch (Throwable $e) { $nz = null; }
    if ($nz !== null):
        $tage = []; $vers = []; $dl30 = []; $web30 = 0;
        $woche = gmdate('Y-m-d', time() - 6 * 86400);
        foreach ($nz as $r) {
            $t = $r['tag'];
            $tage[$t] ??= ['inst' => 0, 'starts' => 0, 'web' => 0, 'dl' => 0];
            if ($r['art'] === 'app') {
                $tage[$t]['inst'] += (int)$r['eindeutig']; $tage[$t]['starts'] += (int)$r['aufrufe'];
                if ($t >= $woche) { $vers[$r['schluessel']] = max($vers[$r['schluessel']] ?? 0, (int)$r['eindeutig']); }
            } elseif ($r['art'] === 'webseite') {
                $tage[$t]['web'] += (int)$r['eindeutig']; $web30 += (int)$r['eindeutig'];
            } elseif ($r['art'] === 'download') {
                $tage[$t]['dl'] += (int)$r['aufrufe']; $dl30[$r['schluessel']] = ($dl30[$r['schluessel']] ?? 0) + (int)$r['aufrufe'];
            }
        }
        $heute = $tage[gmdate('Y-m-d')]['inst'] ?? 0;
        $w = array_filter($tage, fn($k) => $k >= $woche, ARRAY_FILTER_USE_KEY);
        $max7 = $w ? max(array_column($w, 'inst')) : 0;
        $schnitt7 = $w ? round(array_sum(array_column($w, 'inst')) / 7, 1) : 0;
        arsort($vers);
  ?>
  <details class="karte statistik" open>
    <summary>Nutzung</summary>
    <p class="meta">Anonyme Tageszahlen: Abrufe der Update-Prüfung durch die App (höchstens einer je Installation und Tag),
      Besuche der Webseite und Downloads. Gespeichert werden nur Zähler, keine IP-Adressen.</p>
    <div class="zahlen">
      <div class="zahl"><b><?= $heute ?></b><span>Installationen heute</span></div>
      <div class="zahl"><b><?= $max7 ?></b><span>höchstens an einem Tag (7 Tage)</span></div>
      <div class="zahl"><b><?= h((string)$schnitt7) ?></b><span>Schnitt je Tag (7 Tage)</span></div>
      <div class="zahl"><b><?= array_sum($dl30) ?></b><span>Downloads (30 Tage)</span></div>
      <div class="zahl"><b><?= $web30 ?></b><span>Webseitenbesuche (30 Tage)</span></div>
    </div>
    <?php if ($vers): ?>
    <p class="meta">Versionen (7 Tage, Installationen am stärksten Tag)</p>
    <div style="display:grid; gap:4px">
      <?php $mv = max($vers); foreach ($vers as $v => $n): ?>
        <div class="balken"><span><?= h((string)$v) ?></span><i style="width:<?= round($n / max(1, $mv) * 100) ?>%"></i><span><?= $n ?></span></div>
      <?php endforeach ?>
    </div>
    <?php endif ?>
    <?php if ($gesamt): ?>
    <p class="meta">Downloads je Paket (30 Tage / insgesamt)</p>
    <div style="display:grid; gap:4px">
      <?php $mg = max(array_map(fn($r) => (int)$r['a'], $gesamt)); foreach ($gesamt as $r): ?>
        <div class="balken breit"><span><?= h($r['schluessel']) ?></span><i style="width:<?= round((int)$r['a'] / max(1, $mg) * 100) ?>%"></i><span><?= (int)($dl30[$r['schluessel']] ?? 0) ?> / <?= (int)$r['a'] ?></span></div>
      <?php endforeach ?>
    </div>
    <?php endif ?>
    <?php if ($tage): ?>
    <p class="meta">Letzte Tage (Installationen · App-Starts · Webseite · Downloads)</p>
    <table class="meta" style="border-collapse:collapse">
      <?php foreach (array_slice($tage, 0, 14, true) as $t => $r): ?>
        <tr><td style="padding-right:12px"><?= h(date('d.m.', strtotime((string)$t))) ?></td><td style="padding-right:12px"><?= $r['inst'] ?></td>
          <td style="padding-right:12px"><?= $r['starts'] ?></td><td style="padding-right:12px"><?= $r['web'] ?></td><td><?= $r['dl'] ?></td></tr>
      <?php endforeach ?>
    </table>
    <?php else: ?><p class="meta">Noch keine Abrufe gezählt.</p><?php endif ?>
  </details>
  <?php endif ?>

<?php elseif ($ansicht === 'liste'):
    $seite = max(0, (int)($_GET['seite'] ?? 0));
    $st = db()->prepare('SELECT * FROM beitraege WHERE status = ? ORDER BY eingang DESC LIMIT 31 OFFSET ' . ($seite * 30));
    $st->execute([$zeige]);
    $liste = $st->fetchAll();
    $weiter = count($liste) > 30;
    $liste = array_slice($liste, 0, 30); ?>
  <?php if (!$liste): ?><p class="meta">Keine Beiträge mit Status „<?= h($zeige) ?>“.</p>
  <?php else: ?>
  <div class="karte tabelle">
    <table class="uebersicht">
      <tr><th>Nr.</th><th>Eingang</th><th>Spiele</th><?php if ($zeige === 'neu'): ?><th>Stand</th><?php endif ?><th>Im Vergleich zum Bestand</th><th><?= $zeige === 'neu' ? 'Prüfung' : 'Entscheidung' ?></th><?php if ($zeige === 'neu'): ?><th>Texte/Übersetzung von Claude</th><?php endif ?></tr>
      <?php foreach ($liste as $b):
          $d = beitrag_daten($c, $b, $stand, $zeige === 'neu');
          $z = $d['z']; $url = '?beitrag=' . (int)$b['id']; ?>
        <tr class="klick" onclick="location.href='<?= h($url) ?>'">
          <td><a href="<?= h($url) ?>"><strong>#<?= (int)$b['id'] ?></strong></a></td>
          <td><?= h(date('d.m.Y H:i', strtotime((string)$b['eingang']))) ?><?php if ($b['name'] !== ''): ?><br><span class="meta">von <?= h($b['name']) ?></span><?php endif ?></td>
          <td><?= (int)$b['spiele'] ?></td>
          <?php if ($zeige === 'neu'): [$bsK, $bsT, $bsE] = bearbeitungsstand($d); ?>
          <td><?php if ($bsK !== ''): ?><span class="chip stand-<?= h($bsK) ?>" title="<?= h($bsE) ?>"><?= h($bsT) ?></span><?php endif ?></td>
          <?php endif ?>
          <td><div class="chips">
            <?php if (!$d['da']): ?><span class="meta">Datei nicht mehr da</span>
            <?php else: ?>
              <?php if ($z['neu']): ?><span class="chip neu"><?= $z['neu'] ?> neu</span><?php endif ?>
              <?php if ($z['geaendert']): ?><span class="chip geaendert"><?= $z['geaendert'] ?> geändert</span><?php endif ?>
              <?php if ($z['gleich']): ?><span class="chip"><?= $z['gleich'] ?> unverändert</span><?php endif ?>
            <?php endif ?></div></td>
          <td><div class="chips">
            <?php if ($zeige === 'neu'): ?>
              <?php if ($z['rot']): ?><span class="chip rot"><?= $z['rot'] ?> rot</span><?php endif ?>
              <?php if ($z['gelb']): ?><span class="chip gelb"><?= $z['gelb'] ?> gelb</span><?php endif ?>
              <?php if ($d['ds']): ?>
                <?php if ($z['ablehnen']): ?><span class="chip ablehnen">Claude: <?= $z['ablehnen'] ?> ablehnen</span><?php endif ?>
                <?php if ($z['nachbessern']): ?><span class="chip nachbessern">Claude: <?= $z['nachbessern'] ?> nachbessern</span><?php endif ?>
                <?php if (!$z['ablehnen'] && !$z['nachbessern']): ?><span class="chip uebernehmen">Claude: alles gut</span><?php endif ?>
              <?php elseif ($d['da']): ?><span class="meta">Durchsicht steht aus</span><?php endif ?>
              <?php if ($z['ohne_text']): ?><span class="chip"><?= $z['ohne_text'] ?> ohne Text</span><?php endif ?>
            <?php else: ?>
              <span class="meta"><?= h(date('d.m.Y', strtotime((string)$b['entschieden']))) ?><?= $b['notiz'] !== '' ? ' – ' . h(mb_strimwidth($b['notiz'], 0, 90, '…')) : '' ?>
              <?= !empty($b['uebernommen']) ? '<br>im Daten-Repository' : ($b['status'] === 'angenommen' ? '<br>noch nicht im Daten-Repository' : '') ?></span>
            <?php endif ?></div></td>
          <?php if ($zeige === 'neu'): $fehlt = $z['ohne_text'] + $z['luecke']; ?>
          <td class="ctext" onclick="event.stopPropagation()">
            <?php if ($d['da'] && $fehlt): ?>
              <label title="<?= h(trim(($z['ohne_text'] ? $z['ohne_text'] . ' ohne Text (Claude schreibt DE und EN) ' : '') . ($z['luecke'] ? $z['luecke'] . ' ohne Übersetzung (Claude übersetzt)' : ''))) ?> – beim nächsten Lauf der Durchsicht (alle 3 Stunden)">
                <input type="checkbox" class="cbeitrag" data-id="<?= (int)$b['id'] ?>" <?= $z['auftrag'] >= $fehlt ? 'checked' : '' ?>>
                <?= $z['luecke'] && !$z['ohne_text'] ? 'Übersetzen' : ($z['ohne_text'] && !$z['luecke'] ? 'Texte schreiben' : 'Texte + Übersetzung') ?> (<?= $fehlt ?>)</label>
              <span class="st"><?= $z['auftrag'] ? ($z['auftrag'] >= $fehlt ? 'beauftragt' : $z['auftrag'] . ' von ' . $fehlt . ' beauftragt') : '' ?></span>
            <?php else: ?><span class="meta">–</span><?php endif ?>
          </td>
          <?php endif ?>
        </tr>
      <?php endforeach ?>
    </table>
  </div>
  <p class="meta">
    <?php if ($seite > 0): ?><a href="?status=<?= h($zeige) ?>&amp;seite=<?= $seite - 1 ?>">← neuere</a><?php endif ?>
    <?php if ($weiter): ?> <a href="?status=<?= h($zeige) ?>&amp;seite=<?= $seite + 1 ?>">ältere →</a><?php endif ?>
  </p>
  <?php endif ?>

<?php else: // Ein Beitrag
    $b = $offen;
    $d = beitrag_daten($c, $b, $stand, $b['status'] === 'neu');
    extract($d);
    $id = (int)$b['id']; ?>
  <section class="karte" style="display:grid; gap:8px">
    <div class="kopfzeile">
      <h2>Beitrag #<?= $id ?></h2>
      <span class="meta"><?= h(date('d.m.Y H:i', strtotime((string)$b['eingang']))) ?> · <?= (int)$b['spiele'] ?> Spiele<?= $b['name'] !== '' ? ' · von ' . h($b['name']) : '' ?></span>
      <?php if ($da): ?><a href="?zip=<?= $id ?>" class="meta">ZIP herunterladen</a><?php elseif (!$neu): ?><span class="meta">Datei beim Aufräumen gelöscht</span><?php endif ?>
      <a href="?status=<?= h($b['status']) ?>" class="meta">← alle <?= h($b['status'] === 'neu' ? 'neuen' : ($b['status'] === 'angenommen' ? 'angenommenen' : 'abgelehnten')) ?></a>
    </div>
    <?php if ($neu): [$bsK, $bsT, $bsE] = bearbeitungsstand($d); if ($bsK !== ''): ?>
      <div class="stand stand-<?= h($bsK) ?>"><strong><?= h($bsT) ?></strong> – <?= h($bsE) ?></div>
    <?php endif; endif ?>
    <?php if ($b['hinweis'] !== ''): ?><div><em><?= nl2br(h($b['hinweis'])) ?></em></div><?php endif ?>
    <?php if ($ds): ?><div class="claude"><strong>Durchsicht durch Claude</strong> <span class="meta">(<?= h(date('d.m. H:i', strtotime((string)$ds['zeit']))) ?>)</span>
      <?php if ($ds['zusammenfassung'] !== ''): ?><div><?= nl2br(h($ds['zusammenfassung'])) ?></div><?php endif ?>
      <?php if ($ds['bericht'] !== ''): ?><a href="<?= h($ds['bericht']) ?>" target="_blank" rel="noopener">Bericht öffnen</a><?php endif ?></div>
    <?php elseif ($neu && $da): ?><p class="meta">Durchsicht durch Claude steht noch aus (läuft alle 3 Stunden).</p><?php endif ?>
    <?php if (!empty($rm['beitrag']['kommentar'])): ?><div class="claude"><strong>Dein Kommentar aus dem Bericht (intern):</strong> <?= nl2br(h($rm['beitrag']['kommentar'])) ?></div><?php endif ?>
    <?php foreach ($erg['probleme'] as $p): ?><p class="bad"><?= h($p) ?></p><?php endforeach ?>
    <?php if ($vp):
        $lz = array_filter($vp['luecken'] ?? []); ?>
      <?php if ($lz): ?><div class="meta"><strong>Lücken:</strong> <?= h(implode(' · ', array_map(fn($k, $n) => "$n $k", array_keys($lz), $lz))) ?></div><?php endif ?>
      <?php if ($vp['angaben']): ?>
        <details <?= count($vp['angaben']) <= 4 ? 'open' : '' ?>><summary class="meta">Hinweise zum ganzen Beitrag (<?= count($vp['angaben']) ?>)</summary>
          <ul class="hinweise"><?php foreach ($vp['angaben'] as $x): ?><li class="<?= h($x['stufe']) ?>"><?= h($x['text']) ?></li><?php endforeach ?></ul></details>
      <?php endif ?>
    <?php endif ?>
    <?php $fehlt = $z['ohne_text'] + $z['luecke'];
      if ($neu && $da && $fehlt): ?>
      <div class="ctext gesamt">
        <label title="<?= h(trim(($z['ohne_text'] ? $z['ohne_text'] . ' ohne Text: Claude schreibt DE und EN. ' : '') . ($z['luecke'] ? $z['luecke'] . ' ohne Übersetzung: Claude übersetzt den vorhandenen Text.' : ''))) ?> Beim nächsten Lauf der Durchsicht (alle 3 Stunden).">
          <input type="checkbox" class="cbeitrag" data-id="<?= $id ?>" <?= $z['auftrag'] >= $fehlt ? 'checked' : '' ?>>
          <?= $z['luecke'] && !$z['ohne_text'] ? 'Übersetzungen' : ($z['ohne_text'] && !$z['luecke'] ? 'Texte' : 'Texte und Übersetzungen') ?> von Claude machen lassen
          (<?= implode(', ', array_filter([$z['ohne_text'] ? $z['ohne_text'] . ' ohne Text' : '', $z['luecke'] ? $z['luecke'] . ' ohne Übersetzung' : ''])) ?>)</label>
        <span class="st"><?= $z['auftrag'] ? ($z['auftrag'] >= $fehlt ? 'beauftragt' : $z['auftrag'] . ' von ' . $fehlt . ' beauftragt') : '' ?></span>
      </div>
    <?php endif ?>
  </section>

  <?php if ($erg['spiele']):
      $n = count($info);
      $nichtHaken = $neu ? $n - $z['haken'] : 0; ?>
  <div class="leiste">
    <div class="filter" role="group" aria-label="Filter">
      <button type="button" data-filter="alle" class="an">Alle <b><?= $n ?></b></button>
      <?php if ($vp || $ds): ?><button type="button" data-filter="auff">Auffällig <b><?= $z['auff'] ?></b></button><?php endif ?>
      <?php if ($z['neu']): ?><button type="button" data-filter="neu">Neu <b><?= $z['neu'] ?></b></button><?php endif ?>
      <?php if ($z['geaendert']): ?><button type="button" data-filter="geaendert">Geändert <b><?= $z['geaendert'] ?></b></button><?php endif ?>
      <?php if ($z['gleich']): ?><button type="button" data-filter="gleich">Unverändert <b><?= $z['gleich'] ?></b></button><?php endif ?>
      <?php if ($z['ablehnen'] + $z['nachbessern']): ?><button type="button" data-filter="claude">Claude: nicht ok <b><?= $z['ablehnen'] + $z['nachbessern'] ?></b></button><?php endif ?>
      <?php if ($z['ohne_text']): ?><button type="button" data-filter="ohnetext">Ohne Text <b><?= $z['ohne_text'] ?></b></button><?php endif ?>
      <?php if ($z['luecke']): ?><button type="button" data-filter="luecke">Ohne Übersetzung <b><?= $z['luecke'] ?></b></button><?php endif ?>
      <?php if ($neu && $z['ohne_text'] + $z['luecke']): ?><button type="button" data-filter="auftrag">Auftrag an Claude <b id="z-auftrag"><?= $z['auftrag'] ?></b></button><?php endif ?>
      <?php if ($neu): ?><button type="button" data-filter="ohnehaken">Nicht angehakt <b id="z-ohnehaken"><?= $nichtHaken ?></b></button><?php endif ?>
    </div>
    <div class="werkzeug">
      <input type="search" id="suche" placeholder="Titel, Datei, Herausgeber …" aria-label="In diesem Beitrag suchen">
      <select id="ordnung" aria-label="Reihenfolge"><option value="eingang">Reihenfolge wie eingesandt</option><option value="auff">Auffällige zuerst</option><option value="titel">nach Titel</option></select>
      <button type="button" id="auf">Alle aufklappen</button>
      <button type="button" id="zu">Alle zuklappen</button>
      <?php if ($neu): ?><button type="button" id="alle-an" title="sichtbare Spiele anhaken">Sichtbare anhaken</button>
        <button type="button" id="alle-ab" title="Haken bei sichtbaren Spielen entfernen">Sichtbare abwählen</button>
        <?php if ($z['ohne_text'] + $z['luecke']): ?><button type="button" id="claude-an" title="Bei allen Spielen, die Filter und Suche gerade zeigen und denen Text oder Übersetzung fehlt, Claude beauftragen">Gefilterte: Texte/Übersetzung von Claude</button><?php endif ?><?php endif ?>
    </div>
  </div>

  <div class="spiele">
    <p class="leer meta" id="nichts" hidden>Keine Spiele für diesen Filter.</p>
    <?php foreach ($erg['spiele'] as $sha1 => $orig):
        $i = $info[$sha1]; $g = $i['g']; $art = $i['art']; $hw = $i['hw'];
        $v = $vg[$sha1] ?? null;
        $em = $ds['spiele'][$sha1] ?? null;
        $rs = $i['rs'];
        $weg = $wahl !== null && !in_array($sha1, $wahl, true);
        $vorschau = erstes_bild($g);
        $such = mb_strtolower(implode(' ', array_filter([$g['title'] ?? '', implode(' ', $g['files'] ?? []), $g['publisher'] ?? '', $g['developer'] ?? '', is_string($g['group'] ?? null) ? $g['group'] : '', bb_system_name($g), $sha1]))); ?>
      <div class="zeile<?= $weg ? ' weg' : '' ?>" data-art="<?= h($art) ?>" data-auff="<?= $i['auff'] ? 1 : 0 ?>"
           data-gewicht="<?= $i['rot'] * 100 + ($i['em'] === 'ablehnen' ? 80 : ($i['em'] === 'nachbessern' ? 40 : 0)) + $i['gelb'] * 10 + (!empty($rs['ablehnen']) ? 90 : 0) ?>" data-titel="<?= h(mb_strtolower($g['title'] ?? '')) ?>"
           data-claude="<?= in_array($i['em'], ['ablehnen', 'nachbessern'], true) ? 1 : 0 ?>" data-ohnetext="<?= $i['ohne_text'] ? 1 : 0 ?>" data-luecke="<?= $i['luecke'] ? 1 : 0 ?>"
           data-such="<?= h($such) ?>">
        <div class="haken">
          <?php if ($neu): ?><input type="checkbox" name="spiele[]" value="<?= h($sha1) ?>" form="f<?= $id ?>" <?= $i['haken'] ? 'checked' : '' ?> aria-label="übernehmen" title="übernehmen">
          <?php elseif ($weg): ?><span class="bad" title="nicht übernommen">✕</span><?php endif ?>
        </div>
        <details id="s<?= h($sha1) ?>">
          <summary>
            <?php if ($vorschau !== ''): ?><img class="vorschau" loading="lazy" src="?id=<?= $id ?>&amp;bild=<?= h(rawurlencode($vorschau)) ?>" alt=""><?php else: ?><span class="vorschau"></span><?php endif ?>
            <span class="titel"><strong><?= h($g['title'] ?? '') ?></strong>
              <span class="meta" style="display:block"><?= h(implode(' · ', array_filter([$g['year'] ?? '', $g['publisher'] ?? '', $g['format'] ?? '', implode(', ', $g['files'] ?? [])]))) ?></span></span>
            <span class="zeichen">
              <?php if ($art === 'neu'): ?><span class="chip neu">neu</span><?php elseif ($art === 'geaendert'): ?><span class="chip geaendert">geändert</span><?php elseif ($art === 'gleich'): ?><span class="chip">unverändert</span><?php endif ?>
              <?php if (bb_system($g) !== 'c64'): ?><span class="chip system" title="System"><?= h(bb_system_name($g)) ?></span><?php endif ?>
              <?php if (vp_art_von($g) !== 'game'): ?><span class="chip geaendert"><?= h(VP_ARTEN[vp_art_von($g)] ?? vp_art_von($g)) ?></span><?php endif ?>
              <?php if (($req = vg_wert($g, 'requires')) !== ''): ?><span class="chip" title="Benötigte Zusatzhardware">Benötigt: <?= h(vg_anzeige('requires', $req)) ?></span><?php endif ?>
              <?php if ($i['rot']): ?><span class="chip rot">● <?= $i['rot'] ?></span><?php endif ?>
              <?php if ($i['gelb']): ?><span class="chip gelb">● <?= $i['gelb'] ?></span><?php endif ?>
              <?php if ($em && $em['empfehlung'] !== 'uebernehmen'): ?><span class="chip <?= h($em['empfehlung']) ?>">Claude: <?= h(VP_EMPFEHLUNGEN[$em['empfehlung']] ?? '') ?></span><?php endif ?>
              <?php if (!empty($rs['ablehnen'])): ?><span class="chip ablehnen">Bericht: nicht übernehmen</span><?php elseif ($rs && $rs['kommentar'] !== ''): ?><span class="chip">Kommentar</span><?php endif ?>
              <?php if ($i['ohne_text']): ?><span class="chip">ohne Text</span><?php endif ?>
              <?php if (isset($ed[$sha1])): ?><span class="chip">bearbeitet</span><?php endif ?>
            </span>
          </summary>
          <div class="inhalt">
            <div class="meta"><?= h(implode(' · ', array_filter([$g['developer'] ?? '', implode(', ', $g['genres'] ?? []), $g['players'] ?? '']))) ?><?= isset($ed[$sha1]) && !empty($ed[$sha1]['bearbeitet_von']) ? ' · bearbeitet von ' . h(implode(', ', $ed[$sha1]['bearbeitet_von'])) : '' ?></div>
            <div class="meta">SHA-1 <?= h($sha1) ?></div>
            <?php if ($rs): ?><div class="claude"><strong><?= !empty($rs['ablehnen']) ? 'Im Bericht: nicht übernehmen' : 'Dein Kommentar aus dem Bericht (intern)' ?></strong><?= $rs['kommentar'] !== '' ? ': ' . nl2br(h($rs['kommentar'])) : '' ?></div><?php endif ?>
            <?php if ($em): ?><div class="claude <?= h($em['empfehlung']) ?>"><strong>Claude: <?= h(VP_EMPFEHLUNGEN[$em['empfehlung']] ?? '') ?></strong><?= $em['grund'] !== '' ? ' – ' . h($em['grund']) : '' ?></div><?php endif ?>
            <?php if ($hw): ?><ul class="hinweise"><?php foreach ($hw as $x): ?><li class="<?= h($x['stufe']) ?>"><?= h($x['text']) ?></li><?php endforeach ?></ul><?php endif ?>
            <?php if ($art !== 'neu' && ($hk = herkunft_text($stand[$sha1] ?? null)) !== ''): ?>
              <div class="meta">Im Datenbestand: <?= h($hk) ?></div>
            <?php endif ?>
            <?php if ($art === 'geaendert'): ?>
              <details open><summary class="meta">Unterschiede zum Datenbestand</summary>
              <p class="meta">Bei Feldern mit Wert im Bestand bleibt der Bestand. Anhaken, wo die eingereichte Angabe gelten soll.</p>
              <div class="tabelle"><table class="vergleich"><tr><th></th><td class="meta">bisher</td><td class="meta">eingereicht</td><td class="meta">übernehmen</td></tr>
                <?php $ersS = ersetzen_wirksam($orig, $ed[$sha1] ?? null, $ers[$sha1] ?? []);
                  $wahlzelle = function (string $feld, string $alt) use ($neu, $sha1, $ersS, $id): string {
                      // Art: leer heißt „Spiel“, ein Wechsel der Art braucht den Haken (mit_bestand()).
                      // Ebenso das System: leer heißt „C64“.
                      if ($alt === '' && $feld !== 'kind' && $feld !== 'platform') {
                          return '<td class="meta">wird ergänzt</td>';
                      }
                      $an = in_array($feld, $ersS, true);
                      if (!$neu) {
                          return '<td class="meta">' . ($an ? 'eingereicht' : 'Bestand') . '</td>';
                      }
                      return '<td class="ersetzen"><label><input type="checkbox" class="cersetzen" data-id="' . $id . '" data-sha1="' . h($sha1) . '" data-feld="' . h($feld) . '"'
                          . ($an ? ' checked' : '') . '> eingereicht</label> <span class="st meta">' . ($an ? 'ersetzt Bestand' : 'Bestand bleibt') . '</span></td>';
                  }; ?>
                <?php foreach ($v['felder'] as $f => [$alt, $neuw]): ?>
                  <tr><th><?= h(VG_FELDER[$f]) ?></th><td><del><?= h(vg_anzeige($f, $alt) ?: '–') ?></del></td><td><ins><?= h(vg_anzeige($f, $neuw) ?: '–') ?></ins></td><?= $wahlzelle($f, $alt) ?></tr>
                <?php endforeach ?>
                <?php foreach ($v['bilder'] as $ba => [$alt, $neuw]): ?>
                  <tr><th><?= h(VG_BILDARTEN[$ba]) ?></th>
                    <td><?= $alt === '' ? '<del>–</del>' : '<img loading="lazy" src="?standbild=' . h(rawurlencode($alt)) . '" alt="bisher">' ?></td>
                    <td><?= $neuw === '' ? '<ins>– (fällt weg)</ins>' : '<img loading="lazy" src="?id=' . $id . '&amp;bild=' . h(rawurlencode($neuw)) . '" alt="neu">' ?></td><?= $wahlzelle('bild:' . $ba, $alt) ?></tr>
                <?php endforeach ?>
              </table></div></details>
            <?php endif ?>
            <?php if (!empty($ed[$sha1]['claude_felder'])): $cf = $ed[$sha1]['claude_felder']; ?>
              <div class="claude uebernehmen"><strong>Angaben von Claude ergänzt:</strong> <?= h(implode(', ', $cf['felder'] ?? [])) ?>
                <?= ($cf['quellen'] ?? '') !== '' ? '<span class="meta">(' . h($cf['quellen']) . ')</span>' : '' ?> – ändern über „Bearbeiten“.</div>
            <?php endif ?>
            <?php [$tde, $ten] = texte($g);
                  $ausBestand = texte($g) !== texte($i['roh']);
                  $ct = $ausBestand ? null : ($ed[$sha1]['claude_texte'] ?? null);
                  if ($ausBestand): ?>
              <div class="claude uebernehmen"><strong>Beschreibung aus dem Bestand</strong> – die eingereichte gilt nur, wenn du sie in der Unterschiedstabelle anhakst.</div>
            <?php endif;
                  if ($ct): $neuT = in_array('neu', [$ct['de'] ?? '', $ct['en'] ?? ''], true); ?>
              <div class="claude <?= $neuT ? 'nachbessern' : 'uebernehmen' ?>"><strong><?= $neuT ? 'Texte von Claude geschrieben – bitte sichten' : 'Text von Claude ergänzt' ?></strong>
                (<?= h(implode(', ', array_map('strtoupper', array_keys(array_filter(['de' => $ct['de'] ?? '', 'en' => $ct['en'] ?? '']))))) ?>).
                Ändern über „Bearbeiten“; „Annehmen“ übernimmt sie mit „bearbeitet von <?= h(vp_bearbeiter($c)) ?>“.</div>
            <?php endif ?>
            <?php if ($tde !== ''): ?><div><span class="chip">DE</span> <?= nl2br(h($tde)) ?></div><?php endif ?>
            <?php if ($ten !== ''): ?><div lang="en"><span class="chip">EN</span> <?= nl2br(h($ten)) ?></div><?php endif ?>
            <div class="bilder"><?php foreach (bb_alle_bilder($g) as $bart => $bild): ?>
              <img loading="lazy" src="?id=<?= $id ?>&amp;bild=<?= h(rawurlencode($bild)) ?>" alt="<?= h($bart) ?>" title="<?= h($bart) ?>">
            <?php endforeach ?></div>
            <?php if ($neu): ?>
              <details class="bearbeiten">
                <summary>Bearbeiten</summary>
                <?php $gF = $i['roh']; [$tdeF, $tenF] = texte($gF); ?>
                <p class="meta">Das Formular zeigt die eingereichten Angaben. Was du hier bei einem Feld änderst, das im Bestand schon einen Wert hat, ersetzt den Bestand.</p>
                <form method="post">
                  <input type="hidden" name="token" value="<?= h($token) ?>">
                  <input type="hidden" name="id" value="<?= $id ?>">
                  <input type="hidden" name="sha1" value="<?= h($sha1) ?>">
                  <label>Titel <input name="title" value="<?= h($gF['title'] ?? '') ?>" maxlength="200" required></label>
                  <div class="reihe">
                    <label>Jahr <input name="year" value="<?= h($gF['year'] ?? '') ?>" maxlength="20"></label>
                    <label>Spieler <input name="players" value="<?= h($gF['players'] ?? '') ?>" maxlength="50"></label>
                  </div>
                  <label>Herausgeber <input name="publisher" value="<?= h($gF['publisher'] ?? '') ?>" maxlength="200"></label>
                  <label>Entwickler <input name="developer" value="<?= h($gF['developer'] ?? '') ?>" maxlength="200"></label>
                  <div class="reihe">
                    <label>System <select name="system">
                      <?php $sysF = bb_system($gF) . ':' . (is_string($gF['model'] ?? null) ? $gF['model'] : '');
                        foreach (BB_SYSTEME as $s => $sy):
                          foreach (['' => ''] + $sy['modelle'] as $mo => $moName):
                            $wert = "$s:$mo"; ?>
                        <option value="<?= h($wert) ?>" <?= $sysF === $wert ? 'selected' : '' ?>><?= h($sy['name'] . ($moName !== '' ? " – $moName" : ($sy['modelle'] ? ' (Modell ohne Angabe)' : ''))) ?></option>
                      <?php endforeach; endforeach ?>
                    </select></label>
                    <label>Art <select name="kind">
                      <?php foreach (VP_ARTEN as $wert => $name): ?>
                        <option value="<?= h($wert) ?>" <?= vp_art_von($gF) === $wert ? 'selected' : '' ?>><?= h($name) ?></option>
                      <?php endforeach ?>
                    </select></label>
                    <label>Platz (bei Party-Beiträgen) <input name="place" type="number" min="1" max="999" value="<?= h(isset($gF['place']) ? (string)$gF['place'] : '') ?>"></label>
                  </div>
                  <div class="reihe">
                    <label>Gruppe (bei Demos usw.) <input name="group" value="<?= h(is_string($gF['group'] ?? null) ? $gF['group'] : '') ?>" maxlength="200"></label>
                    <label>Party <input name="party" value="<?= h(is_string($gF['party'] ?? null) ? $gF['party'] : '') ?>" maxlength="200"></label>
                  </div>
                  <label>Genres (mit Komma getrennt, nur bei Spielen) <input name="genres" value="<?= h(implode(', ', $gF['genres'] ?? [])) ?>"></label>
                  <div class="meta">Benötigt (nichts angehakt = keine Zusatzhardware):
                    <?php foreach (BB_REQUIRES_NAMEN as $wert => $name): ?>
                      <label><input type="checkbox" name="requires[]" value="<?= h($wert) ?>" <?= in_array($wert, (array)($gF['requires'] ?? []), true) ? 'checked' : '' ?>> <?= h($name) ?></label>
                    <?php endforeach ?>
                  </div>
                  <label>Beschreibung (Deutsch) <textarea name="synopsis" rows="5" maxlength="20000"><?= h($tdeF) ?></textarea></label>
                  <label>Beschreibung (Englisch) <textarea name="synopsis_en" rows="5" maxlength="20000" lang="en"><?= h($tenF) ?></textarea></label>
                  <?php if (bb_alle_bilder($orig)): ?>
                    <div class="meta">Bilder weglassen:
                      <?php foreach (bb_alle_bilder($orig) as $bart => $bild): ?>
                        <label><input type="checkbox" name="drop[]" value="<?= h($bart) ?>" <?= in_array($bart, $ed[$sha1]['drop_images'] ?? [], true) ? 'checked' : '' ?>> <?= h(VG_BILDARTEN[$bart] ?? $bart) ?></label>
                      <?php endforeach ?>
                    </div>
                  <?php endif ?>
                  <div><button name="bearbeiten" value="1">Änderungen speichern</button>
                  <?php if (isset($ed[$sha1])): ?><button name="verwerfen" value="1" formnovalidate>Änderungen verwerfen</button><?php endif ?></div>
                </form>
              </details>
            <?php endif ?>
          </div>
        </details>
        <div class="ctext">
          <?php if ($neu && $i['ersetzbar']):
              $kurz = function (string $f, string $w, bool $neuW = false): string {
                  if (str_starts_with($f, 'bild:')) { return $w === '' ? '(fällt weg)' : ($neuW ? 'anderes Bild' : 'Bild'); }
                  if ($w === '') { return '(leer)'; }
                  $w = preg_replace('/\s+/', ' ', vg_anzeige($f, $w));
                  return mb_strlen($w) > 60 ? mb_substr($w, 0, 57) . '…' : $w;
              };
              $tipZeilen = [];
              foreach ($i['ersetzbar'] as $f => [$lab, $a, $nw]) {
                  $tipZeilen[] = $lab . ': ' . $kurz($f, $a) . ' → ' . $kurz($f, $nw, true);
              }
              $ersS = ersetzen_wirksam($orig, $ed[$sha1] ?? null, $ers[$sha1] ?? []);
              $alleAn = !array_diff(array_keys($i['ersetzbar']), $ersS);
              $teils = !$alleAn && array_intersect(array_keys($i['ersetzbar']), $ersS); ?>
            <label class="cersetzen-alle-l" title="<?= h("Eingereicht statt Bestand übernehmen:\n" . implode("\n", $tipZeilen)) ?>"><input type="checkbox" class="cersetzen-alle" data-id="<?= $id ?>" data-sha1="<?= h($sha1) ?>" <?= $alleAn ? 'checked' : '' ?> <?= $teils ? 'data-teils="1"' : '' ?>> Änderungen übernehmen (<?= count($i['ersetzbar']) ?>)</label>
            <span class="st"><?= $alleAn ? 'ersetzt Bestand' : ($teils ? 'teilweise' : 'Bestand bleibt') ?></span>
          <?php endif ?>
          <?php if ($neu && ($i['ohne_text'] || $i['luecke'])):
              [$tde0, $ten0] = texte($g);
              $was = $i['ohne_text'] ? 'Text von Claude' : ($tde0 === '' ? 'Übersetzung DE' : 'Übersetzung EN');
              $tip = $i['ohne_text'] ? 'Claude schreibt Deutsch und Englisch neu (zur Sichtung)'
                  : 'Claude übersetzt den vorhandenen ' . ($tde0 === '' ? 'englischen Text ins Deutsche' : 'deutschen Text ins Englische'); ?>
            <label title="<?= h($tip) ?> – beim nächsten Lauf der Durchsicht (alle 3 Stunden)"><input type="checkbox" class="cauftrag" value="<?= h($sha1) ?>" <?= $i['auftrag'] ? 'checked' : '' ?>> <?= h($was) ?></label>
            <span class="st"><?= $i['auftrag'] ? 'beauftragt' : '' ?></span>
          <?php endif ?>
        </div>
      </div>
    <?php endforeach ?>
  </div>
  <?php endif ?>

  <?php if ($neu): ?>
    <form method="post" id="f<?= $id ?>" class="entscheidung">
      <input type="hidden" name="token" value="<?= h($token) ?>">
      <input type="hidden" name="id" value="<?= $id ?>">
      <div class="reihe">
        <strong><span id="z-haken"><?= $z['haken'] ?></span> von <?= count($info) ?> Spielen angehakt</strong>
        <span class="meta">„Annehmen“ übernimmt nur die angehakten, in der bearbeiteten Fassung.</span>
      </div>
      <div class="reihe">
        <label class="feld intern">Interne Notiz <span class="wer">bleibt hier auf der Prüfseite, der Einsender sieht sie nicht</span>
          <textarea name="notiz" rows="1"></textarea></label>
        <label class="feld aussen">Nachricht an den Einsender <span class="wer"><?= ($b['schluessel'] ?? '') === ''
          ? 'kommt nicht an: Beitrag von einer älteren Breadbin-Fassung (vor 0.9.7)'
          : 'erscheint in seinem Breadbin beim Abruf des Stands (freiwillig)' ?></span>
          <textarea name="nachricht" rows="1" maxlength="2000"></textarea></label>
        <button name="entscheidung" value="angenommen" class="ok">Annehmen</button>
        <button name="entscheidung" value="abgelehnt" class="bad">Ablehnen</button>
      </div>
    </form>
  <?php else: ?>
    <form method="post" class="karte" style="display:grid; gap:6px">
      <input type="hidden" name="token" value="<?= h($token) ?>"><input type="hidden" name="id" value="<?= $id ?>">
      <label class="feld aussen">Nachricht an den Einsender <span class="wer"><?= ($b['schluessel'] ?? '') === ''
          ? 'kommt nicht an: Beitrag von einer älteren Breadbin-Fassung (vor 0.9.7)'
          : 'erscheint in seinem Breadbin beim nächsten Abruf des Stands' ?></span>
        <textarea name="nachricht" rows="2" maxlength="2000"><?= h((string)($b['nachricht'] ?? '')) ?></textarea></label>
      <div><button name="nachricht_aendern" value="1">Nachricht speichern</button></div>
    </form>
    <p class="karte meta"><?= h($b['status']) ?> am <?= h((string)$b['entschieden']) ?><?= $b['notiz'] !== '' ? ' · Interne Notiz (nur hier): ' . h($b['notiz']) : '' ?><?= !empty($b['uebernommen']) ? ' · ins Daten-Repository übernommen am ' . h((string)$b['uebernommen']) : ($b['status'] === 'angenommen' ? ' · noch nicht im Daten-Repository' : '') ?></p>
  <?php endif ?>
<?php endif ?>
<?php endif ?>
</main>
<?php if ($admin): ?><script>
// Übersicht: Haken je Beitrag „Texte/Übersetzung von Claude“ – Aufträge für alle Spiele ohne Text oder Übersetzung
document.querySelectorAll('.cbeitrag').forEach(cb => cb.addEventListener('change', async () => {
  const st = cb.closest('.ctext').querySelector('.st'); const wert = cb.checked;
  const fd = new FormData();
  fd.append('token', <?= json_encode($token) ?>); fd.append('id', cb.dataset.id); fd.append('alle', '1');
  fd.append('textauftrag', wert ? 'ja' : 'weg'); fd.append('ajax', '1');
  st.className = 'st'; st.textContent = 'speichert …';
  try {
    const j = await (await fetch('./', { method: 'POST', body: fd, credentials: 'same-origin' })).json();
    if (!j.ok) throw new Error();
    st.textContent = wert ? 'beauftragt ✓' : 'zurückgenommen';
    document.querySelectorAll('.cauftrag').forEach(b => {
      b.checked = wert && j.gesetzt.includes(b.value);
      b.closest('.ctext').querySelector('.st').textContent = b.checked ? 'beauftragt' : '';
    });
    const za = document.getElementById('z-auftrag'); if (za) za.textContent = j.auftraege;
  } catch { cb.checked = !wert; st.className = 'st bad'; st.textContent = 'nicht gespeichert'; }
}));
// Spielzeile: „Änderungen übernehmen“ – alle Feld-Haken des Spiels auf einmal
document.querySelectorAll('.cersetzen-alle').forEach(cb => {
  if (cb.dataset.teils) cb.indeterminate = true;
  cb.addEventListener('change', async () => {
    const st = cb.closest('.ctext').querySelector('.st'); const wert = cb.checked;
    const fd = new FormData();
    fd.append('token', <?= json_encode($token) ?>); fd.append('id', cb.dataset.id); fd.append('sha1', cb.dataset.sha1);
    fd.append('ersetzen_alle', wert ? 'ja' : 'weg');
    st.className = 'st'; st.textContent = 'speichert …';
    try {
      const j = await (await fetch('./', { method: 'POST', body: fd, credentials: 'same-origin' })).json();
      if (!j.ok) throw new Error();
      st.textContent = wert ? 'ersetzt Bestand ✓' : 'Bestand bleibt ✓';
      document.querySelectorAll('.cersetzen[data-sha1="' + cb.dataset.sha1 + '"]').forEach(x => {
        x.checked = wert; const s2 = x.closest('td').querySelector('.st'); if (s2) s2.textContent = wert ? 'ersetzt Bestand' : 'Bestand bleibt';
      });
    } catch { cb.checked = !wert; st.className = 'st bad'; st.textContent = 'nicht gespeichert'; }
  });
});
// Unterschiedstabelle: Haken „eingereicht übernehmen“ je Feld sofort speichern
document.querySelectorAll('.cersetzen').forEach(cb => cb.addEventListener('change', async () => {
  const st = cb.closest('td').querySelector('.st'); const wert = cb.checked;
  const fd = new FormData();
  fd.append('token', <?= json_encode($token) ?>); fd.append('id', cb.dataset.id);
  fd.append('sha1', cb.dataset.sha1); fd.append('feld', cb.dataset.feld); fd.append('ersetzen', wert ? 'ja' : 'weg');
  st.className = 'st meta'; st.textContent = 'speichert …';
  try {
    const j = await (await fetch('./', { method: 'POST', body: fd, credentials: 'same-origin' })).json();
    if (!j.ok) throw new Error();
    st.textContent = wert ? 'ersetzt Bestand ✓' : 'Bestand bleibt ✓';
    const alle = document.querySelector('.cersetzen-alle[data-sha1="' + cb.dataset.sha1 + '"]');
    if (alle) {
      const fs = [...document.querySelectorAll('.cersetzen[data-sha1="' + cb.dataset.sha1 + '"]')];
      const an = fs.filter(x => x.checked).length;
      alle.checked = an === fs.length; alle.indeterminate = an > 0 && an < fs.length;
      alle.closest('.ctext').querySelector('.st').textContent = an === fs.length ? 'ersetzt Bestand' : (an ? 'teilweise' : 'Bestand bleibt');
    }
  } catch { cb.checked = !wert; st.className = 'st bad'; st.textContent = 'nicht gespeichert'; }
}));
</script><?php endif ?>
<script>
(() => {
  const zeilen = [...document.querySelectorAll('.zeile')];
  if (!zeilen.length) return;
  let filter = 'alle';
  const suche = document.getElementById('suche');
  const passt = (z) => {
    const cb = z.querySelector('.haken input');
    switch (filter) {
      case 'auff': if (z.dataset.auff !== '1') return false; break;
      case 'neu': case 'geaendert': case 'gleich': if (z.dataset.art !== filter) return false; break;
      case 'claude': if (z.dataset.claude !== '1') return false; break;
      case 'ohnetext': if (z.dataset.ohnetext !== '1') return false; break;
      case 'luecke': if (z.dataset.luecke !== '1') return false; break;
      case 'auftrag': { const a = z.querySelector('.cauftrag'); if (!a || !a.checked) return false; break; }
      case 'ohnehaken': if (!cb || cb.checked) return false; break;
    }
    const q = (suche.value || '').trim().toLowerCase();
    return !q || z.dataset.such.includes(q);
  };
  const zaehlen = () => {
    const cbs = zeilen.map(z => z.querySelector('.haken input')).filter(Boolean);
    const an = cbs.filter(c => c.checked).length;
    const zh = document.getElementById('z-haken'); if (zh) zh.textContent = an;
    const zo = document.getElementById('z-ohnehaken'); if (zo) zo.textContent = cbs.length - an;
    zeilen.forEach(z => { const c = z.querySelector('.haken input'); if (c) z.classList.toggle('weg', !c.checked); });
  };
  const zeigen = () => {
    let n = 0;
    zeilen.forEach(z => { const ja = passt(z); z.hidden = !ja; n += ja ? 1 : 0; });
    document.getElementById('nichts').hidden = n > 0;
  };
  document.querySelectorAll('.filter button').forEach(b => b.addEventListener('click', () => {
    filter = b.dataset.filter;
    document.querySelectorAll('.filter button').forEach(x => x.classList.toggle('an', x === b));
    zeigen();
  }));
  suche.addEventListener('input', zeigen);
  const liste = document.querySelector('.spiele');
  zeilen.forEach((z, i) => z.dataset.nr = i);
  document.getElementById('ordnung').addEventListener('change', e => {
    const o = e.target.value;
    const sortiert = [...zeilen].sort((a, b) => o === 'auff' ? (b.dataset.gewicht - a.dataset.gewicht) || (a.dataset.nr - b.dataset.nr)
      : o === 'titel' ? a.dataset.titel.localeCompare(b.dataset.titel, 'de') : a.dataset.nr - b.dataset.nr);
    sortiert.forEach(z => liste.appendChild(z));
  });
  const sichtbar = () => zeilen.filter(z => !z.hidden);
  document.getElementById('auf').onclick = () => sichtbar().forEach(z => z.querySelector('details').open = true);
  document.getElementById('zu').onclick = () => zeilen.forEach(z => z.querySelector('details').open = false);
  const setze = (wert) => { sichtbar().forEach(z => { const c = z.querySelector('.haken input'); if (c) c.checked = wert; }); zaehlen(); };
  const an = document.getElementById('alle-an'); if (an) an.onclick = () => setze(true);
  const ab = document.getElementById('alle-ab'); if (ab) ab.onclick = () => setze(false);
  document.addEventListener('change', e => { if (e.target.matches('.haken input')) zaehlen(); });
  // Auftrag an Claude (Texte/Übersetzung): sofort speichern
  const form = document.querySelector('form.entscheidung');
  const auftragSenden = async (boxen, wert) => {
    if (!form || !boxen.length) return;
    const fd = new FormData();
    fd.append('token', form.elements.token.value); fd.append('id', form.elements.id.value);
    fd.append('textauftrag', wert ? 'ja' : 'weg'); fd.append('ajax', '1');
    boxen.forEach(b => fd.append('sha1s[]', b.value));
    boxen.forEach(b => { const st = b.closest('.ctext').querySelector('.st'); st.className = 'st'; st.textContent = 'speichert …'; });
    try {
      const r = await fetch('./', { method: 'POST', body: fd, credentials: 'same-origin' });
      const j = await r.json();
      if (!j.ok) throw new Error();
      boxen.forEach(b => { b.checked = wert && j.gesetzt.includes(b.value); b.closest('.ctext').querySelector('.st').textContent = b.checked ? 'beauftragt ✓' : (wert ? '' : 'zurückgenommen'); });
      const za = document.getElementById('z-auftrag'); if (za) za.textContent = j.auftraege;
      const alle = document.querySelectorAll('.cauftrag'), gb = document.querySelector('.cbeitrag');
      if (gb) { gb.checked = [...alle].every(x => x.checked); gb.closest('.ctext').querySelector('.st').textContent = j.auftraege ? (gb.checked ? 'beauftragt' : j.auftraege + ' von ' + alle.length + ' beauftragt') : ''; }
    } catch {
      boxen.forEach(b => { b.checked = !wert; const st = b.closest('.ctext').querySelector('.st'); st.className = 'st bad'; st.textContent = 'nicht gespeichert'; });
    }
  };
  document.addEventListener('change', e => { if (e.target.matches('.cauftrag')) auftragSenden([e.target], e.target.checked); });
  const ca = document.getElementById('claude-an');
  if (ca) ca.onclick = () => auftragSenden(sichtbar().map(z => z.querySelector('.cauftrag')).filter(b => b && !b.checked), true);
  // Sprungmarke (#s<sha1>, z. B. nach dem Speichern) aufklappen
  const ziel = location.hash && document.getElementById(location.hash.slice(1));
  if (ziel && ziel.tagName === 'DETAILS') { ziel.open = true; ziel.scrollIntoView({ block: 'start' }); window.scrollBy(0, -110); }
  zaehlen();
})();
</script>
</body>
</html>
