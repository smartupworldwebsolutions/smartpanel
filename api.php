<?php
// Lightweight AJAX bridge: calls Python api.py (zero daemon) and returns JSON
require_once __DIR__ . '/auth.php';
panel_guard_request(true);
panel_require_auth(true);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$mode = $_GET['mode'] ?? 'stats';
if ($mode === 'job') {
    $id = (string)($_GET['id'] ?? '');
    $file = panel_config_dir() . "/jobs/{$id}.json";
    $job = preg_match('/^[a-f0-9]{24}$/', $id) && is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
    if (!is_array($job)) {
        echo json_encode(['ok' => false, 'error' => 'This job is not known any more.']);
        exit;
    }
    // The Python process died (restart, out of memory): do not let the window wait forever
    if (!in_array($job['state'], ['done', 'failed'], true) && time() - filemtime($file) > 7200) {
        $job['state'] = 'failed';
        $job['message'] = 'This took too long and was stopped.';
    }
    unset($job['input']);
    echo json_encode(['ok' => true] + $job);
    exit;
}
$allowed = ['stats', 'sysinfo', 'ports', 'procs', 'anomalies'];
if (!in_array($mode, $allowed, true)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Invalid mode']);
    exit;
}

$py = __DIR__ . '/api.py';
$out = shell_exec('python3 ' . escapeshellarg($py) . ' ' . escapeshellarg($mode) . ' 2>&1');
if (!$out) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'No output from api.py']);
    exit;
}
echo $out;