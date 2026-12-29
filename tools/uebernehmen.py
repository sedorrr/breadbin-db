#!/usr/bin/env python3
"""Holt angenommene Beiträge vom Annahme-Server und übernimmt sie ins Repository (nur Standardbibliothek).

Aufruf (Workflow „Beiträge übernehmen“):
    BEITRAG_URL=https://…/api/export.php BEITRAG_TOKEN=… python3 tools/uebernehmen.py [--push]
Zum Testen ohne Server:
    python3 tools/uebernehmen.py --zip beitrag-7-geprueft.zip --id 7 [--name "…"]

Je Beitrag: ZIP laden, nur games/xx/<sha1>.json und images/xx/<sha1>.<endung> übernehmen (alles andere wird
übergangen), Bilder ohne Spiel entfernen, tools/pruefen.py laufen lassen, committen. Scheitert die Prüfung, wird
der Beitrag zurückgerollt und übersprungen. Mit --push: am Ende pushen und erst danach die Beiträge auf dem Server
als übernommen vermerken.

Pulls accepted contributions from the submission server into the repository; one commit per contribution,
rolled back if tools/pruefen.py fails; with --push, contributions are marked as imported only after the push.
"""
import argparse, hashlib, io, json, os, re, subprocess, sys, urllib.request, zipfile

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from plattformen import SYSTEME, system  # noqa: E402

ROOT = os.path.abspath(os.path.join(os.path.dirname(__file__), ".."))
GAME = re.compile(r"^games/([0-9a-f]{2})/([0-9a-f]{40})\.json$")
IMAGE = re.compile(r"^images/([0-9a-f]{2})/([0-9a-f]{40})\.(png|jpg|gif|webp)$")
AGENT = "breadbin-uebernehmen/1"


def git(*args, check=True):
    return subprocess.run(["git", *args], cwd=ROOT, check=check, capture_output=True, text=True).stdout


def anfrage(pfad, methode="GET"):
    url = os.environ["BEITRAG_URL"] + pfad
    req = urllib.request.Request(url, method=methode, headers={
        "X-Breadbin-Token": os.environ["BEITRAG_TOKEN"], "User-Agent": AGENT})
    with urllib.request.urlopen(req, timeout=120) as r:
        return r.read()


def zusammenfassung(text):
    print(text)
    pfad = os.environ.get("GITHUB_STEP_SUMMARY")
    if pfad:
        with open(pfad, "a", encoding="utf-8") as f:
            f.write(text + "\n")


def benutzte_bilder():
    used = set()
    for dirpath, _, names in os.walk(os.path.join(ROOT, "games")):
        for n in names:
            if n.endswith(".json"):
                try:
                    g = json.load(open(os.path.join(dirpath, n), encoding="utf-8"))
                except Exception:  # noqa: BLE001 – meldet pruefen.py
                    continue
                used.update((g.get("images") or {}).values())
                used.update((g.get("more_images") or {}).values())
    return used


def ohne_herkunft(g):
    return {k: v for k, v in g.items() if k not in ("history", "edited_by")}


# „Bestand bleibt“ noch einmal gegen das Repository (die Quelle der Wahrheit): Der Annahme-Server führt gegen den
# veröffentlichten Stand zusammen, und der kann veraltet sein (zwei Beiträge zum selben Spiel in einem Lauf, Spiegel
# hängt). Gleiche Regeln wie mit_bestand() in server/lib/beitrag.php; `_ersetzen` (vom Server) nennt die Felder, bei
# denen die eingereichte Angabe gelten soll.
VG_FELDER = ["title", "year", "publisher", "developer", "genres", "players", "text_de", "text_en", "screenscraper_id",
             "kind", "group", "party", "place", "platform", "model", "requires"]
BILDARTEN = {"images": ["sstitle", "ss", "box-2D"], "more_images": ["ss2", "ss3", "ss4"]}
DATEI_FELDER = ["md5", "crc32", "size", "format"]
SPIEL_FELDER = {"version", "sha1", "md5", "crc32", "size", "format", "files", "screenscraper_id", "title", "year",
                "publisher", "developer", "genres", "players", "synopsis", "texts", "images", "more_images", "history",
                "kind", "group", "party", "place", "platform", "model", "requires", "edited_by"}


def texte(g):
    t = g.get("texts") if isinstance(g.get("texts"), dict) else {}
    en = str(t.get("en") or "").strip()
    de = str(t.get("de") or "").strip()
    if not de:
        s = str(g.get("synopsis") or "").strip()
        de = s if s != en else ""
    return de, en


def setze_texte(g, de, en):
    g.pop("texts", None)
    g.pop("synopsis", None)
    if not en:
        if de:
            g["synopsis"] = de
        return g
    g["texts"] = {"de": de, "en": en} if de else {"en": en}
    g["synopsis"] = de or en
    return g


