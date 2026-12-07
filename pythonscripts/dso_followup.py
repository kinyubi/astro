#!/usr/bin/env python3
"""
dso_followup.py -- the checks a new DSO gets, run for the DSOs named.

Started in the background when a DSO is added (Quick Add, or Create DSO in
DSO Admin -- see shared/dso_followup.php), so nothing has to be remembered.
For each DSO, in this order:

  1. Telescopius data -- if the DSO has none yet (Create DSO doesn't fetch
     it), scripts/telescopius_enrich.php DSO -a: saves it and fills blank
     fields (one or two Telescopius calls)
  2. dso_catalog_ids.py -a   -- missing Catalog IDs
  3. dso_audit.py -a         -- size (two dimensions, Sq Arc Mins, Object Size)
  4. dso_types.py -a         -- Object Type
  5. dso_constellations.py -a -- constellation from the position

Each step applies only what it's sure of (-a): a size proposal with a
warning, a type with no clear suggestion, a region-sized Catalog ID are
left alone -- run the script by hand to see those. Output goes to
cache/dso_followup.log when started from the web pages.

Usage:
    dso_followup.py m106 ngc2403
"""
import glob
import os
import shutil
import subprocess
import sys
from datetime import datetime
from pathlib import Path

HERE = Path(__file__).resolve().parent
ROOT = HERE.parent
sys.path.insert(0, str(HERE))
from db_connect import get_connection  # noqa: E402

STEPS = ['dso_catalog_ids.py', 'dso_audit.py', 'dso_types.py', 'dso_constellations.py']


def php_cli():
    """The PHP command-line program: Laragon's on Windows, else the one on PATH."""
    if sys.platform.startswith('win'):
        found = sorted(glob.glob(r'C:\laragon7\bin\php\php-*\php.exe'))
        if found:
            return found[-1]
    return shutil.which('php')


def run(cmd):
    print('$ ' + ' '.join(Path(c).name if i < 2 else c for i, c in enumerate(cmd)), flush=True)
    env = dict(os.environ, PYTHONIOENCODING='utf-8')
    r = subprocess.run(cmd, stdin=subprocess.DEVNULL, stdout=subprocess.PIPE, stderr=subprocess.STDOUT,
                       text=True, encoding='utf-8', errors='replace', cwd=str(HERE), env=env)
    out = r.stdout.strip()
    if out:
        print('\n'.join('  ' + line for line in out.splitlines()), flush=True)
    if r.returncode != 0:
        print(f"  (exit code {r.returncode})", flush=True)


def main():
    # Writing to a log file would use Windows' cp1252, which has no ′ or × -- use UTF-8
    for stream in (sys.stdout, sys.stderr):
        if hasattr(stream, 'reconfigure'):
            stream.reconfigure(encoding='utf-8', errors='replace')
    keys = [k for k in sys.argv[1:] if not k.startswith('-')]
    if not keys:
        sys.exit(__doc__)
    print(f"--- {datetime.now():%Y-%m-%d %H:%M:%S} follow-up for {', '.join(keys)}", flush=True)

    conn = get_connection()
    cur = conn.cursor()
    cur.execute("SELECT DSOKey AS \"DSOKey\" FROM TelescopiusObjects WHERE DSOKey = ANY(?)", (keys,))
    have_tel = {r['DSOKey'].upper() for r in cur.fetchall()}
    conn.close()

    need = [k for k in keys if k.upper() not in have_tel]
    if need:
        php = php_cli()
        script = ROOT / 'scripts' / 'telescopius_enrich.php'
        if php and script.is_file():
            run([php, str(script)] + need + ['-a'])
        else:
            print(f"  Telescopius lookup skipped for {', '.join(need)}: "
                  + ('no PHP command-line program found' if not php else 'no telescopius_enrich.php'), flush=True)

    for step in STEPS:
        run([sys.executable, str(HERE / step)] + keys + ['-a'])
    print('--- done', flush=True)


if __name__ == '__main__':
    main()
