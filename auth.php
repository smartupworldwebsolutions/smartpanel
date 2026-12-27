<?php
// Dual-mode Auth, Host guard & CSRF guard for SmartPanel.
// - Local WSL mode (PANEL_MODE=local): no login, but EVERY request must use an
//   allowed Host (blocks DNS-rebinding / tunnels) and every POST must carry the
//   CSRF token (blocks drive-by attacks from other websites open in the browser).
// - Server mode (PANEL_MODE=server): login + CSRF; Host allowlist only if PANEL_HOSTS is set.
// Extra hosts: PANEL_HOSTS="panel.example.com,10.0.0.5:8090" (comma-separated).

// Show times the way the machine's clock does (PHP uses UTC when php.ini says nothing)
if (!get_cfg_var('date.timezone')) { // ini_get() answers "UTC" even when nothing is set
    $tz = (string)getenv('TZ') ?: trim((string)@file_get_contents('/etc/timezone')) ?: preg_replace('#^.*/zoneinfo/#', '', (string)@readlink('/etc/localtime'));
    if ($tz && in_array($tz, timezone_identifiers_list(DateTimeZone::ALL_WITH_BC), true)) date_default_timezone_set($tz);
    unset($tz);
}

function panel_mode(): string {
    $env = getenv('PANEL_MODE');
    if ($env === 'local' || $env === 'server') {
        return $env;
    }
    // Same rule as scripts/panel_env.py: only WSL is "local" (no login). Anything else is treated
    // as a real server, so a wrong guess can never open the panel without a login.
    static $mode = null;
    return $mode ??= preg_match('/microsoft|wsl/i', (string)@file_get_contents('/proc/sys/kernel/osrelease')) ? 'local' : 'server';
}

function panel_base_dir(): string {
    $env = getenv('PANEL_BASE_DIR');
    if ($env && is_dir($env)) {
        return rtrim($env, '/');
    }
    return is_dir('/mnt/wsl-sites') ? '/mnt/wsl-sites' : '/var/www';
}

function panel_config_dir(): string {
    $dir = __DIR__ . '/config';
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    return $dir;
}

function panel_auth_file(): string {
    return panel_config_dir() . '/auth.json';
}

function panel_session_start(): void {
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    session_name('wslpanel');
    session_set_cookie_params([
        'httponly' => true,
        'samesite' => 'Strict',
        'secure'   => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https',
    ]);
    @session_start();
}

// ---- Host allowlist -------------------------------------------------------
function panel_allowed_hosts(): array {
    $hosts = ['127.0.0.1:8090', 'localhost:8090', '[::1]:8090', 'panel.localhost', '127.0.0.1', 'localhost'];
    foreach (explode(',', (string)getenv('PANEL_HOSTS')) as $h) {
        $h = strtolower(trim($h));
        if ($h !== '') $hosts[] = $h;
    }
    return $hosts;
}

function panel_host_ok(string $host): bool {
    $host = strtolower(trim($host));
    if ($host === '') return false;
    if (panel_mode() === 'server' && trim((string)getenv('PANEL_HOSTS')) === '') {
        return true; // server mode without an explicit list: login + CSRF protect it
    }
    return in_array($host, panel_allowed_hosts(), true);
}

// ---- CSRF -----------------------------------------------------------------
function panel_csrf_key(): string {
    static $key = null;
    if ($key !== null) return $key;
    $file = panel_config_dir() . '/csrf.key';
    if (!is_file($file) || filesize($file) < 32) {
        if (!@file_put_contents($file, bin2hex(random_bytes(32)), LOCK_EX)) {
            $file = rtrim(sys_get_temp_dir(), '/') . '/wsl-panel-csrf-' . getmyuid() . '.key';
            if (!is_file($file) || filesize($file) < 32) {
                @file_put_contents($file, bin2hex(random_bytes(32)), LOCK_EX);
            }
        }
        @chmod($file, 0600);
    }
    $key = trim((string)@file_get_contents($file));
    if (strlen($key) < 32) {
        $key = hash('sha256', __FILE__ . php_uname() . getmyuid()); // last resort, still secret to other origins
    }
    return $key;
}

