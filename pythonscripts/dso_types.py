#!/usr/bin/env python3
"""
dso_types.py -- check each DSO's Object Type against Telescopius.

Telescopius doesn't give one type per object: it gives every tag that
applies (the Pleiades are tagged reflection nebula, dust, open cluster and
star cloud; M42 HII region and open cluster), and the order isn't reliable.
So this only flags clear contradictions, using the saved TelescopiusObjects
data (no Telescopius calls):

  * wrong family -- your type's category is galaxy / nebula / cluster / star
    and none of Telescopius's tags is in that family
  * a specific type with no support -- planetary nebula without a planetary
    tag, supernova remnant without one, globular cluster, reflection nebula,
    emission / HII nebula, open cluster
  * spiral vs barred spiral -- from the galaxy's morphology class (SB... is
    barred, SA... isn't; SAB is left alone)

A suggestion is given only when Telescopius's tags clearly point at one of
your types; otherwise the line says so and you can type the one you want.

Skipped: Sun, Moon and planets, comets and stars (Telescopius only covers
deep-sky objects); DSOs Telescopius didn't find are listed.

SHOWS THE FINDINGS, THEN ASKS which to apply:
    1,3,5-7     those suggestions      all     every suggestion
    3=OPEN_CLUSTER   change 3 to that type (any ObjectTypeID you have)
    Enter       none

Usage:
    dso_types.py                    every DSO
    dso_types.py m45 ngc2264        just these (DSO key or any catalog ID)
    dso_types.py --what-if          report only
    dso_types.py -a                 apply every suggestion without asking
"""
import argparse
import json
import re
import sys
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))
from db_connect import get_connection, get_driver  # noqa: E402

# Telescopius tag -> words, for the report
TAG_WORDS = {
    'gxy': 'galaxy', 'sgx': 'spiral galaxy', 'egx': 'elliptical galaxy', 'lgx': 'lenticular galaxy',
    'igx': 'irregular galaxy', 'osgx': 'galaxy', 'sfgx': 'star-forming galaxy', 'agn': 'active nucleus',
    'eneb': 'emission nebula', 'h2r': 'HII region', 'rneb': 'reflection nebula', 'dneb': 'dark nebula',
    'pneb': 'planetary nebula', 'snr': 'supernova remnant', 'neb': 'nebula', 'dineb': 'diffuse nebula',
    'ism': 'interstellar matter', 'sfr': 'star-forming region', 'hho': 'Herbig-Haro object',
    'glcl': 'globular cluster', 'opcl': 'open cluster', 'opcln': 'cluster with nebula',
    'stcl': 'star cluster', 'stass': 'stellar association', 'mcl': 'molecular cloud', 'ast': 'asterism',
    'str': 'star', 'scd': 'star cloud',
}
CLUSTER_TAGS = {'glcl', 'opcl', 'opcln', 'stcl', 'stass', 'ast', 'scd'}
STAR_TAGS = {'str', 'varst', '2st', 'binst', 'sbin', 'ebin', 'best', 'msqst', 'mst', 'elst', 'evst'}


def tag_families(tags):
    fam = set()
    for t in tags:
        if 'gx' in t or t in ('agn', 'liner'):
            fam.add('galaxy')
        elif t in CLUSTER_TAGS:
            fam.add('cluster')
            if t == 'opcln':              # cluster with nebula: both
                fam.add('nebula')
        elif 'neb' in t or t in ('h2r', 'snr', 'ism', 'sfr', 'hho', 'mcl', 'cld', 'moc', 'mocld'):
            fam.add('nebula')
        elif t in STAR_TAGS:
            fam.add('star')
    return fam


def type_families(type_id, category):
    """Families your type belongs to -- Cluster with Nebula is both a cluster and a nebula."""
    c = f"{category or ''} {type_id or ''}".lower()
    if 'galax' in c or 'spiral' in c or 'elliptical' in c:
        return {'galaxy'}
    fam = set()
    if 'cluster' in c:
        fam.add('cluster')
    if 'nebul' in c or 'remnant' in c or 'region' in c or 'bubble' in c:
        fam.add('nebula')
    if not fam and 'star' in c:
        fam.add('star')
    return fam


# A specific type of yours and the Telescopius tags that back it up
SUPPORT = [
    ('PLANETARY', {'pneb'}),
    ('SUPERNOVA', {'snr'}),
    ('GLOBULAR', {'glcl'}),
    ('REFLECTION', {'rneb'}),
    ('EMISSION', {'eneb', 'h2r'}),
    ('HII', {'eneb', 'h2r'}),
    ('OPEN_CLUSTER', {'opcl', 'opcln', 'stass'}),
]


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


