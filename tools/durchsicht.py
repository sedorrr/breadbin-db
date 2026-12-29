#!/usr/bin/env python3
"""Durchsicht neuer Beiträge durch Claude – Werkzeug für den Rechner des Betreibers (nur Standardbibliothek).

Ablauf (Anleitung: server/VORPRUEFUNG.md):
    python3 tools/durchsicht.py offen                 # Beiträge, die auf Durchsicht warten; Exit 0 = welche, 3 = keine
                                                      # (leert nebenbei Arbeitsordner erledigter Beiträge nach 28 Tagen,
                                                      # BREADBIN_DURCHSICHT_AUFHEBEN_TAGE)
    python3 tools/durchsicht.py holen N [--ziel DIR]  # Beitrag N als JSON (+ Bilder) holen, ScreenScraper-Abgleich
                                                      # (Standard-Ziel: ~/.cache/breadbin-durchsicht/N)
    python3 tools/durchsicht.py senden N DATEI.json   # Empfehlungen an die Prüfseite schicken
    python3 tools/durchsicht.py liste N [--nur auftrag,demo]  # Kurzübersicht des geholten Beitrags (ohne Netz)
    python3 tools/durchsicht.py felder N DATEI.json   # fehlende Angaben (Art, Gruppe, Party, Platz, Jahr, Mitwirkende)
                                                      # aus Assembly64/CSDb/pouet ablegen ({spiele: {sha1: {…}}})
    python3 tools/durchsicht.py texte N DATEI.json    # von Claude geschriebene Texte als Bearbeitung ablegen
                                                      # (JSON {spiele: {sha1: {de, en}}}, nur fehlende Sprachen)
    python3 tools/durchsicht.py rueckmeldung ORDNER   # Kommentare/Ablehnungen aus dem Bericht an die Prüfseite
                                                      # (ORDNER = ArtifactData-Ablage der Sammlung „rueckmeldung“,
                                                      # je Beitrag bNN.json; schickt nur Geändertes; Exit 3 = nichts)

Schlüssel: Umgebungsvariable BREADBIN_DURCHSICHT_TOKEN oder macOS-Schlüsselbund
(`security add-generic-password -a breadbin -s breadbin-durchsicht -w <Schlüssel>`). Adresse:
BREADBIN_DURCHSICHT_URL (Standard: Annahme-Server auf 8bitcavern.de). Eigene Breadbin-Bibliothek für den
ScreenScraper-Abgleich: BREADBIN_APP_DB (Standard: Datenordner der App unter macOS/Linux/Windows).

Die ScreenScraper-Prüfung geht nur hier, nicht auf dem Server: Die eigene Bibliothek enthält die Texte, die die App
von ScreenScraper geholt hat. Ein eingereichter Text, der einem davon weitgehend gleicht, ist nicht teilbar.
Review helper for new contributions; one request per call, so it is safe for the hoster's rate limits.
"""
import argparse, json, os, re, shutil, sqlite3, ssl, subprocess, sys, time, urllib.error, urllib.parse, urllib.request

# Arbeitsordner außerhalb des Repositorys (tools/pruefen.py duldet keine fremden Ordner im Repo).
ARBEIT = os.environ.get("BREADBIN_DURCHSICHT_DIR", os.path.join(os.path.expanduser("~"), ".cache", "breadbin-durchsicht"))
STANDARD_URL = "https://8bitcavern.de/breadbin/db/breadbin/annahme/public/api/durchsicht.php"
AGENT = "breadbin-durchsicht/1"


def schluessel():
    t = os.environ.get("BREADBIN_DURCHSICHT_TOKEN", "").strip()
    if not t and sys.platform == "darwin":
        r = subprocess.run(["security", "find-generic-password", "-a", "breadbin", "-s", "breadbin-durchsicht", "-w"],
                           capture_output=True, text=True)
        t = r.stdout.strip()
    if not t:
        sys.exit("Kein Schlüssel: BREADBIN_DURCHSICHT_TOKEN setzen oder im Schlüsselbund ablegen (siehe VORPRUEFUNG.md)")
    return t


def tls_kontext():
    """Python von python.org bringt auf macOS keine Stammzertifikate mit: certifi, sonst die des Systems."""
    try:
        import certifi
        return ssl.create_default_context(cafile=certifi.where())
    except ImportError:
        pass
    for p in ("/etc/ssl/cert.pem", "/etc/ssl/certs/ca-certificates.crt"):
        if os.path.isfile(p):
            return ssl.create_default_context(cafile=p)
    return ssl.create_default_context()