function panel_csrf_token(): string {
    // Local mode: one stable token per install (no session needed).
    // Server mode: token is bound to the login session.
    $scope = 'local';
    if (panel_mode() === 'server') {
        panel_session_start();
        $scope = session_id() ?: 'nosession';
    }
    return hash_hmac('sha256', 'csrf|' . $scope, panel_csrf_key());
}

function panel_verify_csrf(string $token): bool {
    return $token !== '' && hash_equals(panel_csrf_token(), $token);
}

// Call at the top of every entry point (index.php, api.php, router.php).
function panel_guard_request(bool $json = false, bool $checkCsrf = true): void {
    $fail = function (int $code, string $msg) use ($json): void {
        http_response_code($code);
        if ($json) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'error' => $msg]);
        } else {
            header('Content-Type: text/plain; charset=utf-8');
            echo $msg . "\n";
        }
        exit;
    };

    if (!panel_host_ok((string)($_SERVER['HTTP_HOST'] ?? ''))) {
        $fail(403, 'Blocked: this panel only answers on ' . implode(', ', panel_allowed_hosts())
            . '. Add your host to PANEL_HOSTS if this is intended.');
    }

    $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if (!$checkCsrf || in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
        return;
    }

    $origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
    if ($origin !== '' && $origin !== 'null') {
        $oHost = (string)parse_url($origin, PHP_URL_HOST);
        $oPort = parse_url($origin, PHP_URL_PORT);
        $oFull = strtolower($oHost . ($oPort ? ':' . $oPort : ''));
        $self  = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
        if ($oFull !== $self && !panel_host_ok($oFull)) {
            $fail(403, 'Blocked: cross-site request from ' . $origin);
        }
    }

    $token = (string)($_POST['_csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
    if (!panel_verify_csrf($token)) {
        $hint = empty($_POST) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0
            ? ' (the upload was probably larger than post_max_size)'
            : ' (reload the page and try again)';
        $fail(403, 'Blocked: missing or wrong security token' . $hint . '.');
    }
}

// Small JS block that stamps the token on every POST form and every non-GET fetch().
function panel_csrf_head(): string {
    $t = htmlspecialchars(panel_csrf_token(), ENT_QUOTES);
    return '<meta name="csrf-token" content="' . $t . '">' . "\n"
        . '<script>(function(){var t=document.querySelector(\'meta[name="csrf-token"]\').content;'
        . 'function stamp(){document.querySelectorAll(\'form\').forEach(function(f){'
        . 'if((f.getAttribute("method")||"get").toLowerCase()!=="post")return;'
        . 'var i=f.querySelector(\'input[name="_csrf"]\');'
        . 'if(!i){i=document.createElement("input");i.type="hidden";i.name="_csrf";f.appendChild(i);}i.value=t;});}'
        . 'var of=window.fetch;window.fetch=function(input,init){init=init||{};'
        . 'var m=String(init.method||(input&&input.method)||"GET").toUpperCase();'
        . 'if(m!=="GET"&&m!=="HEAD"){var h=new Headers(init.headers||{});h.set("X-CSRF-Token",t);init.headers=h;'
        . 'if(init.body instanceof FormData&&!init.body.has("_csrf"))init.body.append("_csrf",t);}'
        . 'return of.call(this,input,init).then(function(r){if(r.status===401&&r.url.indexOf(location.origin)===0)location.reload();return r;});};'
        . 'document.addEventListener("submit",stamp,true);'
        . 'document.addEventListener("DOMContentLoaded",function(){stamp();'
        . 'new MutationObserver(stamp).observe(document.body,{childList:true,subtree:true});});})();</script>' . "\n";
}

// ---- Login (server mode only) ----------------------------------------------
// Without this code the first visitor of a new server could make himself the admin.
function panel_setup_code(): string {
    $file = panel_config_dir() . '/setup-code.txt';
    if (!is_file($file)) {
        file_put_contents($file, strtoupper(bin2hex(random_bytes(5))) . "\n");
        @chmod($file, 0600);
    }
    return trim((string)file_get_contents($file));
}

function panel_visitor(): string {
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    if (in_array($ip, ['127.0.0.1', '::1'], true) && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $list = explode(',', (string)$_SERVER['HTTP_X_FORWARDED_FOR']);
        $ip = trim((string)end($list)); // the last one is written by our own Caddy
    }
    return $ip;
}

function panel_login_tries(?string $add = null): array {
    $h = fopen(panel_config_dir() . '/login-tries.json', 'c+');
    flock($h, LOCK_EX);
    $all = array_values(array_filter((array)json_decode((string)stream_get_contents($h), true), fn($t) => ($t[0] ?? 0) > time() - 600));
    if ($add !== null) $all[] = [time(), $add];
    ftruncate($h, 0);
    rewind($h);
    fwrite($h, json_encode(array_slice($all, -200)));
    fclose($h);
    return $all;
}

function panel_login_failed(): void {
    panel_login_tries(panel_visitor());
}

function panel_login_blocked(): bool {
    $all = panel_login_tries();
    return count($all) >= 30 || count(array_filter($all, fn($t) => $t[1] === panel_visitor())) >= 5;
}

function panel_is_authenticated(): bool {
    if (panel_mode() === 'local') {
        return true;
    }
    panel_session_start();
    return !empty($_SESSION['panel_user']);
}

function panel_require_auth(bool $json = false): void {
    if (panel_mode() === 'local') {
        return;
    }
    panel_session_start();

    if (isset($_GET['logout'])) {
        $_SESSION = [];
        session_destroy();
        header('Location: /');
        exit;
    }

    if (!empty($_SESSION['panel_user'])) {
        return;
    }

    if ($json) {
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => 'Unauthorized']);
        exit;
    }

    $authFile = panel_auth_file();
    $isSetup = !is_file($authFile);
    $error = '';

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['panel_auth_action'])) {
        $action = $_POST['panel_auth_action'];
        $user = trim((string)($_POST['username'] ?? ''));
        $pass = (string)($_POST['password'] ?? '');

        // Max 5 failed tries per 10 minutes per visitor address, 30 in total. Kept in a file: a limit
        // in the session is useless, because an attacker simply starts a new session.
        if (panel_login_blocked()) {
            $error = 'Too many failed attempts. Wait 10 minutes.';
        } elseif ($action === 'setup' && $isSetup) {
            if (!hash_equals(panel_setup_code(), strtoupper(trim((string)($_POST['setup_code'] ?? ''))))) {
                panel_login_failed();
                $error = 'The setup code is wrong.';
            } elseif (strlen($user) < 3 || strlen($pass) < 8) {
                $error = 'Username must be at least 3 chars and password at least 8 chars.';
            } else {
                $algo = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT;
                $data = [
                    'username' => $user,
                    'hash'     => password_hash($pass, $algo),
                    'created'  => gmdate('c'),
                ];
                file_put_contents($authFile, json_encode($data, JSON_PRETTY_PRINT));
                @chmod($authFile, 0600);
                @unlink(panel_config_dir() . '/setup-code.txt');
                session_regenerate_id(true);
                $_SESSION['panel_user'] = $user;
                header('Location: /');
                exit;
            }
        } elseif ($action === 'login' && !$isSetup) {
            $data = json_decode((string)file_get_contents($authFile), true) ?: [];
            if (hash_equals((string)($data['username'] ?? ''), $user) && password_verify($pass, (string)($data['hash'] ?? ''))) {
                session_regenerate_id(true);
                $_SESSION['panel_user'] = $user;
                header('Location: /');
                exit;
            }
            panel_login_failed();
            usleep(400000);
            $error = 'Invalid username or password.';
        }
    }

    if ($isSetup) panel_setup_code();
    $title = $isSetup ? 'Initial Admin Setup' : 'Panel Login';
    $btn = $isSetup ? 'Create Admin Account' : 'Sign In';
    $actionName = $isSetup ? 'setup' : 'login';
    http_response_code(401);
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>' . htmlspecialchars($title) . '</title>'
        . '<style>body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;background:#0f172a;color:#e2e8f0;font-family:system-ui,sans-serif}'
        . '.card{width:100%;max-width:360px;background:#1e293b;border:1px solid #334155;border-radius:12px;padding:28px;box-shadow:0 20px 40px rgba(0,0,0,.4)}'
        . 'h1{margin:0 0 6px;font-size:20px}p{margin:0 0 18px;color:#94a3b8;font-size:13px}'
        . 'label{display:block;font-size:12px;color:#cbd5e1;margin-bottom:6px}'
        . 'input{width:100%;box-sizing:border-box;padding:10px 12px;margin-bottom:14px;border-radius:8px;border:1px solid #334155;background:#0f172a;color:#f8fafc;font-size:14px}'
        . 'button{width:100%;padding:10px 14px;border:0;border-radius:8px;background:#3b82f6;color:#fff;font-weight:600;font-size:14px;cursor:pointer}'
        . '.err{background:#7f1d1d;color:#fecaca;padding:8px 10px;border-radius:6px;font-size:13px;margin-bottom:14px}</style></head><body>'
        . '<form class="card" method="post">'
        . '<h1>' . htmlspecialchars($title) . '</h1>'
        . '<p>' . ($isSetup ? 'Set your administrator credentials for server mode.' : 'Authenticate to manage this server.') . '</p>'
        . ($error ? '<div class="err">' . htmlspecialchars($error) . '</div>' : '')
        . '<input type="hidden" name="panel_auth_action" value="' . $actionName . '">'
        . '<input type="hidden" name="_csrf" value="' . htmlspecialchars(panel_csrf_token(), ENT_QUOTES) . '">'
        . ($isSetup ? '<label>Setup code (on the server, run: cat ' . htmlspecialchars(panel_config_dir()) . '/setup-code.txt)</label><input name="setup_code" required autocomplete="off">' : '')
        . '<label>Username</label><input name="username" required autocomplete="username">'
        . '<label>Password</label><input name="password" type="password" required autocomplete="' . ($isSetup ? 'new-password' : 'current-password') . '">'
        . '<button type="submit">' . htmlspecialchars($btn) . '</button>'
        . '</form><p style="position:fixed;bottom:14px;left:0;right:0;text-align:center;margin:0">Developed by <a href="https://smartupworld.com/" target="_blank" rel="noopener" style="color:#94a3b8">SmartUp World</a></p></body></html>';
    exit;
}

