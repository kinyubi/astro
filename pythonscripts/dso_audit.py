#!/usr/bin/env python3
"""
dso_audit.py -- check each DSO's size against published sources.

For every DSO it gathers the apparent size (two dimensions, in arcminutes)
from:
  1. Wikipedia      the article's infobox (dim_v / size_v). Usually the
                    full visible extent -- what matters for framing.
  2. Its own catalog  Sharpless (Sh2), Lynds bright (LBN), Lynds dark (LDN)
                    and Barnard (B), from VizieR. Used for any of those IDs
                    in CatalogIDs or in its saved Telescopius data.
  3. OpenNGC        NGC / IC / Messier objects (the pyongc package).
  4. Telescopius    the saved TelescopiusObjects row (no API calls). It
                    seems to use OpenNGC, and both sometimes give only a
                    bright core (M8: 45' x 30' instead of ~90' x 40').
and proposes the first one found in that order. Only the DSO's own
CatalogIDs are used (Telescopius's ID list also names the complex an object
sits in -- Sh2-185 for IC63 -- whose size isn't the DSO's). When the proposal differs
from the DSO's Sq Arc Mins by more than 15%, it's offered as a numbered
change, with every source listed so you can pick another one or type your
own size. A change sets MajorArcmin / MinorArcmin / SizeSource; the
database works out Sq Arc Mins from them, and Object Size is rewritten
in the house style to match.
DSOs whose size already agrees get their dimensions stored quietly (Sq Arc
Mins may move a little to match them exactly); Object Size is left alone.
Warnings (!) mark proposals to check by hand: sources more than 2x apart;
a change of more than 4x backed by one source; and a Wikipedia article
shared by several DSOs (the Veil pieces all lead to "Veil Nebula" -- its
size is the whole complex, so it's listed last for them). A name that
Wikipedia redirects to a section of a bigger article isn't used at all.
A DSO that already holds any source's dimensions (e.g. one you picked
instead of the proposal) counts as settled and isn't offered again.

Skipped: Sun, Moon and planets, comets, stars (Sq Arc Mins 0), and DSOs
whose size is locked.

SHOWS THE PROPOSALS, THEN ASKS which to apply:
    1,3,5-7     those changes          all     every change
    3=2         change 3, using its source [2] instead
    3=90x40     change 3, with your own size (arcminutes; 90 = 90x90)
    L3          lock change 3's DSO at its current size instead
    Enter       none
A size you type, or lock, is never changed by this script again.

Usage:
    dso_audit.py                    every DSO
    dso_audit.py m8 ngc7000         just these (DSO key or any catalog ID)
    dso_audit.py --what-if          report only
    dso_audit.py -a                 apply without asking -- only proposals with no
                                    warning (!); the rest are left for you
    dso_audit.py --lock m8 90x40    set M8 to 90' x 40' and lock it
    dso_audit.py --lock m8          lock M8 at its current size
    dso_audit.py --unlock m8
    dso_audit.py -r                 fetch Wikipedia / VizieR again (ignore the cache)
    dso_audit.py --check-catalogs   just load the four catalogs and show a sample

Wikipedia answers are cached for 30 days and VizieR catalogs for good, in
astro/cache/. Needs: migrate_add_object_dimensions.py, and
    venv\\Scripts\\pip install pyongc      (for OpenNGC; skipped without it)
"""
import argparse
import hashlib
import json
import math
import re
import sys
import time
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))
from db_connect import get_connection, get_driver  # noqa: E402

CACHE = HERE.parent / 'cache'
WIKI_TTL = 30 * 86400
WIKI_API = 'https://en.wikipedia.org/w/api.php'
USER_AGENT = 'AstroWiibopp/1.0 (https://astro.wiibopp.com; carl@wiibopp.com)'
CHANGE_OVER = 1.15        # proposal differs from Sq Arc Mins by more than 15%
DISAGREE_OVER = 2.0       # sources more than 2x apart get a warning
BIG_JUMP = 4.0            # a change bigger than 4x backed by only one source gets a warning
MOON_ARCMIN = 31
VIZIER_TAP = 'https://tapvizier.cds.unistra.fr/TAPVizieR/tap'
VIZIER_SERVERS = ['vizier.cds.unistra.fr', 'vizier.cfa.harvard.edu', 'vizier.iucaa.in']
VIZIER_FTP = [('https://cdsarc.cds.unistra.fr/ftp', 'cds'),          # .../ftp/VII/20/ReadMe
              ('https://vizier.cfa.harvard.edu/ftp/cats', 'cfa')]    # .../ftp/cats/7/20/ReadMe


# ── Small helpers ───────────────────────────────────────────────────────────

def norm_id(s):
    return re.sub(r'\s+', '', str(s or '')).upper()


def fmt_size(v):
    """'2.5', '10', '1,350' -- one decimal below 10, whole numbers above."""
    if v < 10:
        return f"{v:.1f}".rstrip('0').rstrip('.')
    return f"{round(v):,}"


def fmt_dims(a, b):
    return f"{fmt_size(a)}′ × {fmt_size(b)}′"


def sq(a, b):
    return round(a * (b if b else a), 2)


def ask(question):
    try:
        return input(question).strip()
    except EOFError:
        return ''


def parse_size_arg(s):
    """'90x40', '90 x 40', '90' -> (90.0, 40.0) / (90.0, 90.0); None if unreadable."""
    m = re.fullmatch(r"\s*(\d+(?:\.\d+)?)\s*(?:[x×*]\s*(\d+(?:\.\d+)?))?\s*'?\s*", s or '', re.I)
    if not m:
        return None
    a = float(m.group(1))
    b = float(m.group(2)) if m.group(2) else a
    if a <= 0 or b <= 0:
        return None
    return (max(a, b), min(a, b))


# ── Object Size text (same house style as telescopius_enrich.php) ───────────

