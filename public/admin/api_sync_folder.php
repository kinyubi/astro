<?php
// ============================================================
// api_sync_folder.php  —  Sync Folder button (one DSO)
//
// POST { "DSOKey": "IC1805" }
//      [ "ProjectID": n ]                      only that Project's folder
//      [ "sessionDirHints": { base: session } ] for images with no session
//      [ "delete": true ]                       also delete rows whose _full is gone
//
// The work is gallery_sync_dso() in gallery_sync.php (shared with Sync All
// and scripts/sync_gallery.php). Rows whose _full has gone from
// public/images/full come back in toDelete and are only deleted when the
// request says "delete": true -- the admin asks first.
//
// Publishes first (Carl, 3 Dec 2026): the sync only sees the website's
// images/full, so a render in MyWorks that was never published used to be
// invisible to it. publish_images.cmd <project folder> -a --no-sync runs for
// each of the DSO's Project folders (or just the ProjectID one), then the
// sync runs here so its report shows what was added. A publish error is
// shown but doesn't stop the sync of what's already on the website.
//
// Response: gallery_sync_dso()'s result (inserted, updated, toDelete,
// deleted, needs_session_dir, misnamed, duplicatesRemoved, staleProjects,
// favWithoutFull, fullWithoutFav, thumbs, mode, projectFolder), plus
// publish: [{folder, ok, output}] and publishWrote (anything written,
// renamed or removed).
// ============================================================

require_once __DIR__ . '/auth_api.php';
require_once __DIR__ . '/gallery_sync.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'POST required']);
    exit;
}

// Needs WORKS_ROOT (myWorks on disk); on the VPS it isn't reachable, so
// refuse (localOnly tells the admin UI to show its "run locally" dialog).
if (!gs_works_root_available()) {
    http_response_code(409);
    echo json_encode([
        'error'     => 'Sync Folder is available only when the admin panel is run locally.',
        'localOnly' => true,
    ]);
    exit;
}

$body    = json_decode(file_get_contents('php://input'), true) ?: [];
$dso_key = trim($body['DSOKey'] ?? '');
if ($dso_key === '') {
    http_response_code(400);
    echo json_encode(['error' => 'DSOKey required']);
    exit;
}

const SF_PUBLISH_CMD = 'C:\\Astronomy\\Apps\\pythonScripts\\publish_images.cmd';

/** publish_images for the DSO's Project folders that have session folders. */
function sf_publish(PDO $db, string $dso_key, $project_id): array {
    $stmt = $db->prepare('SELECT ProjectID AS "ProjectID", ProjectFolder AS "ProjectFolder" FROM Projects WHERE DSOKey = ? ORDER BY ProjectID');
    $stmt->execute([$dso_key]);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $p) {
        if ($project_id && (int)$p['ProjectID'] !== (int)$project_id) continue;
        $folder = (string)$p['ProjectFolder'];
        if ($folder === '' || preg_match('/["%!&^|<>]/', $folder)) continue;
        $path = WORKS_ROOT . DIRECTORY_SEPARATOR . $folder;
        if (!is_dir($path)) continue;            // the sync reports missing folders
        $has_session = false;
        foreach (scandir($path) as $s) {
            if (preg_match('/^\d{8}/', $s) && is_dir($path . DIRECTORY_SEPARATOR . $s)) { $has_session = true; break; }
        }
        if (!$has_session) continue;
        if (!is_file(SF_PUBLISH_CMD)) {
            $out[] = ['folder' => $folder, 'ok' => false, 'output' => SF_PUBLISH_CMD . ' not found'];
            continue;
        }
        $proc = proc_open('"' . SF_PUBLISH_CMD . '" "' . $path . '" -a --no-sync',
                          [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
        if (!is_resource($proc)) {
            $out[] = ['folder' => $folder, 'ok' => false, 'output' => 'Could not start publish_images'];
            continue;
        }
        fclose($pipes[0]);
        $text = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $code = proc_close($proc);
        if (!mb_check_encoding($text, 'UTF-8')) $text = mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
        $out[] = ['folder' => $folder, 'ok' => $code === 0, 'output' => trim($text)];
    }
    return $out;
}

try {
    $db = get_db();
    $publish = [];
    if (!gs_uses_solar_pipeline($dso_key)) {
        @set_time_limit(0);
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();   // don't hold up the page's other requests
        putenv('PYTHONIOENCODING=utf-8');
        $publish = sf_publish($db, $dso_key, $body['ProjectID'] ?? null);
    }
    $result = gallery_sync_dso($db, $dso_key, [
        'apply'      => true,
        'delete'     => !empty($body['delete']),
        'project_id' => $body['ProjectID'] ?? null,
        'hints'      => $body['sessionDirHints'] ?? [],
    ]);
    $result['publish'] = $publish;
    $result['publishWrote'] = (bool)array_filter($publish,
        fn($p) => !$p['ok'] || !preg_match('/^Nothing to do\b/m', $p['output']));
    echo json_encode($result);
} catch (GallerySyncError $e) {
    http_response_code(400);
    echo json_encode(['error' => $e->getMessage()]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['error' => $e->getMessage()]);
}