def wert(g, f):
    if f in ("text_de", "text_en"):
        return texte(g)[0 if f == "text_de" else 1].replace("\r", "")
    v = g.get(f, "")
    if isinstance(v, list):
        v = ", ".join(str(x) for x in v)
    return str(v if v is not None else "").replace("\r", "").strip()


def art(g):
    return str(g.get("kind") or "").strip().lower() or "game"


# Felder, deren Haken nicht mehr galt, weil der Bestand beim Übernehmen anders aussah als beim Prüfen (M4).
KONFLIKTE = []


def bestandswert(alt, f):
    """Wert eines Feldes im Bestand wie auf der Prüfseite (Bilder als Pfad)."""
    if f.startswith("bild:"):
        b = {**(alt.get("images") or {}), **(alt.get("more_images") or {})}
        return str(b.get(f[5:]) or "")
    if f == "kind":
        return art(alt)
    if f == "platform":
        return system(alt)
    return wert(alt, f)


def setze_system(g, von):
    """System und Modell von `von` nach `g` übernehmen; beim C64 fehlen beide Felder."""
    for f in ("platform", "model"):
        g.pop(f, None)
        if von.get(f):
            g[f] = von[f]
    return g


def system_aufraeumen(g):
    """C64 ohne Feld `platform`, Modell nur, wenn es das beim System gibt."""
    s = system(g)
    if s == "c64":
        g.pop("platform", None)
    if g.get("model") not in SYSTEME.get(s, {"modelle": []})["modelle"]:
        g.pop("model", None)
    return g


def bestand_bleibt(g, alt, ersetzen, gesehen=None):
    """Spiel aus der geprüften ZIP mit der Datei im Repository zusammenführen (alt ohne history).

    `gesehen` ({feld: Wert}, vom Server): Bestandswert, den der Betreiber beim Haken gesehen hat. Sieht der Bestand jetzt
    anders aus (ein anderer Beitrag hat ihn inzwischen geändert), gilt der Haken nicht – der Bestand bleibt, und das Feld
    wird gemeldet."""
    gesehen = gesehen if isinstance(gesehen, dict) else {}
    gilt = []
    for f in ersetzen:
        if f in gesehen and bestandswert(alt, f) != str(gesehen[f]):
            KONFLIKTE.append(f"{g.get('title') or g.get('sha1')}: {f}")
        else:
            gilt.append(f)
    ersetzen = gilt
    g = {k: v for k, v in g.items() if k in SPIEL_FELDER}
    for f in DATEI_FELDER:
        if f in alt:
            g[f] = alt[f]
    namen = list(dict.fromkeys([str(x) for x in alt.get("files") or []] + [str(x) for x in g.get("files") or []]))
    if namen:
        g["files"] = namen[:max(10, len(alt.get("files") or []))]
    if art(alt) != art(g) and "kind" not in ersetzen:
        g.pop("kind", None)
        if art(alt) != "game":
            g["kind"] = alt["kind"]
    # System wie die Art: Fehlt es, ist es der C64 – kein leeres Feld, das ein Beitrag still füllen dürfte. Bleibt das
    # System des Bestands, gehört auch dessen Modell dazu; gilt das eingereichte, gilt das alte Modell nicht mehr.
    anderes_system = system(alt) != system(g)
    if anderes_system and "platform" not in ersetzen:
        setze_system(g, alt)
    de, en = texte(g)
    neu_texte = False
    for f in VG_FELDER:
        a = wert(alt, f)
        if f in ("kind", "platform") or (f == "model" and anderes_system):
            continue
        if a == "" or a == wert(g, f) or f in ersetzen:
            continue
        if f == "text_de":
            de, neu_texte = a, True
        elif f == "text_en":
            en, neu_texte = a, True
        else:
            g[f] = alt[f]
    if neu_texte:
        g = setze_texte(g, de, en)
    alt_b = {**(alt.get("images") or {}), **(alt.get("more_images") or {})}
    neu_b = {**(g.get("images") or {}), **(g.get("more_images") or {})}
    for feld, arten in BILDARTEN.items():
        for a_ in arten:
            a = str(alt_b.get(a_) or "")
            if not a or a == str(neu_b.get(a_) or "") or f"bild:{a_}" in ersetzen:
                continue
            g.setdefault(feld, {})
            g[feld][a_] = a
    if art(g) != "game":
        g.pop("genres", None)
        g.pop("players", None)
    return system_aufraeumen(g)


def json_text(g):
    return (json.dumps(g, ensure_ascii=False, indent=2) + "\n").encode("utf-8")