def parse_distance(text):
    """Light-years from DistanceLY text ('~1,300 light-years', '2.73 million', '5,000–6,000')."""
    if not text or not str(text).strip():
        return None
    t = str(text).lower().replace(',', '')
    nums = re.findall(r'\d+(?:\.\d+)?', t)
    if not nums or len(nums) > 2:
        return None
    mult = 1e9 if 'billion' in t else 1e6 if 'million' in t else 1e3 if 'thousand' in t else 1
    vals = [float(n) * mult for n in nums]
    d = sum(vals) / len(vals)
    return (d, len(vals) == 2) if d > 0 else None


def size_text(old, distance_text, a, b):
    """'~2.5 light-years across; ~10 arcminutes—~0.3× the full Moon's diameter.' (a, b in arcmin)"""
    if a >= 120:
        da, db = a / 60, b / 60
        angular = f"~{fmt_size(da)}°" if abs(a - b) < 6 else f"~{fmt_size(da)}°×{fmt_size(db)}°"
    else:
        angular = f"~{fmt_size(a)} arcminutes" if abs(a - b) < 0.5 else f"~{fmt_size(a)}×{fmt_size(b)} arcminutes"
    if a < 1:
        angular = f"~{fmt_size(a * 60)} arcseconds" if abs(a - b) < 0.1 else f"~{fmt_size(a * 60)}×{fmt_size(b * 60)} arcseconds"
    r = a / MOON_ARCMIN
    moon = f"~{fmt_size(r) if r >= 0.1 else f'{r:.1g}'}× the full Moon's diameter"

    ly = None
    dist = parse_distance(distance_text)
    if dist:
        v = dist[0] * math.radians(a / 60)
        if v < 10:
            ly = f"~{fmt_size(v)} light-years across"
        else:
            v = round(v, -int(math.floor(math.log10(v))) + 1)
            ly = f"~{v:,.0f} light-years across"
    else:
        m = re.search(r'~?[\d.,]+(?:\s*(?:–|-|to)\s*[\d.,]+)?\s*(?:thousand |million )?light-years?(?: across)?',
                      old or '', re.I)
        if m:
            ly = m.group(0)
    return (f"{ly}; " if ly else '') + f"{angular}—{moon}."


# ── Source: Wikipedia infobox ───────────────────────────────────────────────

class Wikipedia:
    def __init__(self, refresh):
        self.refresh = refresh
        self.dir = CACHE / 'wikipedia_wikitext'
        self.down = None      # set to an error message once Wikipedia can't be reached

    def _get(self, params):
        params = dict(params, format='json', formatversion='2')
        key = hashlib.sha1(json.dumps(params, sort_keys=True).encode()).hexdigest()
        f = self.dir / f"{key}.json"
        if not self.refresh and f.exists() and time.time() - f.stat().st_mtime < WIKI_TTL:
            try:
                return json.loads(f.read_text(encoding='utf-8'))
            except ValueError:
                pass
        if self.down:
            return None
        try:
            import requests
            r = requests.get(WIKI_API, params=params, timeout=15, headers={'User-Agent': USER_AGENT})
            r.raise_for_status()
            d = r.json()
        except Exception as e:   # noqa: BLE001 -- any failure means "no article"
            self.down = str(e).split('\n')[0][:120]
            return None
        self.dir.mkdir(parents=True, exist_ok=True)
        f.write_text(json.dumps(d), encoding='utf-8')
        time.sleep(0.2)
        return d

    @staticmethod
    def title_for_id(cid):
        """M31 -> Messier 31, B150 -> Barnard 150, SH2-129 -> Sh 2-129, NGC7000 -> NGC 7000."""
        i = norm_id(cid)
        for pat, fmt in ((r'SH2-?(\d+)', 'Sh 2-{}'), (r'M(\d+)', 'Messier {}'),
                         (r'B(\d+)', 'Barnard {}'), (r'C(\d+)', 'Caldwell {}')):
            m = re.fullmatch(pat, i)
            if m:
                return fmt.format(m.group(1))
        if '-' in i:
            return i
        return re.sub(r'^([A-Z]+)(\d.*)$', r'\1 \2', i)

    def article(self, names, ids):
        """(title, lead wikitext, how) for the first of these titles that is a real article.
        how: None, or ('via', asked) for a redirect, or ('section', asked, fragment) when the
        name only leads to a section of a bigger article (e.g. one part of the Veil)."""
        titles = []
        for t in [n for n in names if n] + [self.title_for_id(i) for i in ids]:
            if t not in titles:
                titles.append(t)
        for t in titles:
            d = self._get({'action': 'query', 'titles': t, 'redirects': '1',
                           'prop': 'revisions|pageprops', 'rvprop': 'content', 'rvslots': 'main',
                           'rvsection': '0', 'ppprop': 'disambiguation'})
            p = ((d or {}).get('query') or {}).get('pages', [None])[0]
            if not p or p.get('missing') or 'disambiguation' in (p.get('pageprops') or {}):
                continue
            revs = p.get('revisions') or []
            text = ((revs[0].get('slots') or {}).get('main') or {}).get('content') if revs else None
            if text:
                how = None
                for r in ((d.get('query') or {}).get('redirects') or []):
                    if r.get('tofragment'):
                        how = ('section', t, r['tofragment'])
                    elif how is None:
                        how = ('via', t)
                return p['title'], text, how
        return None, None, None


INFOBOX_FIELDS = ('dim_v', 'size_v', 'angular_size', 'appdiam', 'dimensions')