def anfrage(abfrage, daten=None, roh=False):
    url = os.environ.get("BREADBIN_DURCHSICHT_URL", STANDARD_URL) + "?" + abfrage
    req = urllib.request.Request(url, data=daten, method="POST" if daten is not None else "GET", headers={
        "X-Breadbin-Token": schluessel(), "User-Agent": AGENT, "Content-Type": "application/json"})
    try:
        with urllib.request.urlopen(req, timeout=60, context=tls_kontext()) as r:
            inhalt = r.read()
    except urllib.error.HTTPError as e:
        inhalt = e.read()
        try:
            j = json.loads(inhalt)
            fehler = j.get("fehler") or "; ".join((j.get("uebersprungen") or [])[:8]) or "nichts abgelegt"
        except Exception:  # noqa: BLE001
            fehler = inhalt[:200].decode("utf-8", "replace")
        sys.exit(f"HTTP {e.code}: {fehler}")
    except urllib.error.URLError as e:
        sys.exit(f"Server nicht erreichbar: {e.reason}")
    return inhalt if roh else json.loads(inhalt)


# ---- ScreenScraper-Abgleich mit der eigenen Bibliothek ----

def app_db():
    p = os.environ.get("BREADBIN_APP_DB")
    if p:
        return p
    home = os.path.expanduser("~")
    for kand in (os.path.join(home, "Library/Application Support/de.dersedor.breadbin/spiele.sqlite"),
                 os.path.join(os.environ.get("XDG_DATA_HOME", os.path.join(home, ".local/share")), "de.dersedor.breadbin/spiele.sqlite"),
                 os.path.join(os.environ.get("APPDATA", ""), "de.dersedor.breadbin/spiele.sqlite")):
        if os.path.isfile(kand):
            return kand
    return None


def woerter(t):
    t = t.lower()
    for a, b in (("ä", "ae"), ("ö", "oe"), ("ü", "ue"), ("ß", "ss")):
        t = t.replace(a, b)
    return re.findall(r"[a-z0-9]+", t)


def schindeln(t, n=5):
    w = woerter(t)
    return {" ".join(w[i:i + n]) for i in range(max(0, len(w) - n + 1))}


class SSTexte:
    """Alle ScreenScraper-Texte der eigenen Bibliothek, über 5-Wort-Schindeln durchsuchbar."""

    def __init__(self, pfad):
        con = sqlite3.connect(f"file:{pfad}?mode=ro", uri=True)
        self.texte = []
        self.index = {}
        for sha1, gid, titel, syn in con.execute(
                "SELECT sha1, game_id, title, synopsis FROM metadata WHERE provider LIKE 'screenscraper%' "
                "AND synopsis IS NOT NULL AND length(synopsis) >= 80"):
            i = len(self.texte)
            self.texte.append((sha1, gid or "", titel or "", syn))
            for s in schindeln(syn):
                self.index.setdefault(s, []).append(i)
        con.close()

    def treffer(self, text, grenze=0.35):
        """Bester ScreenScraper-Text, von dem mindestens `grenze` der Schindeln des eingereichten Texts stammen."""
        eigen = schindeln(text)
        if len(eigen) < 8:
            return None
        zaehl = {}
        for s in eigen:
            for i in self.index.get(s, ()):
                zaehl[i] = zaehl.get(i, 0) + 1
        if not zaehl:
            return None
        i, n = max(zaehl.items(), key=lambda x: x[1])
        anteil = n / len(eigen)
        if anteil < grenze:
            return None
        sha1, gid, titel, syn = self.texte[i]
        return {"anteil": round(anteil, 2), "titel": titel, "game_id": gid, "sha1": sha1, "auszug": syn[:200]}


# ---- Abgleich mit den lokalen Assembly64-Daten (tools/assembly64_index.py) ----

ARTNAMEN = {"game": "Spiel", "demo": "Demo", "intro": "Intro", "music": "Musik", "diskmag": "Diskmag", "tool": "Werkzeug",
            "graphics": "Grafik", "misc": "Sonstiges"}


def assembly64():
    sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
    import assembly64_index as a64
    if not os.path.isfile(a64.INDEX):
        return None, None
    return a64, a64.oeffnen()