def einspielen(daten, eintrag=None):
    """Spielt eine Austauschdatei ein. Gibt (neu, geändert, unverändert, bilder) zurück.

    `eintrag` ({date, by, contribution?}) kommt als Herkunft (Feld `history`) an jedes neue bzw. geänderte Spiel; eine
    mitgeschickte `history` wird verworfen – die Herkunft trägt nur dieses Werkzeug ein. `edited_by` (Liste) setzt die
    Prüfseite in die geprüfte ZIP, wenn ein Spiel dort bearbeitet wurde; es wandert in den Herkunftseintrag und wird
    aus der Spieldatei entfernt."""
    z = zipfile.ZipFile(io.BytesIO(daten))
    namen = z.namelist()
    praefix = next((n[: -len("breadbin-share.json")] for n in namen if re.match(r"^([^/]+/)?breadbin-share\.json$", n)),
                   None)
    if praefix is None:
        raise ValueError("breadbin-share.json fehlt / missing")
    manifest = json.loads(z.read(praefix + "breadbin-share.json"))
    if manifest.get("format") != "breadbin-share" or manifest.get("license") != "CC-BY-SA-4.0":
        raise ValueError("kein Breadbin-Austauschformat unter CC BY-SA 4.0 / not a CC BY-SA 4.0 Breadbin exchange file")
    neu = geaendert = gleich = bilder = 0
    for n in namen:
        if not n.startswith(praefix) or n.endswith("/"):
            continue
        rel = n[len(praefix):]
        inhalt = z.read(n)
        if m := GAME.match(rel):
            if m.group(2)[:2] != m.group(1) or json.loads(inhalt).get("sha1") != m.group(2):
                raise ValueError(f"{rel}: Prüfsumme passt nicht zum Pfad / sha1 does not match the path")
        elif m := IMAGE.match(rel):
            if hashlib.sha1(inhalt).hexdigest() != m.group(2) or m.group(2)[:2] != m.group(1):
                raise ValueError(f"{rel}: Dateiname ist nicht die SHA-1 des Inhalts / name is not the content's SHA-1")
        else:
            continue  # breadbin-share.json und alles Fremde bleiben draußen
        ziel = os.path.join(ROOT, *rel.split("/"))
        alt = open(ziel, "rb").read() if os.path.isfile(ziel) else None
        if rel.startswith("images/"):
            bilder += alt is None
        else:
            roh = json.loads(inhalt)
            bearbeitet = [str(x).strip()[:100] for x in roh.get("edited_by") or [] if str(x).strip()]
            ersetzen = roh.get("_ersetzen")
            gesehen = roh.get("_gesehen")
            g = {k: v for k, v in ohne_herkunft(roh).items() if not k.startswith("_")}
            vorher = json.loads(alt) if alt is not None else None
            if vorher is not None:
                # Ohne `_ersetzen` (ältere Server-Fassung): nichts ersetzen, was im Repository einen Wert hat.
                g = bestand_bleibt(g, ohne_herkunft(vorher), ersetzen if isinstance(ersetzen, list) else [], gesehen)
            if vorher is not None and ohne_herkunft(vorher) == g:
                gleich += 1
                continue  # gleicher Inhalt (nur andere Schreibweise): Datei samt Herkunft im Repository lassen
            if vorher is None:
                neu += 1
            else:
                geaendert += 1
            if eintrag:
                hist = list(vorher.get("history") or []) if vorher else []
                e = {**eintrag, "action": "changed" if hist else "added"}
                if bearbeitet:
                    e["edited_by"] = sorted(set(bearbeitet))
                hist.append(e)
                g["history"] = hist
            elif vorher and vorher.get("history"):
                g["history"] = vorher["history"]
            inhalt = json_text(g)
        if alt != inhalt:
            os.makedirs(os.path.dirname(ziel), exist_ok=True)
            with open(ziel, "wb") as f:
                f.write(inhalt)
    # Bilder, die nach dem Austausch kein Spiel mehr benutzt, entfernen (pruefen.py verlangt das)
    used = benutzte_bilder()
    for dirpath, _, names in os.walk(os.path.join(ROOT, "images")):
        for n in names:
            rel = os.path.relpath(os.path.join(dirpath, n), ROOT).replace(os.sep, "/")
            if rel not in used:
                os.remove(os.path.join(ROOT, rel))
    return neu, geaendert, gleich, bilder


def zuruecksetzen():
    git("checkout", "--", "games", "images", check=False)
    git("clean", "-fdq", "--", "games", "images", check=False)


