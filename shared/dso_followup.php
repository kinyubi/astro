<?php
// ============================================================
// shared/dso_followup.php -- run a new DSO's checks in the background
//
//     df_start(['NGC2403']);
//
// Starts pythonscripts/dso_followup.py with the project's venv Python,
// detached, so the web request never waits: Telescopius data (if missing),
// Catalog IDs, size, Object Type and constellation -- each applying only
// what it's sure of. Called when a DSO is added (admin/api_quickadd.php, and
// Create DSO in admin/api_save.php). Output goes to cache/dso_followup.log
// (kept to the last ~200 KB).
// ============================================================

require_once __DIR__ . '/visibility_refresh.php';   // vr_python()

function df_start(array $keys): bool
{
    $keys = array_values(array_unique(array_filter(array_map(
        fn($k) => strtoupper(trim((string) $k)), $keys))));
    // Keys go on a command line: allow only what DSO keys use.
    $keys = array_values(array_filter($keys, fn($k) => preg_match('/^[A-Z0-9][A-Z0-9 _+.\-]*$/', $k)));
    if (!$keys) return false;

    $root   = dirname(__DIR__);
    $script = $root . DIRECTORY_SEPARATOR . 'pythonscripts' . DIRECTORY_SEPARATOR . 'dso_followup.py';
    $logDir = $root . DIRECTORY_SEPARATOR . 'cache';
    $log    = $logDir . DIRECTORY_SEPARATOR . 'dso_followup.log';
    if (!is_dir($logDir)) @mkdir($logDir, 0775, true);
    if (is_file($log) && filesize($log) > 200000) {
        @file_put_contents($log, substr((string) file_get_contents($log), -100000), LOCK_EX);
    }
    $py = vr_python();
    if ($py === null || !is_file($script)) {
        @file_put_contents($log, '--- ' . date('Y-m-d H:i:s') . ' ' . implode(' ', $keys) . ': not started: '
            . ($py === null ? 'no venv Python' : 'no dso_followup.py') . "\n", FILE_APPEND | LOCK_EX);
        return false;
    }
    $argStr = implode(' ', array_map('escapeshellarg', $keys));
    if (PHP_OS_FAMILY === 'Windows') {
        $cmd = 'start "" /B "' . $py . '" "' . $script . '" ' . $argStr . ' >> "' . $log . '" 2>&1';
        $h = @popen($cmd, 'r');
        if ($h === false) return false;
        pclose($h);
        return true;
    }
    $cmd = 'nohup ' . escapeshellarg($py) . ' ' . escapeshellarg($script) . ' ' . $argStr
         . ' >> ' . escapeshellarg($log) . ' 2>&1 < /dev/null &';
    @exec($cmd, $out, $rc);
    return $rc === 0;
}
