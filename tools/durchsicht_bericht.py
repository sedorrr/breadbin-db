#!/usr/bin/env python3
"""Baut aus Durchsicht-Ordnern (tools/durchsicht.py holen) eine Berichtsseite für das Artefakt „Beitragsdurchsicht“.

    python3 tools/durchsicht_bericht.py AUSGABE.html [--hinweis TEXT] [--gelesen GELESEN.json] ORDNER [ORDNER …]

Knopf „Als gelesen markieren“ je Beitrag: Das Artefakt braucht dafür die Fähigkeiten
`{db: {rules: [{path: "gelesen", read: "view", write: "owner"}]}, user: {}}`; markiert wird im Dokument
`gelesen/b<Nr>` = {gelesen: true, zeit, stand}. `--gelesen` nimmt die Markierungen (ArtifactData `list` der Sammlung
`gelesen`, als JSON-Datei {"b31": {"zeit": …, "stand": …}, …} oder als Liste der Dokumente) und klappt gelesene
Beiträge unten ein – außer seit dem Lesen kam etwas hinzu (`stand` älter als der Bearbeitungsstand des Beitrags).

Jeder Ordner enthält beitrag.json (von „holen“) und empfehlung.json (von Claude geschrieben, gleiches Format wie für
„senden“: {zusammenfassung, spiele: {sha1: {empfehlung, grund}}}). Titelbilder werden klein eingebettet.
Builds the phone-friendly report page from review folders.
"""
import base64, html, json, os, sys

PRUEFSEITE = os.environ.get("BREADBIN_PRUEFSEITE_URL", "https://8bitcavern.de/breadbin/db/breadbin/annahme/public/admin/")
EMPF = {"uebernehmen": ("übernehmen", "ok"), "nachbessern": ("nachbessern", "warn"), "ablehnen": ("ablehnen", "bad")}
MAX_BILDER = 80