def clean_wikitext(v):
    v = re.sub(r'<!--.*?-->', '', v, flags=re.S)
    v = re.sub(r'<ref[^>/]*/>', '', v)
    v = re.sub(r'<ref[^>]*>.*?</ref>', '', v, flags=re.S)
    v = re.sub(r'<br\s*/?>', ';', v)
    v = re.sub(r'<[^>]+>', '', v)

    def val(m):          # {{val|90|x|40|u=arcmin}} -> 90 x 40 arcmin
        parts = m.group(1).split('|')
        unit = ''
        out = []
        for p in parts[1:]:
            p = p.strip()
            if re.match(r'(u|ul|up|upl)\s*=', p):
                unit = p.split('=', 1)[1].strip()
            elif '=' not in p:
                out.append(p)
        return ' '.join(out) + (' ' + unit if unit else '')
    v = re.sub(r'\{\{\s*((?:val|nowrap|nobr)\b[^{}]*)\}\}', lambda m: val(m) if m.group(1).lower().startswith('val') else m.group(1).split('|', 1)[-1], v, flags=re.I)
    v = re.sub(r'\{\{\s*(?:sfrac|frac)[^{}]*\}\}', '', v, flags=re.I)
    v = re.sub(r'\{\{[^{}]*\}\}', '', v)
    v = re.sub(r'\[\[(?:[^|\]]*\|)?([^\]]*)\]\]', r'\1', v)
    v = (v.replace('&times;', '×').replace('&prime;', '′').replace('&Prime;', '″')
          .replace('&nbsp;', ' ').replace("''", ''))
    return v.strip()


def parse_angular(v, default_unit=None):
    """'90′ × 40′', '3.167° × 1°', '120 × 100 arcmin', '1° 30′' -> (major, minor) arcmin or None.
    default_unit: used when no unit is given at all ('min' for Wikipedia infoboxes, whose
    dim_v / size_v fields are in arcminutes by the templates' convention)."""
    first = re.split(r'[;(]|\bor\b', v)[0]
    toks = re.findall(r"\d+(?:\.\d+)?|×|\bx\b|\bby\b|°|′|″|'|\"|arcmin\w*|arcsec\w*|deg\w*|\bmoa\b|\bsoa\b", first, re.I)
    groups, cur = [], []
    for t in toks:
        tl = t.lower()
        if tl in ('×', 'x', 'by'):
            groups.append(cur)
            cur = []
        elif re.fullmatch(r'\d+(?:\.\d+)?', t):
            cur.append([float(t), None])
        else:
            unit = 'deg' if tl in ('°',) or tl.startswith('deg') else \
                   'min' if tl in ('′', "'", 'moa') or tl.startswith('arcmin') else \
                   'sec' if tl in ('″', '"', 'soa') or tl.startswith('arcsec') else None
            if cur and cur[-1][1] is None:
                cur[-1][1] = unit
    groups.append(cur)
    groups = [g for g in groups if g][:2]
    if not groups:
        return None
    last_unit = next((u for g in reversed(groups) for _, u in reversed(g) if u), default_unit)
    if last_unit is None:
        return None          # no unit anywhere: can't tell degrees from arcminutes
    dims = []
    for g in groups:
        total = 0.0
        for n, u in g:
            u = u or last_unit
            total += n * 60 if u == 'deg' else n / 60 if u == 'sec' else n
        dims.append(total)
    a = dims[0]
    b = dims[1] if len(dims) > 1 else a
    a, b = max(a, b), min(a, b)
    if not (0.01 <= b and a <= 3000):
        return None
    return (a, b)


def infobox_size(wikitext):
    """((major, minor) or None, raw field text or None)."""
    for field in INFOBOX_FIELDS:
        m = re.search(r'^[ \t]*\|[ \t]*' + field + r'[ \t]*=[ \t]*(.*)$', wikitext, re.M | re.I)
        if m and m.group(1).strip():
            raw = clean_wikitext(m.group(1))
            if raw:
                return parse_angular(raw, default_unit='min'), raw
    return None, None


# ── Source: VizieR catalogs (whole catalog fetched once, kept on disk) ──────

CATALOGS = {
    # prefix in our IDs -> (VizieR catalog, label, ID column names to try)
    'SH2': ('VII/20', 'Sharpless', ['Sh2', 'Sh 2', 'SH2']),
    'LBN': ('VII/9', 'LBN', ['LBN', 'Seq']),
    'LDN': ('VII/7A', 'LDN', ['LDN']),
    'B':   ('VII/220A', 'Barnard', ['Barn', 'B']),
}


SIZE_UNITS = ('arcmin', "'", 'deg2', 'deg**2', 'deg^2')


def has_size(t):
    return any(str(t[c].unit or '').lower() in SIZE_UNITS for c in t.colnames)


def pick_table(tables):
    """A catalog can have several tables (Barnard: the catalog and its notes):
    the biggest one that has a size column, else the biggest."""
    tables = [t for t in tables if t is not None and len(t)]
    if not tables:
        return None
    sized = [t for t in tables if has_size(t)]
    return max(sized or tables, key=len)


