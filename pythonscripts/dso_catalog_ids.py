#!/usr/bin/env python3
"""
dso_catalog_ids.py -- add missing Catalog IDs from the saved Telescopius data.

For each DSO it takes every ID Telescopius knows (TelescopiusObjects -- no
Telescopius calls), keeps the catalogs below, writes them the house way
(M33, NGC7000, IC434, C14, SH2-129, LBN576, LDN1228, B33, MEL20, VDB141,
ARP85) and proposes the ones the DSO doesn't have yet. It only adds: an ID
you already have, and which one is primary, are never changed.

Catalogs kept: Messier, NGC, IC, Caldwell, Sharpless, LBN, LDN, Barnard,
Melotte, van den Bergh, Arp.

Telescopius's lists also name the region an object sits in (Sh2-185 for
IC63; Sh2-117 for the North America Nebula, which also covers the Pelican).
So:
  * an ID Telescopius gives for two or more of your DSOs isn't offered
  * a Sharpless / LBN / LDN / Barnard ID whose catalog size is more than 4x
    the DSO's is shown as a bigger region and added only if you name it
  * an ID that already belongs to another DSO isn't offered
(Sizes come from the VizieR catalogs dso_audit.py saved; run that first.)

SHOWS THE PROPOSALS, THEN ASKS which to add:
    1,3,5-7          those DSOs' offered IDs       all     every offered ID
    3=SH2-185        just these IDs for DSO 3 (join several with +:
                     3=NGC1976+SH2-281) -- also how to add a bigger region
    Enter            none

Usage:
    dso_catalog_ids.py                  every DSO
    dso_catalog_ids.py m42 ic434        just these (DSO key or any catalog ID)
    dso_catalog_ids.py --what-if        report only
    dso_catalog_ids.py -a               add every offered ID without asking
"""
import argparse
import json
import re
import sys
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))
from db_connect import get_connection, get_driver  # noqa: E402

KEEP_RE = re.compile(r'^(NGC|IC|SH2-|LDN|LBN|VDB|MEL|ARP|M|B|C)\s*(\d+[A-Z]?)$')
PREFIXES = [(r'^MESSIER\s*', 'M'), (r'^BARNARD\s*', 'B'), (r'^SH\s*2\s*-\s*', 'SH2-'),
            (r'^SHARPLESS\s*(2\s*-\s*)?', 'SH2-'),
            (r'^CALDWELL\s*', 'C'), (r'^MELOTTE\s*', 'MEL'), (r'^VAN\s*DEN\s*BERGH\s*', 'VDB')]
REGION_OVER = 4.0      # catalog size more than 4x the DSO's -> a bigger region


def catalog_id(raw):
    """'M 33' -> 'M33', 'Sh 2-129' -> 'SH2-129', 'Caldwell 14' -> 'C14'; None for catalogs not kept."""
    s = str(raw or '').strip().upper()
    for pat, rep in PREFIXES:
        s = re.sub(pat, rep, s)
    m = KEEP_RE.match(s)
    return m.group(1) + m.group(2) if m else None


def norm_id(s):
    return re.sub(r'\s+', '', str(s or '')).upper()


def title(key, name):
    name = re.sub(r'\s+', ' ', name or '').strip()
    if norm_id(name).startswith(norm_id(key)):
        return name
    return f"{key} {name}".strip()


def ask(question):
    try:
        return input(question).strip()
    except EOFError:
        return ''


def fmt(v):
    return f"{v:.1f}".rstrip('0').rstrip('.') if v < 10 else f"{round(v):,}"