CSS = """
<title>Beitragsdurchsicht</title>
<meta name="claude:viewport-fit-sides" content="cover">
<style>
/* Layout: eine Spalte, je Beitrag ein Block, je Spiel eine Zeile mit Empfehlung vorn – wie die Prüfseite */
:root { --bg: #f6f5f2; --panel: #ffffff; --fg: #1d1c22; --muted: #6b6977; --line: #e2e0e8; --accent: #4b3fa0;
  --ok: #2c7a4c; --warn: #9a6a00; --bad: #b3261e;
  --sans: "IBM Plex Sans", system-ui, sans-serif; --mono: "IBM Plex Mono", ui-monospace, monospace; }
@media (prefers-color-scheme: dark) { :root:not([data-theme="light"]) { --bg: #17161c; --panel: #201f27; --fg: #e8e6ef;
  --muted: #9a97a8; --line: #34323e; --accent: #8b7ff0; --ok: #72cc97; --warn: #e8b84a; --bad: #ff8a80; color-scheme: dark } }
:root[data-theme="dark"] { --bg: #17161c; --panel: #201f27; --fg: #e8e6ef; --muted: #9a97a8; --line: #34323e;
  --accent: #8b7ff0; --ok: #72cc97; --warn: #e8b84a; --bad: #ff8a80; color-scheme: dark }
body { background: var(--bg); color: var(--fg); font: 15px/1.5 var(--sans); padding-block: 20px 40px;
  padding-left: max(16px, env(safe-area-inset-left, 0px)); padding-right: max(16px, env(safe-area-inset-right, 0px)); }
main { max-width: 860px; margin: 0 auto; display: grid; gap: 20px; }
h1 { font-size: 24px; margin: 0; text-wrap: balance; } h2 { font-size: 18px; margin: 0; }
.meta { color: var(--muted); font-size: 13px; }
.beitrag { background: var(--panel); border: 1px solid var(--line); border-radius: 10px; padding: 14px; display: grid; gap: 10px; min-width: 0; }
.zahlen { display: flex; flex-wrap: wrap; gap: 6px; }
.pill { font-size: 12px; font-weight: 600; padding: 2px 9px; border-radius: 10px; white-space: nowrap; }
.pill.ok { color: var(--ok); background: color-mix(in srgb, var(--ok) 15%, transparent); }
.pill.warn { color: var(--warn); background: color-mix(in srgb, var(--warn) 17%, transparent); }
.pill.bad { color: var(--bad); background: color-mix(in srgb, var(--bad) 15%, transparent); }
.spiel { display: grid; grid-template-columns: 96px 1fr; gap: 10px; border-top: 1px solid var(--line); padding-top: 10px; }
.spiel img, .spiel .leer { width: 96px; aspect-ratio: 8 / 5; object-fit: cover; image-rendering: pixelated; border-radius: 4px;
  border: 1px solid var(--line); background: var(--bg); max-width: 100%; }
.spiel > div { min-width: 0; display: grid; gap: 3px; }
.kopf { display: flex; flex-wrap: wrap; gap: 6px; align-items: baseline; }
.datei { font: 12px var(--mono); color: var(--muted); overflow-wrap: anywhere; }
ul { margin: 0; padding-left: 18px; font-size: 13px; } li.rot { color: var(--bad); } li.gelb { color: var(--warn); }
a { color: var(--accent); }
.lesen { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
.lesen button { font: inherit; font-size: 14px; padding: 8px 14px; border-radius: 8px; border: 1px solid var(--accent);
  background: var(--accent); color: var(--panel); cursor: pointer; min-height: 40px; }
.lesen button.zurueck { background: transparent; color: var(--accent); }
.lesen button:focus-visible { outline: 2px solid var(--fg); outline-offset: 2px; }
.rm { display: grid; gap: 6px; margin-top: 4px; }
.rm textarea { font: inherit; font-size: 15px; width: 100%; box-sizing: border-box; min-height: 44px; padding: 8px 10px;
  border-radius: 8px; border: 1px solid var(--line); background: var(--bg); color: var(--fg); resize: vertical; }
.rm .zeile { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
.rm button { font: inherit; font-size: 14px; padding: 8px 14px; border-radius: 8px; min-height: 40px; cursor: pointer;
  border: 1px solid var(--bad); background: transparent; color: var(--bad); }
.rm button.an { background: var(--bad); color: var(--panel); }
.rm button:focus-visible, .rm textarea:focus-visible { outline: 2px solid var(--fg); outline-offset: 2px; }
.spiel.weg strong { text-decoration: line-through; }
.beitrag.abgelehnt { border-color: var(--bad); }
.beitrag.ist-gelesen > :not(h2):not(.lesen):not(.meta.kopfzeile) { display: none; }
.beitrag.ist-gelesen { opacity: .8; }
details.gelesene > summary { cursor: pointer; font-weight: 600; }
details.gelesene { display: grid; gap: 12px; }
@media (max-width: 480px) { .spiel { grid-template-columns: 64px 1fr; } .spiel img, .spiel .leer { width: 64px; } }
</style>
"""


def e(s):
    return html.escape(str(s or ""))


def bild(g):
    for art in ("sstitle", "ss", "box-2D"):
        b = (g.get("bilder") or {}).get(art)
        if b and b.get("datei") and os.path.isfile(b["datei"]) and os.path.getsize(b["datei"]) < 200_000:
            typ = {"png": "png", "jpg": "jpeg", "gif": "gif", "webp": "webp"}[b["datei"].rsplit(".", 1)[1]]
            return f'<img src="data:image/{typ};base64,{base64.b64encode(open(b["datei"], "rb").read()).decode()}" alt="">'
    return '<span class="leer"></span>'


def stand_von(b):
    """Bearbeitungsstand eines Beitrags: jüngster Zeitstempel von Durchsicht, Texten und Angaben (ISO, UTC)."""
    zeiten = [str((b.get("durchsicht") or {}).get("zeit") or "")]
    for g in b["spiele"]:
        zeiten += [str((g.get("claude_texte") or {}).get("zeit") or ""), str((g.get("claude_felder") or {}).get("zeit") or "")]
    return max(zeiten)