class VizierCatalogs:
    def __init__(self, refresh):
        self.refresh = refresh
        self.tables = {}
        self.problems = []
        self.dead = set()
        self.worked = None

    def _load(self, cat):
        if cat in self.tables:
            return self.tables[cat]
        f = CACHE / 'vizier' / (cat.replace('/', '_') + '.ecsv')
        table, errors = None, []
        try:
            from astropy.table import Table
            if f.exists() and not self.refresh:
                table = Table.read(f, format='ascii.ecsv')
                if not has_size(table):
                    table = None          # cached the wrong table (e.g. Barnard's notes): fetch again
        except Exception as e:   # noqa: BLE001
            errors.append(f"cache: {str(e).splitlines()[0][:100]}")
        if table is None:
            for name, how in self._ways():
                if name in self.dead:
                    continue
                try:
                    table = how(cat)
                    if table is not None and len(table):
                        self.worked = name
                        break
                    table = None
                except Exception as e:   # noqa: BLE001
                    msg = str(e).splitlines()[0]
                    if re.search(r'timeout|timed out|max retries|connection', msg, re.I):
                        self.dead.add(name)        # don't wait on it again for the next catalog
                        msg = "can't connect"
                    errors.append(f"{name}: {msg[:90]}")
            if table is not None:
                try:
                    f.parent.mkdir(parents=True, exist_ok=True)
                    table.write(f, format='ascii.ecsv', overwrite=True)
                except Exception:   # noqa: BLE001 -- not cached, still used this run
                    pass
        if table is None:
            self.problems.append(f"VizieR {cat} couldn't be loaded ({'; '.join(errors) or ('no source could be reached' if len(self.dead) == len(self._ways()) else 'no rows')})")
        self.tables[cat] = table
        return table

    def _ways(self):
        """Ways to get a catalog, tried in order until one works."""
        ways = []
        for server in VIZIER_SERVERS:
            ways.append((server, lambda cat, sv=server: self._from_astroquery(cat, sv)))
        for base, style in VIZIER_FTP:
            ways.append((base.split('/')[2] + ' files', lambda cat, b=base, st=style: self._from_files(cat, b, st)))
        ways.append(('TAP', self._from_tap))
        return ways

    @staticmethod
    def _from_astroquery(cat, server):
        from astroquery.vizier import Vizier
        v = Vizier(columns=['**'], row_limit=-1, vizier_server=server)
        v.TIMEOUT = 30
        return pick_table(list(v.get_catalogs(cat)))

    @staticmethod
    def _from_files(cat, base, style):
        """The catalog's own files (ReadMe + data) from the CDS archive or a mirror,
        read with astropy's CDS reader (which takes column names and units from the ReadMe)."""
        import gzip
        import requests
        from astropy.table import Table
        part, num = cat.split('/')
        roman = {'I': 1, 'II': 2, 'III': 3, 'IV': 4, 'V': 5, 'VI': 6, 'VII': 7, 'VIII': 8, 'IX': 9}[part]
        url = f"{base}/{cat}/" if style == 'cds' else f"{base}/{roman}/{num}/"
        raw = CACHE / 'vizier' / 'files' / cat.replace('/', '_')
        raw.mkdir(parents=True, exist_ok=True)

        def fetch(name):
            for n in (name, name + '.gz'):
                r = requests.get(url + n, timeout=30, headers={'User-Agent': USER_AGENT})
                if r.status_code == 200 and r.content:
                    body = r.content
                    if body[:2] == b'\x1f\x8b':
                        body = gzip.decompress(body)
                    (raw / name).write_bytes(body)
                    return raw / name
            raise RuntimeError(f"{url}{name} not found")

        readme = fetch('ReadMe')
        text = readme.read_text(encoding='latin-1')
        # File Summary lines: "catalog.dat   57   313   The Sharpless Catalogue"
        summary = text.split('File Summary', 1)[-1].split('Byte-by-byte', 1)[0]
        files = [f for f in re.findall(r'^\s*(\S+)\s+\d+\s+(\d+)\s', summary, re.M)
                 if f[0].lower() != 'readme' and not f[0].lower().endswith(('.fit', '.fits', '.gif', '.png'))]
        if not files:
            raise RuntimeError("no data file named in the ReadMe")
        name = max(files, key=lambda x: int(x[1]))[0]
        data = fetch(name)
        return Table.read(str(data), readme=str(readme), format='ascii.cds')

    @staticmethod
    def _from_tap(cat):
        """Whole catalog through VizieR's TAP service (its biggest table if it has several)."""
        import pyvo
        tap = pyvo.dal.TAPService(VIZIER_TAP)
        names = [str(r['table_name']) for r in
                 tap.search(f"SELECT table_name FROM TAP_SCHEMA.tables WHERE table_name LIKE '{cat}/%'")]
        return pick_table([tap.search(f'SELECT * FROM "{name}"', maxrec=200000).to_table() for name in names])

    def size(self, prefix, number):
        """((major, minor), label) from the catalog, or (None, None)."""
        cat, label, idcols = CATALOGS[prefix]
        t = self._load(cat)
        if t is None:
            return None, None
        lower = {c.lower(): c for c in t.colnames}
        idcol = next((lower[c.lower()] for c in idcols if c.lower() in lower), None)
        if idcol is None:
            self._problem(cat, f"no ID column (has {', '.join(t.colnames)})")
            return None, None
        units = {c: str(t[c].unit or '').lower() for c in t.colnames}
        arcmin = [c for c in t.colnames if units[c] in ('arcmin', "'")]
        area = [c for c in t.colnames if units[c] in ('deg2', 'deg**2', 'deg^2')]
        want = number.lstrip('0') or '0'
        for row in t:
            if str(row[idcol]).strip().lstrip('0') != want:
                continue
            vals = []
            for c in arcmin:
                try:
                    x = float(row[c])
                    if x > 0 and not math.isnan(x):
                        vals.append(x)
                except (TypeError, ValueError):
                    pass
            if vals:
                a = vals[0]
                b = vals[1] if len(vals) > 1 else a
                return (max(a, b), min(a, b)), f"{label} {number}"
            for c in area:
                try:
                    x = float(row[c])
                except (TypeError, ValueError):
                    continue
                if x > 0 and not math.isnan(x):
                    s = math.sqrt(x) * 60      # square degrees -> side of a square in arcmin
                    return (s, s), f"{label} {number} (area {x:g} sq°)"
            if not arcmin and not area:
                self._problem(cat, f"no size column in arcmin or deg2 (has {', '.join(t.colnames)})")
            return None, None
        return None, None

    def _problem(self, cat, msg):
        line = f"VizieR {cat}: {msg} -- skipped"
        if line not in self.problems:
            self.problems.append(line)