def main():
    for stream in (sys.stdout, sys.stderr):      # UTF-8 when sent to a file
        if not stream.isatty() and hasattr(stream, 'reconfigure'):
            stream.reconfigure(encoding='utf-8', errors='replace')

    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument('dsos', nargs='*', help='DSO keys or catalog IDs (default: every DSO)')
    ap.add_argument('-a', '--apply', action='store_true', help='Add every offered ID without asking')
    ap.add_argument('--what-if', '-w', '-n', '--dry-run', dest='what_if', action='store_true', help='Report only')
    args = ap.parse_args()

    if get_driver() != 'pgsql':
        sys.exit("This script needs the Postgres database (shared/db_config.json driver isn't 'pgsql').")
    conn = get_connection()
    cur = conn.cursor()

    cur.execute("""
        SELECT o.DSOKey AS "DSOKey", o.CommonName AS "CommonName", o.ObjectTypeID AS "ObjectTypeID",
               o.SqArcMins AS "SqArcMins",
               t.MatchStatus AS "MatchStatus", t.TelescopiusID AS "TelescopiusID", t.AllIDs AS "AllIDs"
        FROM Objects o LEFT JOIN TelescopiusObjects t ON t.DSOKey = o.DSOKey
        ORDER BY o.DSOKey
    """)
    objects = {r['DSOKey']: dict(r) for r in cur.fetchall()}
    cur.execute('SELECT CatalogID AS "CatalogID", DSOKey AS "DSOKey" FROM CatalogIDs')
    owner = {}
    have = {k: set() for k in objects}
    spelled = []        # IDs stored in a longer form, e.g. SHARPLESS292 for SH2-292
    for r in cur.fetchall():
        raw = norm_id(r['CatalogID'])
        short = catalog_id(r['CatalogID']) or catalog_id(re.sub(r'^SHARPLESS\s*', 'SH2-', raw)) or raw
        owner[raw] = owner[short] = r['DSOKey']
        have.setdefault(r['DSOKey'], set()).update({raw, short})
        if short != raw:
            spelled.append((r['DSOKey'], r['CatalogID'], short))
    for k in objects:
        have[k].add(norm_id(k))

    keys = list(objects)
    if args.dsos:
        by = {norm_id(k): k for k in objects}
        for cid, k in owner.items():
            by.setdefault(cid, k)
        keys, unknown = [], []
        for n in args.dsos:
            k = by.get(norm_id(n))
            if k is None:
                unknown.append(n)
            elif k not in keys:
                keys.append(k)
        if unknown:
            print('Not in the database: ' + ', '.join(unknown) + '\n')
        if not keys:
            sys.exit(1)

    # Every DSO's Telescopius IDs, in house form -- across all DSOs, to spot shared (parent) IDs
    tel = {}
    for k, o in objects.items():
        if o['MatchStatus'] != 'matched':
            continue
        ids = o['AllIDs']
        if isinstance(ids, str):
            try:
                ids = json.loads(ids)
            except ValueError:
                ids = []
        found = []
        for raw in [o['TelescopiusID']] + list(ids or []):
            c = catalog_id(raw)
            if c and c not in found:
                found.append(c)
        tel[k] = found
    used_by = {}
    for k, ids in tel.items():
        for c in ids:
            used_by.setdefault(c, []).append(k)

    # Catalog sizes, to spot an ID for a bigger region (VizieR files dso_audit.py saved)
    try:
        import dso_audit
        viz = dso_audit.VizierCatalogs(False)
        viz._ways = lambda: []          # cached files only -- never go online from here
    except Exception:   # noqa: BLE001
        viz = None

    def region_note(k, c):
        if viz is None or objects[k]['SqArcMins'] in (None, 0):
            return None
        m = re.fullmatch(r'(SH2-|LBN|LDN|B)(\d+)', c)
        if not m:
            return None
        prefix = {'SH2-': 'SH2', 'LBN': 'LBN', 'LDN': 'LDN', 'B': 'B'}[m.group(1)]
        dims, label = viz.size(prefix, m.group(2))
        if not dims:
            return None
        cat_sq = dims[0] * dims[1]
        mine = float(objects[k]['SqArcMins'])
        if cat_sq > REGION_OVER * mine:
            return f"{label.split(' (')[0]} is {fmt(dims[0])}′ × {fmt(dims[1])}′ vs this DSO's {fmt(mine)} sq arcmin"
        return None

    proposals, shared_notes, owned_notes, not_found = [], [], [], []
    for k in keys:
        o = objects[k]
        t = str(o['ObjectTypeID'] or '').upper()
        if t == 'SOLAR_SYSTEM' or re.match(r'^C\d{4}', k, re.I) or 'COMET' in t:
            continue
        if k not in tel:
            if o['MatchStatus'] is not None and not t.endswith('_STAR'):
                not_found.append(title(k, o['CommonName']))
            continue
        offer, regions = [], []
        for c in tel[k]:
            if c in have[k]:
                continue
            if owner.get(c) and owner[c] != k:
                owned_notes.append(f"{title(k, o['CommonName'])}: {c} already belongs to "
                                   f"{title(owner[c], objects[owner[c]]['CommonName'])}")
                continue
            others = [x for x in used_by.get(c, []) if x != k]
            if others:
                shared_notes.append(f"{title(k, o['CommonName'])}: {c} -- Telescopius also gives it for "
                                    + ', '.join(title(x, objects[x]['CommonName']) for x in others))
                continue
            note = region_note(k, c)
            (regions.append((c, note)) if note else offer.append(c))
        if offer or regions:
            proposals.append({'key': k, 'offer': offer, 'regions': regions})

    for i, p in enumerate(proposals, 1):
        o = objects[p['key']]
        shown = sorted({c for c in have[p['key']]
                        if not any(c == raw for k2, raw, _ in spelled if k2 == p['key'])})
        print(f"[{i}] {title(p['key'], o['CommonName'])}: has {', '.join(shown)}")
        if p['offer']:
            print(f"      add: {', '.join(p['offer'])}")
        for c, note in p['regions']:
            print(f"      bigger region, only if you name it: {c} ({note})")
    if proposals:
        print()
    if shared_notes:
        print('Not offered -- the same ID for more than one DSO (probably the region they sit in):')
        print('\n'.join('  ' + x for x in sorted(set(shared_notes))) + '\n')
    if owned_notes:
        print('Not offered -- already another DSO\'s ID:')
        print('\n'.join('  ' + x for x in owned_notes) + '\n')
    mine = [x for x in spelled if x[0] in keys]
    if mine:
        print('Written the long way (counted as the short form here; rename in DSO Admin if you like):')
        for k, raw, short in mine:
            print(f"  {title(k, objects[k]['CommonName'])}: {raw} = {short}")
        print()
    if not_found:
        print(f"Not checked -- Telescopius didn't find them ({len(not_found)}): " + ', '.join(not_found) + '\n')
    if viz is None:
        print("(Couldn't load the saved VizieR catalogs, so bigger regions aren't spotted -- run dso_audit.py first.)\n")

    if not proposals:
        print('No Catalog IDs to add.')
        conn.close()
        return
    if args.what_if:
        print('What-if: nothing saved.')
        conn.close()
        return

    picks = {}
    if args.apply:
        picks = {i: p['offer'] for i, p in enumerate(proposals) if p['offer']}
    else:
        print('Which to add? Numbers (1,3,5-7) or "all" add the offered IDs; 3=SH2-185 (several: 3=NGC1976+SH2-281)')
        print('adds just those, including a bigger region; Enter for none.')
        while True:
            answer, picks, bad = ask('> '), {}, []
            if answer.lower() == 'all':
                picks = {i: p['offer'] for i, p in enumerate(proposals) if p['offer']}
                break
            for part in re.split(r'[\s,]+', answer):
                if not part:
                    continue
                m = re.fullmatch(r'(\d+)-(\d+)', part)
                m2 = re.fullmatch(r'(\d+)=(.+)', part)
                if m and 1 <= int(m.group(1)) <= int(m.group(2)) <= len(proposals):
                    for i in range(int(m.group(1)) - 1, int(m.group(2))):
                        if proposals[i]['offer']:
                            picks[i] = proposals[i]['offer']
                elif part.isdigit() and 1 <= int(part) <= len(proposals) and proposals[int(part) - 1]['offer']:
                    picks[int(part) - 1] = proposals[int(part) - 1]['offer']
                elif m2 and 1 <= int(m2.group(1)) <= len(proposals):
                    i = int(m2.group(1)) - 1
                    allowed = proposals[i]['offer'] + [c for c, _ in proposals[i]['regions']]
                    wanted = [catalog_id(x) or norm_id(x) for x in m2.group(2).split('+')]
                    if all(w in allowed for w in wanted):
                        picks[i] = wanted
                    else:
                        bad.append(part + ' (not one of its listed IDs)')
                else:
                    bad.append(part)
            if not bad:
                break
            print("  Didn't understand: " + ', '.join(bad) + ' -- try again, or Enter for none.')
    if not picks:
        print('\nNothing added.')
        conn.close()
        return

    done = []
    try:
        for i, ids in sorted(picks.items()):
            k = proposals[i]['key']
            for c in ids:
                cur.execute("INSERT INTO CatalogIDs (CatalogID, DSOKey, IsPrimary) VALUES (?, ?, 0) ON CONFLICT DO NOTHING",
                            (c, k))
            done.append(f"  {title(k, objects[k]['CommonName'])}: {', '.join(ids)}")
        conn.commit()
    except Exception as e:
        conn.rollback()
        sys.exit(f"\nError -- rolled back, nothing was changed: {e}")
    conn.close()
    n = sum(len(v) for v in picks.values())
    print(f"\nAdded {n} Catalog ID{'s' if n != 1 else ''}:")
    print('\n'.join(done))


if __name__ == '__main__':
    main()
