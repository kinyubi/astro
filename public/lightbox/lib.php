<?php
// ============================================================
// lightbox/lib.php — shared helpers for the image Lightbox
//
// Scans C:\Astronomy\MyWorks (WORKS_ROOT, admin/config.php) for a DSO's
// observation sessions and the typed images in each session folder:
//
//   MyWorks/<project>/<YYYYMMDD_...>/<base>_<type>[_annotated].jpg
//   type = fav | full | wall | 4k
//
// Walls are usually not files. A session's wall is made on the fly from
// its _full, turned to landscape the way the gallery turns it
// (slideshow/overlay.js): 90 degrees counterclockwise, or clockwise when
// the name has a "_cw_" token, then flipped left to right when the name
// has a "_fw_" token. A landscape _full is left as is. It is listed under
// the name <base>_wall.jpg (so its rating is kept apart from the _full's)
// and flagged 'generated', like a fav made from the _full.
// A real <base>_wall.jpg in the MyWorks session folder is a hand-made wall
// for when the _cw_ / _fw_ rule can't turn the _full right: it is shown as
// it is, not generated. publish_images puts it on the web as
// images/full/<base>_wall.jpg, so the hosted site shows it too.
//
// Hosted mode (lb_hosted()): on the hosted site there is no MyWorks, so the
// published copies in public/images (fav/, full/, wall4k/) are shown
// instead, grouped into the same project/session folders by the
// .published.json manifest there (GalleryImages + Projects for any file it
// doesn't list). Names are lower case in that mode. Add ?site=1 to see the
// same view locally. Ratings match on DSO token + session + file name
// without regard to case, so both modes share them.
//
// Only the session folder itself is scanned (not master/ or work/), the
// same as titling.py. Sessions whose name contains "ignore" or "bust" are
// flagged as ignored (titling.py skips them) and are left out unless the
// page's "Show ignored sessions" box is ticked. Images hidden from the
// gallery (GalleryImages.IsHidden <> 0) are always listed, flagged
// 'hidden' -- that's a gallery setting, not a Lightbox filter; api.php
// adds it, with the image's database entry (lb_gallery_entries()).
//
// Fragment matching mirrors titling.py's resolve_input_path():
//   1. exact folder name (case-insensitive)
//   2. substring match, where 'mosaic' in the fragment must agree with
//      'mosaic' in the folder name (ngc7380 vs ngc7380_..._mosaic)
//   first alphabetical match wins; the other matches are returned too.
//
// Ratings live in the ImageRatings table (dsodb/migrations/
// migrate_add_image_ratings.py), keyed by (DSOToken, SessionDir, FileName).
// DSOToken is the folder's first '_' token, uppercased (M31, SH2-101) —
// it survives a project-folder rename, unlike the folder name itself.
// ============================================================

require_once __DIR__ . '/../admin/config.php';
require_once __DIR__ . '/../../shared/db.php';

const LB_TYPES = ['fav', 'full', 'wall', '4k'];

// public/images subfolder for each type, for the "on site" badge.
// A wall is on site when its _full is.
const LB_SITE_DIRS = [
    'fav'  => 'fav',
    'full' => 'full',
    'wall' => 'full',
    '4k'   => 'wall4k',
];

const LB_PALETTES = ['sho', 'hoo', 'hso', 'hos'];

function lb_root(): string
{
    return rtrim(WORKS_ROOT, '\\/');
}

/** public/images, where the published copies live. */
function lb_site_root(): ?string
{
    static $root = false;
    if ($root === false) $root = realpath(__DIR__ . '/../images') ?: null;
    return $root;
}

/**
 * Hosted mode: there's no MyWorks to read (the hosted site), or the
 * request asks for the published images with ?site=1.
 */
function lb_hosted(): bool
{
    static $hosted = null;
    if ($hosted === null) $hosted = !empty($_GET['site']) || !is_dir(lb_root());
    return $hosted;
}

/**
 * Lower-case BaseName => "projectfolder/sessiondir" from GalleryImages,
 * for published files the .published.json manifest doesn't list.
 */