def catalog_refs(ids):
    """[(prefix, number)] for Sh2 / LBN / LDN / Barnard IDs."""
    out = []
    for i in ids:
        n = norm_id(i)
        for prefix, pat in (('SH2', r'SH2-?(\d+)'), ('LBN', r'LBN(\d+)'),
                            ('LDN', r'LDN(\d+)'), ('B', r'B(\d+)')):
            m = re.fullmatch(pat, n)
            if m and (prefix, m.group(1)) not in out:
                out.append((prefix, m.group(1)))
    return out


# ── Source: OpenNGC ─────────────────────────────────────────────────────────

def openngc_size(ids, ongc):
    if ongc is None:
        return None, None
    # NGC / IC numbers first: OpenNGC reads some Messier numbers its own way
    # (M102 -> NGC5457, the Pinwheel), so a Messier number is only the fallback.
    ids = sorted(ids, key=lambda i: norm_id(i).startswith('M'))
    for i in ids:
        n = norm_id(i)
        if not re.fullmatch(r'(NGC|IC)\d+[A-Z]?|M\d+', n) or n == 'M102':   # M102 is ambiguous
            continue
        try:
            o = ongc.get(n)
        except Exception:   # noqa: BLE001
            continue
        if o is None:
            continue
        dims = getattr(o, 'dimensions', None) or (None, None)
        a, b = dims[0], dims[1]
        if a:
            b = b or a
            return (max(a, b), min(a, b)), f"OpenNGC {o.name}"
    return None, None


# ── Main ────────────────────────────────────────────────────────────────────

def load_dsos(cur):
    cur.execute("""
        SELECT o.DSOKey AS "DSOKey", o.CommonName AS "CommonName", o.ObjectTypeID AS "ObjectTypeID",
               o.SqArcMins AS "SqArcMins", o.ObjectSize AS "ObjectSize", o.DistanceLY AS "DistanceLY",
               o.MajorArcmin AS "MajorArcmin", o.MinorArcmin AS "MinorArcmin",
               o.SizeSource AS "SizeSource", o.SizeLocked AS "SizeLocked",
               t.MatchStatus AS "MatchStatus", t.MajorArcsec AS "MajorArcsec",
               t.MinorArcsec AS "MinorArcsec", t.AllIDs AS "AllIDs"
        FROM Objects o
        LEFT JOIN TelescopiusObjects t ON t.DSOKey = o.DSOKey
        ORDER BY o.DSOKey
    """)
    dsos = {r['DSOKey']: dict(r) for r in cur.fetchall()}
    cur.execute('SELECT DSOKey AS "DSOKey", CatalogID AS "CatalogID" FROM CatalogIDs ORDER BY IsPrimary DESC, CatalogID')
    for r in cur.fetchall():
        if r['DSOKey'] in dsos:
            dsos[r['DSOKey']].setdefault('ids', []).append(r['CatalogID'])
    for d in dsos.values():
        # Only our own IDs: Telescopius's ID list also holds parent complexes
        # (Sh2-185 for IC63, Sh2-117 for NGC7000), whose size isn't the DSO's.
        ids = [d['DSOKey']] + d.get('ids', [])
        seen, out = set(), []
        for i in ids:
            if norm_id(i) and norm_id(i) not in seen:
                seen.add(norm_id(i))
                out.append(i)
        d['ids'] = out
    return dsos


def skip_reason(d):
    t = str(d['ObjectTypeID'] or '').upper()
    if t == 'SOLAR_SYSTEM':
        return 'Sun, Moon or planet'
    if re.match(r'^C\d{4}', d['DSOKey'], re.I) or 'COMET' in t:
        return 'comet'
    if t == 'SINGLE_STAR' or (d['SqArcMins'] is not None and float(d['SqArcMins']) == 0):
        return 'star'
    if d['SizeLocked']:
        return 'size locked'
    return None


def title(d):
    name = re.sub(r'\s+', ' ', d['CommonName'] or '').strip()
    if norm_id(name).startswith(norm_id(d['DSOKey'])):
        return name
    return f"{d['DSOKey']} {name}".strip()


def resolve(dsos, names):
    by = {}
    for k, d in dsos.items():
        for i in [k] + d['ids']:
            by.setdefault(norm_id(i), k)
    keys, unknown = [], []
    for n in names:
        k = by.get(norm_id(n))
        if k is None:
            unknown.append(n)
        elif k not in keys:
            keys.append(k)
    return keys, unknown


def gather(d, wiki, viz, ongc):
    """Every size found for this DSO, in priority order: [(label, (a, b), source name)]; plus notes."""
    found, notes = [], []
    wtitle, wtext, how = wiki.article([d['CommonName']], d['ids'])
    d['wiki_title'] = None
    if wtext and how and how[0] == 'section':
        notes.append(f'Wikipedia sends "{how[1]}" to the "{how[2]}" section of "{wtitle}" -- '
                     'that article\'s size is for the whole thing, so it isn\'t used')
    elif wtext:
        dims, raw = infobox_size(wtext)
        via = re.sub(r'\s+', ' ', how[1]) if how else ''
        label = f'Wikipedia "{wtitle}"' + (f' (via "{via}")' if how and norm_id(via) != norm_id(wtitle) else '')
        if dims:
            found.append((label, dims, 'Wikipedia'))
            d['wiki_title'] = wtitle
        elif raw:
            notes.append(f'{label} gives "{raw}" -- couldn\'t read that as a size')
    for prefix, number in catalog_refs(d['ids']):
        dims, label = viz.size(prefix, number)
        if dims:
            found.append((label, dims, CATALOGS[prefix][1]))
    dims, label = openngc_size(d['ids'], ongc)
    if dims:
        found.append((label, dims, 'OpenNGC'))
    if d['MatchStatus'] == 'matched' and d['MajorArcsec']:
        a = float(d['MajorArcsec']) / 60
        b = float(d['MinorArcsec'] or d['MajorArcsec']) / 60
        found.append(('Telescopius', (max(a, b), min(a, b)), 'Telescopius'))
    found = [(lab, (round(dm[0], 2), round(dm[1], 2)), src) for lab, dm, src in found]
    # Same dimensions from two sources: list once (first, i.e. better-ranked, wins)
    out = []
    for f in found:
        if not any(abs(f[1][0] - g[1][0]) < 0.05 and abs(f[1][1] - g[1][1]) < 0.05 for g in out):
            out.append(f)
    return out, notes


