<?php
// ============================================================
// lightbox/api.php — JSON API for the Lightbox page
//
//   GET  ?action=dsos                       all project folders + per-type counts
//   GET  ?action=resolve&q=andro            titling.py-style fragment match
//   GET  ?action=images&project=<folder>&type=fav[&hidden=1]
//        hidden=1 includes IGNORE/bust sessions. Each image has 'hidden' (hidden
//        from the gallery) and 'entryId' (its GalleryImageID, null when it has no
//        database entry yet) -- the page hides/shows it in the gallery through
//        admin/api_gallery_image.php, as DSO Admin does
//        type=all returns the fav, full and wall images together (the All tab)
//   POST ?action=rate   JSON {project, session, file, rating (1-5|null), note[, together]}
//        together: the rating also goes to the image's other Fav / Full / Wall
//        (each keeps its own note); the answer's "files" lists every file rated
//   GET  ?action=status&project=<folder>  (local) MyWorks renders the website or
//        gallery hasn't caught up with -- lib.php lb_publish_status()
//   POST ?action=deletefav JSON {project, session, file}  (local) deletes that
//        _fav from MyWorks and answers at once -- the image then shows the fav
//        generated from its _full. The page then runs action=fix for that
//        session in the background (publish and sync).
//   POST ?action=fix    JSON {project, sessions: [session folder, ...]}  (local)
//        publish_images for those sessions -a, then the gallery sync for its
//        DSO -- lib.php lb_fix_project()
//
// Add &site=1 to any of them for the published images (public/images)
// instead of MyWorks; that is also what happens when MyWorks isn't there
// (the hosted site). See lib.php.
// ============================================================

require_once __DIR__ . '/../admin/auth_api.php';
require_once __DIR__ . '/lib.php';

header('Content-Type: application/json; charset=utf-8');