// ---- Shared helpers for modules -------------------------------------------
// Starts a long task in the background. The page follows it through /api.php?mode=job&id=...
function panel_job_start(string $script, array $input, ?string $id = null): array {
    $dir = panel_config_dir() . '/jobs';
    if (!is_dir($dir) && !@mkdir($dir, 0700, true)) {
        return ['notice' => "Error: cannot write in {$dir}."];
    }
    $id ??= bin2hex(random_bytes(12));
    $file = "{$dir}/{$id}.json";
    file_put_contents($file, json_encode(['state' => 'waiting', 'steps' => [], 'input' => $input]));
    @chmod($file, 0600);
    shell_exec('PANEL_MODE=' . panel_mode() . ' PANEL_BASE_DIR=' . escapeshellarg(panel_base_dir())
        . ' setsid python3 ' . escapeshellarg(__DIR__ . '/scripts/' . $script) . ' ' . escapeshellarg($file)
        . ' >>' . escapeshellarg("{$dir}/errors.txt") . ' 2>&1 < /dev/null &');
    return ['notice' => 'Working on it...', 'job' => $id];
}

// State of many services with ONE systemctl call: ['x.service' => ['active'=>, 'boot'=>, 'desc'=>]].
function panel_units(array $units): array {
    if (!$units) return [];
    $raw = (string)shell_exec('systemctl show -p Id,LoadState,ActiveState,UnitFileState,Description '
        . implode(' ', array_map('escapeshellarg', $units)) . ' 2>/dev/null');
    $out = [];
    foreach (preg_split('/\n\s*\n/', trim($raw)) ?: [] as $block) {
        $v = [];
        foreach (explode("\n", $block) as $ln) {
            [$k, $x] = array_pad(explode('=', $ln, 2), 2, '');
            $v[$k] = $x;
        }
        if (!empty($v['Id']) && ($v['LoadState'] ?? '') !== 'not-found') {
            $out[$v['Id']] = ['active' => ($v['ActiveState'] ?? '') === 'active', 'boot' => ($v['UnitFileState'] ?? '') === 'enabled',
                'desc' => ($v['Description'] ?? '') ?: $v['Id']];
        }
    }
    return $out;
}

