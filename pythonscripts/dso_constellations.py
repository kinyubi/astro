#!/usr/bin/env python3
"""
dso_constellations.py -- set each DSO's constellation from its position.

Works out which constellation every DSO's RA/Dec falls in, using the
official IAU constellation boundaries that come with Skyfield (no lookups,
nothing downloaded), and proposes a change wherever Objects says otherwise
or has no constellation. Run it after positions change (e.g. after
telescopius_enrich), since the answer is only as good as the RA/Dec.

Skipped: the Sun, Moon and planets, comets (they move), and DSOs with no
RA/Dec. An object right on a boundary goes by its stored position -- for a
big nebula that is its catalog centre.

SHOWS THE PROPOSALS, THEN ASKS which to apply:
    1,3,5-7     those          all     every one          Enter     none
A constellation not in the Constellations table yet is added to it first.

Usage:
    dso_constellations.py                 every DSO
    dso_constellations.py ngc6946 m64     just these (DSO key or any catalog ID)
    dso_constellations.py --what-if       report only
    dso_constellations.py -a              apply every proposal without asking
"""
import argparse
import re
import sys
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))
from db_connect import get_connection, get_driver  # noqa: E402


# IAU genitives, for a constellation added to the Constellations table
GENITIVES = {
    'And': 'Andromedae', 'Ant': 'Antliae', 'Aps': 'Apodis', 'Aqr': 'Aquarii',
    'Aql': 'Aquilae', 'Ara': 'Arae', 'Ari': 'Arietis', 'Aur': 'Aurigae',
    'Boo': 'Bootis', 'Cae': 'Caeli', 'Cam': 'Camelopardalis', 'Cnc': 'Cancri',
    'CVn': 'Canum Venaticorum', 'CMa': 'Canis Majoris', 'CMi': 'Canis Minoris', 'Cap': 'Capricorni',
    'Car': 'Carinae', 'Cas': 'Cassiopeiae', 'Cen': 'Centauri', 'Cep': 'Cephei',
    'Cet': 'Ceti', 'Cha': 'Chamaeleontis', 'Cir': 'Circini', 'Col': 'Columbae',
    'Com': 'Comae Berenices', 'CrA': 'Coronae Australis', 'CrB': 'Coronae Borealis', 'Crv': 'Corvi',
    'Crt': 'Crateris', 'Cru': 'Crucis', 'Cyg': 'Cygni', 'Del': 'Delphini',
    'Dor': 'Doradus', 'Dra': 'Draconis', 'Equ': 'Equulei', 'Eri': 'Eridani',
    'For': 'Fornacis', 'Gem': 'Geminorum', 'Gru': 'Gruis', 'Her': 'Herculis',
    'Hor': 'Horologii', 'Hya': 'Hydrae', 'Hyi': 'Hydri', 'Ind': 'Indi',
    'Lac': 'Lacertae', 'Leo': 'Leonis', 'LMi': 'Leonis Minoris', 'Lep': 'Leporis',
    'Lib': 'Librae', 'Lup': 'Lupi', 'Lyn': 'Lyncis', 'Lyr': 'Lyrae',
    'Men': 'Mensae', 'Mic': 'Microscopii', 'Mon': 'Monocerotis', 'Mus': 'Muscae',
    'Nor': 'Normae', 'Oct': 'Octantis', 'Oph': 'Ophiuchi', 'Ori': 'Orionis',
    'Pav': 'Pavonis', 'Peg': 'Pegasi', 'Per': 'Persei', 'Phe': 'Phoenicis',
    'Pic': 'Pictoris', 'Psc': 'Piscium', 'PsA': 'Piscis Austrini', 'Pup': 'Puppis',
    'Pyx': 'Pyxidis', 'Ret': 'Reticuli', 'Sge': 'Sagittae', 'Sgr': 'Sagittarii',
    'Sco': 'Scorpii', 'Scl': 'Sculptoris', 'Sct': 'Scuti', 'Ser': 'Serpentis',
    'Sex': 'Sextantis', 'Tau': 'Tauri', 'Tel': 'Telescopii', 'Tri': 'Trianguli',
    'TrA': 'Trianguli Australis', 'Tuc': 'Tucanae', 'UMa': 'Ursae Majoris', 'UMi': 'Ursae Minoris',
    'Vel': 'Velorum', 'Vir': 'Virginis', 'Vol': 'Volantis', 'Vul': 'Vulpeculae',
}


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


def parse_numbers(answer, n):
    """'1,3,5-7' / 'all' -> sorted indexes (0-based); plus anything not understood."""
    if answer.lower() == 'all':
        return list(range(n)), []
    picked, bad = set(), []
    for part in re.split(r'[\s,]+', answer):
        if not part:
            continue
        m = re.fullmatch(r'(\d+)-(\d+)', part)
        if m and 1 <= int(m.group(1)) <= int(m.group(2)) <= n:
            picked.update(range(int(m.group(1)) - 1, int(m.group(2))))
        elif part.isdigit() and 1 <= int(part) <= n:
            picked.add(int(part) - 1)
        else:
            bad.append(part)
    return sorted(picked), bad


