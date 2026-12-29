#!/usr/bin/env python3
"""Prüft die Breadbin-Gemeinschaftsdatenbank (nur Python-Standardbibliothek).

Aufruf: python3 tools/pruefen.py [Wurzelordner]
Beendet sich mit 1, wenn etwas nicht stimmt, und nennt jede Stelle.
Checks the Breadbin community database; exits with 1 and lists every problem.
"""
import hashlib, json, os, re, sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from plattformen import SYSTEME, system  # noqa: E402

ROOT = sys.argv[1] if len(sys.argv) > 1 else os.path.join(os.path.dirname(__file__), "..")
HEX = re.compile(r"^[0-9a-f]+$")
KINDS = {"sstitle", "ss", "box-2D"}
# Weitere Spielszenen (ab Breadbin 0.9.4) im eigenen Feld more_images – ältere Fassungen überlesen es.
EXTRA_KINDS = {"ss2", "ss3", "ss4"}
EXTS = {"png": b"\x89PNG", "jpg": b"\xff\xd8\xff", "gif": b"GIF8", "webp": b"RIFF"}
MAX_IMAGE = 8 * 1024 * 1024
MAX_JSON = 256 * 1024
TEXT_FIELDS = ["title", "year", "publisher", "developer", "players", "synopsis"]
DATE = re.compile(r"^\d{4}-\d{2}-\d{2}$")
# Felder einer Spieldatei (wie SharedGame in der App); alles andere zeigt die Prüfseite nicht und gehört nicht hinein.
GAME_KEYS = {"version", "sha1", "md5", "crc32", "size", "format", "files", "screenscraper_id", "title", "year", "publisher",
             "developer", "genres", "players", "synopsis", "texts", "images", "more_images", "history", "kind", "group",
             "party", "place", "platform", "model", "requires"}
# Zusatzhardware (Feld requires, fehlt, wenn keine nötig ist; seit Breadbin 0.9.10). Die App überliest unbekannte Werte,
# hier sind nur diese erlaubt.
REQUIRES = ["ultimate", "ultimate_audio", "upic", "reu", "reu16m"]


def check_history(rel, hist):
    """Herkunft eines Eintrags: [{date, by, action, contribution?}], trägt tools/uebernehmen.py selbst ein."""
    if not isinstance(hist, list) or not hist:
        bad(rel, "history muss eine nicht leere Liste sein / must be a non-empty list")
        return
    for i, h in enumerate(hist):
        if not isinstance(h, dict) or set(h) - {"date", "by", "action", "contribution", "edited_by"}:
            bad(rel, f"history[{i}]: nur date, by, action, contribution, edited_by / only these keys")
            continue
        eb = h.get("edited_by", [])
        if not isinstance(eb, list) or not all(isinstance(x, str) and x.strip() and len(x) <= 100 for x in eb):
            bad(rel, f"history[{i}].edited_by: Liste von Namen / list of names")
        if not DATE.match(str(h.get("date", ""))):
            bad(rel, f"history[{i}].date muss JJJJ-MM-TT sein / must be YYYY-MM-DD")
        if not isinstance(h.get("by"), str) or not h["by"].strip() or len(h["by"]) > 100:
            bad(rel, f"history[{i}].by: Name (höchstens 100 Zeichen) / name (max. 100 characters)")
        if h.get("action") not in ("added", "changed"):
            bad(rel, f"history[{i}].action: added oder changed / added or changed")
        if "contribution" in h and not (isinstance(h["contribution"], int) and h["contribution"] > 0):
            bad(rel, f"history[{i}].contribution muss eine positive Zahl sein / must be a positive number")
    if isinstance(hist[0], dict) and hist[0].get("action") != "added":
        bad(rel, "history beginnt mit added / history starts with added")

problems = []
zahl = {s: 0 for s in SYSTEME}  # Spieldateien je System


def bad(where, what):
    problems.append(f"{where}: {what}")


def is_hex(s, n):
    return isinstance(s, str) and len(s) == n and bool(HEX.match(s))


