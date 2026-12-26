<?php

// --- Plesk-style WP Plugins / Themes AJAX drawer API ---
if (isset($_GET['sd_ajax'])) {
    header('Content-Type: application/json; charset=utf-8');
    $base = function_exists('panel_base_dir') ? panel_base_dir() : '/mnt/wsl-sites';
    $site = function_exists('panel_safe_name') ? panel_safe_name((string)($_GET['site'] ?? '')) : '';
    $path = rtrim($base, '/') . '/' . $site;
    if (!$site || !is_dir($path)) { echo json_encode(['ok'=>false,'error'=>'Site not found']); exit; }

    if (trim((string)shell_exec('command -v wp')) === '') {
        echo json_encode(['ok' => false, 'error' => 'The WordPress tool (wp-cli) is missing. Run scripts/apply.sh once.', 'items' => []]);
        exit;
    }
    // plugins must run under the PHP version of their site
    $own = (string)(panel_sites()[$site]['php'] ?? '');
    $bin = trim((string)shell_exec('command -v wp'));
    $wp = $own !== '' && in_array($own, panel_php_installed(), true) && str_contains((string)@file_get_contents($bin, false, null, 0, 60), 'php')
        ? '/usr/bin/php' . $own . ' ' . escapeshellarg($bin) : 'wp';
    $act = $_GET['sd_ajax'];
    if ($act === 'wp_plugins') {
        $cmd = $wp . ' --path=' . escapeshellarg($path) . ' plugin list --format=json --allow-root 2>/dev/null';
        $out = shell_exec($cmd);
        $data = json_decode($out ?: '[]', true);
        echo json_encode(['ok'=>is_array($data) && $data,'items'=>is_array($data)?$data:[],'error'=>$data ? '' : 'WordPress could not list them. Is the database running?']);
        exit;
    }
    if ($act === 'wp_themes') {
        $cmd = $wp . ' --path=' . escapeshellarg($path) . ' theme list --format=json --allow-root 2>/dev/null';
        $out = shell_exec($cmd);
        $data = json_decode($out ?: '[]', true);
        echo json_encode(['ok'=>is_array($data) && $data,'items'=>is_array($data)?$data:[],'error'=>$data ? '' : 'WordPress could not list them. Is the database running?']);
        exit;
    }
    if ($act === 'wp_plugin_toggle' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $slug = preg_replace('/[^a-zA-Z0-9._-]/', '', $_POST['slug'] ?? '');
        $state = ($_POST['state'] ?? '') === '1' ? 'activate' : 'deactivate';
        $cmd = $wp . ' --path=' . escapeshellarg($path) . ' plugin ' . $state . ' ' . escapeshellarg($slug) . ' --allow-root 2>&1';
        exec($cmd, $lines, $rc);
        echo json_encode(['ok'=>$rc === 0,'out'=>trim(implode("\n", $lines))]);
        exit;
    }
    if ($act === 'wp_plugin_delete' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $slug = preg_replace('/[^a-zA-Z0-9._-]/', '', $_POST['slug'] ?? '');
        $cmd = $wp . ' --path=' . escapeshellarg($path) . ' plugin delete ' . escapeshellarg($slug) . ' --allow-root 2>&1';
        exec($cmd, $lines, $rc);
        echo json_encode(['ok'=>$rc === 0,'out'=>trim(implode("\n", $lines))]);
        exit;
    }
    if ($act === 'wp_theme_activate' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $slug = preg_replace('/[^a-zA-Z0-9._-]/', '', $_POST['slug'] ?? '');
        $cmd = $wp . ' --path=' . escapeshellarg($path) . ' theme activate ' . escapeshellarg($slug) . ' --allow-root 2>&1';
        exec($cmd, $lines, $rc);
        echo json_encode(['ok'=>$rc === 0,'out'=>trim(implode("\n", $lines))]);
        exit;
    }
    echo json_encode(['ok'=>false,'error'=>'Unknown action']);
    exit;
}

// Module 30: Plesk-style Websites & Domains (Accordion Rows + Tabbed Drawer + WP Toolkit)
if (!function_exists('panel_base_dir')) {
    require_once dirname(__DIR__) . '/auth.php';
}