// Result of a slow command without waiting: shows the last known answer and refreshes it in the background.
function panel_cached_cmd(string $key, string $cmd, int $ttl = 600): string {
    $dir = panel_config_dir() . '/cache';
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    $file = $dir . '/' . md5($key);
    clearstatcache(true, $file);
    $has = is_file($file);
    if (!$has || time() - filemtime($file) > $ttl) {
        touch($file); // the next page view does not start a second one
        $f = escapeshellarg($file);
        shell_exec("({ {$cmd} ; } >{$f}.new 2>/dev/null; mv {$f}.new {$f}) >/dev/null 2>&1 &");
    }
    return $has ? trim((string)file_get_contents($file)) : '...';
}

function panel_dir_size(string $path): string {
    return panel_cached_cmd("size:{$path}", 'nice -n 19 du -sh ' . escapeshellarg($path) . ' | cut -f1') ?: '...';
}

// Registered sites by folder name, from sites.json (kept up to date by scripts/sites_sync.py).
function panel_sites(): array {
    $file = panel_base_dir() . '/sites.json';
    $out = [];
    foreach ((array)(is_file($file) ? json_decode((string)file_get_contents($file), true) : []) as $s) {
        if (is_array($s)) $out[basename((string)($s['path'] ?? $s['name'] ?? ''))] = $s;
    }
    return $out;
}