function lb_out(array $data, int $code = 200): void
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $action = $_GET['action'] ?? '';

    if (lb_hosted() && !lb_site_root()) {
        lb_out(['error' => 'The public/images folder was not found.'], 500);
    }
    $mode = ['hosted' => lb_hosted(), 'canLocal' => is_dir(lb_root())];

    switch ($action) {

    case 'dsos':
        $db = lb_try_db();
        $names = lb_common_names($db);
        $out = [];
        foreach (lb_project_dirs() as $folder) {
            $c = lb_counts($folder);   // images hidden from the gallery count too
            if ($c['sessions'] === 0 && count(lb_sessions($folder)) === 0) continue;
            $token = lb_token($folder);
            $out[] = [
                'folder'   => $folder,
                'token'    => $token,
                'name'     => $names[str_replace(' ', '', $token)] ?? null,
                'counts'   => $c['counts'],
                'sessions' => $c['sessions'],
            ];
        }
        lb_out(['dsos' => $out] + $mode);

    case 'resolve':
        lb_out(lb_resolve((string)($_GET['q'] ?? '')));

    case 'images':
        $project = (string)($_GET['project'] ?? '');
        $type    = (string)($_GET['type'] ?? 'fav');
        if (!lb_clean_name($project) || !in_array($project, lb_project_dirs(), true)) {
            lb_out(['error' => "Unknown DSO folder: $project"], 404);
        }
        if ($type !== 'all' && !in_array($type, LB_TYPES, true)) lb_out(['error' => "Unknown type: $type"], 400);

        $db = lb_try_db();
        $showHidden = !empty($_GET['hidden']) || !empty($_GET['ignored']);   // 'ignored' = old name
        $res = $type === 'all'
            ? lb_all_images($project, $showHidden)
            : lb_images($project, $type, $showHidden);
        $token = lb_token($project);

        $ratings = [];
        $ratingsError = null;
        if ($db) {
            try {
                $ratings = lb_ratings($db, $token);
            } catch (Throwable $e) {
                $ratingsError = lb_is_missing_table($e)
                    ? 'The ImageRatings table doesn\'t exist yet — run dsodb/migrations/migrate_add_image_ratings.py'
                    : 'Ratings unavailable: ' . $e->getMessage();
            }
        } else {
            $ratingsError = 'Database not reachable — ratings are read-only until it is.';
        }
        $order = lb_gallery_order($db);   // DSO Admin's image order; null = not a gallery image
        $featured = lb_featured_bases($db);
        $entries = lb_gallery_entries($db);
        foreach ($res['images'] as &$img) {
            $key = lb_match_key($img['base']);     // tolerates a _cw_/_fw_ rename not yet published
            $img['order'] = $order[$key] ?? null;
            $entry = lb_pick_entry($entries[$key] ?? [], $img['session']);
            $img['entryId']  = $entry['id'] ?? null;               // its GalleryImages row
            $img['hidden']   = $entry ? $entry['hidden'] : false;  // hidden from the gallery
            $img['featured'] = $entry ? $entry['featured'] : isset($featured[$key]);   // the gallery card's picture
            $r = $ratings[strtolower($img['session'] . '/' . $img['file'])] ?? null;
            $img['rating'] = $r['rating'] ?? null;
            $img['note']   = $r['note'] ?? '';
        }
        unset($img);

        $names = lb_common_names($db);
        lb_out([
            'project'      => $project,
            'token'        => $token,
            'name'         => $names[str_replace(' ', '', $token)] ?? null,
            'type'         => $type,
            'images'       => $res['images'],
            'sessions'     => $res['sessions'],
            'ratingsError' => $ratingsError,
        ] + $mode);

    case 'status':
        $project = (string)($_GET['project'] ?? '');
        if (!lb_clean_name($project) || !in_array($project, lb_project_dirs(), true)) {
            lb_out(['error' => "Unknown DSO folder: $project"], 404);
        }
        lb_out(lb_publish_status($project, lb_try_db()) + $mode);

    case 'fix':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') lb_out(['error' => 'POST required'], 405);
        if (lb_hosted() || !is_dir(lb_root())) lb_out(['error' => 'Only on the PC that has MyWorks.'], 409);
        $in = json_decode(file_get_contents('php://input'), true);
        $project = is_array($in) ? (string)($in['project'] ?? '') : '';
        if (!lb_clean_name($project) || !in_array($project, lb_project_dirs(), true)) {
            lb_out(['error' => "Unknown DSO folder: $project"], 404);
        }
        $sessions = array_values(array_filter(array_map('strval', (array)($in['sessions'] ?? [])), 'strlen'));
        lb_out(lb_fix_project($project, $sessions, get_db()));

    case 'deletefav':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') lb_out(['error' => 'POST required'], 405);
        if (lb_hosted() || !is_dir(lb_root())) lb_out(['error' => 'Only on the PC that has MyWorks.'], 409);
        $in = json_decode(file_get_contents('php://input'), true);
        $project = is_array($in) ? (string)($in['project'] ?? '') : '';
        $session = is_array($in) ? (string)($in['session'] ?? '') : '';
        $file    = is_array($in) ? (string)($in['file'] ?? '') : '';
        if (!lb_clean_name($project) || !in_array($project, lb_project_dirs(), true)) {
            lb_out(['error' => "Unknown DSO folder: $project"], 404);
        }
        lb_out(['deleted' => lb_delete_fav($project, $session, $file)]);

    case 'rate':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') lb_out(['error' => 'POST required'], 405);
        $in = json_decode(file_get_contents('php://input'), true);
        if (!is_array($in)) lb_out(['error' => 'Bad JSON'], 400);
        $project = (string)($in['project'] ?? '');
        $session = (string)($in['session'] ?? '');
        $file    = (string)($in['file'] ?? '');
        if (!lb_image_source($project, $session, $file)) lb_out(['error' => 'Image not found'], 404);
        $rating = $in['rating'] ?? null;
        if ($rating !== null) {
            $rating = (int)$rating;
            if ($rating < 1 || $rating > 5) lb_out(['error' => 'Rating must be 1-5'], 400);
        }
        $note = mb_substr(trim((string)($in['note'] ?? '')), 0, 2000);
        $db = get_db();
        $files = [$file];
        try {
            lb_save_rating($db, $project, $session, $file, $rating, $note);
            if (!empty($in['together'])) {
                foreach (lb_rating_group($project, $session, $file) as $f) {
                    if (strcasecmp($f, $file) === 0) continue;
                    lb_save_rating_keep_note($db, $project, $session, $f, $rating);
                    $files[] = $f;
                }
            }
        } catch (Throwable $e) {
            if (lb_is_missing_table($e)) {
                lb_out(['error' => 'Run dsodb/migrations/migrate_add_image_ratings.py first'], 500);
            }
            throw $e;
        }
        lb_out(['ok' => true, 'rating' => $rating, 'note' => $note, 'files' => $files]);

    default:
        lb_out(['error' => 'Unknown action'], 400);
    }
} catch (Throwable $e) {
    lb_out(['error' => $e->getMessage()], 500);
}