if (!function_exists('sites_discover')) {
    function sites_discover(string $baseDir): array {
        $skip = ['smartpanel', 'dashboard', 'phpmyadmin', 'lost+found', 'backups'];
        $sites = [];
        $reg = panel_sites();
        foreach (@scandir($baseDir) ?: [] as $name) {
            if ($name === '.' || $name === '..' || str_starts_with($name, '.')) continue;
            if (in_array($name, $skip, true)) continue;
            $path = rtrim($baseDir, '/') . '/' . $name;
            if (!is_dir($path)) continue;
            $isWp = is_file($path . '/wp-config.php') || is_file($path . '/wp-includes/version.php');
            $wpVer = '';
            if (is_file($path . '/wp-includes/version.php')) {
                $vc = (string)@file_get_contents($path . '/wp-includes/version.php');
                if (preg_match('/\$wp_version\s*=\s*[\'"]([^\'"]+)[\'"]/', $vc, $m)) $wpVer = $m[1];
            }
            $wpDebug = false;
            $wpCronOff = false;
            if (is_file($path . '/wp-config.php')) {
                $wc = (string)@file_get_contents($path . '/wp-config.php');
                $wpDebug = (bool)preg_match('/define\s*\(\s*[\'"]WP_DEBUG[\'"]\s*,\s*true\s*\)/i', $wc);
                $wpCronOff = (bool)preg_match('/define\s*\(\s*[\'"]DISABLE_WP_CRON[\'"]\s*,\s*true\s*\)/i', $wc);
            }
            $maint = is_file($path . '/.maintenance');
            $hasGit = is_dir($path . '/.git');
            $size = panel_dir_size($path);
            $sites[] = [
                'name'      => $name,
                'path'      => $path,
                'is_wp'     => $isWp,
                'wp_ver'    => $wpVer,
                'wp_debug'  => $wpDebug,
                'wp_cron_off' => $wpCronOff,
                'maint'     => $maint,
                'has_git'   => $hasGit,
                'size'      => $size ?: '?',
                'host'      => $reg[$name]['hosts'][0] ?? ($name . '.localhost'),
                'hosts'     => $reg[$name]['hosts'] ?? [],
                'port'      => (int)($reg[$name]['port'] ?? 0),
                'proxy'     => false,
                'reg'       => $reg[$name] ?? [],
                'on'        => ($reg[$name]['autostart'] ?? true) !== false,
            ];
        }
        foreach ($reg as $name => $r) {
            if (($r['type'] ?? '') !== 'proxy' || !empty($r['removed']) || empty($r['hosts'])) continue;
            $sites = array_values(array_filter($sites, fn($x) => $x['name'] !== $name));
            $sites[] = ['name' => $name, 'path' => 'app on port ' . (int)$r['port'], 'is_wp' => false, 'wp_ver' => '', 'wp_debug' => false,
                'wp_cron_off' => false, 'maint' => false, 'has_git' => false, 'size' => '-', 'host' => $r['hosts'][0],
                'hosts' => $r['hosts'], 'port' => (int)$r['port'], 'proxy' => true, 'on' => true, 'reg' => $r];
        }
        return $sites;
    }

    // The part of the Caddyfile that belongs to one address (blocks end with a } at the line start).
    function sites_caddy_block(string $baseDir, string $host): string {
        static $raw = null;
        $raw ??= (string)@file_get_contents(rtrim($baseDir, '/') . '/Caddyfile');
        return preg_match('/^(?:https?:\/\/)?' . preg_quote($host, '/') . ' \{.*?^\}/ms', $raw, $m) ? $m[0] : "No address set up for {$host} yet.";
    }

    function sites_set_wp_const(string $wpConfig, string $const, bool $val): bool {
        if (!is_file($wpConfig) || !is_writable($wpConfig)) return false;
        $src = (string)file_get_contents($wpConfig);
        $boolStr = $val ? 'true' : 'false';
        $rx = "/define\s*\(\s*['\"]" . preg_quote($const, '/') . "['\"]\s*,\s*(true|false)\s*\)\s*;/i";
        if (preg_match($rx, $src)) {
            $src = preg_replace($rx, "define( '{$const}', {$boolStr} );", $src, 1);
        } else {
            $line = "define( '{$const}', {$boolStr} );
";
            if (strpos($src, "/* That's all, stop editing!") !== false) {
                $src = str_replace("/* That's all, stop editing!", $line . "/* That's all, stop editing!", $src);
            } else {
                $src .= "
" . $line;
            }
        }
        return file_put_contents($wpConfig, $src) !== false;
    }
}

