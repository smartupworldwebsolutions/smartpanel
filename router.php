<?php
// Router for PHP's built-in server:  php -S 127.0.0.1:8090 -t <dir> <dir>/router.php
// Runs the Host/CSRF guard for EVERY request (adminer.php included) and refuses to
// serve private files (.git/, config/auth.json, csrf.key, scripts, docs, backups).
require_once __DIR__ . '/auth.php';

$path = rawurldecode((string)parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH));
$path = '/' . ltrim(str_replace('\\', '/', $path), '/');

$deny = [
    '#/\.#',                                   // any dotfile / dot-folder (.git, .env, .gitattributes)
    '#^/(config|scripts|modules)(/|$)#',       // private folders (modules are loaded by index.php only)
    '#\.(md|sh|py|ps1|json|key|log|bak|sql|gz|zip|tar|ini)$#i',
    '#^/(auth|router)\.php$#',
];
foreach ($deny as $rx) {
    if (preg_match($rx, $path)) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo "Not found\n";
        return true;
    }
}

if ($path === '/adminer.php') {
    // Adminer has its own CSRF tokens and DB login; we add the Host check + panel login.
    panel_guard_request(false, false);
    panel_require_auth();
    return false;
}

panel_guard_request(str_starts_with($path, '/api.php'));

return false; // let the built-in server serve the file / run the script
