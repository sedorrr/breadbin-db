# Breadbin-Gemeinschaftsdatenbank

*English: [README.md](README.md)*

Angaben zu Spielen für C64, C16/Plus4, VC20 und Amiga, geschrieben von Breadbin-Nutzern – frei nutzbar unter
[CC BY-SA 4.0](LICENSE). [Breadbin](https://8bitcavern.de) liest diese Datenbank und ordnet jeden
Eintrag über die Prüfsumme deinen Dateien zu, egal wie sie heißen und wo sie liegen.

## Was hier liegt

Spiele für vier Systeme: C64, C16/Plus4, VC20 und Amiga. Ein Eintrag ohne das Feld `platform` gehört zum C64; `c16`, `vc20`
und `amiga` kennzeichnen die anderen. Jedes System wird als eigene Datei veröffentlicht (`breadbin-db.zip` für den C64,
`breadbin-db-c16.zip`, `breadbin-db-vc20.zip`, `breadbin-db-amiga.zip`).

- `games/<ab>/<sha1>.json` – je Spieldatei (Disk-Abbild, Modul, Programm) eine Datei, benannt nach der
  SHA-1 ihres Inhalts: Prüfsummen, bekannte Dateinamen, Titel, Jahr, Herausgeber, Entwickler, Genres,
  Spieler, Beschreibung und die verwendeten Bilder.
- `images/<ab>/<sha1>.<ext>` – Bilder (Titelbild, Spielszene, Verpackung), benannt nach der SHA-1 des
  Bildes selbst.
- `breadbin-share.json` – Format und Lizenz der Daten.

Breadbins Austauschdateien (Teilen → Austauschdatei speichern) haben denselben Aufbau; eine
Austauschdatei lässt sich also direkt in dieses Repository auspacken.

## Daten nutzen

Breadbin lädt den aktuellen Stand mit **Gemeinschaftsdaten aktualisieren**. Alternativ die
Austauschdateien aus dem Release „stand“ (je System eine) herunterladen und in Breadbin mit **Austauschdatei einlesen …**
öffnen.

## Mitmachen

Siehe [CONTRIBUTING.md](CONTRIBUTING.md). Kurz: Angaben in Breadbin selbst schreiben, Austauschdatei
speichern, in einen Fork dieses Repositorys auspacken und einen Pull Request stellen. Jeder Beitrag wird
automatisch geprüft (`tools/pruefen.py`).

Willkommen ist nur Selbsterstelltes: eigene Texte und eigene Bildschirmfotos. Texte und Bilder von
ScreenScraper, MobyGames, fremde Verpackungsscans oder Grafiken der Herausgeber dürfen nicht hinein.

## Lizenz

Die Daten stehen unter der Creative-Commons-Lizenz Namensnennung – Weitergabe unter gleichen
Bedingungen 4.0 International ([LICENSE](LICENSE)). Namensnennung: „Breadbin-Gemeinschaftsdatenbank,
https://github.com/sedorrr/breadbin-db“ und die Beitragenden laut Git-Verlauf.
