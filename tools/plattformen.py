"""Systeme der Gemeinschaftsdaten – die eine Liste für pruefen.py, paket.py, seite.py und uebernehmen.py.

Feld `platform` in einer Spieldatei (fehlt beim C64) und Feld `model` (nur bei Systemen mit Modellen, fehlt ohne Angabe).
Gleiche Werte wie `PLATFORMS` in der App (core/src/db.rs) und BB_SYSTEME in server/lib/pruefen.php.
Jedes System hat eine eigene Austauschdatei; `breadbin-db.zip` enthält nur C64, denn Fassungen vor 0.10.0 lehnen
andere Systeme ab.

Systems of the community data: one list for all tools. `breadbin-db.zip` stays C64 only (older app versions reject
other systems), every other system has its own file `breadbin-db-<system>.zip`.
"""

SYSTEME = {
    "c64": {"name": "C64", "modelle": []},
    "c16": {"name": "C16/Plus4", "modelle": ["plus4", "c16"]},
    "vc20": {"name": "VC20", "modelle": ["none", "3k", "8k", "16k", "24k", "32k", "35k", "b5"]},
    "amiga": {"name": "Amiga", "modelle": ["a500", "a500plus", "a600", "a1000", "a1200", "a2000", "a4000", "cd32"]},
}


def system(g):
    """System eines Spiels; ohne Angabe C64."""
    return str(g.get("platform") or "").strip().lower() or "c64"


def anhang(s):
    """Namensteil der Dateien eines Systems: '' beim C64, sonst '-<system>' (breadbin-db-c16.zip, stand-c16.json …)."""
    return "" if s == "c64" else f"-{s}"