def a64_hinweise(g, treffer):
    """Hinweise aus den Assembly64-Treffern: Art laut CSDb/Sammlung gegen die angegebene Art."""
    h = []
    angegeben = g.get("art") or "game"
    pruef = [t for t in treffer if t["treffer"] == "pruefsumme"]
    if pruef:
        t = pruef[0]
        wo = ", ".join(x for x in (t["gruppe"], t["jahr"], t["party"] and f"{t['party']} {t['wettbewerb']} Platz {t['platz']}".strip(),
                                    t["csdb_id"] and f"CSDb {t['csdb_id']}") if x)
        laut = f"Assembly64 ({t['quelle'] or 'Sammlung'}): „{t['titel']}“" + (f" – {wo}" if wo else "")
        art = t["art"] if t["art"] in ARTNAMEN else "misc"
        if art != angegeben and not ({art, angegeben} <= {"demo", "intro"}):
            h.append({"stufe": "gelb", "regel": "art_a64",
                      "text": f"Angegeben: {ARTNAMEN.get(angegeben, angegeben)}, laut {laut} aber Art „{ARTNAMEN[art]}“ – Art prüfen"})
        else:
            h.append({"stufe": "info", "regel": "art_a64", "text": f"Datei bekannt: {laut} ({ARTNAMEN[art]})"})
    elif treffer:
        # gleiche Veröffentlichung nur einmal nennen, die mit den meisten Angaben zuerst
        eindeutig = {}
        for t in sorted(treffer, key=lambda t: -sum(bool(t[k]) for k in ("gruppe", "jahr", "csdb_id"))):
            eindeutig.setdefault((t["art"], t["titel"].lower()), t)
        namen = "; ".join(f"{ARTNAMEN.get(t['art'], t['art'])} „{t['titel']}“ {t['gruppe']} {t['jahr']}".strip()
                          for t in list(eindeutig.values())[:3])
        arten = {t["art"] for t in treffer}
        if angegeben not in arten and not (angegeben in ("demo", "intro") and arten & {"demo", "intro"}):
            h.append({"stufe": "gelb", "regel": "art_a64",
                      "text": f"Angegeben: {ARTNAMEN.get(angegeben, angegeben)}, gleicher Titel in Assembly64 aber nur als: {namen} – Art prüfen (andere Datei)"})
        else:
            h.append({"stufe": "info", "regel": "art_a64", "text": f"Gleicher Titel in Assembly64 (nicht dieselbe Datei): {namen}"})
    return h


# ---- Fehlende Angaben bei Demos usw.: Assembly64 (lokal) → CSDb → pouet.net ----

def _n(t):
    return re.sub(r"[^a-z0-9]+", "", (t or "").lower())


def system_von(g):
    """System eines Spiels aus der Antwort des Servers (Feld `platform` steht in `zusatz`); ohne Angabe C64."""
    return str((g.get("zusatz") or {}).get("platform") or "").strip().lower() or "c64"