// Runs scripts/sites_sync.py ('' = everything, or start/stop + folder) and returns its text.
// Name, theme and colour of the panel (Settings > Look). 'light' turns the finished dark page around
// with one CSS filter, so every module and every new page works in it without extra code.
function panel_look(): array {
    $d = json_decode((string)@file_get_contents(panel_config_dir() . '/look.json'), true);
    return (is_array($d) ? $d : []) + ['name' => '', 'theme' => 'dark', 'accent' => '#38bdf8', 'size' => 'normal', 'start' => 'home', 'hide' => []];
}

function panel_look_css(): string {
    $l = panel_look();
    $css = ':root{--accent:' . $l['accent'] . '}';
    if ($l['theme'] === 'black') $css .= ':root{--bg:#000;--sidebar:#0a0a0a;--card:#161616;--border:#2e2e2e}';
    // the filter also turns the chosen colour, so it gets the colour that becomes the chosen one
    [$r, $g, $b] = array_map('hexdec', str_split(substr($l['accent'], 1), 2));
    $y = 2 * (.213 * $r + .715 * $g + .072 * $b);
    $turned = vsprintf('#%02x%02x%02x', array_map(fn($c) => 255 - (int)max(0, min(255, round($y - $c))), [$r, $g, $b]));
    $f = 'filter:invert(1) hue-rotate(180deg)';
    $light = ':root{--accent:' . $turned . ';--bg:#0d0b08;--sidebar:#030302;--card:#000;--border:#2b2620;--muted:#a8a29a}html{' . $f . ';background:#fff}'
        . 'dialog,img,video,iframe,canvas,.ap-ic,input[type=color]{' . $f . '}dialog img,dialog canvas{filter:none}';
    if ($l['theme'] === 'light') $css .= $light;
    if ($l['theme'] === 'auto') $css .= '@media(prefers-color-scheme:light){' . $light . '}';
    if ($l['size'] !== 'normal') $css .= 'body{zoom:' . ($l['size'] === 'small' ? '.9' : '1.12') . '}.sidebar{height:calc(100vh / ' . ($l['size'] === 'small' ? '.9' : '1.12') . ')}';
    return '<style>' . $css . '</style>';
}