def lock_cmd(conn, dsos, name, size_arg, unlock):
    keys, unknown = resolve(dsos, [name])
    if unknown:
        sys.exit(f"Not in the database: {name}")
    k = keys[0]
    d = dsos[k]
    cur = conn.cursor()
    if unlock:
        cur.execute("UPDATE Objects SET SizeLocked = false WHERE DSOKey = ?", (k,))
        conn.commit()
        print(f"{title(d)}: size unlocked.")
        return
    if size_arg:
        dims = parse_size_arg(size_arg)
        if not dims:
            sys.exit(f"Can't read \"{size_arg}\" as a size -- use e.g. 90x40 (arcminutes).")
        new_text = size_text(d['ObjectSize'], d['DistanceLY'], *dims)
        cur.execute("""UPDATE Objects SET MajorArcmin = ?, MinorArcmin = ?, SizeSource = 'manual',
                       SizeLocked = true, ObjectSize = ? WHERE DSOKey = ?""",
                    (dims[0], dims[1], new_text, k))
        conn.commit()
        print(f"{title(d)}: size set to {fmt_dims(*dims)} = {fmt_size(sq(*dims))} sq arcmin, and locked.")
        print(f"  Object Size: {new_text}")
    else:
        cur.execute("UPDATE Objects SET SizeLocked = true WHERE DSOKey = ?", (k,))
        conn.commit()
        now = fmt_size(float(d['SqArcMins'])) if d['SqArcMins'] is not None else 'blank'
        print(f"{title(d)}: size locked at {now} sq arcmin.")


def parse_answer(answer, n_changes, changes):
    """{index: ('source', i) | ('size', (a, b)) | ('lock', None) | ('default', None)}; and complaints."""
    chosen, bad = {}, []
    if answer.lower() == 'all':
        return {i: ('default', None) for i in range(n_changes)}, bad
    for part in re.split(r'[\s,]+', answer):
        if not part:
            continue
        m = re.fullmatch(r'(\d+)-(\d+)', part)
        if m:
            for i in range(int(m.group(1)), int(m.group(2)) + 1):
                if 1 <= i <= n_changes:
                    chosen[i - 1] = ('default', None)
            continue
        m = re.fullmatch(r'[lL](\d+)', part)
        if m and 1 <= int(m.group(1)) <= n_changes:
            chosen[int(m.group(1)) - 1] = ('lock', None)
            continue
        m = re.fullmatch(r'(\d+)=(.+)', part)
        if m and 1 <= int(m.group(1)) <= n_changes:
            i, what = int(m.group(1)) - 1, m.group(2)
            srcs = changes[i]['sources']
            if what.isdigit() and 1 <= int(what) <= len(srcs):
                chosen[i] = ('source', int(what) - 1)
                continue
            dims = parse_size_arg(what)
            if dims:
                chosen[i] = ('size', dims)
                continue
        if part.isdigit() and 1 <= int(part) <= n_changes:
            chosen[int(part) - 1] = ('default', None)
            continue
        bad.append(part)
    return chosen, bad


