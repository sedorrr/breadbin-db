#!/usr/bin/env python3
"""Baut aus dem Repository je System eine Austauschdatei, die Breadbin einliest, dazu eine Kurzbeschreibung:

    dist/breadbin-db.zip       + dist/stand.json         nur C64 (auch für Fassungen vor 0.10.0, die nichts anderes kennen)
    dist/breadbin-db-c16.zip   + dist/stand-c16.json     ebenso vc20, amiga – nur Systeme, zu denen es Einträge gibt

Builds one exchange file per system from the repository; `breadbin-db.zip` always contains C64 entries only.
"""
import json, os, sys, time, zipfile

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from plattformen import SYSTEME, anhang, system  # noqa: E402

ROOT = os.path.abspath(sys.argv[1] if len(sys.argv) > 1 else os.path.join(os.path.dirname(__file__), ".."))
DIST = os.path.join(ROOT, "dist")


def main():
    spiele = {s: [] for s in SYSTEME}
    bilder = {s: set() for s in SYSTEME}
    for dirpath, _, files in os.walk(os.path.join(ROOT, "games")):
        for f in files:
            if not f.endswith(".json"):
                continue
            pfad = os.path.join(dirpath, f)
            g = json.load(open(pfad, encoding="utf-8"))
            s = system(g)
            if s not in SYSTEME:
                sys.exit(f"{f}: unbekanntes System {s} / unknown platform")
            spiele[s].append(os.path.relpath(pfad, ROOT).replace(os.sep, "/"))
            for feld in ("images", "more_images"):
                bilder[s].update((g.get(feld) or {}).values())
    kopf = json.load(open(os.path.join(ROOT, "breadbin-share.json"), encoding="utf-8"))
    jetzt = int(time.time())
    os.makedirs(DIST, exist_ok=True)
    for s in SYSTEME:
        name = f"breadbin-db{anhang(s)}.zip"
        ziel, stand = os.path.join(DIST, name), os.path.join(DIST, f"stand{anhang(s)}.json")
        if not spiele[s] and s != "c64":
            for alt in (ziel, stand):  # von einem früheren Lauf
                if os.path.exists(alt):
                    os.remove(alt)
            continue
        kopf.update({"created": jetzt, "app": "breadbin-db", "games": len(spiele[s])})
        with zipfile.ZipFile(ziel, "w") as z:
            z.writestr("breadbin-share.json", json.dumps(kopf, indent=2, ensure_ascii=False), zipfile.ZIP_DEFLATED)
            for p in sorted(spiele[s]) + sorted(bilder[s]):
                method = zipfile.ZIP_STORED if p.startswith("images/") else zipfile.ZIP_DEFLATED
                z.write(os.path.join(ROOT, p), p, compress_type=method)
        with open(stand, "w", encoding="utf-8") as f:
            json.dump({"games": len(spiele[s]), "created": jetzt, "file": name}, f)
        print(f"{ziel}: {len(spiele[s])} Spiele / games, {len(bilder[s])} Bilder / pictures, "
              f"{os.path.getsize(ziel) / 1048576:.1f} MB")


if __name__ == "__main__":
    main()