def check_manifest():
    path = os.path.join(ROOT, "breadbin-share.json")
    try:
        m = json.load(open(path, encoding="utf-8"))
    except Exception as e:  # noqa: BLE001
        bad("breadbin-share.json", f"nicht lesbar / unreadable: {e}")
        return
    if m.get("format") != "breadbin-share":
        bad("breadbin-share.json", "format muss „breadbin-share“ sein / must be breadbin-share")
    if m.get("version") != 1:
        bad("breadbin-share.json", "version muss 1 sein / must be 1")
    if m.get("license") != "CC-BY-SA-4.0":
        bad("breadbin-share.json", "license muss CC-BY-SA-4.0 sein / must be CC-BY-SA-4.0")


def check_games():
    used_images = set()
    games_dir = os.path.join(ROOT, "games")
    count = 0
    for sub in sorted(os.listdir(games_dir)) if os.path.isdir(games_dir) else []:
        subpath = os.path.join(games_dir, sub)
        if not os.path.isdir(subpath) or not is_hex(sub, 2):
            bad(f"games/{sub}", "nur Unterordner mit zwei Hex-Zeichen / only two-hex-digit folders")
            continue
        for name in sorted(os.listdir(subpath)):
            rel = f"games/{sub}/{name}"
            path = os.path.join(subpath, name)
            if not name.endswith(".json"):
                bad(rel, "nur .json-Dateien / only .json files")
                continue
            count += 1
            if os.path.getsize(path) > MAX_JSON:
                bad(rel, "größer als 256 KB / larger than 256 KB")
                continue
            try:
                g = json.load(open(path, encoding="utf-8"))
            except Exception as e:  # noqa: BLE001
                bad(rel, f"kein gültiges JSON / invalid JSON: {e}")
                continue
            sha1 = g.get("sha1")
            if not is_hex(sha1, 40):
                bad(rel, "sha1 fehlt oder ungültig (40 Hex-Zeichen, klein) / sha1 missing or invalid")
                continue
            if rel != f"games/{sha1[:2]}/{sha1}.json":
                bad(rel, f"Pfad passt nicht zur Prüfsumme, erwartet games/{sha1[:2]}/{sha1}.json / path does not match sha1")
            if g.get("version") != 1:
                bad(rel, "version muss 1 sein / must be 1")
            fremd = sorted(set(g) - GAME_KEYS)
            if fremd:
                bad(rel, f"unbekannte Felder {', '.join(fremd)} / unknown fields")
            if not is_hex(g.get("md5", ""), 32):
                bad(rel, "md5 fehlt oder ungültig / md5 missing or invalid")
            if not is_hex(g.get("crc32", ""), 8):
                bad(rel, "crc32 fehlt oder ungültig (8 Hex-Zeichen) / crc32 missing or invalid")
            if not isinstance(g.get("size"), int) or g["size"] <= 0:
                bad(rel, "size muss eine positive Zahl sein / size must be a positive number")
            if not isinstance(g.get("title"), str) or not g["title"].strip():
                bad(rel, "title fehlt / title missing")
            for f in TEXT_FIELDS:
                if f in g and not isinstance(g[f], str):
                    bad(rel, f"{f} muss Text sein / must be a string")
            texts = g.get("texts", {})
            if not isinstance(texts, dict) or not all(k in ("de", "en") and isinstance(v, str) and len(v) <= 20000
                                                      for k, v in texts.items()):
                bad(rel, "texts: nur de/en mit Text (höchstens 20 000 Zeichen) / only de/en with text (max. 20,000 characters)")
            if not isinstance(g.get("genres", []), list) or not all(isinstance(x, str) for x in g.get("genres", [])):
                bad(rel, "genres muss eine Liste von Texten sein / must be a list of strings")
            if not isinstance(g.get("files", []), list):
                bad(rel, "files muss eine Liste sein / must be a list")
            if "history" in g:
                check_history(rel, g["history"])
            # System (seit Breadbin 0.10.0; Feld beim C64 weglassen) und Modell dieses Systems
            if "platform" in g and g["platform"] not in SYSTEME:
                bad(rel, f"unbekanntes System {g['platform']!r} (erlaubt: {', '.join(SYSTEME)}) / unknown platform")
            elif "model" in g and g["model"] not in SYSTEME[system(g)]["modelle"]:
                bad(rel, f"Modell {g['model']!r} gibt es beim System {system(g)} nicht / unknown model for this platform")
            if "requires" in g:
                r = g["requires"]
                if not (isinstance(r, list) and r and all(x in REQUIRES for x in r) and len(set(r)) == len(r)):
                    bad(rel, f"requires: Liste aus {', '.join(REQUIRES)}, ohne Doppelte, leer weglassen "
                             "/ list of known values")
            zahl[system(g)] = zahl.get(system(g), 0) + 1
            sid = g.get("screenscraper_id", "")
            if sid and not (isinstance(sid, str) and sid.isdigit()):
                bad(rel, "screenscraper_id nur Ziffern / digits only")
            for field, kinds in (("images", KINDS), ("more_images", EXTRA_KINDS)):
                imgs = g.get(field, {})
                if not isinstance(imgs, dict):
                    bad(rel, f"{field} muss ein Objekt sein / must be an object")
                    continue
                for kind, img in imgs.items():
                    if kind not in kinds:
                        bad(rel, f"unbekannte Bildart {kind} / unknown picture type")
                    m = re.match(r"^images/([0-9a-f]{2})/([0-9a-f]{40})\.(png|jpg|gif|webp)$", img or "")
                    if not m or not m.group(2).startswith(m.group(1)):
                        bad(rel, f"ungültiger Bildpfad {img} / invalid picture path")
                        continue
                    used_images.add(img)
                    if not os.path.isfile(os.path.join(ROOT, img)):
                        bad(rel, f"Bild fehlt {img} / picture missing")
    return count, used_images