def main():
    # Output sent to a file (dso_audit.cmd > audit.txt) would use Windows' cp1252,
    # which has no ′ or × -- write UTF-8 instead.
    for stream in (sys.stdout, sys.stderr):
        if not stream.isatty() and hasattr(stream, 'reconfigure'):
            stream.reconfigure(encoding='utf-8', errors='replace')
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument('dsos', nargs='*', help='DSO keys or catalog IDs (default: every DSO)')
    ap.add_argument('-a', '--apply', action='store_true', help='Apply without asking (only proposals whose sources agree)')
    ap.add_argument('--what-if', '-w', '-n', '--dry-run', dest='what_if', action='store_true', help='Report only')
    ap.add_argument('-r', '--refresh', action='store_true', help='Fetch Wikipedia / VizieR again')
    ap.add_argument('--lock', action='store_true', help='Lock the named DSO (optionally at a size: --lock m8 90x40)')
    ap.add_argument('--unlock', action='store_true', help='Unlock the named DSO')
    ap.add_argument('--check-catalogs', action='store_true',
                    help='Just load the four VizieR catalogs and say what was found (no database needed)')
    args = ap.parse_args()

    if args.check_catalogs:
        viz = VizierCatalogs(args.refresh)
        for prefix, (cat, label, idcols) in CATALOGS.items():
            t = viz._load(cat)
            if t is None:
                continue
            units = ', '.join(f"{c} [{t[c].unit}]" for c in t.colnames if t[c].unit is not None)
            print(f"{label} ({cat}): {len(t):,} rows" + (f" from {viz.worked}" if viz.worked else ' (cached)')
                  + f"; columns {', '.join(t.colnames)}")
            viz.worked = None
            print(f"    with units: {units or 'none'}")
        for x in viz.problems:
            print(x)
        test = [('SH2', '129'), ('LBN', '25'), ('LDN', '1228'), ('B', '33')]
        for prefix, number in test:
            dims, label = viz.size(prefix, number)
            print(f"  {CATALOGS[prefix][1]} {number}: " + (f"{fmt_dims(*dims)} ({label})" if dims else 'no size'))
        return

    if get_driver() != 'pgsql':
        sys.exit("This script needs the Postgres database (shared/db_config.json driver isn't 'pgsql').")
    conn = get_connection()
    cur = conn.cursor()
    cur.execute("""SELECT column_name AS "c" FROM information_schema.columns
                   WHERE table_schema = 'public' AND table_name = 'objects'""")
    cols = {r['c'] for r in cur.fetchall()}
    if not {'majorarcmin', 'minorarcmin', 'sizesource', 'sizelocked'} <= cols:
        sys.exit("Objects has no size dimension columns yet -- run dsodb/migrations/migrate_add_object_dimensions.py -a first.")

    dsos = load_dsos(cur)

    if args.lock or args.unlock:
        if not args.dsos or len(args.dsos) > 2:
            sys.exit("Usage: dso_audit.py --lock <DSO> [90x40]   or   dso_audit.py --unlock <DSO>")
        lock_cmd(conn, dsos, args.dsos[0], args.dsos[1] if len(args.dsos) > 1 else None, args.unlock)
        conn.close()
        return

    if args.dsos:
        keys, unknown = resolve(dsos, args.dsos)
        if unknown:
            print('Not in the database: ' + ', '.join(unknown) + '\n')
        if not keys:
            sys.exit(1)
    else:
        keys = list(dsos)

    try:
        from pyongc import ongc
    except ImportError:
        ongc = None
    wiki = Wikipedia(args.refresh)
    viz = VizierCatalogs(args.refresh)

    changes, store, nothing_found, notes, skipped = [], [], [], [], []
    gathered = {}
    print(f"Checking the size of {len(keys)} DSO{'s' if len(keys) != 1 else ''}...")
    for n, k in enumerate(keys, 1):
        d = dsos[k]
        if sys.stdout.isatty():
            print(f"\r  {n} of {len(keys)}: {k:<30}", end='', flush=True)
        why = skip_reason(d)
        if why:
            if args.dsos:
                skipped.append(f"{title(d)} ({why})")
            continue
        sources, n_notes = gather(d, wiki, viz, ongc)
        notes += [f"{title(d)}: {x}" for x in n_notes]
        if not sources:
            nothing_found.append(title(d))
            continue
        gathered[k] = sources
    if sys.stdout.isatty():
        print('\r' + ' ' * 60 + '\r', end='')

    # One Wikipedia article serving several DSOs (the three Veil pieces -> "Veil Nebula")
    # describes the whole complex, not each part: demote it and say so.
    # For a run on a few DSOs, still check which article every other DSO leads to
    # (answers are cached, so after the first full run this costs nothing).
    for k, d in dsos.items():
        if k in gathered or 'wiki_title' in d or skip_reason(d):
            continue
        wt, text, how = wiki.article([d['CommonName']], d['ids'])
        d['wiki_title'] = wt if text and not (how and how[0] == 'section') and infobox_size(text)[0] else None
    by_article = {}
    for k, d in dsos.items():
        if d.get('wiki_title') and not skip_reason(d):
            by_article.setdefault(d['wiki_title'], []).append(k)

    for k, sources in gathered.items():
        d = dsos[k]
        warnings = []
        others = [o for o in by_article.get(d.get('wiki_title'), []) if o != k]
        if others:
            names = ', '.join(title(dsos[o]) for o in others)
            sources = [x for x in sources if x[2] != 'Wikipedia'] + \
                      [(x[0] + ' (shared)', x[1], x[2]) for x in sources if x[2] == 'Wikipedia']
            warnings.append(f'Wikipedia "{d["wiki_title"]}" is also the article for {names} -- '
                            'its size is probably for the whole complex.')
        label, dims, src = sources[0]
        new_sq = sq(*dims)
        cur_sq = float(d['SqArcMins']) if d['SqArcMins'] is not None else None
        spread = max(sq(*s[1]) for s in sources) / min(sq(*s[1]) for s in sources)
        # Already holds one of the sources' dimensions (the proposal, or one you picked before): settled.
        if d['MajorArcmin'] is not None:
            ma, mi = float(d['MajorArcmin']), float(d['MinorArcmin'] or d['MajorArcmin'])
            if any(abs(ma - s[1][0]) < 0.05 and abs(mi - s[1][1]) < 0.05 for s in sources):
                continue
        if spread > DISAGREE_OVER:
            warnings.append(f"Sources differ by {spread:.1f}x.")
        backing = sum(1 for x in sources if max(sq(*x[1]), new_sq) / min(sq(*x[1]), new_sq) <= CHANGE_OVER)
        if cur_sq and cur_sq > 0 and max(cur_sq, new_sq) / min(cur_sq, new_sq) > BIG_JUMP and backing < 2:
            warnings.append(f"A {max(cur_sq, new_sq) / min(cur_sq, new_sq):.0f}x change resting on one source -- "
                            "check it's about this object, not a part of it or the complex it's in.")
        # Proposal matches the current value: just store its dimensions -- unless the
        # proposal comes from an article shared by several DSOs.
        if not others and cur_sq is not None and cur_sq > 0 \
                and max(cur_sq, new_sq) / min(cur_sq, new_sq) <= CHANGE_OVER:
            store.append({'key': k, 'dims': dims, 'source': src, 'label': label, 'cur_sq': cur_sq})
        else:
            changes.append({'key': k, 'sources': sources, 'cur_sq': cur_sq, 'warnings': warnings})

    # ── Report ──
    for i, c in enumerate(changes, 1):
        d = dsos[c['key']]
        now = 'blank' if c['cur_sq'] is None else fmt_size(c['cur_sq'])
        label, dims, _ = c['sources'][0]
        print(f"[{i}] {title(d)}: Sq Arc Mins {now} -> {fmt_size(sq(*dims))}")
        w = max(len(x[0]) for x in c['sources'])
        for j, (lab, dm, _) in enumerate(c['sources'], 1):
            mark = '   <- proposed' if j == 1 else ''
            print(f"      [{j}] {lab:<{w}}  {fmt_dims(*dm):<14} = {fmt_size(sq(*dm)):>7}{mark}")
        for w in c['warnings']:
            print(f"      ! {w}")
        print(f"      Object Size: {d['ObjectSize'] or 'blank'}")
        print(f"               -> {size_text(d['ObjectSize'], d['DistanceLY'], *dims)}")
        print()

    if store:
        print(f"Already about right -- dimensions to store ({len(store)}):")
        for s in store:
            d = dsos[s['key']]
            print(f"  {title(d)}: {fmt_dims(*s['dims'])} from {s['label']} "
                  f"(Sq Arc Mins {fmt_size(s['cur_sq'])} -> {fmt_size(sq(*s['dims']))})")
        print()
    if nothing_found:
        print(f"No size found in any source ({len(nothing_found)}): " + ', '.join(nothing_found) + '\n')
    for x in notes:
        print(x)
    for x in viz.problems:
        print(x)
    if wiki.down:
        print(f"Wikipedia couldn't be reached ({wiki.down}) -- its sizes are missing from this run.")
    if notes or viz.problems or wiki.down:
        print()
    if skipped:
        print('Skipped: ' + ', '.join(skipped) + '\n')

    # Which sources took part, so a missing one is noticed
    checked = [k for k in keys if not skip_reason(dsos[k])]
    used = {}
    for k in gathered:
        for x in gathered[k]:
            used[x[2]] = used.get(x[2], 0) + 1
    saved_tel = sum(1 for k in checked if dsos[k]['MatchStatus'] == 'matched')
    sized_tel = sum(1 for k in checked if dsos[k]['MatchStatus'] == 'matched' and dsos[k]['MajorArcsec'])
    print("Sources (DSOs each gave a size for, after dropping repeats of the same size):")
    print(f"  Wikipedia {used.get('Wikipedia', 0)}"
          + (f" -- couldn't be reached: {wiki.down}" if wiki.down else ''))
    print('  Catalogs ' + ', '.join(f"{lab} {used.get(lab, 0)}" for _, lab, _ in CATALOGS.values()))
    print(f"  OpenNGC {used.get('OpenNGC', 0)}" if ongc is not None else
          "  OpenNGC not used -- pyongc isn't installed: venv\\Scripts\\pip install pyongc")
    print(f"  Telescopius {used.get('Telescopius', 0)} (saved data for {saved_tel} of {len(checked)} DSOs, "
          f"{sized_tel} with a size)")
    print()

    if not changes and not store:
        print("Nothing to change -- sizes agree with the sources.")
        conn.close()
        return
    if args.what_if:
        print("What-if: nothing saved.")
        conn.close()
        return

    # ── Decide ──
    picks = {}
    do_store = bool(store)
    if args.apply:
        # Unattended: only changes with no warnings; the rest wait for a person.
        picks = {i: ('default', None) for i, c in enumerate(changes) if not c['warnings']}
        held = len(changes) - len(picks)
        if held:
            print(f"-a: {held} change{'s' if held != 1 else ''} with a warning (!) left for you to review.")
    else:
        if changes:
            print('Which changes? Numbers (1,3,5-7) or "all"; 3=2 uses source [2] for change 3;')
            print('3=90x40 sets your own size (arcminutes); L3 locks change 3\'s DSO as it is; Enter for none.')
            while True:
                picks, bad = parse_answer(ask('> '), len(changes), changes)
                if not bad:
                    break
                print('  Didn\'t understand: ' + ', '.join(bad) + ' -- try again (or Enter for none).')
        if store:
            do_store = ask(f"Store the dimensions for the {len(store)} DSO{'s' if len(store) != 1 else ''} "
                           "that are already about right? [y/N] ").lower() in ('y', 'yes')

    # ── Apply (one transaction) ──
    done = []
    try:
        for i, (how, val) in sorted(picks.items()):
            c = changes[i]
            d = dsos[c['key']]
            if how == 'lock':
                cur.execute("UPDATE Objects SET SizeLocked = true WHERE DSOKey = ?", (c['key'],))
                now = 'blank' if c['cur_sq'] is None else fmt_size(c['cur_sq'])
                done.append(f"  {title(d)}: locked at {now}")
                continue
            if how == 'size':
                dims, src, locked = val, 'manual', True
            else:
                lab, dims, src = c['sources'][val if how == 'source' else 0]
                locked = False
            text = size_text(d['ObjectSize'], d['DistanceLY'], *dims)
            cur.execute("""UPDATE Objects SET MajorArcmin = ?, MinorArcmin = ?, SizeSource = ?,
                           SizeLocked = ?, ObjectSize = ? WHERE DSOKey = ?""",
                        (dims[0], dims[1], src, locked, text, c['key']))
            done.append(f"  {title(d)}: {fmt_dims(*dims)} = {fmt_size(sq(*dims))} ({src}"
                        + (', locked' if locked else '') + ')')
        n_stored = 0
        if do_store:
            for s in store:
                cur.execute("""UPDATE Objects SET MajorArcmin = ?, MinorArcmin = ?, SizeSource = ?
                               WHERE DSOKey = ?""", (s['dims'][0], s['dims'][1], s['source'], s['key']))
                n_stored += 1
        conn.commit()
    except Exception as e:
        conn.rollback()
        sys.exit(f"\nError -- rolled back, nothing was changed: {e}")
    conn.close()

    print()
    if done:
        print(f"Changed {len(done)} size{'s' if len(done) != 1 else ''}:")
        print('\n'.join(done))
    if n_stored:
        print(f"Stored dimensions for {n_stored} DSO{'s' if n_stored != 1 else ''} that were already about right.")
    if not done and not n_stored:
        print("Nothing changed.")


if __name__ == '__main__':
    main()
