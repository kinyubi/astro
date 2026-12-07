"""
Migration: Catalog IDs without spaces ("GUM 1" -> "GUM1", "NGC 7000" -> "NGC7000").

1. Every CatalogIDs row whose ID has a digit and a space loses its spaces
   (uppercased too). IDs with no digit -- names, e.g. "GAMMA CASSIOPEIA" --
   are left alone.
     * the spaceless ID doesn't exist yet       -> the row is renamed
     * it already exists for the same DSO       -> the spaced row is removed
       (its "primary" mark moves to the other one if it had it)
     * it already exists for a different DSO    -> left alone and listed,
       for you to sort out in DSO Admin
2. Adds a trigger so it stays that way: whatever writes a Catalog ID (DSO
   Admin, Quick Add, scripts), an ID with a digit is stored uppercase with
   no spaces.

Safe to re-run.

DRY RUN BY DEFAULT. With no flags this only reports what it would do.
Re-run with -a/--apply to make the change.

    python migrate_catalogid_no_spaces.py            # dry run (no DB changes)
    python migrate_catalogid_no_spaces.py --apply    # do it for real

Connection info is read from shared/db_config.json by default (same file
shared/db.php uses). Override with -c/--config, or --pg-host/--pg-port/
--pg-db/--pg-user/--pg-password if running this from somewhere else.
"""
import argparse
import json
import re
import sys
from pathlib import Path

try:
    import psycopg2
except ImportError:
    sys.exit("psycopg2 is not installed. Run:\n    pip install psycopg2-binary --break-system-packages")

DEFAULT_CONFIG = Path(__file__).resolve().parent.parent.parent / 'shared' / 'db_config.json'

FUNCTION_SQL = r"""
CREATE OR REPLACE FUNCTION catalogids_tidy() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    IF NEW.catalogid ~ '[0-9]' THEN
        NEW.catalogid := upper(regexp_replace(NEW.catalogid, '\s+', '', 'g'));
    END IF;
    RETURN NEW;
END
$$
"""
TRIGGER_SQL = """
CREATE TRIGGER catalogids_tidy_trg
BEFORE INSERT OR UPDATE ON catalogids
FOR EACH ROW EXECUTE FUNCTION catalogids_tidy()
"""


def get_connection(args):
    if args.pg_host and args.pg_db and args.pg_user and args.pg_password:
        host, port, db, user, password = (args.pg_host, args.pg_port, args.pg_db, args.pg_user, args.pg_password)
    else:
        cfg_path = Path(args.config) if args.config else DEFAULT_CONFIG
        if not cfg_path.exists():
            sys.exit(f"Config file not found: {cfg_path}\nPass -c/--config <path to db_config.json>, or supply "
                     "--pg-host/--pg-port/--pg-db/--pg-user/--pg-password directly.")
        with open(cfg_path, 'r') as f:
            cfg = json.load(f)
        if cfg.get('driver') != 'pgsql':
            sys.exit(f"{cfg_path} has driver={cfg.get('driver')!r}, expected 'pgsql'.")
        host, port, db = cfg['pg_host'], cfg.get('pg_port', 5432), cfg['pg_dbname']
        user, password = cfg['pg_user'], cfg['pg_password']
    print(f"Connecting to postgres://{user}@{host}:{port}/{db} ...")
    return psycopg2.connect(host=host, port=port, dbname=db, user=user, password=password)


def main():
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument('-a', '--apply', action='store_true', help='Actually make the change (default is dry run).')
    parser.add_argument('-c', '--config')
    parser.add_argument('-H', '--pg-host')
    parser.add_argument('-P', '--pg-port', default=5432, type=int)
    parser.add_argument('-d', '--pg-db')
    parser.add_argument('-u', '--pg-user')
    parser.add_argument('-p', '--pg-password')
    args = parser.parse_args()

    conn = get_connection(args)
    conn.autocommit = False
    try:
        with conn.cursor() as cur:
            cur.execute("""SELECT c.catalogid, c.dsokey, COALESCE(c.isprimary, 0), o.commonname
                           FROM catalogids c LEFT JOIN objects o ON o.dsokey = c.dsokey""")
            rows = cur.fetchall()
            owner = {r[0]: r[1] for r in rows}
            names = {r[1]: r[3] for r in rows}

            def who(k):
                n = re.sub(r'\s+', ' ', names.get(k) or '').strip()
                return n if re.sub(r'\s', '', n).upper().startswith(k.upper()) else f"{k} {n}".strip()

            renames, removes, clashes = [], [], []
            taken = set(owner)
            for cid, key, prim, _ in sorted(rows):
                if not re.search(r'\d', cid) or not re.search(r'\s', cid):
                    continue
                new = re.sub(r'\s+', '', cid).upper()
                if new not in taken:
                    renames.append((cid, new, key))
                    taken.add(new)
                elif owner.get(new, key) == key:
                    removes.append((cid, new, key, prim))
                else:
                    clashes.append((cid, new, key, owner[new]))

            cur.execute("SELECT 1 FROM pg_trigger WHERE tgname = 'catalogids_tidy_trg' "
                        "AND tgrelid = 'public.catalogids'::regclass")
            has_trigger = cur.fetchone() is not None

            print("Plan:")
            for cid, new, key in renames:
                print(f"  {who(key)}: '{cid}' -> {new}")
            for cid, new, key, prim in removes:
                print(f"  {who(key)}: remove '{cid}' -- it already has {new}"
                      + (" (which becomes primary)" if prim else ''))
            if not renames and not removes:
                print("  no Catalog IDs with spaces to fix")
            print("  " + ("replace" if has_trigger else "create")
                  + " trigger catalogids_tidy_trg (IDs with a digit: uppercase, no spaces)")
            if clashes:
                print("\nLeft alone -- the spaceless ID belongs to another DSO (sort out in DSO Admin):")
                for cid, new, key, other in clashes:
                    print(f"  {who(key)}: '{cid}' -- {new} is {who(other)}'s")

            if not args.apply:
                print("\nDry run only -- no changes made. Re-run with --apply to execute this.")
                return

            for cid, new, key, prim in removes:
                if prim:
                    cur.execute("UPDATE catalogids SET isprimary = 1 WHERE catalogid = %s AND dsokey = %s", (new, key))
                cur.execute("DELETE FROM catalogids WHERE catalogid = %s AND dsokey = %s", (cid, key))
            for cid, new, key in renames:
                cur.execute("UPDATE catalogids SET catalogid = %s WHERE catalogid = %s AND dsokey = %s", (new, cid, key))
            cur.execute(FUNCTION_SQL)
            if not has_trigger:
                cur.execute(TRIGGER_SQL)
            conn.commit()
            print(f"\nDone. Renamed {len(renames)}, removed {len(removes)} duplicate"
                  f"{'s' if len(removes) != 1 else ''}; trigger in place. Committed.")
    except Exception:
        conn.rollback()
        print("\nError -- rolled back, no changes were made.", file=sys.stderr)
        raise
    finally:
        conn.close()


if __name__ == '__main__':
    main()