def einsender(name):
    """Angezeigter Name eines Einsenders: Schreibvarianten aus tools/einsender.json zusammenfassen, leer = „anonym“."""
    name = re.sub(r"\s+", " ", name or "").strip()[:100]
    try:
        alias = json.load(open(os.path.join(ROOT, "tools", "einsender.json"), encoding="utf-8"))
    except FileNotFoundError:
        alias = {}
    for key, val in alias.items():
        if key.lower() == name.lower():
            return val
    return name or "anonym"


def uebernehmen(nr, daten, name="", datum=None):
    """Ein Beitrag → ein Commit. Gibt True zurück, wenn etwas committet wurde oder nichts zu tun war."""
    import datetime
    eintrag = {"date": datum or datetime.date.today().isoformat(), "by": einsender(name)}
    if nr:
        eintrag["contribution"] = nr
    KONFLIKTE.clear()
    try:
        neu, geaendert, gleich, bilder = einspielen(daten, eintrag)
    except Exception as e:  # noqa: BLE001
        zuruecksetzen()
        zusammenfassung(f"- ✗ Beitrag {nr}: nicht lesbar / unreadable: {e}")
        return False
    pr = subprocess.run([sys.executable, os.path.join(ROOT, "tools", "pruefen.py"), ROOT],
                        capture_output=True, text=True)
    if pr.returncode != 0:
        zuruecksetzen()
        zusammenfassung(f"- ✗ Beitrag {nr}: Prüfung gescheitert / check failed\n```\n{pr.stdout[-3000:]}\n```")
        return False
    git("add", "-A", "games", "images")
    if not git("status", "--porcelain", "--", "games", "images").strip():
        zusammenfassung(f"- = Beitrag {nr}: schon vollständig im Repository / already in the repository ({gleich} Spiele)")
        return True
    name = re.sub(r"[\r\n]+", " ", name).strip()[:100]
    titel = f"Beitrag {nr} übernommen: {neu} neue, {geaendert} geänderte Spiele, {bilder} neue Bilder"
    text = titel + (f"\n\nEingesandt von / contributed by: {name}" if name else "")
    if KONFLIKTE:
        hinweis = ("Bestand inzwischen geändert, Haken nicht angewandt / stock changed since review, kept: "
                   + "; ".join(KONFLIKTE[:20]))
        text += "\n\n" + hinweis
        zusammenfassung(f"- ⚠ Beitrag {nr}: {hinweis}")
    git("-c", "user.name=Breadbin", "-c", "user.email=breadbin@8bitcavern.de", "commit", "-q", "-m", text)
    zusammenfassung(f"- ✓ {titel}" + (f" ({name})" if name else ""))
    return True


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--push", action="store_true", help="am Ende pushen und auf dem Server vermerken")
    ap.add_argument("--zip", help="lokale Austauschdatei statt Server (Test)")
    ap.add_argument("--id", type=int, default=0)
    ap.add_argument("--name", default="")
    a = ap.parse_args()
    if git("status", "--porcelain", "--", "games", "images").strip():
        sys.exit("games/ oder images/ hat nicht committete Änderungen / uncommitted changes in games/ or images/")

    if a.zip:
        ok = uebernehmen(a.id, open(a.zip, "rb").read(), a.name)
        sys.exit(0 if ok else 1)

    for var in ("BEITRAG_URL", "BEITRAG_TOKEN"):
        if not os.environ.get(var):
            sys.exit(f"{var} fehlt / missing")
    liste = json.loads(anfrage("?liste")).get("beitraege", [])
    if not liste:
        print("Keine neuen angenommenen Beiträge / no new accepted contributions")
        return
    zusammenfassung(f"### Beiträge übernehmen ({len(liste)})")
    start = git("rev-parse", "HEAD").strip()
    erledigt, fehler = [], 0
    for b in liste:
        nr = int(b["id"])
        try:
            daten = anfrage(f"?id={nr}")
        except Exception as e:  # noqa: BLE001
            zusammenfassung(f"- ✗ Beitrag {nr}: Abruf gescheitert / download failed: {e}")
            fehler += 1
            continue
        if uebernehmen(nr, daten, b.get("name") or ""):
            erledigt.append(nr)
        else:
            fehler += 1
    neue_commits = git("rev-parse", "HEAD").strip() != start
    if a.push and erledigt:
        if neue_commits:
            git("push", "-q")
        for nr in erledigt:
            antwort = json.loads(anfrage(f"?uebernommen={nr}", "POST"))
            if not antwort.get("ok"):
                zusammenfassung(f"- ⚠ Beitrag {nr}: auf dem Server nicht vermerkt / not marked on the server")
    out = os.environ.get("GITHUB_OUTPUT")
    if out:
        with open(out, "a") as f:
            f.write(f"geaendert={'1' if neue_commits else '0'}\n")
    sys.exit(1 if fehler else 0)


if __name__ == "__main__":
    main()