def gelesen_laden(pfad):
    """Markierungen als {"b31": {"zeit", "stand"}}; versteht auch die Ausgabe von ArtifactData list (Liste von Dokumenten)."""
    if not pfad:
        return {}
    d = json.load(open(pfad, encoding="utf-8"))
    if isinstance(d, dict) and "documents" in d:
        d = d["documents"]
    if isinstance(d, list):
        aus = {}
        for x in d:
            pfad_x = str(x.get("path") or x.get("id") or "")
            daten = x.get("data") or x.get("value") or x
            aus[pfad_x.rsplit("/", 1)[-1]] = daten
        d = aus
    return {k: v for k, v in d.items() if isinstance(v, dict) and v.get("gelesen", True)}


SKRIPT = """<script>
(async () => {
  const sektionen = [...document.querySelectorAll('section.beitrag[data-id]')];
  const zeige = (s, doc) => {
    const knopf = s.querySelector('.lesen button'), info = s.querySelector('.lesen .info');
    const neuer = doc && doc.stand && s.dataset.stand && doc.stand < s.dataset.stand;
    const gelesen = !!(doc && doc.gelesen && !neuer);
    s.classList.toggle('ist-gelesen', gelesen);
    knopf.textContent = gelesen ? 'Wieder als ungelesen zeigen' : 'Als gelesen markieren';
    knopf.classList.toggle('zurueck', gelesen);
    let t = '';
    if (doc && doc.zeit) {
      const z = new Date(doc.zeit);
      t = (neuer ? 'Seit dem Lesen am ' : 'Gelesen am ') + z.toLocaleDateString('de-DE') + ', ' +
          z.toLocaleTimeString('de-DE', {hour: '2-digit', minute: '2-digit'}) + (neuer ? ' kam etwas hinzu.' : '');
    }
    info.textContent = t;
  };
  let db = null, darf = false;
  try {
    db = await claude.use('db');
    const user = await claude.use('user');
    darf = !!(user && await user.isOwner());
  } catch (e) { db = null; }
  if (!db) {
    sektionen.forEach(s => { s.querySelector('.lesen .info').textContent = 'Markieren geht nur angemeldet in claude.ai.'; });
    return;
  }
  const stand = {};
  sektionen.forEach(s => {
    const knopf = s.querySelector('.lesen button');
    knopf.hidden = !darf;
    knopf.addEventListener('click', async () => {
      knopf.disabled = true;
      const ref = db.doc('gelesen/b' + s.dataset.id);
      const doc = stand[s.dataset.id];
      const neuer = doc && doc.stand && doc.stand < s.dataset.stand;
      try {
        if (doc && doc.gelesen && !neuer) { await ref.delete(); }
        else { await ref.set({gelesen: true, zeit: new Date().toISOString(), stand: s.dataset.stand}); }
      } catch (e) {
        s.querySelector('.lesen .info').textContent = 'Speichern ging nicht – bitte später noch einmal.';
      } finally { knopf.disabled = false; }
    });
  });
  const timer = setTimeout(() => sektionen.forEach(s => {
    const i = s.querySelector('.lesen .info'); if (!i.textContent) i.textContent = 'Markierungen werden geladen …';
  }), 10000);
  // Rückmeldungen: rueckmeldung/b<Nr> = {beitrag: {ablehnen, kommentar}, spiele: {sha1: {ablehnen, kommentar}}, geaendert}
  const rm = {}, warte = {};
  const gleich = (x, y) => !!(x && x.ablehnen) === !!(y && y.ablehnen) && ((x && x.kommentar) || '') === ((y && y.kommentar) || '');
  const zeigeRm = (s, vonAussen) => {
    const id = s.dataset.id, doc = rm[id] || {beitrag: {}, spiele: {}};
    let server = {beitrag: {}, spiele: {}};
    try { server = JSON.parse(s.dataset.server || '{}'); } catch (e) {}
    const status = (el, x, y) => {
      const leer = !(x && (x.ablehnen || x.kommentar));
      el.textContent = leer && !(y && (y.ablehnen || y.kommentar)) ? '' :
        (gleich(x, y) ? 'Auf der Prüfseite angekommen.' : 'Gespeichert – geht beim nächsten Lauf an die Prüfseite.');
    };
    const b = s.querySelector('.beitrag-rm');
    if (b) {
      const ta = b.querySelector('textarea'), kn = b.querySelector('button');
      if (vonAussen && document.activeElement !== ta) ta.value = doc.beitrag.kommentar || '';
      const an = !!doc.beitrag.ablehnen;
      kn.classList.toggle('an', an); kn.setAttribute('aria-pressed', an);
      kn.textContent = an ? 'Abgelehnt – zurücknehmen' : (kn.dataset.frage ? 'Wirklich ablehnen? Noch einmal tippen' : 'Ganzen Beitrag ablehnen');
      s.classList.toggle('abgelehnt', an);
      status(b.querySelector('.status'), doc.beitrag, server.beitrag);
    }
    s.querySelectorAll('.rm[data-sha]').forEach(r => {
      const x = doc.spiele[r.dataset.sha] || {}, ta = r.querySelector('textarea'), kn = r.querySelector('button');
      if (vonAussen && document.activeElement !== ta) ta.value = x.kommentar || '';
      kn.classList.toggle('an', !!x.ablehnen); kn.setAttribute('aria-pressed', !!x.ablehnen);
      kn.textContent = x.ablehnen ? 'Nicht übernehmen ✓' : 'Nicht übernehmen';
      r.closest('.spiel').classList.toggle('weg', !!x.ablehnen);
      status(r.querySelector('.status'), x, server.spiele[r.dataset.sha]);
    });
  };
  const speichere = (s, sofort) => {
    const id = s.dataset.id;
    clearTimeout(warte[id]);
    warte[id] = setTimeout(async () => {
      const doc = rm[id];
      doc.geaendert = new Date().toISOString();
      try { await db.doc('rueckmeldung/b' + id).set(doc); }
      catch (e) { s.querySelectorAll('.rm .status').forEach(x => { x.textContent = 'Speichern ging nicht – bitte noch einmal.'; }); }
    }, sofort ? 0 : 800);
  };
  sektionen.forEach(s => {
    if (!darf) return;
    const id = s.dataset.id;
    const hol = () => (rm[id] = rm[id] || {beitrag: {}, spiele: {}});
    s.querySelectorAll('.rm').forEach(r => { r.hidden = false; });
    const b = s.querySelector('.beitrag-rm');
    b.querySelector('textarea').addEventListener('input', ev => { hol().beitrag.kommentar = ev.target.value; zeigeRm(s); speichere(s); });
    const kn = b.querySelector('button');
    kn.addEventListener('click', () => {
      const d = hol();
      if (d.beitrag.ablehnen) { d.beitrag.ablehnen = false; }
      else if (!kn.dataset.frage) { kn.dataset.frage = '1'; zeigeRm(s); setTimeout(() => { delete kn.dataset.frage; zeigeRm(s); }, 5000); return; }
      else { d.beitrag.ablehnen = true; delete kn.dataset.frage; }
      zeigeRm(s); speichere(s, true);
    });
    s.querySelectorAll('.rm[data-sha]').forEach(r => {
      const sha = r.dataset.sha;
      const x = () => (hol().spiele[sha] = hol().spiele[sha] || {});
      r.querySelector('textarea').addEventListener('input', ev => { x().kommentar = ev.target.value; zeigeRm(s); speichere(s); });
      r.querySelector('button').addEventListener('click', () => { x().ablehnen = !x().ablehnen; zeigeRm(s); speichere(s, true); });
    });
  });
  db.collection('rueckmeldung').onSnapshot(snap => {
    snap.docs.forEach(d => {
      const id = d.id.replace(/^b/, '');
      if (!warte[id] || !document.querySelector('section[data-id="' + id + '"] textarea:focus')) {
        const v = d.data() || {}; rm[id] = {beitrag: v.beitrag || {}, spiele: v.spiele || {}};
      }
    });
    sektionen.forEach(s => zeigeRm(s, true));
  });
  db.collection('gelesen').onSnapshot(snap => {
    clearTimeout(timer);
    for (const k of Object.keys(stand)) delete stand[k];
    snap.docs.forEach(d => { stand[d.id.replace(/^b/, '')] = d.data(); });
    sektionen.forEach(s => zeige(s, stand[s.dataset.id]));
  }, () => clearTimeout(timer));
})();
</script>
"""