function panel_php_default(): string {
    return preg_match('/(\d+\.\d+)$/', (string)realpath('/usr/bin/php'), $m) ? $m[1] : PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
}

// Versions a website can use, newest first (same rule as scripts/panel_env.py).
function panel_php_installed(): array {
    $out = [];
    foreach (glob('/usr/bin/php[0-9].[0-9]') ?: [] as $b) {
        $v = substr(basename($b), 3);
        if (panel_mode() === 'local' || is_dir("/etc/php/{$v}/fpm/pool.d")) $out[] = $v;
    }
    rsort($out, SORT_NATURAL);
    return $out ?: [panel_php_default()];
}

// Version a registered site gets now.
function panel_php_of(array $site): string {
    $v = (string)($site['php'] ?? '');
    return in_array($v, panel_php_installed(), true) ? $v : panel_php_default();
}

function panel_sites_sync(string $cmd = '', string $name = '', string $more = ''): string {
    $run = 'PANEL_MODE=' . panel_mode() . ' PANEL_BASE_DIR=' . escapeshellarg(panel_base_dir())
        . ' python3 ' . escapeshellarg(__DIR__ . '/scripts/sites_sync.py')
        . ($cmd !== '' ? ' ' . escapeshellarg($cmd) . ($name !== '' ? ' ' . escapeshellarg($name) : '') . ($more !== '' ? ' ' . escapeshellarg($more) : '') : '');
    $lines = [];
    $code = 0;
    exec($run . ' 2>&1 < /dev/null', $lines, $code);
    return ($code === 0 ? '' : "Error: some steps failed\n") . trim(implode("\n", $lines));
}

// The one place that knows where the database tool lives. Uses the direct port, so the
// link works even when Caddy (the .localhost addresses) is down or not set up.
function panel_db_url(string $db = ''): string {
    if (panel_mode() === 'server') {
        // 127.0.0.1 would be the visitor's own PC there: use Adminer behind the panel login
        return '/adminer.php' . ($db !== '' ? '?server=localhost&db=' . rawurlencode($db) : '');
    }
    return 'http://127.0.0.1:8091/' . ($db !== '' ? 'index.php?route=/database/structure&db=' . rawurlencode($db) : '');
}

// Safe single folder name inside base dir: letters, digits, . _ - ; never starts with a dot.
function panel_safe_name(string $name): string {
    $name = preg_replace('/[^a-zA-Z0-9._-]/', '', $name);
    return ltrim((string)$name, '.');
}

// Ports already taken: sites.json, Caddyfile and anything listening right now.
function panel_used_ports(string $baseDir): array {
    $used = [8080, 8090, 8091];
    $sj = rtrim($baseDir, '/') . '/sites.json';
    if (is_file($sj)) {
        foreach ((array)(json_decode((string)file_get_contents($sj), true) ?: []) as $s) {
            if (!empty($s['port'])) $used[] = (int)$s['port'];
        }
    }
    $cf = rtrim($baseDir, '/') . '/Caddyfile';
    if (is_file($cf) && preg_match_all('/127\.0\.0\.1:(\d{2,5})/', (string)file_get_contents($cf), $m)) {
        foreach ($m[1] as $p) $used[] = (int)$p;
    }
    $ss = (string)shell_exec('ss -tlnH 2>/dev/null');
    if (preg_match_all('/:(\d{2,5})\s/', $ss, $m)) {
        foreach ($m[1] as $p) $used[] = (int)$p;
    }
    return array_values(array_unique($used));
}

function panel_next_free_port(string $baseDir, int $start = 8084): int {
    $used = panel_used_ports($baseDir);
    $port = $start;
    while (in_array($port, $used, true) && $port < 65000) {
        $port++;
    }
    return $port;
}