def quellen_sammeln(g):
    """Vorschlag für fehlende Angaben eines Nicht-Spiels (oder eines vermutlichen Nicht-Spiels).
    Reihenfolge laut Nutzer: zuerst die lokalen Assembly64-Daten, dann CSDb, erst danach pouet.net."""
    import csdb, pouet
    a64 = [t for t in g.get("assembly64") or [] if t["treffer"] == "pruefsumme"]
    angegeben = g.get("art") or "game"
    if angegeben == "game" and not any(t["art"] not in ("game",) for t in a64):
        return None
    zus = g.get("zusatz") or {}
    fehlt = {f for f in ("group", "party", "place") if not str(zus.get(f) or "").strip()}
    fehlt |= {f for f in ("year", "developer") if not str(g.get(f) or "").strip()}
    if angegeben == "game":
        fehlt.add("kind")
    v, herkunft, quellen, notiz = {}, {}, {}, []
    titel = _n(g.get("title"))
    dateien = {f.lower() for f in g.get("files") or []}

    def setze(feld, wert, quelle):
        if feld in fehlt and feld not in v and str(wert or "").strip():
            v[feld] = wert
            herkunft[feld] = quelle

    # 1. Assembly64 über die Prüfsumme (die Datei ist bekannt). Art nur, wenn der Titel zur Veröffentlichung passt –
    #    eine Partydiskette steht dort bei jedem Beitrag, der darauf liegt.
    csdb_id = None
    for t in sorted(a64, key=lambda t: -sum(bool(t[k]) for k in ("gruppe", "jahr", "party", "platz", "csdb_id"))):
        passt = _n(t["titel"]) == titel
        if passt:
            setze("kind", t["art"] if t["art"] in ("demo", "intro", "music", "graphics", "diskmag", "tool") else "", "Assembly64")
            setze("group", t["gruppe"], "Assembly64")
            setze("year", t["jahr"], "Assembly64")
            setze("party", t["party"], "Assembly64")
            setze("place", int(t["platz"]) if t["platz"].isdigit() else "", "Assembly64")
            csdb_id = csdb_id or (int(t["csdb_id"]) if t["csdb_id"] else None)
    if a64:
        quellen["assembly64"] = a64[:3]
    offen = lambda: fehlt - set(v)  # noqa: E731
    # 2. CSDb – über die Nummer aus Assembly64, sonst über den Namen
    try:
        if offen() and not csdb_id:
            for i, name in csdb.suche(g.get("title") or ""):
                if _n(name) == titel or len(csdb.suche(g.get("title") or "")) == 1:
                    csdb_id = i
                    break
        if offen() and csdb_id:
            r = csdb.release(csdb_id)
            if r and (_n(r["name"]) == titel or _n(r["aka"]) == titel or dateien & {d.lower() for d in r["dateien"]}):
                quellen["csdb"] = r
                if r["art"] is None:
                    notiz.append(f"laut CSDb {r['id']} ein Cracktro ({r['typ']}) – wird nicht aufgenommen")
                for feld, wert in csdb.vorschlag(r, g).items():
                    setze(feld, wert, f"CSDb {r['id']}")
            elif r:
                notiz.append(f"CSDb {csdb_id} („{r['name']}“) passt nicht zum Titel")
    except Exception as e:  # noqa: BLE001 – Netz, Grenze erreicht
        notiz.append(f"CSDb: {e}")
    # 3. pouet.net, wenn noch etwas fehlt
    try:
        if offen():
            treffer = [p for p in pouet.suche(g.get("title") or "") if _n(p["name"]) == titel]
            gruppe = _n(v.get("group") or zus.get("group") or "")
            if gruppe:
                treffer = [p for p in treffer if any(_n(x) and _n(x) in gruppe for x in p["gruppen"])] or treffer
            if treffer:
                p = treffer[0]
                quellen["pouet"] = p
                if p["art"] and p["art"] != "game":
                    setze("kind", p["art"], f"pouet {p['id']}")
                setze("group", ", ".join(p["gruppen"]), f"pouet {p['id']}")
                setze("year", p["jahr"], f"pouet {p['id']}")
                setze("party", p["party"], f"pouet {p['id']}")
                setze("place", int(p["platz"]) if p["platz"] else "", f"pouet {p['id']}")
    except Exception as e:  # noqa: BLE001
        notiz.append(f"pouet: {e}")
    return {"vorschlag": v, "herkunft": herkunft, "fehlt_noch": sorted(offen()), "quellen": quellen, "notiz": notiz}


# ---- Aufräumen: Arbeitsordner erledigter Beiträge ----

# Wie lange der Ordner eines nicht mehr offenen Beitrags (angenommen, abgelehnt, aufgeräumt) nach der letzten Änderung
# bleibt. Umgebungsvariable BREADBIN_DURCHSICHT_AUFHEBEN_TAGE, Standard 28.
AUFHEBEN_TAGE = 28
# bleibt immer stehen (merkt sich gesendete Rückmeldungen, sonst würden sie erneut geschickt)
BEHALTEN = {"rueckmeldung-gesendet.json"}


def _juengste_aenderung(ordner):
    neu = os.lstat(ordner).st_mtime
    for wurzel, dirs, dateien in os.walk(ordner):
        for n in dirs + dateien:
            try:
                neu = max(neu, os.lstat(os.path.join(wurzel, n)).st_mtime)
            except OSError:
                pass
    return neu