function lb_site_db_sessions(): array
{
    static $map = null;
    if ($map !== null) return $map;
    $map = [];
    $db = lb_try_db();
    if (!$db) return $map;
    try {
        $rows = $db->query('SELECT gi.BaseName AS "BaseName", gi.SessionDir AS "SessionDir",
                                   p.ProjectFolder AS "ProjectFolder"
                            FROM GalleryImages gi JOIN Projects p ON gi.ProjectID = p.ProjectID')
                   ->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return $map;
    }
    foreach ($rows as $r) {
        $folder  = trim((string)$r['ProjectFolder']);
        $session = trim((string)$r['SessionDir']);
        if ($folder !== '' && $session !== '') {
            $map[strtolower(trim((string)$r['BaseName']))] = strtolower($folder . '/' . $session);
        }
    }
    return $map;
}

/**
 * The published images as project => session => [file names], all lower
 * case, built from what is really in public/images fav/, full/ and wall4k/.
 */
function lb_site_index(): array
{
    static $idx = null;
    if ($idx !== null) return $idx;
    $idx = [];
    $root = lb_site_root();
    if (!$root) return $idx;
    $manifest = json_decode((string)@file_get_contents(lb_join($root, '.published.json')), true);
    $manifest = is_array($manifest) ? array_change_key_case($manifest, CASE_LOWER) : [];
    foreach (['fav', 'full', 'wall4k'] as $dir) {
        foreach (@scandir(lb_join($root, $dir)) ?: [] as $f) {
            $c = lb_classify($f);
            if (!$c || $c['annotated'] || LB_SITE_DIRS[$c['type']] !== $dir) continue;   // full/ also holds hand-made walls
            $where = $manifest[strtolower($dir . '/' . $f)] ?? (lb_site_db_sessions()[$c['base']] ?? null);
            $parts = is_string($where) ? explode('/', strtolower($where)) : [];
            if (count($parts) !== 2 || !lb_clean_name($parts[0]) || !lb_is_session_dir($parts[1])) continue;
            $idx[$parts[0]][$parts[1]][] = $f;
        }
    }
    ksort($idx, SORT_STRING);
    return $idx;
}

function lb_join(string ...$parts): string
{
    return implode(DIRECTORY_SEPARATOR, $parts);
}

function lb_is_session_dir(string $name): bool
{
    return strlen($name) >= 8 && ctype_digit(substr($name, 0, 8));
}

function lb_is_ignored(string $name): bool
{
    $l = strtolower($name);
    return str_contains($l, 'ignore') || str_contains($l, 'bust');
}

function lb_token(string $folder): string
{
    return strtoupper(explode('_', $folder)[0]);
}

/** A single path component that can't climb out of its parent. */
function lb_clean_name(string $name): bool
{
    return $name !== '' && $name !== '.' && $name !== '..'
        && !preg_match('#[\\\\/:\x00]#', $name);
}

/** All project folders under MyWorks, sorted the way Python's sorted() does. */
function lb_project_dirs(): array
{
    if (lb_hosted()) return array_map('strval', array_keys(lb_site_index()));
    $root = lb_root();
    $out = [];
    foreach (@scandir($root) ?: [] as $name) {
        if ($name[0] === '.') continue;
        if (is_dir(lb_join($root, $name))) $out[] = $name;
    }
    sort($out, SORT_STRING);
    return $out;
}

/**
 * titling.py-style fragment resolution.
 * Returns ['match' => folder|null, 'candidates' => [folders...]].
 */
function lb_resolve(string $q, ?array $dirs = null): array
{
    $dirs = $dirs ?? lb_project_dirs();
    $q = strtolower(trim($q));
    if ($q === '') return ['match' => null, 'candidates' => []];

    foreach ($dirs as $d) {
        if (strtolower($d) === $q) return ['match' => $d, 'candidates' => [$d]];
    }

    $wantMosaic = str_contains($q, 'mosaic');
    $cands = [];
    foreach ($dirs as $d) {
        $l = strtolower($d);
        if (str_contains($l, $q) && str_contains($l, 'mosaic') === $wantMosaic) $cands[] = $d;
    }
    return ['match' => $cands[0] ?? null, 'candidates' => $cands];
}

/**
 * Classify a file name. Returns null if it isn't a typed JPEG, else
 * ['type' => fav|full|wall|4k, 'annotated' => bool, 'base' => stem-without-suffixes,
 *  'palette' => 'HOO'|null].
 */
function lb_classify(string $file): ?array
{
    if (!preg_match('/\.jpe?g$/i', $file)) return null;
    $stem = strtolower(preg_replace('/\.jpe?g$/i', '', $file));
    $annotated = false;
    if (str_ends_with($stem, '_annotated')) {
        $annotated = true;
        $stem = substr($stem, 0, -strlen('_annotated'));
    }
    foreach (LB_TYPES as $t) {
        $suffix = '_' . $t;
        if (str_ends_with($stem, $suffix)) {
            $base = substr($stem, 0, -strlen($suffix));
            $palette = null;
            foreach (array_reverse(explode('_', $base)) as $seg) {
                if (in_array($seg, LB_PALETTES, true)) { $palette = strtoupper($seg); break; }
            }
            return ['type' => $t, 'annotated' => $annotated, 'base' => $base, 'palette' => $palette];
        }
    }
    return null;
}

/** True when a "_"-separated token of the name is "cw" (as overlay.js isClockwise()). */
function lb_is_clockwise(string $name): bool
{
    $stem = strtolower(preg_replace('/\.jpe?g$/i', '', $name));
    return in_array('cw', explode('_', $stem), true);
}

/** True when a "_"-separated token of the name is "fw": flipped left to right
 *  once turned (as overlay.js isFlipped()). */
function lb_is_flipped(string $name): bool
{
    $stem = strtolower(preg_replace('/\.jpe?g$/i', '', $name));
    return in_array('fw', explode('_', $stem), true);
}

const LB_FAV_ASPECT = 4 / 5;    // w / h of a fav made from a _full (publish_images.py FAV_ASPECT)

/**
 * The fav publish_images.py makes from a _full when a session has no _fav:
 * [x, y, w, h] of the crop -- the full width, with equal amounts clipped off
 * the top and bottom to make 4:5 (or off the sides, for a _full wider than 4:5).
 */
function lb_fav_crop(int $w, int $h): array
{
    if ($h <= 0 || $w <= 0) return [0, 0, $w, $h];
    if ($w / $h <= LB_FAV_ASPECT) {
        $ch = min($h, (int)round($w / LB_FAV_ASPECT));
        return [0, intdiv($h - $ch, 2), $w, $ch];
    }
    $cw = min($w, (int)round($h * LB_FAV_ASPECT));
    return [intdiv($w - $cw, 2), 0, $cw, $h];
}

/** "X_full.jpg" -> "X_fav.jpg" (a generated fav's name), and back. */
function lb_fav_name(string $fullFile): string
{
    return preg_replace('/_full(\.jpe?g)$/i', '_fav$1', $fullFile);
}

function lb_full_of_fav(string $favFile): string
{
    return preg_replace('/_fav(\.jpe?g)$/i', '_full$1', $favFile);
}

/**
 * True for a hand-made _wall in MyWorks. A wall the old make_wall.py wrote
 * there (JPEG comment "make_wall: ...", near the start of the file) is just
 * the _full turned, so it doesn't count -- the generated wall is shown.
 */
function lb_is_hand_made_wall(string $path): bool
{
    $head = @file_get_contents($path, false, null, 0, 65536);
    return $head !== false && !str_contains($head, 'make_wall:');
}

/** "X_full.jpg" -> "X_wall.jpg" (the virtual wall name), and back. */
function lb_wall_name(string $fullFile): string
{
    return preg_replace('/_full(\.jpe?g)$/i', '_wall$1', $fullFile);
}

function lb_full_name(string $wallFile): string
{
    return preg_replace('/_wall(\.jpe?g)$/i', '_full$1', $wallFile);
}

/**
 * Degrees clockwise to turn a _full of $w x $h into a landscape wall:
 * 0 if it's already landscape (or square), 90 for _cw_, else -90.
 */
function lb_wall_rotation(string $fullFile, ?int $w, ?int $h): int
{
    if (!$w || !$h || $h <= $w) return 0;
    return lb_is_clockwise($fullFile) ? 90 : -90;
}

/** Facts about a session folder that can be read from its name. */
function lb_session_meta(string $session): array
{
    $d = DateTime::createFromFormat('Ymd', substr($session, 0, 8));
    $meta = [
        'session'  => $session,
        'date'     => $d ? $d->format('Y-m-d') : null,
        'ignored'  => lb_is_ignored($session),
        'rig'      => null,
        'frames'   => null,
        'exposure' => null,
        'minutes'  => null,
        'mosaic'   => str_contains(strtolower($session), 'mosaic'),
    ];
    foreach (explode('_', $session) as $seg) {
        if (preg_match('/^S\d+P?$/i', $seg)) $meta['rig'] = strtoupper($seg);
    }
    if (preg_match('/(\d+)x(\d+)s/i', $session, $m)) {
        $meta['frames']   = (int)$m[1];
        $meta['exposure'] = (int)$m[2];
        $meta['minutes']  = (int)round($m[1] * $m[2] / 60);
    }
    return $meta;
}

/** Session folder names for a project, oldest first. */
function lb_sessions(string $project): array
{
    if (lb_hosted()) {
        $out = array_map('strval', array_keys(lb_site_index()[$project] ?? []));
        sort($out, SORT_STRING);
        return $out;
    }
    $dir = lb_join(lb_root(), $project);
    $out = [];
    foreach (@scandir($dir) ?: [] as $name) {
        if (lb_is_session_dir($name) && is_dir(lb_join($dir, $name))) $out[] = $name;
    }
    sort($out, SORT_STRING);
    return $out;
}

/**
 * How an image is matched to its gallery row: lower case, without _cw_ /
 * _fw_ tokens (as gallery_sync.php gs_rename_key()). So a render renamed
 * in MyWorks (a token added or dropped) still finds its gallery entry
 * before publish_images and sync_gallery have carried the new name through.
 */
function lb_match_key(string $base): string
{
    return implode('_', array_filter(explode('_', strtolower(trim($base))),
                                     fn($t) => $t !== 'cw' && $t !== 'fw'));
}

/**
 * lb_match_key(BaseName) => position in the gallery order set in DSO Admin
 * (the same order the gallery shows: featured first, then SortOrder, then
 * GalleryImageID; hidden images last). Empty if the DB isn't reachable.
 */
function lb_gallery_order(?PDO $db): array
{
    if (!$db) return [];
    $sql = 'SELECT BaseName AS "BaseName" FROM GalleryImages
            ORDER BY %s COALESCE(IsFeature, 0) DESC, COALESCE(SortOrder, 0), GalleryImageID';
    try {
        $rows = $db->query(sprintf($sql, 'COALESCE(IsHidden, 0),'))->fetchAll(PDO::FETCH_COLUMN);
    } catch (Throwable $e) {
        try {
            $rows = $db->query(sprintf($sql, ''))->fetchAll(PDO::FETCH_COLUMN);   // no IsHidden column yet
        } catch (Throwable $e2) {
            return [];
        }
    }
    $out = [];
    foreach ($rows as $i => $b) {
        $k = lb_match_key((string)$b);
        if (!isset($out[$k])) $out[$k] = $i;
    }
    return $out;
}

/** File names in one session (MyWorks folder, or its published copies), sorted. */
function lb_session_files(string $project, string $session): array
{
    $files = lb_hosted()
        ? (lb_site_index()[$project][$session] ?? [])
        : (@scandir(lb_join(lb_root(), $project, $session)) ?: []);
    sort($files, SORT_STRING);
    return $files;
}

/** Where a session's file is on disk (not checked). */
function lb_file_path(string $project, string $session, string $file): string
{
    if (!lb_hosted()) return lb_join(lb_root(), $project, $session, $file);
    $c = lb_classify($file);
    return lb_join((string)lb_site_root(), LB_SITE_DIRS[$c['type'] ?? 'fav'], $file);
}

/**
 * Every database entry (GalleryImages row), by lb_match_key(BaseName):
 * [key => [['id', 'session' (lower case), 'hidden', 'featured'], ...]].
 * Empty if the DB isn't reachable or the IsHidden column doesn't exist yet.
 */
function lb_gallery_entries(?PDO $db): array
{
    if (!$db) return [];
    try {
        $rows = $db->query('SELECT GalleryImageID AS "id", BaseName AS "BaseName", SessionDir AS "SessionDir",
                                   COALESCE(IsHidden, 0) AS "IsHidden", COALESCE(IsFeature, 0) AS "IsFeature"
                            FROM GalleryImages')->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return [];
    }
    $out = [];
    foreach ($rows as $r) {
        $out[lb_match_key((string)$r['BaseName'])][] = [
            'id'       => (int)$r['id'],
            'session'  => strtolower(trim((string)$r['SessionDir'])),
            'hidden'   => (int)$r['IsHidden'] !== 0,
            'featured' => (int)$r['IsFeature'] !== 0,
        ];
    }
    return $out;
}

/** The database entry of one image: its session's, else the only one with that name. */
function lb_pick_entry(array $entries, string $session): ?array
{
    foreach ($entries as $e) {
        if ($e['session'] === strtolower($session)) return $e;
    }
    return count($entries) === 1 ? $entries[0] : null;
}

/**
 * lb_match_key()s of each DSO's featured gallery image (the one the
 * gallery shows on the card -- GalleryImages.IsFeature <> 0), as a set.
 * Empty if the DB isn't reachable.
 */
function lb_featured_bases(?PDO $db): array
{
    if (!$db) return [];
    try {
        $rows = $db->query('SELECT BaseName AS "BaseName" FROM GalleryImages WHERE COALESCE(IsFeature, 0) <> 0')
                   ->fetchAll(PDO::FETCH_COLUMN);
    } catch (Throwable $e) {
        return [];
    }
    $out = [];
    foreach ($rows as $b) $out[lb_match_key((string)$b)] = true;
    return $out;
}

const LB_PUBLISH_CMD = 'C:\\Astronomy\\Apps\\pythonScripts\\publish_images.cmd';

/** Lower-case "<base>" of a "<base>_fav.jpg" / "_full.jpg" / "_wall.jpg" name, or null. */
function lb_render_base(string $file): ?string
{
    return preg_match('/^(.+)_(fav|full|wall)\.jpe?g$/i', $file, $m) ? $m[1] : null;
}

/**
 * Where a project's MyWorks images and the web images (public/images)
 * disagree (local only), for the Lightbox's "out of step" notice. MyWorks is
 * the truth; everything is compared within one session folder:
 *   unpublished  MyWorks images with no web image yet, or newer than it
 *                (gallery_sync.php gallery_unpublished(), the rules
 *                publish_images.py uses), one entry per image:
 *                [session, base, files, what (missing|outdated|both), notes,
 *                 webName = the web image's name when this session's image
 *                 is still on the web under its old name (a _cw_ / _fw_
 *                 token added or dropped in MyWorks), else null]
 *   unsynced     MyWorks image and web image match, but the session's
 *                gallery entry still has the old name -- a web image that
 *                no longer exists: [session, base, entryName]
 *   duplicates   names in more than one session (publish_images skips them)
 *   canFix       publish_images.cmd is there to run
 */
function lb_publish_status(string $project, ?PDO $db): array
{
    require_once __DIR__ . '/../admin/gallery_sync.php';
    $empty = ['unpublished' => [], 'unsynced' => [], 'duplicates' => [], 'canFix' => false];
    if (lb_hosted() || !gs_works_root_available()) return $empty;

    $site = (string)lb_site_root();
    $on_web = fn(string $base): bool => is_file(lb_join($site, 'full', "{$base}_full.jpg"))
                                       || is_file(lb_join($site, 'fav', "{$base}_fav.jpg"));

    // Gallery entries by session folder: lower(session) => [BaseName, ...]
    $entries = [];
    if ($db) {
        try {
            $rows = $db->query('SELECT BaseName AS "BaseName", SessionDir AS "SessionDir" FROM GalleryImages')
                       ->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $r) {
                $s = strtolower(trim((string)$r['SessionDir']));
                $b = trim((string)$r['BaseName']);
                if ($s !== '' && $b !== '') $entries[$s][] = $b;
            }
        } catch (Throwable $e) { /* no gallery entries: old names just aren't named */ }
    }
    // This session's gallery entry for base under another name (only a
    // _cw_ / _fw_ token differs), or null when it has one called base.
    $old_name = function (string $session, string $base) use ($entries): ?string {
        $names = $entries[strtolower($session)] ?? [];
        foreach ($names as $g) if (strcasecmp($g, $base) === 0) return null;
        foreach ($names as $g) if (lb_match_key($g) === lb_match_key($base)) return $g;
        return null;
    };

    $up = gallery_unpublished(strtolower(explode('_', $project)[0]));
    $byImage = [];
    foreach (['missing', 'outdated'] as $what) {
        foreach ($up[$what] as $m) {
            if (strcasecmp($m['Project'], $project) !== 0) continue;
            $base = lb_render_base($m['File']);
            if ($base === null) continue;
            $k = strtolower($m['SessionDir'] . '/' . $base);
            if (!isset($byImage[$k])) {
                $old = $old_name($m['SessionDir'], $base);
                $byImage[$k] = ['session' => $m['SessionDir'], 'base' => $base, 'files' => [], 'what' => $what,
                                'notes' => [], 'webName' => ($old !== null && $on_web($old)) ? $old : null];
            }
            if (!in_array($m['File'], $byImage[$k]['files'], true)) $byImage[$k]['files'][] = $m['File'];
            if ($byImage[$k]['what'] !== $what) $byImage[$k]['what'] = 'both';
            if (!empty($m['Note'])) $byImage[$k]['notes'][] = $m['Note'];
        }
    }

    // MyWorks and web match, but this session's gallery entry still has the
    // old name -- one whose web image is gone, so the gallery can't show it.
    $unsynced = [];
    foreach (lb_sessions($project) as $s) {
        if (lb_is_ignored($s)) continue;
        foreach (lb_session_files($project, $s) as $f) {
            $base = lb_render_base($f);
            if ($base === null || isset($byImage[strtolower("$s/$base")])) continue;
            if (!preg_match('/_full\.jpe?g$/i', $f) || !$on_web($base)) continue;
            $old = $old_name($s, $base);
            if ($old !== null && !$on_web($old)) {
                $unsynced[] = ['session' => $s, 'base' => $base, 'entryName' => $old];
            }
        }
    }

    $dups = [];
    foreach ($up['duplicates'] as $d) {
        foreach ($d['Sessions'] as $w) {
            if (stripos($w, $project . '\\') === 0) { $dups[] = $d; break; }
        }
    }
    return ['unpublished' => array_values($byImage), 'unsynced' => $unsynced,
            'duplicates' => $dups, 'canFix' => is_file(LB_PUBLISH_CMD)];
}

/**
 * Bring the web images and gallery in step with MyWorks, as add_cw.py does
 * after a rename: publish_images.cmd for the given session folders (their
 * full MyWorks paths, so the right session is published; the whole project
 * when none are given), then the gallery sync for the project's DSO (DSO
 * Admin's Sync Folder). Local only.
 * Returns ['ok', 'publish' => output text, 'publishCode', 'sync' => [lines], 'syncError'].
 */
function lb_fix_project(string $project, array $sessions, PDO $db): array
{
    require_once __DIR__ . '/../admin/gallery_sync.php';
    $bad = '/["%!&^|<>]/';
    if (preg_match($bad, $project)) throw new RuntimeException("Can't pass that folder name to publish_images: $project");
    $known = lb_sessions($project);
    $targets = [];
    $skipped = [];
    foreach ($sessions as $s) {
        if (!in_array($s, $known, true) || preg_match($bad, $s)) throw new RuntimeException("Unknown session folder: $s");
        // publish_images never publishes ignored (IGNORE / bust) sessions
        if (lb_is_ignored($s)) { $skipped[] = $s; continue; }
        $targets[] = '"' . lb_join(lb_root(), $project, $s) . '"';
    }
    if ($skipped && !$targets) {
        return ['ok' => true, 'publish' => 'Nothing to publish: ' . implode(', ', $skipped)
                . ' is an ignored session, so it is not on the website.',
                'publishCode' => 0, 'sync' => [], 'syncError' => null];
    }
    if (!$targets) $targets[] = '"' . $project . '"';
    if (!is_file(LB_PUBLISH_CMD)) throw new RuntimeException(LB_PUBLISH_CMD . ' not found');

    @set_time_limit(0);
    ignore_user_abort(true);
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();   // don't hold up the page's other requests
    putenv('PYTHONIOENCODING=utf-8');

    $cmd = '"' . LB_PUBLISH_CMD . '" ' . implode(' ', $targets) . ' -a';
    $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
    if (!is_resource($proc)) throw new RuntimeException('Could not start publish_images');
    fclose($pipes[0]);
    $text = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $code = proc_close($proc);
    if (!mb_check_encoding($text, 'UTF-8')) $text = mb_convert_encoding($text, 'UTF-8', 'Windows-1252');

    $out = ['ok' => $code === 0, 'publish' => trim($text), 'publishCode' => $code, 'sync' => [], 'syncError' => null];
    if ($code !== 0) {
        $out['syncError'] = 'publish_images ended with an error, so the database entries were not synced.';
        return $out;
    }
    $stmt = $db->prepare('SELECT DISTINCT DSOKey AS "DSOKey" FROM Projects WHERE LOWER(ProjectFolder) = LOWER(?)');
    $stmt->execute([$project]);
    $keys = $stmt->fetchAll(PDO::FETCH_COLUMN);
    if (!$keys) {
        $out['ok'] = false;
        $out['syncError'] = "No DSO has $project as a Project, so the database entries weren't synced -- add the Project in DSO Admin.";
        return $out;
    }
    foreach ($keys as $key) {
        try {
            $r = gallery_sync_dso($db, $key, ['apply' => true]);
            foreach ($r['report'] as $line) {
                $out['sync'][] = ($line['session'] ? $line['session'] . ': ' : '') . $line['text'];
            }
            if (!$r['report']) $out['sync'][] = "$key: the database entries were already up to date.";
        } catch (Throwable $e) {
            $out['ok'] = false;
            $out['syncError'] = "$key: " . $e->getMessage();
        }
    }
    return $out;
}

/**
 * Count of plain (non-annotated) images per type in non-ignored sessions,
 * leaving out images hidden in GalleryImages.
 * Cheap: directory listings only, no image headers read.
 */
function lb_counts(string $project, array $hidden = []): array
{
    $counts = array_fill_keys(LB_TYPES, 0);
    $sessions = 0;
    $pairs = [];
    $walls = 0;
    foreach (lb_sessions($project) as $s) {
        if (lb_is_ignored($s)) continue;
        $sessions++;
        $favs = $fulls = $realWalls = [];
        foreach (lb_session_files($project, $s) as $f) {
            $c = lb_classify($f);
            if (!$c || $c['annotated'] || isset($hidden[$c['base']])) continue;
            $counts[$c['type']]++;
            if ($c['type'] === 'fav' || $c['type'] === 'full') $pairs[$s . '/' . $c['base']] = true;
            if ($c['type'] === 'fav') $favs[$c['base']] = true;
            if ($c['type'] === 'full') $fulls[$c['base']] = true;
            if ($c['type'] === 'wall'
                && lb_is_hand_made_wall(lb_file_path($project, $s, $f))) $realWalls[$c['base']] = true;
        }
        // a _full with no _fav shows a generated fav (MyWorks only)
        if (!lb_hosted()) $counts['fav'] += count(array_diff_key($fulls, $favs));
        // one wall per _full (real or generated), plus real walls with no _full
        $walls += count($fulls + $realWalls);
    }
    $counts['wall'] = $walls;
    $counts['all']  = count($pairs);     // the All tab: one pairing per image (its fav + full + wall)
    return ['counts' => $counts, 'sessions' => $sessions];
}

/**
 * Every image of one type across a project's sessions.
 * $showHidden includes ignored (IGNORE / bust) sessions. $hidden (base
 * names) leaves those images out unless $showHidden -- api.php no longer
 * passes it: images hidden from the gallery are always listed.
 */
function lb_images(string $project, string $type, bool $showHidden, array $hidden = []): array
{
    $root = lb_root();
    $siteRoot = realpath(__DIR__ . '/../images');
    $srcType = $type === 'wall' ? 'full' : $type;
    $images = [];
    $sessions = [];
    foreach (lb_sessions($project) as $s) {
        $meta = lb_session_meta($s);
        if ($meta['ignored'] && !$showHidden) continue;
        $found = 0;
        $hiddenN = 0;
        // Fav tab: the session's _full renders by base, for generated favs
        // (a _full with no _fav) and for comparing a real fav with one.
        $favBases = $fullFiles = $realWalls = [];
        // Wall tab: hand-made _wall files in MyWorks, by base -- shown instead
        // of the wall generated from the _full.
        if ($type === 'wall') {
            foreach (lb_session_files($project, $s) as $f) {
                $c = lb_classify($f);
                if ($c && !$c['annotated'] && $c['type'] === 'wall'
                    && lb_is_hand_made_wall(lb_file_path($project, $s, $f))) $realWalls[$c['base']] = $f;
            }
        }
        if ($type === 'fav' && !lb_hosted()) {
            foreach (lb_session_files($project, $s) as $f) {
                $c = lb_classify($f);
                if (!$c || $c['annotated']) continue;
                if ($c['type'] === 'fav') $favBases[$c['base']] = true;
                if ($c['type'] === 'full') $fullFiles[$c['base']] = $f;
            }
        }
        $genSize = function (string $fullFile) use ($project, $s): array {
            $sz = @getimagesize(lb_file_path($project, $s, $fullFile));
            if (!$sz) return [null, null];
            [, , $cw, $ch] = lb_fav_crop($sz[0], $sz[1]);
            return [$cw, $ch];
        };
        foreach (lb_session_files($project, $s) as $f) {
            $c = lb_classify($f);
            // Old _annotated renders still sit in some sessions; they're never shown.
            if (!$c || $c['type'] !== $srcType || $c['annotated']) continue;
            $isHidden = isset($hidden[$c['base']]);
            if ($isHidden && !$showHidden) { $hiddenN++; unset($realWalls[$c['base']]); continue; }
            $path = lb_file_path($project, $s, $f);
            $size = @getimagesize($path);
            $w = $size[0] ?? null;
            $h = $size[1] ?? null;
            $file = $f;
            $source = $f;
            $rotate = 0;
            $flip = false;
            $generated = false;
            if ($type === 'wall' && isset($realWalls[$c['base']])) {
                $file = $source = $realWalls[$c['base']];      // hand-made wall, as it is
                unset($realWalls[$c['base']]);
                $path = lb_file_path($project, $s, $file);
                $size = @getimagesize($path);
                $w = $size[0] ?? null;
                $h = $size[1] ?? null;
            } elseif ($type === 'wall') {
                $file = lb_wall_name($f);
                $rotate = lb_wall_rotation($f, $w, $h);
                $flip = $rotate !== 0 && lb_is_flipped($f);
                if ($rotate) [$w, $h] = [$h, $w];
                $generated = true;                              // made from the _full
            }
            $siteDir = LB_SITE_DIRS[$type];
            $images[] = $meta + [
                'type'    => $type,
                'file'    => $file,        // the rating key; a virtual _wall name for generated walls
                'source'  => $source,      // the file on disk
                'rotate'  => $rotate,      // degrees clockwise img.php turns it
                'flip'    => $flip,        // then flipped left to right (_fw_)
                'base'    => $c['base'],   // lower case: for matching only
                'name'    => preg_replace('/_(fav|full|wall|4k)(_annotated)?\.jpe?g$/i', '', $f),   // as spelt in MyWorks
                'palette' => $c['palette'],
                'hidden'  => $isHidden,
                'width'   => $w,
                'height'  => $h,
                'bytes'   => @filesize($path) ?: null,
                'mtime'   => @filemtime($path) ?: null,
                'onSite'  => $siteRoot ? is_file(lb_join($siteRoot, $siteDir, $type === 'wall' ? lb_full_name($file) : $f)) : false,
                'generated' => $generated,
                'genSource' => $type === 'fav' ? ($fullFiles[$c['base']] ?? null) : null,   // its _full, for Compare
            ];
            if ($type === 'fav' && isset($fullFiles[$c['base']])) {
                [$images[count($images) - 1]['genWidth'], $images[count($images) - 1]['genHeight']] = $genSize($fullFiles[$c['base']]);
            }
            $found++;
        }
        // A hand-made _wall with no _full beside it: shown as it is.
        foreach ($realWalls as $base => $wf) {
            if (isset($hidden[$base]) && !$showHidden) { $hiddenN++; continue; }
            $path = lb_file_path($project, $s, $wf);
            $size = @getimagesize($path);
            $images[] = $meta + [
                'type' => 'wall', 'file' => $wf, 'source' => $wf, 'rotate' => 0, 'flip' => false,
                'base' => $base, 'name' => preg_replace('/_wall\.jpe?g$/i', '', $wf),
                'palette' => lb_classify($wf)['palette'], 'hidden' => isset($hidden[$base]),
                'width' => $size[0] ?? null, 'height' => $size[1] ?? null,
                'bytes' => @filesize($path) ?: null, 'mtime' => @filemtime($path) ?: null,
                'onSite' => false, 'generated' => false, 'genSource' => null,
            ];
            $found++;
        }
        // A _full with no _fav: the fav publish_images makes from it, cut on the fly.
        foreach ($fullFiles as $base => $full) {
            if (isset($favBases[$base])) continue;
            if (isset($hidden[$base]) && !$showHidden) { $hiddenN++; continue; }
            $fav = lb_fav_name($full);
            $path = lb_file_path($project, $s, $full);
            [$w, $h] = $genSize($full);
            $images[] = $meta + [
                'type'      => 'fav',
                'file'      => $fav,       // the rating key: the name a real fav would have
                'source'    => $full,      // made from this
                'rotate'    => 0,
                'flip'      => false,
                'base'      => $base,
                'name'      => preg_replace('/_fav\.jpe?g$/i', '', $fav),
                'palette'   => lb_classify($full)['palette'],
                'hidden'    => isset($hidden[$base]),
                'width'     => $w,
                'height'    => $h,
                'bytes'     => null,
                'mtime'     => @filemtime($path) ?: null,
                'onSite'    => $siteRoot ? is_file(lb_join($siteRoot, 'fav', preg_replace('/\.jpeg$/i', '.jpg', $fav))) : false,
                'generated' => true,
                'genSource' => $full,
            ];
            $found++;
        }
        $sessions[] = $meta + ['count' => $found, 'hidden' => $hiddenN];
    }
    return ['images' => $images, 'sessions' => $sessions];
}

/**
 * The All tab: every fav, full and wall image of a project in one list (each
 * has its 'type'); the page pairs them up by session + base name.
 */
function lb_all_images(string $project, bool $showHidden, array $hidden = []): array
{
    $images = [];
    $sessions = [];
    foreach (['fav', 'full', 'wall'] as $type) {
        $one = lb_images($project, $type, $showHidden, $hidden);
        $images = array_merge($images, $one['images']);
        foreach ($one['sessions'] as $s) {
            $k = $s['session'];
            if (!isset($sessions[$k])) { $sessions[$k] = $s; continue; }
            $sessions[$k]['count']  = max($sessions[$k]['count'], $s['count']);
            $sessions[$k]['hidden'] = max($sessions[$k]['hidden'], $s['hidden']);
        }
    }
    return ['images' => $images, 'sessions' => array_values($sessions)];
}

/** Absolute path of a session image, or null if the request is bad. */
function lb_safe_path(string $project, string $session, string $file): ?string
{
    if (!lb_clean_name($project) || !lb_clean_name($session) || !lb_clean_name($file)) return null;
    if (!lb_is_session_dir($session) || !lb_classify($file)) return null;
    if (lb_hosted()) {
        if (!in_array($file, lb_site_index()[$project][$session] ?? [], true)) return null;
        $real = realpath(lb_file_path($project, $session, $file));
        return ($real !== false && is_file($real)) ? $real : null;
    }
    $path = lb_join(lb_root(), $project, $session, $file);
    $real = realpath($path);
    $root = realpath(lb_root());
    if ($real === false || $root === false || !is_file($real)) return null;
    $prefix = rtrim($root, '\\/') . DIRECTORY_SEPARATOR;
    if (strncasecmp($real, $prefix, strlen($prefix)) !== 0) return null;
    return $real;
}

/**
 * Where a Lightbox image's pixels come from, or null if the request is bad:
 * ['path' => absolute path, 'rotate' => degrees clockwise, 'flip' => flipped
 * left to right after turning]. A _wall name is the hand-made _wall in
 * MyWorks when there is one (unless $gen), else it is made from the
 * session's _full (see the top of this file).
 */
function lb_image_source(string $project, string $session, string $file, bool $gen = false): ?array
{
    $c = lb_classify($file);
    if (!$c) return null;
    // A fav that isn't in MyWorks (or ?gen=1, to compare with one that is):
    // cut from the session's _full the way publish_images does ('crop').
    if ($c['type'] === 'fav' && !$c['annotated'] && !lb_hosted()) {
        $real = $gen ? null : lb_safe_path($project, $session, $file);
        if ($real !== null) return ['path' => $real, 'rotate' => 0, 'flip' => false, 'crop' => false];
        foreach ([lb_full_of_fav($file), preg_replace('/_fav\.jpe?g$/i', '_full.jpeg', $file),
                  preg_replace('/_fav\.jpe?g$/i', '_full.jpg', $file)] as $cand) {
            $full = lb_safe_path($project, $session, $cand);
            if ($full !== null) return ['path' => $full, 'rotate' => 0, 'flip' => false, 'crop' => true];
        }
        return null;
    }
    if ($c['type'] === 'wall') {
        if ($c['annotated']) return null;
        $real = $gen ? null : lb_safe_path($project, $session, $file);
        if ($real !== null && lb_is_hand_made_wall($real)) return ['path' => $real, 'rotate' => 0, 'flip' => false];
        $full = lb_safe_path($project, $session, lb_full_name($file));
        if ($full === null) return null;
        $size = @getimagesize($full);
        $rotate = lb_wall_rotation(basename($full), $size[0] ?? null, $size[1] ?? null);
        return ['path' => $full, 'rotate' => $rotate,
                'flip' => $rotate !== 0 && lb_is_flipped(basename($full))];
    }
    $path = lb_safe_path($project, $session, $file);
    return $path === null ? null : ['path' => $path, 'rotate' => 0, 'flip' => false];
}

/**
 * DSO token => CommonName, resolved through Objects and CatalogIDs
 * (same idea as check-missing's infer_dso_key). Empty array if the DB
 * isn't reachable — names are a nicety, not required.
 */
function lb_common_names(?PDO $db): array
{
    if (!$db) return [];
    $norm = fn($s) => strtoupper(str_replace(' ', '', (string)$s));
    $names = [];
    try {
        $rows = $db->query('SELECT DSOKey AS "DSOKey", CommonName AS "CommonName" FROM Objects')
                   ->fetchAll(PDO::FETCH_ASSOC);
        $byKey = [];
        foreach ($rows as $r) {
            $byKey[$r['DSOKey']] = $r['CommonName'];
            $names[$norm($r['DSOKey'])] = $r['CommonName'];
        }
        foreach ($db->query('SELECT CatalogID AS "CatalogID", DSOKey AS "DSOKey" FROM CatalogIDs')
                    ->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $k = $norm($c['CatalogID']);
            if (!isset($names[$k]) && isset($byKey[$c['DSOKey']])) $names[$k] = $byKey[$c['DSOKey']];
        }
    } catch (Throwable $e) {
        return [];
    }
    return $names;
}

function lb_try_db(): ?PDO
{
    try {
        return get_db();
    } catch (Throwable $e) {
        return null;
    }
}

/** True if the PDOException means "ImageRatings doesn't exist yet". */
function lb_is_missing_table(Throwable $e): bool
{
    $m = strtolower($e->getMessage());
    return str_contains($m, 'imageratings') &&
        (str_contains($m, 'no such table') || str_contains($m, 'does not exist') || str_contains($m, 'undefined table'));
}

/** "Session/File" => ['rating'=>, 'note'=>, 'updated'=>] for one DSO token. */
function lb_ratings(PDO $db, string $token): array
{
    $stmt = $db->prepare('SELECT SessionDir AS "SessionDir", FileName AS "FileName", Rating AS "Rating",
                                 Note AS "Note", UpdatedAt AS "UpdatedAt"
                          FROM ImageRatings WHERE DSOToken = ?');
    $stmt->execute([$token]);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        // lower case: published copies and MyWorks names differ only in case
        $out[strtolower($r['SessionDir'] . '/' . $r['FileName'])] = [
            'rating'  => $r['Rating'] !== null ? (int)$r['Rating'] : null,
            'note'    => $r['Note'] ?? '',
            'updated' => $r['UpdatedAt'],
        ];
    }
    return $out;
}

/**
 * The rating keys (file names) of one image's Fav, Full and Wall in a session,
 * as they exist: [base]_fav.jpg, [base]_full.jpg, and the virtual
 * [base]_wall.jpg when there's a _full. For a _4k (or anything else) just
 * the file itself. Spelt as on disk.
 */
function lb_rating_group(string $project, string $session, string $file): array
{
    if (!preg_match('/^(.+)_(fav|full|wall)\.jpe?g$/i', $file, $m)) return [$file];
    $base = strtolower($m[1]);
    $out = [];
    $hasFav = false;
    $full = null;
    foreach (lb_session_files($project, $session) as $f) {
        $c = lb_classify($f);
        if (!$c || $c['annotated'] || $c['base'] !== $base) continue;
        if ($c['type'] === 'fav') { $out[] = $f; $hasFav = true; }
        if ($c['type'] === 'full') { $out[] = $f; $out[] = lb_wall_name($f); $full = $f; }
    }
    if (!$hasFav && $full !== null && !lb_hosted()) $out[] = lb_fav_name($full);   // the generated fav
    return $out ?: [$file];
}

/**
 * Delete a session's real _fav from MyWorks (local only). The image then shows
 * the fav generated from its _full; its rating stays (same name). Returns the
 * file name deleted.
 */
function lb_delete_fav(string $project, string $session, string $file): string
{
    if (lb_hosted()) throw new RuntimeException('Only on the PC that has MyWorks.');
    $c = lb_classify($file);
    if (!$c || $c['type'] !== 'fav' || $c['annotated']) throw new RuntimeException("Not a _fav: $file");
    $path = lb_safe_path($project, $session, $file);
    if ($path === null) throw new RuntimeException("$file isn't in $project\\$session");
    if (!@unlink($path)) throw new RuntimeException("Couldn't delete $file (is it open in another program?)");
    return basename($path);
}

/** Set the rating of one file, keeping whatever note it already has. */
function lb_save_rating_keep_note(PDO $db, string $project, string $session, string $file, ?int $rating): void
{
    $find = $db->prepare('SELECT Note AS "Note" FROM ImageRatings
                          WHERE DSOToken = ? AND LOWER(SessionDir) = LOWER(?) AND LOWER(FileName) = LOWER(?)');
    $find->execute([lb_token($project), $session, $file]);
    lb_save_rating($db, $project, $session, $file, $rating, (string)($find->fetchColumn() ?: ''));
}

/** Upsert a rating/note; an empty rating AND empty note deletes the row. */
function lb_save_rating(PDO $db, string $project, string $session, string $file,
                        ?int $rating, string $note): void
{
    $token = lb_token($project);
    // Published copies are lower case, MyWorks names aren't: reuse the row's
    // own spelling, so an image has one rating wherever it is rated.
    $find = $db->prepare('SELECT SessionDir AS "SessionDir", FileName AS "FileName" FROM ImageRatings
                          WHERE DSOToken = ? AND LOWER(SessionDir) = LOWER(?) AND LOWER(FileName) = LOWER(?)');
    $find->execute([$token, $session, $file]);
    if ($row = $find->fetch(PDO::FETCH_ASSOC)) {
        $session = $row['SessionDir'];
        $file    = $row['FileName'];
    }
    $type  = lb_classify($file)['type'];
    if ($rating === null && trim($note) === '') {
        $stmt = $db->prepare('DELETE FROM ImageRatings WHERE DSOToken = ? AND SessionDir = ? AND FileName = ?');
        $stmt->execute([$token, $session, $file]);
        return;
    }
    $stmt = $db->prepare(
        'INSERT INTO ImageRatings (DSOToken, SessionDir, FileName, ProjectFolder, ImageType, Rating, Note, UpdatedAt)
         VALUES (?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP)
         ON CONFLICT (DSOToken, SessionDir, FileName) DO UPDATE SET
             ProjectFolder = excluded.ProjectFolder,
             ImageType     = excluded.ImageType,
             Rating        = excluded.Rating,
             Note          = excluded.Note,
             UpdatedAt     = CURRENT_TIMESTAMP'
    );
    $stmt->execute([$token, $session, $file, $project, $type, $rating, $note === '' ? null : $note]);
}