def main():
    for stream in (sys.stdout, sys.stderr):      # UTF-8 when sent to a file
        if not stream.isatty() and hasattr(stream, 'reconfigure'):
            stream.reconfigure(encoding='utf-8', errors='replace')

    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument('dsos', nargs='*', help='DSO keys or catalog IDs (default: every DSO)')
    ap.add_argument('-a', '--apply', action='store_true', help='Apply every suggestion without asking')
    ap.add_argument('--what-if', '-w', '-n', '--dry-run', dest='what_if', action='store_true', help='Report only')
    args = ap.parse_args()

    if get_driver() != 'pgsql':
        sys.exit("This script needs the Postgres database (shared/db_config.json driver isn't 'pgsql').")
    conn = get_connection()
    cur = conn.cursor()

    cur.execute("""
        SELECT ot.ObjectTypeID AS "ObjectTypeID", ot.TypeName AS "TypeName", oc.CategoryName AS "CategoryName"
        FROM ObjectTypes ot LEFT JOIN ObjectCategories oc ON ot.CategoryID = oc.CategoryID
    """)
    types = {r['ObjectTypeID']: dict(r) for r in cur.fetchall()}

    def have(*words):
        """The first of your types whose ID contains all these words."""
        for tid in sorted(types):
            if all(w in tid.upper() for w in words):
                return tid
        return None

    cur.execute("""
        SELECT o.DSOKey AS "DSOKey", o.CommonName AS "CommonName", o.ObjectTypeID AS "ObjectTypeID",
               t.MatchStatus AS "MatchStatus", t.Types AS "Types", t.MorphClass AS "MorphClass",
               t.MainName AS "MainName"
        FROM Objects o LEFT JOIN TelescopiusObjects t ON t.DSOKey = o.DSOKey
        ORDER BY o.DSOKey
    """)
    objects = {r['DSOKey']: dict(r) for r in cur.fetchall()}
    cur.execute("""SELECT column_name AS "c" FROM information_schema.columns
                   WHERE table_schema = 'public' AND table_name = 'objects' AND column_name = 'lastupdated'""")
    touch = ', LastUpdated = CURRENT_TIMESTAMP' if cur.fetchone() else ''

    keys = list(objects)
    if args.dsos:
        by = {norm_id(k): k for k in objects}
        cur.execute('SELECT DSOKey AS "DSOKey", CatalogID AS "CatalogID" FROM CatalogIDs')
        for r in cur.fetchall():
            by.setdefault(norm_id(r['CatalogID']), r['DSOKey'])
        keys, unknown = [], []
        for n in args.dsos:
            k = by.get(norm_id(n))
            (unknown.append(n) if k is None else keys.append(k) if k not in keys else None)
        if unknown:
            print('Not in the database: ' + ', '.join(unknown) + '\n')
        if not keys:
            sys.exit(1)

    def suggest(tags, morph):
        """Your type that Telescopius's tags clearly point at, or None."""
        tags = set(tags)
        if 'pneb' in tags:
            return have('PLANETARY')
        if 'snr' in tags:
            return have('SUPERNOVA')
        if 'glcl' in tags:
            return have('GLOBULAR')
        if 'galaxy' in tag_families(tags):
            m = (morph or '').upper()
            if m.startswith('SB'):
                return have('BARRED')
            if m.startswith('SA') and not m.startswith('SAB'):
                return have('SPIRAL', 'GALAXY')
            if m.startswith('E'):
                return have('ELLIPTICAL')
            return None
        if tags & {'eneb', 'h2r'}:
            return have('EMISSION') or have('HII')
        if 'rneb' in tags:
            return have('REFLECTION')
        if 'opcln' in tags:
            return have('CLUSTER', 'NEBULA') or have('OPEN_CLUSTER')
        if 'opcl' in tags:
            return have('OPEN_CLUSTER')
        return None

    findings, not_found, skipped = [], [], []
    for k in keys:
        o = objects[k]
        tid = (o['ObjectTypeID'] or '').upper()
        cat = (types.get(o['ObjectTypeID'] or '', {}).get('CategoryName') or '').lower()
        if tid == 'SOLAR_SYSTEM' or re.match(r'^C\d{4}', k, re.I) or 'COMET' in tid \
                or (tid.endswith('_STAR') or ('star' in cat and 'cluster' not in cat)):
            if args.dsos:
                skipped.append(title(k, o['CommonName']))
            continue
        if o['MatchStatus'] != 'matched':
            not_found.append(title(k, o['CommonName']))
            continue
        tags = o['Types']
        if isinstance(tags, str):
            try:
                tags = json.loads(tags)
            except ValueError:
                tags = []
        tags = [str(t).lower() for t in (tags or [])]
        morph = (o['MorphClass'] or '').strip()
        mine = types.get(o['ObjectTypeID'] or '', {})
        fam = type_families(o['ObjectTypeID'], mine.get('CategoryName'))
        tfam = tag_families(tags)

        why = None
        if not tid:
            why = 'no type yet'
        elif fam and tfam and not (fam & tfam):
            why = (f"your type is a {' / '.join(sorted(fam))}, "
                   f"Telescopius says {' / '.join(sorted(tfam))}")
        else:
            # Every word of a combined type counts (Emission/Reflection is backed by either)
            backing = set().union(*[b for word, b in SUPPORT if word in tid]) if any(
                word in tid for word, _ in SUPPORT) else None
            if backing is not None and not (set(tags) & backing):
                why = f"Telescopius has nothing backing {mine.get('TypeName') or tid}"
        if why is None and fam == {'galaxy'}:
            m = morph.upper()
            if 'BARRED' in tid and m.startswith('SA') and not m.startswith('SAB'):
                why = f"morphology {morph} is an unbarred spiral"
            elif 'BARRED' not in tid and 'SPIRAL' in tid and m.startswith('SB'):
                why = f"morphology {morph} is a barred spiral"
        if why is None:
            continue
        sug = suggest(tags, morph)
        if sug == o['ObjectTypeID']:
            sug = None
        words = [TAG_WORDS[t] for t in tags if t in TAG_WORDS]
        findings.append({'key': k, 'why': why, 'suggest': sug, 'words': list(dict.fromkeys(words)),
                         'morph': morph})

    def tname(tid):
        return f"{types[tid]['TypeName']} ({tid})" if tid in types and types[tid]['TypeName'] else (tid or 'blank')

    for i, f in enumerate(findings, 1):
        o = objects[f['key']]
        print(f"[{i}] {title(f['key'], o['CommonName'])}: {tname(o['ObjectTypeID'])} -- {f['why']}")
        print(f"      Telescopius ({o['MainName'] or 'no name'}): {', '.join(f['words']) or 'no tags I recognise'}"
              + (f"; morphology {f['morph']}" if f['morph'] else ''))
        print(f"      -> {tname(f['suggest'])}" if f['suggest'] else
              "      -> no clear suggestion; type one (e.g. " + str(i) + "=OPEN_CLUSTER) or leave it")
        print()
    if not_found:
        print(f"Not checked -- Telescopius didn't find them ({len(not_found)}): " + ', '.join(not_found) + '\n')
    if skipped:
        print('Skipped: ' + ', '.join(skipped) + '\n')
    if not findings:
        print('Every Object Type is consistent with Telescopius.')
        conn.close()
        return
    print('Your types: ' + ', '.join(sorted(types)) + '\n')
    if args.what_if:
        print('What-if: nothing saved.')
        conn.close()
        return

    picks = {}
    if args.apply:
        picks = {i: f['suggest'] for i, f in enumerate(findings) if f['suggest']}
    else:
        print('Which changes? Numbers (1,3,5-7) or "all" take the suggestion; 3=OPEN_CLUSTER sets a type; Enter for none.')
        while True:
            answer, picks, bad = ask('> '), {}, []
            if answer.lower() == 'all':
                picks = {i: f['suggest'] for i, f in enumerate(findings) if f['suggest']}
                break
            for part in re.split(r'[\s,]+', answer):
                if not part:
                    continue
                m = re.fullmatch(r'(\d+)-(\d+)', part)
                m2 = re.fullmatch(r'(\d+)=(\w+)', part)
                if m and 1 <= int(m.group(1)) <= int(m.group(2)) <= len(findings):
                    for i in range(int(m.group(1)) - 1, int(m.group(2))):
                        if findings[i]['suggest']:
                            picks[i] = findings[i]['suggest']
                elif part.isdigit() and 1 <= int(part) <= len(findings) and findings[int(part) - 1]['suggest']:
                    picks[int(part) - 1] = findings[int(part) - 1]['suggest']
                elif m2 and 1 <= int(m2.group(1)) <= len(findings) and m2.group(2).upper() in types:
                    picks[int(m2.group(1)) - 1] = m2.group(2).upper()
                else:
                    bad.append(part)
            if not bad:
                break
            print("  Didn't understand: " + ', '.join(bad) + ' (a number with no suggestion needs =TYPE)'
                  ' -- try again, or Enter for none.')
    if not picks:
        print('\nNothing changed.')
        conn.close()
        return

    done = []
    try:
        for i, tid in sorted(picks.items()):
            k = findings[i]['key']
            cur.execute(f"UPDATE Objects SET ObjectTypeID = ?{touch} WHERE DSOKey = ?", (tid, k))
            done.append(f"  {title(k, objects[k]['CommonName'])}: {tname(tid)}")
        conn.commit()
    except Exception as e:
        conn.rollback()
        sys.exit(f"\nError -- rolled back, nothing was changed: {e}")
    conn.close()
    print(f"\nChanged {len(done)} type{'s' if len(done) != 1 else ''}:")
    print('\n'.join(done))


if __name__ == '__main__':
    main()