def aufraeumen(offene_ids, tage=None, jetzt=None, basis=None):
    """Löscht in den Arbeitsordnern (Name = Beitragsnummer) nicht mehr offener Beiträge alles außer BEHALTEN, wenn
    seit der letzten Änderung mehr als `tage` Tage vergangen sind. Andere Ordner (csdb, pouet, bericht-speicher …) und
    Dateien bleiben. Rückgabe: [(Nummer, freigegebene Bytes)]."""
    basis = basis or ARBEIT
    if tage is None:
        try:
            tage = int(os.environ.get("BREADBIN_DURCHSICHT_AUFHEBEN_TAGE", AUFHEBEN_TAGE))
        except ValueError:
            tage = AUFHEBEN_TAGE
    grenze = (jetzt or time.time()) - tage * 86400
    offen_ = {int(i) for i in offene_ids}
    weg = []
    if not os.path.isdir(basis):
        return weg
    for name in sorted(os.listdir(basis)):
        pfad = os.path.join(basis, name)
        if not name.isdigit() or int(name) in offen_ or os.path.islink(pfad) or not os.path.isdir(pfad):
            continue
        inhalt = [n for n in os.listdir(pfad) if n not in BEHALTEN]
        if not inhalt or _juengste_aenderung(pfad) > grenze:
            continue
        frei = 0
        for n in inhalt:
            p = os.path.join(pfad, n)
            if os.path.isdir(p) and not os.path.islink(p):
                for w, _d, ds in os.walk(p):
                    frei += sum(os.lstat(os.path.join(w, x)).st_size for x in ds)
                shutil.rmtree(p)
            else:
                frei += os.lstat(p).st_size
                os.remove(p)
        weg.append((int(name), frei))
    return weg


# ---- Befehle ----

def offen(_a):
    d = anfrage("offen")
    # Nebenbei: Arbeitsordner erledigter Beiträge nach einigen Wochen leeren (nur mit gültiger Antwort des Servers)
    if d.get("ok"):
        try:
            weg = aufraeumen([b["id"] for b in d["beitraege"]])
            if weg:
                print(f"Aufgeräumt: Arbeitsordner von {len(weg)} erledigten Beiträgen geleert "
                      f"({sum(b for _, b in weg) / 1048576:.1f} MB).")
        except OSError as e:
            print(f"Aufräumen übersprungen: {e}")
    warten = [b for b in d["beitraege"] if not b["durchgesehen"] or b.get("textauftraege")]
    for b in d["beitraege"]:
        auf = f"  TEXTAUFTRÄGE: {b['textauftraege']}" if b.get("textauftraege") else ""
        print(f"#{b['id']}  {b['eingang']}  {b['spiele']} Spiele  "
              + ("durchgesehen " + (b["durchsicht_zeit"] or "") if b["durchgesehen"] else "WARTET auf Durchsicht") + auf)
    if not warten:
        print("Nichts zu tun: kein Beitrag wartet auf Durchsicht.")
        return 3
    return 0


REPO = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
# So viele 404 hintereinander, dann keine weiteren Bildabfragen (der Hoster sperrt sonst die Heim-IP).
MAX_BILDFEHLER = 3


def bild_schreiben(datei, inhalt):
    """Erst vollständig daneben schreiben, dann umbenennen: ein Abbruch hinterlässt keine leere oder halbe Datei."""
    with open(datei + ".teil", "wb") as f:
        f.write(inhalt)
    os.replace(datei + ".teil", datei)


def bilder_holen(nr, spiele, ordner, repo=REPO):
    """Bilder der Spiele nach `ordner` legen und je Bild `datei` eintragen. Bei Spielen im Bestand nennt der Server auch
    Bilder, die nur im Bestand liegen; ausliefern kann er nur die des Beitrags (die haben `ok`). Bestandsbilder kommen
    deshalb aus dem lokalen Daten-Repo. Rückgabe: Liste der fehlenden Bilder (Dateiname und Grund)."""
    fehlend, fehler = [], 0
    for g in spiele:
        for art, b in (g.get("bilder") or {}).items():
            datei = os.path.join(ordner, f"{g['sha1'][:8]}-{art}.{b['pfad'].rsplit('.', 1)[1]}")
            lokal = os.path.join(repo, b["pfad"])
            if os.path.isfile(datei) and os.path.getsize(datei):
                pass
            elif (re.fullmatch(r"images/[0-9a-f]{2}/[0-9a-f]{40}\.(png|jpg|gif|webp)", b["pfad"])
                  and os.path.isfile(lokal) and os.path.getsize(lokal)):
                with open(lokal, "rb") as f:
                    bild_schreiben(datei, f.read())
            else:
                grund = None
                if "ok" not in b:
                    grund = "nur im Bestand, lokales Daten-Repo hat es nicht (git pull?)"
                elif fehler >= MAX_BILDFEHLER:
                    grund = f"nicht abgefragt nach {MAX_BILDFEHLER} Fehlern hintereinander"
                else:
                    try:
                        inhalt = anfrage(f"id={nr}&bild={urllib.parse.quote(b['pfad'])}", roh=True)
                        fehler = 0
                        if inhalt:
                            bild_schreiben(datei, inhalt)
                        else:
                            grund = "leere Antwort"
                    except SystemExit as e:
                        if "HTTP 404" not in str(e):
                            raise
                        fehler += 1
                        grund = str(e)
                if grund:
                    if os.path.isfile(datei):  # leere Datei aus einem früheren Abbruch
                        os.remove(datei)
                    fehlend.append(f"{os.path.basename(datei)}: {grund}")
                    continue
            b["datei"] = datei
    return fehlend