def check_images(used):
    images_dir = os.path.join(ROOT, "images")
    for sub in sorted(os.listdir(images_dir)) if os.path.isdir(images_dir) else []:
        if not os.path.isdir(os.path.join(images_dir, sub)) or not is_hex(sub, 2):
            bad(f"images/{sub}", "nur Unterordner mit zwei Hex-Zeichen / only two-hex-digit folders")
            continue
        for name in sorted(os.listdir(os.path.join(images_dir, sub))):
            rel = f"images/{sub}/{name}"
            path = os.path.join(images_dir, sub, name)
            stem, _, ext = name.partition(".")
            if ext not in EXTS:
                bad(rel, "nur png, jpg, gif, webp / only png, jpg, gif, webp")
                continue
            if os.path.getsize(path) > MAX_IMAGE:
                bad(rel, "größer als 8 MB / larger than 8 MB")
                continue
            data = open(path, "rb").read()
            if not data.startswith(EXTS[ext]) or (ext == "webp" and data[8:12] != b"WEBP"):
                bad(rel, "Inhalt passt nicht zur Endung / content does not match the extension")
            if hashlib.sha1(data).hexdigest() != stem or stem[:2] != sub:
                bad(rel, "Dateiname muss die SHA-1 des Inhalts sein / file name must be the SHA-1 of the content")
            if rel not in used:
                bad(rel, "wird von keinem Spiel benutzt / not used by any game")


def main():
    check_manifest()
    count, used = check_games()
    check_images(used)
    allowed = {"breadbin-share.json", "games", "images", "tools", "README.md", "README.de.md", "LICENSE",
               "CONTRIBUTING.md", ".github", ".gitignore", ".git", "dist", "server", "app"}
    for name in os.listdir(ROOT):
        if name not in allowed:
            bad(name, "unerwartete Datei oder Ordner / unexpected file or folder")
    if problems:
        print(f"{len(problems)} Problem(e) / problem(s):")
        for p in problems:
            print("  -", p)
        sys.exit(1)
    je = ", ".join(f"{SYSTEME[s]['name']} {n}" for s, n in zahl.items() if n)
    print(f"OK: {count} Spiele / games ({je}), {len(used)} Bilder / pictures")


if __name__ == "__main__":
    main()