return [
    'id' => 'sites',
    'tabs' => ['websites'],
    'order' => 20,
    'actions' => [
        'site_php' => function ($p, $ctx) {
            $ini = array_filter(array_map('strval', array_filter((array)($p['ini'] ?? []), 'is_scalar')), fn($v) => $v !== '');
            return ['notice' => panel_sites_sync('php', panel_safe_name((string)($p['site'] ?? '')),
                (string)json_encode(['php' => (string)($p['php'] ?? ''), 'ini' => (object)$ini]))];
        },
        'site_setup'  => fn($p, $ctx) => ['notice' => panel_sites_sync('setup', panel_safe_name((string)($p['site'] ?? '')))],
        'site_remove' => fn($p, $ctx) => ['notice' => panel_sites_sync('remove', panel_safe_name((string)($p['site'] ?? '')))],
        'site_start'  => fn($p, $ctx) => ['notice' => panel_sites_sync('start', panel_safe_name((string)($p['site'] ?? '')))],
        'site_stop'   => fn($p, $ctx) => ['notice' => panel_sites_sync('stop', panel_safe_name((string)($p['site'] ?? '')))],
        'site_wp_toggle' => function ($p, $ctx) {
            $base = realpath(panel_base_dir()) ?: panel_base_dir();
            $name = panel_safe_name(basename((string)($p['site'] ?? '')));
            $path = rtrim($base, '/') . '/' . $name;
            if ($name === '' || !is_dir($path)) return ['notice' => "Site not found: {$name}"];
            $flag = (string)($p['flag'] ?? '');
            $val = !empty($p['val']);

            if ($flag === 'maint') {
                $mf = $path . '/.maintenance';
                if ($val) {
                    @file_put_contents($mf, "<?php \$upgrading = " . time() . "; ?>
");
                    return ['notice' => "Maintenance mode ENABLED for {$name}."];
                }
                @unlink($mf);
                return ['notice' => "Maintenance mode DISABLED for {$name}."];
            }
            if ($flag === 'debug') {
                $ok = sites_set_wp_const($path . '/wp-config.php', 'WP_DEBUG', $val);
                return ['notice' => $ok ? "WP_DEBUG set to " . ($val ? 'true' : 'false') . " for {$name}." : "Could not write wp-config.php for {$name}."];
            }
            if ($flag === 'cron') {
                $ok = sites_set_wp_const($path . '/wp-config.php', 'DISABLE_WP_CRON', $val);
                return ['notice' => $ok ? "DISABLE_WP_CRON set to " . ($val ? 'true' : 'false') . " for {$name}." : "Could not write wp-config.php for {$name}."];
            }
            return ['notice' => 'Unknown WordPress toggle.'];
        },
        'site_git_pull' => function ($p, $ctx) {
            $base = realpath(panel_base_dir()) ?: panel_base_dir();
            $name = panel_safe_name(basename((string)($p['site'] ?? '')));
            $path = rtrim($base, '/') . '/' . $name;
            if ($name === '' || !is_dir($path . '/.git')) return ['notice' => "No Git repository found in {$name}."];
            // --ff-only: never create surprise merge commits on a site folder
            $out = trim((string)shell_exec('git -C ' . escapeshellarg($path) . ' pull --ff-only 2>&1'));
            return ['notice' => "git pull ({$name}):
" . ($out ?: 'Already up to date.')];
        },
    ],
    'render' => function (): string {
        $baseDir = realpath(panel_base_dir()) ?: panel_base_dir();
        $sites = sites_discover($baseDir);
        $server = panel_mode() === 'server';

        $rows = '';
        foreach ($sites as $i => $s) {
            $id = 'sd-' . $i;
            $name = $s['name'];
            $host = $s['host'];
            $hasVhost = (bool)$s['hosts'];
            $vhostBlock = sites_caddy_block($baseDir, $host);
            $url = ($server ? 'https://' : 'http://') . $host;
            $hasSite = $s['proxy'] || $hasVhost || is_file($s['path'] . '/index.php') || is_file($s['path'] . '/index.html');
            if ($server && !$s['proxy']) {
                $running = $hasVhost && $s['on'];
            } else {
                $fp = $s['port'] && $hasVhost ? @fsockopen('127.0.0.1', $s['port'], $en, $es, 0.3) : false;
                $running = (bool)$fp;
                if ($fp) fclose($fp);
            }
            $state = $running ? 'Running' : ($hasVhost ? 'Stopped' : ($hasSite ? 'Not set up' : 'No website files'));
            $statusDot = '<span class="sd-dot' . ($running ? ' on' : '') . '"></span> ' . $state;
            $btn = fn($act, $text, $ask = '') => '<button name="action" value="' . $act . '"' . ($ask ? ' data-confirm="' . htmlspecialchars($ask) . '"' : '') . '>' . $text . '</button> ';
            $runBtn = '';
            if ($hasSite) {
                $runBtn = '<form method="post" class="a"><input type="hidden" name="site" value="' . htmlspecialchars($name) . '">'
                    . ($hasVhost
                        ? ($s['proxy'] ? '' : ($running ? $btn('site_stop', 'Stop') : $btn('site_start', 'Start')))
                            . $btn('site_remove', 'Remove address', "Take {$host} offline? The files and the database stay.")
                        : $btn('site_setup', 'Set up this site'))
                    . '</form>';
            }
            $initials = strtoupper(substr($name, 0, 2));
            $wpBadge = $s['is_wp'] ? '<span class="sd-pill wp">WP' . ($s['wp_ver'] ? ' ' . htmlspecialchars($s['wp_ver']) : '') . '</span>' : '<span class="sd-pill">App</span>';

            // ---- PHP of this site
            $phpNow = panel_php_of($s['reg']);
            $phpOwn = (string)($s['reg']['php'] ?? '');
            $phpTab = '<div style="padding:14px;color:#94a3b8">Press "Set up this site" first.</div>';
            if ($s['proxy']) {
                $phpTab = '<div style="padding:14px;color:#94a3b8">This app does not use PHP.</div>';
            } elseif ($hasVhost) {
                $o = fn(string $v, string $t, string $cur) => '<option value="' . htmlspecialchars($v) . '"' . ($v === $cur ? ' selected' : '') . '>' . htmlspecialchars($t) . '</option>';
                $vers = $o('', 'Default (PHP ' . panel_php_default() . ')', $phpOwn);
                foreach (panel_php_installed() as $v) $vers .= $o($v, 'PHP ' . $v, $phpOwn);
                $gone = $phpOwn !== '' && $phpOwn !== $phpNow ? '<p class="m" style="color:#fbbf24">PHP ' . htmlspecialchars($phpOwn) . ' is not installed any more, so the default is used.</p>' : '';
                $f = '';
                foreach ([
                    'memory_limit' => ['Memory limit', ['128M', '256M', '512M', '1G', '2G']],
                    'upload_max_filesize' => ['Largest upload', ['8M', '32M', '64M', '128M', '256M', '512M', '1G']],
                    'post_max_size' => ['Largest form (post_max_size)', ['16M', '64M', '128M', '256M', '512M', '1G']],
                    'max_execution_time' => ['Time limit (seconds)', ['30', '60', '120', '300', '600']],
                    'max_input_vars' => ['Form fields (max_input_vars)', ['1000', '3000', '5000', '10000']],
                    'display_errors' => ['Show PHP errors on the page', ['On', 'Off']],
                ] as $k => [$label, $list]) {
                    $cur = (string)($s['reg']['php_ini'][$k] ?? '');
                    if ($cur !== '' && !in_array($cur, $list, true)) $list[] = $cur;
                    $f .= '<label>' . $label . '<select name="ini[' . $k . ']">' . $o('', 'Default', $cur) . implode('', array_map(fn($v) => $o($v, $v, $cur), $list)) . '</select></label>';
                }
                $phpTab = '<div class="sd-box"><h4>PHP for ' . htmlspecialchars($name) . '</h4>' . $gone
                    . '<form method="post" class="sd-php"><input type="hidden" name="action" value="site_php"><input type="hidden" name="site" value="' . htmlspecialchars($name) . '">'
                    . '<label>PHP version<select name="php">' . $vers . '</select></label>' . $f
                    . '<div class="sd-php-go"><button type="submit">Save</button> <a href="?tab=php">Install another version</a></div></form>'
                    . '<p class="m">This changes only this website. "Default" follows the PHP Settings page. If the website stops working after the change, it is switched back automatically.</p></div>';
            }

            $wpTabContent = '';
            if ($s['is_wp']) {
                $maintOn = $s['maint'];
                $dbgOn = $s['wp_debug'];
                $cronOff = $s['wp_cron_off'];
                $wpTabContent = '<div class="sd-wp-bar">'
                    . '<a href="?tab=files&fm_dir=' . urlencode($name) . '">&#128193; Files</a>'
                    . '<a href="#" onclick="sdOpenWpDrawer(\'' . htmlspecialchars($name) . '\',\'plugins\');return false">&#129513; Plugins</a>'
                    . '<a href="#" onclick="sdOpenWpDrawer(\'' . htmlspecialchars($name) . '\',\'themes\');return false">&#127912; Themes</a>'
                    . '<a href="' . htmlspecialchars(panel_db_url()) . '" target="_blank">&#128451; Database</a>'
                    . '<a href="?tab=logs&log=wsl-site@' . urlencode($name) . '.service">&#128220; Logs</a>'
                    . '<a href="#" onclick="sdPhp(\'' . $id . '\');return false">&#9881; PHP ' . $phpNow . '</a>'
                    . '</div>'
                    . '<div class="sd-wp-cols">'
                    . '<div class="sd-box"><h4>Updates &amp; Status</h4>'
                    . '<div class="sd-kv"><span>WordPress</span><strong>' . htmlspecialchars($s['wp_ver'] ?: 'Detected') . '</strong></div>'
                    . '<div class="sd-kv"><span>Document Root</span><code>' . htmlspecialchars($s['path']) . '</code></div>'
                    . '<div class="sd-kv"><span>URL</span><a href="' . htmlspecialchars($url) . '" target="_blank">' . htmlspecialchars($url) . '</a></div>'
                    . '</div>'
                    . '<div class="sd-box"><h4>Tools</h4>'
                    . '<form method="post" class="sd-tog-row"><input type="hidden" name="action" value="site_wp_toggle"><input type="hidden" name="site" value="' . htmlspecialchars($name) . '"><input type="hidden" name="flag" value="debug"><input type="hidden" name="val" value="' . ($dbgOn ? '0' : '1') . '"><span>Debugging (WP_DEBUG)</span><button type="submit" class="sd-sw ' . ($dbgOn ? 'on' : '') . '"></button></form>'
                    . '<form method="post" class="sd-tog-row"><input type="hidden" name="action" value="site_wp_toggle"><input type="hidden" name="site" value="' . htmlspecialchars($name) . '"><input type="hidden" name="flag" value="maint"><input type="hidden" name="val" value="' . ($maintOn ? '0' : '1') . '"><span>Maintenance mode</span><button type="submit" class="sd-sw ' . ($maintOn ? 'on' : '') . '"></button></form>'
                    . '<form method="post" class="sd-tog-row"><input type="hidden" name="action" value="site_wp_toggle"><input type="hidden" name="site" value="' . htmlspecialchars($name) . '"><input type="hidden" name="flag" value="cron"><input type="hidden" name="val" value="' . ($cronOff ? '0' : '1') . '"><span>Disable wp-cron.php</span><button type="submit" class="sd-sw ' . ($cronOff ? 'on' : '') . '"></button></form>'
                    . '</div></div>';
            } else {
                $wpTabContent = '<div style="padding:14px;color:#94a3b8">No WordPress installation detected in <code>' . htmlspecialchars($name) . '</code>.</div>';
            }

            $gitBtn = $s['has_git']
                ? '<form method="post" style="margin:0"><input type="hidden" name="action" value="site_git_pull"><input type="hidden" name="site" value="' . htmlspecialchars($name) . '"><button type="submit" class="sd-tile">&#128260; <strong>Git Pull</strong><small>Update repo</small></button></form>'
                : '';

            $rows .= '<div class="sd-item" data-domain="' . htmlspecialchars(strtolower($name)) . '">'
                . '<div class="sd-row" onclick="sdToggle(\'' . $id . '\')">'
                . '<span class="sd-caret" id="c-' . $id . '">&#9656;</span>'
                . '<span class="sd-av">' . htmlspecialchars($initials) . '</span>'
                . '<span class="sd-name">' . htmlspecialchars($name) . ' ' . $wpBadge . ($s['proxy'] || !$hasVhost ? '' : '<span class="sd-pill">PHP ' . $phpNow . '</span>') . '</span>'
                . '<span class="sd-status">' . $statusDot . '</span>'
                . '<span class="sd-size">' . htmlspecialchars($s['size']) . '</span>'
                . '<span class="sd-qicons" onclick="event.stopPropagation()">'
                . '<a href="' . htmlspecialchars($url) . '" target="_blank" title="Open site">&#127760;</a>'
                . '<a href="?tab=files&fm_dir=' . urlencode($name) . '" title="Files">&#128193;</a>'
                . '<a href="' . htmlspecialchars(panel_db_url()) . '" target="_blank" title="phpMyAdmin">&#128451;</a>'
                . ($s['proxy'] ? '' : '<a href="#" onclick="sdPhp(\'' . $id . '\');return false" title="PHP of this website">&#9881;</a>')
                . '</span></div>'

                . '<div class="sd-drawer" id="d-' . $id . '">'
                . '<div class="sd-rail">'
                . '<div class="sd-thumb"><span>' . htmlspecialchars($host) . '</span></div>'
                . ($s['is_wp'] ? '<a class="sd-btn-primary" href="' . htmlspecialchars($url) . '/wp-admin/" target="_blank">Log in to WordPress</a>' : '<a class="sd-btn-primary" href="' . htmlspecialchars($url) . '" target="_blank">Open Site</a>')
                . $runBtn
                . '<div class="sd-stat"><span>Disk space</span><strong>' . htmlspecialchars($s['size']) . '</strong></div>'
                . '<div class="sd-stat"><span>Path</span><code>' . htmlspecialchars($name) . '</code></div>'
                . '</div>'

                . '<div class="sd-panel">'
                . '<div class="sd-tabs">'
                . '<button type="button" class="sd-tab ' . ($s['is_wp'] ? 'active' : '') . '" onclick="sdTab(\'' . $id . '\',\'wp\',this)">WordPress</button>'
                . '<button type="button" class="sd-tab ' . (!$s['is_wp'] ? 'active' : '') . '" onclick="sdTab(\'' . $id . '\',\'dash\',this)">Dashboard</button>'
                . '<button type="button" class="sd-tab" data-tab="php" onclick="sdTab(\'' . $id . '\',\'php\',this)">PHP</button>'
                . '<button type="button" class="sd-tab" onclick="sdTab(\'' . $id . '\',\'dns\',this)">Hosting &amp; DNS</button>'
                . '</div>'
                . '<div class="sd-pane ' . ($s['is_wp'] ? 'active' : '') . '" id="p-' . $id . '-wp">' . $wpTabContent . '</div>'
                . '<div class="sd-pane ' . (!$s['is_wp'] ? 'active' : '') . '" id="p-' . $id . '-dash">'
                . '<div class="sd-tiles">'
                . '<a class="sd-tile" href="?tab=files&fm_dir=' . urlencode($name) . '">&#128193; <strong>Files</strong><small>Browse &amp; edit</small></a>'
                . '<a class="sd-tile" href="' . htmlspecialchars(panel_db_url()) . '" target="_blank">&#128451; <strong>Databases</strong><small>phpMyAdmin</small></a>'
                . ($s['proxy'] ? '' : '<a class="sd-tile" href="#" onclick="sdPhp(\'' . $id . '\');return false">&#9881; <strong>PHP ' . $phpNow . '</strong><small>Version &amp; settings</small></a>')
                . '<a class="sd-tile" href="?tab=backups">&#128190; <strong>Backups</strong><small>Snapshots</small></a>'
                . '<a class="sd-tile" href="?tab=logs&log=wsl-site@' . urlencode($name) . '.service">&#128220; <strong>Logs</strong><small>Service logs</small></a>'
                . $gitBtn
                . '</div></div>'
                . '<div class="sd-pane" id="p-' . $id . '-php">' . $phpTab . '</div>'
                . '<div class="sd-pane" id="p-' . $id . '-dns">'
                . '<div class="sd-box"><h4>Caddy Virtual Host</h4><pre class="sd-pre">' . htmlspecialchars($vhostBlock) . '</pre></div>'
                . '</div></div></div></div>';
        }
        if ($rows === '') {
            $rows = '<div style="padding:28px;text-align:center;color:#94a3b8">No site folders found in ' . htmlspecialchars($baseDir) . '.</div>';
        }

        $css = '<style>
.sd-wrap{background:#0f172a;border:1px solid rgba(148,163,184,0.16);border-radius:12px;overflow:hidden;color:#e2e8f0;font-size:13px;box-shadow:0 12px 32px rgba(0,0,0,.3)}
.sd-top{display:flex;align-items:center;gap:8px;padding:12px 16px;background:#111827;border-bottom:1px solid rgba(148,163,184,0.14);flex-wrap:wrap}
.sd-top a,.sd-top button{border:1px solid rgba(148,163,184,0.22);background:#1e293b;color:#e2e8f0!important;padding:6px 12px;border-radius:6px;text-decoration:none!important;font-size:12.5px;font-weight:600;cursor:pointer}
.sd-top a.primary{background:#0284c7;border-color:#0284c7;color:#fff!important}
.sd-filter{margin-left:auto;background:#0b1220;border:1px solid rgba(148,163,184,0.22);color:#f8fafc;border-radius:6px;padding:6px 10px;width:220px;font-size:12.5px}
.sd-hdr{display:grid;grid-template-columns:24px 34px 1fr 140px 90px 120px;gap:10px;padding:9px 16px;background:#0b1220;border-bottom:1px solid rgba(148,163,184,0.14);font-size:11px;color:#94a3b8;text-transform:uppercase;font-weight:600}
.sd-item{border-bottom:1px solid rgba(148,163,184,0.08)}
.sd-row{display:grid;grid-template-columns:24px 34px 1fr 140px 90px 120px;gap:10px;align-items:center;padding:11px 16px;cursor:pointer;transition:background .12s}
.sd-row:hover{background:rgba(56,189,248,0.06)}
.sd-caret{color:#64748b;font-size:12px;transition:transform .15s}
.sd-caret.open{transform:rotate(90deg);color:#38bdf8}
.sd-av{width:28px;height:28px;border-radius:6px;background:rgba(2,132,199,0.2);color:#7dd3fc;display:inline-flex;align-items:center;justify-content:center;font-weight:700;font-size:11px}
.sd-name{font-weight:600;color:#f8fafc;display:flex;align-items:center;gap:8px}
.sd-pill{font-size:10.5px;padding:2px 7px;border-radius:999px;background:rgba(148,163,184,0.15);color:#94a3b8;font-weight:600}
.sd-pill.wp{background:rgba(56,189,248,0.16);color:#38bdf8}
.sd-status{color:#cbd5e1;font-size:12px;display:flex;align-items:center;gap:6px}
.sd-dot{width:8px;height:8px;border-radius:50%;background:#64748b;display:inline-block}
.sd-dot.on{background:#22c55e;box-shadow:0 0 8px rgba(34,197,94,.7)}
.sd-size{color:#94a3b8;font-size:12.5px}
.sd-qicons{display:flex;gap:10px;justify-content:flex-end}
.sd-qicons a{border:0!important;background:none!important;padding:2px!important;font-size:14px;text-decoration:none!important;opacity:.8}
.sd-qicons a:hover{opacity:1}
.sd-drawer{display:none;grid-template-columns:220px 1fr;gap:18px;padding:16px 20px;background:#0b1220;border-top:1px solid rgba(148,163,184,0.12)}
.sd-drawer.open{display:grid}
.sd-rail{display:flex;flex-direction:column;gap:10px}
.sd-thumb{height:105px;border-radius:8px;background:linear-gradient(135deg,#1e293b,#0f172a);border:1px solid rgba(148,163,184,0.18);display:flex;align-items:center;justify-content:center;color:#38bdf8;font-weight:600;font-size:12px}
.sd-btn-primary{display:block;text-align:center;background:#0284c7;color:#fff!important;text-decoration:none!important;border:0!important;padding:8px 12px;border-radius:6px;font-weight:600;font-size:12.5px}
.sd-btn-primary:hover{background:#0369a1}
.sd-stat{display:flex;justify-content:space-between;font-size:12px;color:#94a3b8;padding:4px 0;border-bottom:1px solid rgba(148,163,184,0.08)}
.sd-stat strong,.sd-stat code{color:#e2e8f0}
.sd-tabs{display:flex;gap:4px;border-bottom:1px solid rgba(148,163,184,0.14);margin-bottom:12px}
.sd-tab{background:none;border:0;border-bottom:2px solid transparent;color:#94a3b8;padding:8px 14px;cursor:pointer;font-size:13px;font-weight:600}
.sd-tab.active{color:#38bdf8;border-bottom-color:#38bdf8}
.sd-php{display:grid;grid-template-columns:repeat(auto-fill,minmax(200px,1fr));gap:12px;margin:0 0 10px}
.sd-php select{padding:8px 10px;font-size:13px}
.sd-php-go{grid-column:1/-1;display:flex;gap:14px;align-items:center}
.sd-pane{display:none}
.sd-pane.active{display:block}
.sd-wp-bar{display:flex;gap:14px;flex-wrap:wrap;padding-bottom:12px;margin-bottom:12px;border-bottom:1px solid rgba(148,163,184,0.10)}
.sd-wp-bar a{border:0!important;background:none!important;padding:0!important;color:#38bdf8!important;text-decoration:none!important;font-size:12.5px;font-weight:500}
.sd-wp-bar a:hover{text-decoration:underline!important}
.sd-wp-cols{display:grid;grid-template-columns:1fr 1fr;gap:14px}
.sd-box{background:#111827;border:1px solid rgba(148,163,184,0.14);border-radius:8px;padding:12px 14px}
.sd-box h4{margin:0 0 10px;font-size:12px;text-transform:uppercase;color:#94a3b8}
.sd-kv{display:flex;justify-content:space-between;gap:10px;padding:5px 0;font-size:12.5px;border-bottom:1px solid rgba(148,163,184,0.06)}
.sd-kv a{border:0!important;background:none!important;padding:0!important;color:#38bdf8!important}
.sd-tog-row{display:flex;justify-content:space-between;align-items:center;padding:6px 0;margin:0;border-bottom:1px solid rgba(148,163,184,0.06);font-size:12.5px}
.sd-sw{width:34px;height:18px;border-radius:999px;border:0;background:#334155;cursor:pointer;position:relative;padding:0}
.sd-sw::after{content:"";position:absolute;top:2px;left:2px;width:14px;height:14px;border-radius:50%;background:#fff;transition:left .14s}
.sd-sw.on{background:#0284c7}
.sd-sw.on::after{left:18px}
.sd-tiles{display:grid;grid-template-columns:repeat(auto-fill,minmax(160px,1fr));gap:10px}
.sd-tile{display:flex;flex-direction:column;gap:3px;padding:12px;border-radius:8px;background:#111827;border:1px solid rgba(148,163,184,0.16)!important;color:#e2e8f0!important;text-decoration:none!important;cursor:pointer;text-align:left;width:100%}
.sd-tile:hover{border-color:#38bdf8!important}
.sd-tile small{color:#94a3b8;font-size:11px}
.sd-pre{margin:0;font-family:ui-monospace,Consolas,monospace;font-size:12px;color:#7dd3fc;white-space:pre-wrap;word-break:break-word}

.sd-backdrop{display:none;position:fixed;inset:0;background:rgba(2,6,23,.65);z-index:998}
.sd-backdrop.open{display:block}
.sd-slide{position:fixed;top:0;left:0;bottom:0;width:440px;max-width:95vw;background:#0f172a;border-right:1px solid rgba(148,163,184,.2);z-index:999;display:flex;flex-direction:column;transform:translateX(-100%);transition:transform .18s ease;box-shadow:16px 0 40px rgba(0,0,0,.5)}
.sd-slide.open{transform:translateX(0)}
.sd-slide-hdr{display:flex;align-items:center;justify-content:space-between;padding:18px 20px;border-bottom:1px solid rgba(148,163,184,.14)}
.sd-slide-hdr h3{margin:0;font-size:17px;color:#f8fafc;text-transform:none;letter-spacing:0}
.sd-slide-x{background:none;border:0;color:#94a3b8;font-size:20px;cursor:pointer;padding:2px 6px}
.sd-slide-x:hover{color:#f8fafc}
.sd-slide-body{padding:18px 20px;overflow-y:auto;flex:1}
.sd-slide-sub{font-size:13px;color:#cbd5e1;margin:0 0 14px;font-weight:600}
.sd-add-grid{display:grid;grid-template-columns:1fr 1fr;gap:10px}
.sd-add-card{display:flex;flex-direction:column;gap:5px;padding:13px;border-radius:8px;background:#1e293b;border:1px solid rgba(148,163,184,.16)!important;color:#f8fafc!important;text-decoration:none!important;transition:border-color .14s,background .14s}
.sd-add-card:hover{border-color:#38bdf8!important;background:#243247}
.sd-add-card .ic{font-size:18px}
.sd-add-card strong{font-size:13px;color:#f8fafc}
.sd-add-card small{font-size:11.5px;color:#94a3b8;line-height:1.35}
.sd-slide-foot{padding:14px 20px;border-top:1px solid rgba(148,163,184,.14)}

.wp-drw-bg{display:none;position:fixed;inset:0;background:rgba(2,6,23,.65);z-index:1000}
.wp-drw-bg.open{display:block}
.wp-drw{position:fixed;top:0;left:0;bottom:0;width:620px;max-width:96vw;background:#0f172a;border-right:1px solid rgba(148,163,184,.22);z-index:1001;display:flex;flex-direction:column;transform:translateX(-100%);transition:transform .18s ease;box-shadow:18px 0 44px rgba(0,0,0,.55)}
.wp-drw.open{transform:translateX(0)}
.wp-drw-hdr{display:flex;align-items:center;justify-content:space-between;padding:16px 20px;border-bottom:1px solid rgba(148,163,184,.15)}
.wp-drw-hdr h3{margin:0;font-size:17px;color:#f8fafc}
.wp-drw-hdr small{color:#94a3b8;font-size:12px}
.wp-drw-x{background:none;border:0;color:#94a3b8;font-size:22px;cursor:pointer}
.wp-drw-x:hover{color:#fff}
.wp-drw-bar{display:flex;gap:8px;padding:10px 20px;border-bottom:1px solid rgba(148,163,184,.12);background:#0b1220}
.wp-drw-bar input{flex:1;background:#1e293b;border:1px solid rgba(148,163,184,.25);border-radius:6px;padding:6px 10px;color:#f8fafc;font-size:12.5px}
.wp-drw-body{flex:1;overflow-y:auto;padding:6px 20px 20px}
.wp-row{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:10px 4px;border-bottom:1px solid rgba(148,163,184,.1)}
.wp-row-name{font-size:13px;color:#f1f5f9;font-weight:500;display:flex;align-items:center;gap:8px;flex-wrap:wrap}
.wp-badge-mu{font-size:10px;font-weight:700;padding:1px 6px;border-radius:4px;border:1px solid #38bdf8;color:#38bdf8}
.wp-badge-upd{font-size:10.5px;color:#38bdf8;font-weight:600}
.wp-sw{position:relative;width:36px;height:20px;display:inline-block;flex-shrink:0}
.wp-sw input{opacity:0;width:0;height:0}
.wp-sw span{position:absolute;inset:0;background:#334155;border-radius:99px;cursor:pointer;transition:.16s}
.wp-sw span:before{content:"";position:absolute;height:14px;width:14px;left:3px;bottom:3px;background:#fff;border-radius:50%;transition:.16s}
.wp-sw input:checked + span{background:#0284c7}
.wp-sw input:checked + span:before{transform:translateX(16px)}
.wp-del{background:none;border:0;color:#64748b;cursor:pointer;font-size:15px;padding:2px 6px}
.wp-del:hover{color:#f87171}
</style>';

        $js = <<<'JS'
<script>
function sdToggle(id){
  var d=document.getElementById("d-"+id), c=document.getElementById("c-"+id);
  if(!d)return;
  d.classList.toggle("open");
  if(c)c.classList.toggle("open");
}
function sdTab(id,tab,btn){
  var drawer=document.getElementById("d-"+id);
  if(!drawer)return;
  drawer.querySelectorAll(".sd-pane").forEach(function(p){p.classList.remove("active");});
  drawer.querySelectorAll(".sd-tab").forEach(function(b){b.classList.remove("active");});
  var pane=document.getElementById("p-"+id+"-"+tab);
  if(pane)pane.classList.add("active");
  if(btn)btn.classList.add("active");
}
function sdPhp(id){
  var d=document.getElementById("d-"+id);
  if(!d)return;
  if(!d.classList.contains("open")) sdToggle(id);
  sdTab(id,"php",d.querySelector(".sd-tab[data-tab=php]"));
}
function sdFilter(q){
  q=q.trim().toLowerCase();
  document.querySelectorAll(".sd-item").forEach(function(el){
    el.style.display=(!q || el.getAttribute("data-domain").indexOf(q)!==-1)?"block":"none";
  });
}
</script>
JS;

        return $css
            . '<div class="sd-wrap">'
            . '<div class="sd-top">'
            . '<button type="button" class="primary" onclick="sdAddOpen()">+ Add Website</button>'
            . '<span style="color:#94a3b8;font-size:12px">' . count($sites) . ' site(s)</span>'
            . '<input type="text" class="sd-filter" placeholder="Find domain..." oninput="sdFilter(this.value)">'
            . '</div>'
            . '<div class="sd-hdr"><span></span><span></span><span>Domain name</span><span>Status</span><span>Disk</span><span style="text-align:right">Actions</span></div>'
            . $rows
            . '</div>' . $js . '
<div class="wp-drw-bg" id="wpDrwBg" onclick="sdCloseWpDrawer()"></div>
<div class="wp-drw" id="wpDrw">
  <div class="wp-drw-hdr">
    <div><h3 id="wpDrwTitle">WordPress Plugins</h3><small id="wpDrwSub"></small></div>
    <button type="button" class="wp-drw-x" onclick="sdCloseWpDrawer()">&times;</button>
  </div>
  <div class="wp-drw-bar">
    <input type="text" id="wpDrwFilter" placeholder="Filter..." oninput="sdFilterWpRows(this.value)">
  </div>
  <div class="wp-drw-body" id="wpDrwBody">Loading...</div>
</div>
<script>
function sdCloseWpDrawer(){
  document.getElementById(\'wpDrwBg\').classList.remove(\'open\');
  document.getElementById(\'wpDrw\').classList.remove(\'open\');
}
function sdFilterWpRows(q){
  q = (q||\'\').toLowerCase();
  document.querySelectorAll(\'#wpDrwBody .wp-row\').forEach(function(r){
    r.style.display = r.textContent.toLowerCase().indexOf(q) !== -1 ? \'flex\' : \'none\';
  });
}
function sdEsc(t){ var d = document.createElement(\'div\'); d.textContent = t; return d.innerHTML; }
function sdWpPost(act, site, data){
  var fd = new FormData(); Object.keys(data).forEach(function(k){ fd.append(k, data[k]); });
  return fetch(\'?tab=websites&sd_ajax=\' + act + \'&site=\' + encodeURIComponent(site), {method:\'POST\', body:fd})
    .then(function(r){ return r.json(); })
    .then(function(d){ if(!d.ok) throw new Error(d.out || d.error || \'WordPress refused.\'); panelToast(\'Done\'); })
    .catch(function(e){ panelToast(e.message, true); throw e; });
}
function sdOpenWpDrawer(site, kind){
  document.getElementById(\'wpDrwTitle\').textContent = kind === \'themes\' ? \'WordPress Themes\' : \'WordPress Plugins\';
  document.getElementById(\'wpDrwSub\').textContent = site;
  document.getElementById(\'wpDrwFilter\').value = \'\';
  document.getElementById(\'wpDrwBody\').innerHTML = \'<div style="padding:20px;color:#94a3b8">Loading \' + kind + \'...</div>\';
  document.getElementById(\'wpDrwBg\').classList.add(\'open\');
  document.getElementById(\'wpDrw\').classList.add(\'open\');
  fetch(\'?tab=websites&sd_ajax=wp_\' + kind + \'&site=\' + encodeURIComponent(site))
    .then(function(r){ return r.json(); })
    .then(function(d){
      if(!d.ok || !d.items.length){
        document.getElementById(\'wpDrwBody\').innerHTML = \'<div style="padding:20px;color:#f87171">\' + sdEsc(d.error || (\'No \' + kind + \' found.\')) + \'</div>\';
        return;
      }
      var html = \'\';
      d.items.forEach(function(it){
        var isAct = it.status === \'active\' || it.status === \'must-use\';
        var isMu = it.status === \'must-use\';
        var upd = (it.update && it.update !== \'none\') ? \'<span class="wp-badge-upd">Update</span>\' : \'\';
        if(kind === \'plugins\'){
          html += \'<div class="wp-row">\'
            + \'<div class="wp-row-name">\' + sdEsc(it.title || it.name) + \' <span style="color:#64748b;font-weight:400">\' + sdEsc(it.version||\'\') + \'</span>\'
            + (isMu ? \'<span class="wp-badge-mu">MUST-USE</span>\' : \'\') + upd + \'</div>\'
            + \'<div style="display:flex;align-items:center;gap:10px">\'
            + (isMu ? \'\' : \'<label class="wp-sw"><input type="checkbox" \'+(isAct?\'checked\':\'\')+\' onchange="sdTogglePlugin(\\\'\'+site+\'\\\',\\\'\'+it.name+\'\\\',this)"><span></span></label>\')
            + (isMu ? \'\' : \'<button type="button" class="wp-del" title="Delete" onclick="sdDeletePlugin(\\\'\'+site+\'\\\',\\\'\'+it.name+\'\\\',this)">&#128465;</button>\')
            + \'</div></div>\';
        } else {
          html += \'<div class="wp-row">\'
            + \'<div class="wp-row-name">\' + sdEsc(it.title || it.name) + \' <span style="color:#64748b;font-weight:400">\' + sdEsc(it.version||\'\') + \'</span>\'
            + (isAct ? \'<span class="wp-badge-mu">ACTIVE</span>\' : \'\') + upd + \'</div>\'
            + (isAct ? \'\' : \'<button type="button" style="padding:5px 10px;border-radius:6px;background:#0284c7;border:0;color:#fff;cursor:pointer;font-size:12px" onclick="sdActivateTheme(\\\'\'+site+\'\\\',\\\'\'+it.name+\'\\\')">Activate</button>\')
            + \'</div>\';
        }
      });
      document.getElementById(\'wpDrwBody\').innerHTML = html;
    });
}
function sdTogglePlugin(site, slug, box){
  box.disabled = true;
  sdWpPost(\'wp_plugin_toggle\', site, {slug: slug, state: box.checked ? \'1\' : \'0\'})
    .catch(function(){ box.checked = !box.checked; }).then(function(){ box.disabled = false; });
}
function sdDeletePlugin(site, slug, btn){
  if(!confirm(\'Delete plugin "\' + slug + \'"?\')) return;
  sdWpPost(\'wp_plugin_delete\', site, {slug: slug}).then(function(){ btn.closest(\'.wp-row\').remove(); }, function(){});
}
function sdActivateTheme(site, slug){
  sdWpPost(\'wp_theme_activate\', site, {slug: slug}).then(function(){ sdOpenWpDrawer(site, \'themes\'); }, function(){});
}
</script>
' . '
';
    },
];