def holen(a):
    d = anfrage(f"id={a.id}")
    ziel = a.ziel or os.path.join(ARBEIT, str(a.id))
    os.makedirs(os.path.join(ziel, "bilder"), exist_ok=True)
    pfad = app_db()
    ss = SSTexte(pfad) if pfad and not a.ohne_ss else None
    a64, a64con = assembly64()
    for g in d["spiele"]:
        # Assembly64, CSDb und pouet nur beim C64: Bei anderen Systemen träfe höchstens der gleiche Titel.
        c64 = system_von(g) == "c64"
        if a64con and c64:
            g["assembly64"] = a64.suche(a64con, g["sha1"], g["title"])
            g["hinweise"][0:0] = [x for x in a64_hinweise(g, g["assembly64"]) if x["stufe"] != "info"]
            g["hinweise"] += [x for x in a64_hinweise(g, g["assembly64"]) if x["stufe"] == "info"]
        g["screenscraper"] = {}
        if ss:
            for sp in ("de", "en"):
                t = ss.treffer(g.get(f"text_{sp}") or "")
                if t:
                    g["screenscraper"][sp] = t
                    g["hinweise"].insert(0, {"stufe": "rot", "regel": "ss_lokal",
                                             "text": f"Text {sp.upper()} gleicht zu {int(t['anteil'] * 100)} % dem ScreenScraper-Text "
                                                     f"von „{t['titel']}“ (nicht teilbar)"})
        if a64con and c64 and not a.ohne_quellen:
            q = quellen_sammeln(g)
            if q:
                g["angaben"] = q
                if q["vorschlag"]:
                    g["hinweise"].append({"stufe": "info", "regel": "angaben", "text": "Fehlende Angaben belegt: " + ", ".join(
                        f"{k} = {q['vorschlag'][k]} ({q['herkunft'][k]})" for k in q["vorschlag"])})
    fehlend = [] if a.ohne_bilder else bilder_holen(a.id, d["spiele"], os.path.join(ziel, "bilder"))
    d["screenscraper_abgleich"] = bool(ss)
    d["assembly64_abgleich"] = bool(a64con)
    json.dump(d, open(os.path.join(ziel, "beitrag.json"), "w", encoding="utf-8"), ensure_ascii=False, indent=2)
    rot = sum(1 for g in d["spiele"] if any(h["stufe"] == "rot" for h in g["hinweise"]))
    gelb = sum(1 for g in d["spiele"] if not any(h["stufe"] == "rot" for h in g["hinweise"])
               and any(h["stufe"] == "gelb" for h in g["hinweise"]))
    print(f"Beitrag #{a.id}: {len(d['spiele'])} Spiele, {rot} rot, {gelb} gelb → {ziel}/beitrag.json"
          + ("" if ss else "  (ohne ScreenScraper-Abgleich: keine Bibliothek gefunden)")
          + ("" if a64con else "  (ohne Assembly64-Abgleich: tools/assembly64_index.py bauen)"))
    if fehlend:
        print(f"{len(fehlend)} Bilder fehlen:")
        for x in fehlend:
            print("  " + x)
    return 0


def senden(a):
    daten = json.load(open(a.datei, encoding="utf-8"))
    r = anfrage(f"durchsicht={a.id}", json.dumps(daten, ensure_ascii=False).encode())
    print(f"Durchsicht für Beitrag #{r['id']} abgelegt ({r['spiele']} Spiele) – steht jetzt auf der Prüfseite.")
    return 0