def main():
    args = sys.argv[1:]
    aus = args.pop(0)
    hinweis, gelesen_pfad = "", None
    while args and args[0] in ("--hinweis", "--gelesen"):
        if args[0] == "--hinweis":
            hinweis = args[1]
        else:
            gelesen_pfad = args[1]
        args = args[2:]
    ordner = args
    gelesen = gelesen_laden(gelesen_pfad)
    teile, gelesene, bilder, sichten = [], [], 0, []
    gesamt = {"uebernehmen": 0, "nachbessern": 0, "ablehnen": 0}
    for o in ordner:
        b = json.load(open(os.path.join(o, "beitrag.json"), encoding="utf-8"))
        em = json.load(open(os.path.join(o, "empfehlung.json"), encoding="utf-8"))
        zahl = {"uebernehmen": 0, "nachbessern": 0, "ablehnen": 0}
        zeilen = []
        reihenfolge = {"ablehnen": 0, "nachbessern": 1, "uebernehmen": 2}
        spiele = sorted(b["spiele"], key=lambda g: (reihenfolge.get(em["spiele"].get(g["sha1"], {}).get("empfehlung"), 3),
                                                    g["title"].lower()))
        for g in spiele:
            x = em["spiele"].get(g["sha1"], {})
            k = x.get("empfehlung", "")
            if k in zahl:
                zahl[k] += 1
            name, klasse = EMPF.get(k, ("ohne Empfehlung", "warn"))
            ct = g.get("claude_texte") or {}
            sprachen = ", ".join(sp.upper() for sp in ("de", "en") if ct.get(sp))
            if any(ct.get(sp) == "neu" for sp in ("de", "en")):
                texthinweis = f'<div class="pill warn" style="justify-self:start">Texte von Claude geschrieben ({sprachen}) – bitte auf der Prüfseite sichten</div>'
                sichten.append(g["title"])
            elif sprachen:
                texthinweis = f'<div class="pill ok" style="justify-self:start">{sprachen} von Claude ergänzt</div>'
            elif g.get("textauftrag"):
                texthinweis = '<div class="pill warn" style="justify-self:start">Textauftrag offen</div>'
            else:
                texthinweis = ""
            hinweise = "".join(f'<li class="{e(h["stufe"])}">{e(h["text"])}</li>' for h in g["hinweise"] if h["stufe"] != "info")
            bestand = (g.get("bestand") or {}).get("art", "")
            img = bild(g) if bilder < MAX_BILDER else '<span class="leer"></span>'
            bilder += 1
            zeilen.append(f"""<div class="spiel" id="s{e(g['sha1'])}">{img}<div>
  <div class="kopf"><span class="pill {klasse}">{e(name)}</span><strong>{e(g['title'])}</strong>
    <span class="meta">{e(' · '.join(filter(None, [g.get('year'), g.get('publisher'), ', '.join(g.get('genres') or []),
                                                  {'neu': 'neu', 'geaendert': 'ändert Bestand', 'gleich': 'unverändert'}.get(bestand, '')])))}</span></div>
  <div class="datei">{e(', '.join(g.get('files') or []))}</div>
  {texthinweis}
  {f'<div>{e(x.get("grund"))}</div>' if x.get('grund') else ''}
  {f'<ul>{hinweise}</ul>' if hinweise else ''}
  <div class="rm" data-sha="{e(g['sha1'])}" hidden>
    <textarea rows="1" placeholder="Kommentar zu diesem Spiel (optional)" aria-label="Kommentar zu {e(g['title'])}"></textarea>
    <div class="zeile"><button type="button" class="weg-knopf" aria-pressed="false">Nicht übernehmen</button><span class="status meta"></span></div>
  </div>
</div></div>""")
        for k in gesamt:
            gesamt[k] += zahl[k]
        von = f" · von {e(b['name'])}" if b.get("name") else ""
        server = {"beitrag": b.get("rueckmeldung_beitrag") or {},
                  "spiele": {g["sha1"]: g["rueckmeldung"] for g in b["spiele"] if g.get("rueckmeldung")}}
        stand = stand_von(b)
        markiert = gelesen.get(f"b{b['id']}")
        ist_gelesen = bool(markiert) and str(markiert.get("stand") or "") >= stand
        ziel = gelesene if ist_gelesen else teile
        ziel.append(f"""<section class="beitrag{' ist-gelesen' if ist_gelesen else ''}" data-id="{int(b['id'])}" data-stand="{e(stand)}" data-server="{e(json.dumps(server, ensure_ascii=False))}"><h2>Beitrag #{b['id']}</h2>
<div class="meta kopfzeile">{e(b['eingang'])} · {len(b['spiele'])} Spiele{von} · <a href="{e(PRUEFSEITE)}?beitrag={int(b['id'])}" target="_blank" rel="noopener">Prüfseite öffnen</a></div>
<div class="lesen"><button type="button" id="lesen-{int(b['id'])}" hidden>Als gelesen markieren</button><span class="info meta"></span></div>
<div class="rm beitrag-rm" hidden>
  <textarea rows="2" placeholder="Kommentar zum ganzen Beitrag (optional, erscheint auf der Prüfseite)" aria-label="Kommentar zu Beitrag {int(b['id'])}"></textarea>
  <div class="zeile"><button type="button" class="ablehnen-knopf" aria-pressed="false">Ganzen Beitrag ablehnen</button><span class="status meta"></span></div>
</div>
<div class="zahlen"><span class="pill ok">{zahl['uebernehmen']} übernehmen</span><span class="pill warn">{zahl['nachbessern']} nachbessern</span>
<span class="pill bad">{zahl['ablehnen']} ablehnen</span></div>
{f'<div>{e(em.get("zusammenfassung"))}</div>' if em.get('zusammenfassung') else ''}
{''.join(f'<div class="meta" style="color:var(--bad)">{e(h["text"])}</div>' for h in b.get('angaben') or [])}
{'' if b.get('screenscraper_abgleich') else '<div class="meta">ScreenScraper-Abgleich fehlte (keine eigene Bibliothek gefunden).</div>'}
{''.join(zeilen)}</section>""")
    letzter = max((json.load(open(os.path.join(o, "beitrag.json"))).get("eingang", "") for o in ordner), default="")
    seite = CSS + f"""<main>
<header><h1>Beitragsdurchsicht</h1>
<p class="meta">Empfehlungen von Claude zu Beiträgen, die auf der Prüfseite warten (letzter Eingang {e(letzter)}).
Mit „Als gelesen markieren“ klappst du einen Beitrag ein; kommt danach etwas hinzu, erscheint er wieder.
Entschieden wird auf der Prüfseite; dort stehen dieselben Empfehlungen an jedem Spiel.
Kommentare, „Nicht übernehmen“ und „Ganzen Beitrag ablehnen“ werden sofort hier gespeichert und beim nächsten stündlichen
Lauf an die Prüfseite übertragen: „Nicht übernehmen“ nimmt dort den Haken weg, „Ganzen Beitrag ablehnen“ lehnt ihn ab.</p>
{f'<p class="pill warn" style="display:inline-block;white-space:normal">{e(hinweis)}</p>' if hinweis else ''}
<div class="zahlen"><span class="pill ok">{gesamt['uebernehmen']} übernehmen</span><span class="pill warn">{gesamt['nachbessern']} nachbessern</span>
<span class="pill bad">{gesamt['ablehnen']} ablehnen</span></div>
{f'<p><strong>Zur Sichtung:</strong> neue Texte von Claude bei {e(", ".join(sichten))}.</p>' if sichten else ''}</header>
{''.join(teile) if teile else ('<p>Alle wartenden Beiträge sind gelesen.</p>' if gelesene else '<p>Zurzeit wartet kein Beitrag.</p>')}
{f'<details class="gelesene"><summary>Gelesen ({len(gelesene)})</summary>{"".join(gelesene)}</details>' if gelesene else ''}
</main>
""" + SKRIPT
    open(aus, "w", encoding="utf-8").write(seite)
    print(f"{aus}: {len(ordner)} Beiträge, davon {len(gelesene)} gelesen")


if __name__ == "__main__":
    main()