def main():
    for stream in (sys.stdout, sys.stderr):      # UTF-8 when sent to a file
        if not stream.isatty() and hasattr(stream, 'reconfigure'):
            stream.reconfigure(encoding='utf-8', errors='replace')

    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument('dsos', nargs='*', help='DSO keys or catalog IDs (default: every DSO)')
    ap.add_argument('-a', '--apply', action='store_true', help='Apply every proposal without asking')
    ap.add_argument('--what-if', '-w', '-n', '--dry-run', dest='what_if', action='store_true', help='Report only')
    args = ap.parse_args()

    from skyfield.api import load_constellation_map, load_constellation_names, position_of_radec
    constellation_at = load_constellation_map()
    iau_names = dict(load_constellation_names())          # 'Cyg' -> 'Cygnus'

    if get_driver() != 'pgsql':
        sys.exit("This script needs the Postgres database (shared/db_config.json driver isn't 'pgsql').")
    conn = get_connection()
    cur = conn.cursor()

    cur.execute("""
        SELECT DSOKey AS "DSOKey", CommonName AS "CommonName", ObjectTypeID AS "ObjectTypeID",
               RAHours AS "RAHours", DecDegrees AS "DecDegrees", ConstellationID AS "ConstellationID"
        FROM Objects ORDER BY DSOKey
    """)
    objects = {r['DSOKey']: dict(r) for r in cur.fetchall()}
    cur.execute('SELECT ConstellationID AS "ConstellationID", Name AS "Name" FROM Constellations')
    table = {r['ConstellationID'].upper(): r['Name'] for r in cur.fetchall() if r['ConstellationID']}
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
            if k is None:
                unknown.append(n)
            elif k not in keys:
                keys.append(k)
        if unknown:
            print('Not in the database: ' + ', '.join(unknown) + '\n')
        if not keys:
            sys.exit(1)

    def name_of(code):
        return table.get(code) or iau_names.get(code.title(), code)

    changes, no_position, skipped = [], [], []
    for k in keys:
        o = objects[k]
        t = str(o['ObjectTypeID'] or '').upper()
        if t == 'SOLAR_SYSTEM' or re.match(r'^C\d{4}', k, re.I) or 'COMET' in t:
            if args.dsos:
                skipped.append(title(k, o['CommonName']))
            continue
        if o['RAHours'] is None or o['DecDegrees'] is None:
            no_position.append(title(k, o['CommonName']))
            continue
        abbr = constellation_at(position_of_radec(float(o['RAHours']), float(o['DecDegrees'])))
        code = abbr.upper()
        now = (o['ConstellationID'] or '').strip().upper()
        if now == code:
            continue
        changes.append({'key': k, 'code': code, 'abbr': abbr, 'now': now})

    for i, c in enumerate(changes, 1):
        o = objects[c['key']]
        was = f"{name_of(c['now'])} ({c['now']})" if c['now'] else 'blank'
        new = f"{iau_names.get(c['abbr'], c['code'])} ({c['code']})"
        extra = '' if c['code'] in table else '  -- will be added to the Constellations table'
        print(f"[{i}] {title(c['key'], o['CommonName'])}: {was} -> {new}{extra}")
    if changes:
        print()
    if no_position:
        print(f"No RA/Dec, so not checked ({len(no_position)}): " + ', '.join(no_position) + '\n')
    if skipped:
        print('Skipped: ' + ', '.join(skipped) + '\n')

    if not changes:
        print('Every constellation agrees with its position.')
        conn.close()
        return
    if args.what_if:
        print('What-if: nothing saved.')
        conn.close()
        return

    if args.apply:
        picked = list(range(len(changes)))
    else:
        while True:
            picked, bad = parse_numbers(ask('Which changes? Numbers (1,3,5-7), "all", or Enter for none: '),
                                        len(changes))
            if not bad:
                break
            print("  Didn't understand: " + ', '.join(bad) + ' -- try again (or Enter for none).')
    if not picked:
        print('\nNothing changed.')
        conn.close()
        return

    done, added = [], []
    try:
        for i in picked:
            c = changes[i]
            if c['code'] not in table:
                cur.execute("INSERT INTO Constellations (ConstellationID, Name, GenitiveName) VALUES (?, ?, ?)",
                            (c['code'], iau_names.get(c['abbr'], c['code']), GENITIVES.get(c['abbr'])))
                table[c['code']] = iau_names.get(c['abbr'], c['code'])
                added.append(table[c['code']])
            cur.execute(f"UPDATE Objects SET ConstellationID = ?{touch} WHERE DSOKey = ?", (c['code'], c['key']))
            o = objects[c['key']]
            done.append(f"  {title(c['key'], o['CommonName'])}: {table[c['code']]}")
        conn.commit()
    except Exception as e:
        conn.rollback()
        sys.exit(f"\nError -- rolled back, nothing was changed: {e}")
    conn.close()

    print()
    if added:
        print('Added to the Constellations table: ' + ', '.join(added))
    print(f"Changed {len(done)} constellation{'s' if len(done) != 1 else ''}:")
    print('\n'.join(done))


if __name__ == '__main__':
    main()
