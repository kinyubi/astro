"""
Migration: give Objects its size as two dimensions instead of only a product.

Adds to the objects table:
    majorarcmin   REAL     -- long axis in arcminutes
    minorarcmin   REAL     -- short axis in arcminutes (blank = same as major)
    sizesource    TEXT     -- where the dimensions came from, e.g. 'OpenNGC',
                              'Sharpless (VizieR)', 'Telescopius', 'manual'
    sizelocked    BOOLEAN  -- true = scripts must never change this DSO's size
                              (for sizes Carl set by hand, e.g. M8's 90' x 40')

and a trigger that keeps SqArcMins in step with the dimensions:
  * whenever majorarcmin is set, SqArcMins = major x minor (a missing minor
    counts as equal to major) -- same rule as before, so the number can't
    drift from the dimensions any more
  * if something changes SqArcMins on its own (the Sq Arc Mins box in DSO
    Admin, AI Populate), the dimensions no longer describe it, so they are
    cleared (and SizeSource too, unless that write also set it). The typed
    number is kept as it is.
SizeLocked is a promise for scripts (enrich, audit); it doesn't stop you
editing a size by hand in DSO Admin.

Nothing is backfilled: the dimensions start blank and get filled by the DSO
audit / telescopius_enrich. Existing SqArcMins values are left untouched.

Safe to re-run: only adds what's missing; the trigger function is replaced.

DRY RUN BY DEFAULT. With no flags this only reports what it would do.
Re-run with -a/--apply to make the change.

    python migrate_add_object_dimensions.py            # dry run (no DB changes)
    python migrate_add_object_dimensions.py --apply    # do it for real

Connection info is read from shared/db_config.json by default (same file
shared/db.php uses). Override with -c/--config, or --pg-host/--pg-port/
--pg-db/--pg-user/--pg-password if running this from somewhere else.

Requires psycopg2:  pip install psycopg2-binary --break-system-packages
"""
import argparse
import json
import sys
from pathlib import Path

try:
    import psycopg2
except ImportError:
    sys.exit(
        "psycopg2 is not installed. Run:\n"
        "    pip install psycopg2-binary --break-system-packages"
    )

DEFAULT_CONFIG = Path(__file__).resolve().parent.parent.parent / 'shared' / 'db_config.json'

COLUMNS = [
    ('majorarcmin', "REAL CHECK (majorarcmin IS NULL OR majorarcmin > 0)"),
    ('minorarcmin', "REAL CHECK (minorarcmin IS NULL OR minorarcmin > 0)"),
    ('sizesource',  "TEXT"),
    ('sizelocked',  "BOOLEAN NOT NULL DEFAULT false"),
]

FUNCTION_SQL = """
CREATE OR REPLACE FUNCTION objects_size_sync() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'UPDATE'
       AND NEW.sqarcmins   IS DISTINCT FROM OLD.sqarcmins
       AND NEW.majorarcmin IS NOT DISTINCT FROM OLD.majorarcmin
       AND NEW.minorarcmin IS NOT DISTINCT FROM OLD.minorarcmin THEN
        -- Sq Arc Mins was set on its own: the dimensions no longer match it.
        NEW.majorarcmin := NULL;
        NEW.minorarcmin := NULL;
        IF NEW.sizesource IS NOT DISTINCT FROM OLD.sizesource THEN
            NEW.sizesource := NULL;
        END IF;
    ELSIF NEW.majorarcmin IS NOT NULL THEN
        NEW.sqarcmins := round((NEW.majorarcmin * COALESCE(NEW.minorarcmin, NEW.majorarcmin))::numeric, 2);
    END IF;
    RETURN NEW;
END
$$
"""

TRIGGER_SQL = """
CREATE TRIGGER objects_size_sync_trg
BEFORE INSERT OR UPDATE ON objects
FOR EACH ROW EXECUTE FUNCTION objects_size_sync()
"""


def get_connection(args):
    if args.pg_host and args.pg_db and args.pg_user and args.pg_password:
        host, port, db, user, password = (
            args.pg_host, args.pg_port, args.pg_db, args.pg_user, args.pg_password
        )
    else:
        cfg_path = Path(args.config) if args.config else DEFAULT_CONFIG
        if not cfg_path.exists():
            sys.exit(
                f"Config file not found: {cfg_path}\n"
                "Pass -c/--config <path to db_config.json>, or supply "
                "--pg-host/--pg-port/--pg-db/--pg-user/--pg-password directly."
            )
        with open(cfg_path, 'r') as f:
            cfg = json.load(f)
        if cfg.get('driver') != 'pgsql':
            sys.exit(
                f"{cfg_path} has driver={cfg.get('driver')!r}, expected 'pgsql'. "
                "This script targets the live Postgres database."
            )
        host = cfg['pg_host']
        port = cfg.get('pg_port', 5432)
        db = cfg['pg_dbname']
        user = cfg['pg_user']
        password = cfg['pg_password']

    print(f"Connecting to postgres://{user}@{host}:{port}/{db} ...")
    return psycopg2.connect(host=host, port=port, dbname=db, user=user, password=password)


def object_columns(cur):
    cur.execute("""
        SELECT column_name FROM information_schema.columns
        WHERE table_schema = 'public' AND table_name = 'objects'
    """)
    return {r[0] for r in cur.fetchall()}


def trigger_exists(cur):
    cur.execute("""
        SELECT 1 FROM pg_trigger
        WHERE tgname = 'objects_size_sync_trg' AND tgrelid = 'public.objects'::regclass
    """)
    return cur.fetchone() is not None


def main():
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument('-a', '--apply', action='store_true', help='Actually make the change (default is dry run).')
    parser.add_argument('-c', '--config', help='Path to db_config.json (default: shared/db_config.json next to this repo).')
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
            cols = object_columns(cur)
            if not cols:
                sys.exit("No objects table in this database -- wrong database?")
            if 'sqarcmins' not in cols:
                sys.exit("objects has no sqarcmins column -- not what this migration expects.")

            to_add = [(n, d) for n, d in COLUMNS if n not in cols]
            has_trigger = trigger_exists(cur)

            print("Plan:")
            for n, d in to_add:
                print(f"  add column objects.{n} {d}")
            print("  " + ("replace" if has_trigger else "create")
                  + " trigger objects_size_sync_trg (SqArcMins = major x minor)")

            if not args.apply:
                print("\nDry run only -- no changes made. Re-run with --apply to execute this.")
                return

            for n, d in to_add:
                cur.execute(f"ALTER TABLE objects ADD COLUMN {n} {d}")
            cur.execute(FUNCTION_SQL)
            if not has_trigger:
                cur.execute(TRIGGER_SQL)
            conn.commit()
            print("Done. Committed.")
    except Exception:
        conn.rollback()
        print("\nError -- rolled back, no changes were made.", file=sys.stderr)
        raise
    finally:
        conn.close()


if __name__ == '__main__':
    main()