def liste(a):
    """Kurzübersicht eines geholten Beitrags (aus ~/.cache/breadbin-durchsicht/N/beitrag.json, ohne Netz) – damit die
    geplante Aufgabe keine eigenen Inline-Skripte braucht (die lösen bei jedem Lauf Rückfragen aus)."""
    pfad = os.path.join(ARBEIT, str(a.id), "beitrag.json")
    if not os.path.isfile(pfad):
        sys.exit(f"{pfad} fehlt – zuerst: python3 tools/durchsicht.py holen {a.id}")
    d = json.load(open(pfad, encoding="utf-8"))
    print(f"Beitrag #{d['id']} vom {d['eingang']}, {len(d['spiele'])} Spiele" + (f", von {d['name']}" if d.get("name") else ""))
    for h in d.get("angaben") or []:
        print(f"  [{h['stufe']}] {h['text']}")
    nur = set(a.nur.split(",")) if a.nur else None
    for g in d["spiele"]:
        passt = ("auftrag" in nur and g.get("textauftrag")) or ("demo" in nur and ((g.get("art") or "game") != "game"
                                                                                   or g.get("angaben"))) if nur else True
        if not passt:
            continue
        ct = g.get("claude_texte") or {}
        status = "Textauftrag" if g.get("textauftrag") else ("Text von Claude" if ct else
                                                              ("Text" if g["text_de"] or g["text_en"] else "ohne Text"))
        print(f"\n{g['sha1']}  {g['title']}  [{g.get('art') or 'game'}]  {status}")
        print(f"  Dateien: {', '.join(g.get('files') or [])} · {g.get('format', '')} · Jahr {g.get('year') or '–'}"
              f" · {g.get('publisher') or '–'} · {', '.join(g.get('genres') or []) or '–'} · Spieler {g.get('players') or '–'}")
        if g.get("zusatz"):
            print(f"  Zusatz: {json.dumps(g['zusatz'], ensure_ascii=False)}")
        rm = g.get("rueckmeldung")
        if rm:
            print(f"  Betreiber (Bericht): {'nicht übernehmen' if rm.get('ablehnen') else 'Kommentar'}"
                  + (f" – {rm['kommentar']}" if rm.get("kommentar") else ""))
        if g.get("developer"):
            print(f"  Mitwirkende: {g['developer']}")
        for sp in ("de", "en"):
            if g.get(f"text_{sp}"):
                print(f"  {sp.upper()}: {g[f'text_{sp}'][:300]}{'…' if len(g[f'text_{sp}']) > 300 else ''}")
        for h in g.get("hinweise") or []:
            if h["stufe"] != "info" or a.alle:
                print(f"  [{h['stufe']}] {h['text']}")
        q = g.get("angaben")
        if q:
            if q["vorschlag"]:
                print("  Vorschlag: " + json.dumps(q["vorschlag"], ensure_ascii=False) + "  Quellen: "
                      + json.dumps(q["herkunft"], ensure_ascii=False))
            for n in q.get("notiz") or []:
                print(f"  Notiz: {n}")
            if q.get("quellen", {}).get("csdb"):
                r = q["quellen"]["csdb"]
                print(f"  CSDb {r['id']}: {r['name']} · {r['typ']} · {r['datum']} · {', '.join(r['gruppen'])} · Dateien {', '.join(r['dateien'][:4])}")
        for art, b in (g.get("bilder") or {}).items():
            if b.get("datei"):
                print(f"  Bild {art}: {b['datei']}")
    return 0


def felder(a):
    daten = json.load(open(a.datei, encoding="utf-8"))
    r = anfrage(f"felder={a.id}", json.dumps(daten, ensure_ascii=False).encode())
    print(f"{r['felder']} Angaben für Beitrag #{r['id']} abgelegt (auf der Prüfseite als „bearbeitet von Breadbin“).")
    for w in r.get("uebersprungen") or []:
        print("  übersprungen:", w)
    return 0


def texte(a):
    daten = json.load(open(a.datei, encoding="utf-8"))
    r = anfrage(f"texte={a.id}", json.dumps(daten, ensure_ascii=False).encode())
    print(f"{r['texte']} Texte für Beitrag #{r['id']} abgelegt (auf der Prüfseite als „bearbeitet von Breadbin“).")
    for w in r.get("uebersprungen") or []:
        print("  übersprungen:", w)
    return 0


def _dokument(pfad):
    """Liest ein von ArtifactData abgelegtes Dokument (mit oder ohne Hülle {data, version})."""
    d = json.load(open(pfad, encoding="utf-8"))
    if isinstance(d, dict) and isinstance(d.get("data"), dict):
        d = d["data"]
    return d if isinstance(d, dict) else {}


def rueckmeldung(a):
    """Rückmeldungen des Betreibers aus dem Bericht (Artefakt-Speicher, Sammlung „rueckmeldung“, Dokument bNN) an den
    Server schicken. Gesendetes merkt sich ~/.cache/breadbin-durchsicht/NN/rueckmeldung-gesendet.json; nur Änderungen
    gehen hinaus (je Beitrag eine Anfrage). Exit 3 = nichts Neues."""
    if not os.path.isdir(a.ordner):
        print("Keine Rückmeldungen im Bericht.")
        return 3
    gesendet_n = 0
    for name in sorted(os.listdir(a.ordner)):
        m = re.fullmatch(r"b(\d+)\.json", name)
        if not m:
            continue
        nr = int(m.group(1))
        doc = _dokument(os.path.join(a.ordner, name))
        daten = {"beitrag": doc.get("beitrag") or {}, "spiele": doc.get("spiele") or {}}
        merk = os.path.join(ARBEIT, str(nr), "rueckmeldung-gesendet.json")
        alt = json.load(open(merk, encoding="utf-8")) if os.path.isfile(merk) else None
        if alt == daten:
            continue
        try:
            r = anfrage(f"rueckmeldung={nr}", json.dumps(daten, ensure_ascii=False).encode())
        except SystemExit as e:
            print(f"Beitrag #{nr}: nicht übertragen ({e})")
            if "HTTP 404" not in str(e):
                continue
            # schon entschieden oder aufgeräumt: merken, damit es nicht jede Stunde wieder versucht wird
            r = None
        os.makedirs(os.path.dirname(merk), exist_ok=True)
        json.dump(daten, open(merk, "w", encoding="utf-8"), ensure_ascii=False)
        if r is None:
            continue
        gesendet_n += 1
        print(f"Beitrag #{nr}: {r['spiele']} Rückmeldungen zu Spielen an die Prüfseite übertragen"
              + (" – Beitrag abgelehnt" if r.get("abgelehnt") else ""))
        bk = daten["beitrag"]
        if bk.get("kommentar"):
            print(f"  Kommentar zum Beitrag: {bk['kommentar']}")
        for sha1, x in daten["spiele"].items():
            if x.get("kommentar") or x.get("ablehnen"):
                print(f"  {sha1}: {'nicht übernehmen' if x.get('ablehnen') else 'Kommentar'}"
                      + (f" – {x['kommentar']}" if x.get("kommentar") else ""))
        for w in r.get("uebersprungen") or []:
            print("  übersprungen:", w)
    if not gesendet_n:
        print("Nichts Neues aus dem Bericht.")
        return 3
    return 0


def main():
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    sub = ap.add_subparsers(dest="befehl", required=True)
    sub.add_parser("offen").set_defaults(f=offen)
    h = sub.add_parser("holen")
    h.add_argument("id", type=int)
    h.add_argument("--ziel")
    h.add_argument("--ohne-bilder", action="store_true")
    h.add_argument("--ohne-ss", action="store_true")
    h.add_argument("--ohne-quellen", action="store_true", help="keine CSDb-/pouet-Abfragen")
    h.set_defaults(f=holen)
    s = sub.add_parser("senden")
    s.add_argument("id", type=int)
    s.add_argument("datei")
    s.set_defaults(f=senden)
    li = sub.add_parser("liste", help="Kurzübersicht eines geholten Beitrags (ohne Netz)")
    li.add_argument("id", type=int)
    li.add_argument("--nur", help="auftrag,demo – nur Spiele mit Textauftrag bzw. Nicht-Spiele")
    li.add_argument("--alle", action="store_true", help="auch Info-Hinweise")
    li.set_defaults(f=liste)
    f = sub.add_parser("felder")
    f.add_argument("id", type=int)
    f.add_argument("datei")
    f.set_defaults(f=felder)
    t = sub.add_parser("texte")
    t.add_argument("id", type=int)
    t.add_argument("datei")
    t.set_defaults(f=texte)
    r = sub.add_parser("rueckmeldung", help="Kommentare/Ablehnungen aus dem Bericht an die Prüfseite")
    r.add_argument("ordner")
    r.set_defaults(f=rueckmeldung)
    a = ap.parse_args()
    sys.exit(a.f(a))


if __name__ == "__main__":
    main()
