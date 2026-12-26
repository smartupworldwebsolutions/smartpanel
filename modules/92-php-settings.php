<?php
// Module 92: PHP Settings Cockpit (Tabs, Preset Radios, Accordions, Dropdowns, Extensions, Raw php.ini)
if (!function_exists('panel_base_dir')) {
    require_once dirname(__DIR__) . '/auth.php';
}

if (!function_exists('phpset_discover')) {
    // Local sites run on PHP's own server (cli ini), real servers on PHP-FPM
    function phpset_ini_path(string $ver): string {
        foreach (panel_mode() === 'local' ? ['cli', 'fpm'] : ['fpm', 'cli'] as $sapi) {
            if (is_file("/etc/php/{$ver}/{$sapi}/php.ini")) return "/etc/php/{$ver}/{$sapi}/php.ini";
        }
        return '';
    }

    // Makes a saved php.ini count. Returns text for the user.
    function phpset_apply(string $ver): string {
        if (panel_mode() === 'local') {
            panel_sites_sync('restart');
            return ' All running local websites were restarted with it.';
        }
        $out = trim((string)shell_exec('sudo -n systemctl reload ' . escapeshellarg("php{$ver}-fpm.service") . ' 2>&1'));
        return $out === '' ? ' PHP was reloaded.' : "\nError: PHP could not be reloaded: {$out}";
    }

    function phpset_discover(): array {
        $versions = [];
        foreach (glob('/etc/php/*', GLOB_ONLYDIR) ?: [] as $dir) {
            $ver = basename($dir);
            if (!preg_match('/^\d+\.\d+$/', $ver)) continue;
            $svc = "php{$ver}-fpm.service";
            $hasFpm = is_dir("$dir/fpm") || trim((string)shell_exec("systemctl list-unit-files " . escapeshellarg($svc) . " --no-legend 2>/dev/null")) !== '';
            $active = $hasFpm ? (trim((string)shell_exec("systemctl is-active " . escapeshellarg($svc) . " 2>/dev/null")) === 'active') : false;
            $iniPath = phpset_ini_path($ver);
            $versions[$ver] = [
                'ver'     => $ver,
                'svc'     => $svc,
                'has_fpm' => $hasFpm,
                'active'  => $active,
                'ini'     => $iniPath,
                'sapi'    => $hasFpm ? 'FPM' : 'CLI',
            ];
        }
        krsort($versions, SORT_NATURAL);
        return $versions;
    }

    function phpset_read_ini(string $iniPath): array {
        $keys = [
            'memory_limit', 'upload_max_filesize', 'post_max_size',
            'max_execution_time', 'max_input_vars', 'display_errors',
            'expose_php', 'allow_url_fopen',
        ];
        $vals = array_fill_keys($keys, '');
        if ($iniPath === '' || !is_readable($iniPath)) return $vals;
        foreach (file($iniPath, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            $t = trim($line);
            if ($t === '' || str_starts_with($t, ';')) continue;
            foreach ($keys as $k) {
                if (preg_match('/^' . preg_quote($k, '/') . '\s*=\s*(.+)$/', $t, $m)) {
                    $vals[$k] = trim($m[1]);
                }
            }
        }
        return $vals;
    }

    // [version => number of websites using it]
    function phpset_domain_counts(string $baseDir): array {
        $counts = [];
        foreach (panel_sites() as $s) {
            if (empty($s['hosts']) || ($s['type'] ?? '') === 'proxy') continue;
            $v = panel_php_of($s);
            $counts[$v] = ($counts[$v] ?? 0) + 1;
        }
        return $counts;
    }

    // Installed versions and the ones that can be added. Dates: end of security updates (php.net).
    function phpset_versions_card(array $counts): string {
        $end = ['8.5' => '2029-12-31', '8.4' => '2028-12-31', '8.3' => '2027-12-31', '8.2' => '2026-12-31', '8.1' => '2025-12-31', '8.0' => '2023-11-26', '7.4' => '2022-11-28'];
        $have = panel_php_installed();
        $all = array_unique(array_merge($have, array_map('strval', array_keys($end))));
        rsort($all, SORT_NATURAL);
        $rows = '';
        foreach ($all as $v) {
            $old = isset($end[$v]) && $end[$v] < date('Y-m-d');
            $in = in_array($v, $have, true);
            $rows .= '<tr><td><strong>PHP ' . htmlspecialchars($v) . '</strong>' . ($v === panel_php_default() ? ' <span class="ps-pill">default</span>' : '') . '</td>'
                . '<td>' . (isset($end[$v]) ? ($old ? '<span style="color:#fbbf24">No security updates since ' : '<span>Security updates until ') . $end[$v] . '</span>' : '') . '</td>'
                . '<td>' . ($in ? ($counts[$v] ?? 0) . ' website(s)' : '-') . '</td><td>'
                . ($in ? 'Installed' : '<form method="post" style="margin:0"><input type="hidden" name="action" value="php_install"><input type="hidden" name="ver" value="' . htmlspecialchars($v) . '"><button'
                    . ($old ? ' data-confirm="PHP ' . htmlspecialchars($v) . ' gets no security updates any more. Install it only for a website that really needs it. Continue?"' : '') . '>Install</button></form>')
                . '</td></tr>';
        }
        return '<h3>PHP versions</h3><table class="tbl"><thead><tr><th>Version</th><th>Support</th><th>Used by</th><th></th></tr></thead><tbody>' . $rows . '</tbody></table>'
            . '<p class="m">To give a website its own version: Websites &amp; Domains, open the website, PHP. The settings below count for every website without its own values.</p>';
    }

    function phpset_extensions(string $ver): array {
        $bin = is_executable("/usr/bin/php{$ver}") ? "/usr/bin/php{$ver}" : 'php';
        $out = trim((string)shell_exec(escapeshellcmd($bin) . ' -m 2>/dev/null'));
        $exts = [];
        foreach (explode("\n", $out) as $ln) {
            $ln = trim($ln);
            if ($ln === '' || str_starts_with($ln, '[')) continue;
            $exts[] = $ln;
        }
        natcasesort($exts);
        return array_values($exts);
    }
}

return [
    'id' => 'php-settings',
    'tabs' => ['php'],
    'order' => 10,
    'tab_meta' => [
        'php' => ['label' => 'PHP Settings', 'order' => 65],
    ],
    'actions' => [
        'php_install' => fn($p, $ctx) => panel_job_start('php_versions.py', ['op' => 'install', 'ver' => (string)($p['ver'] ?? '')]),
        'php_toggle_fpm' => function ($p, $ctx) {
            $ver = preg_replace('/[^0-9.]/', '', (string)($p['ver'] ?? ''));
            $turnOn = !empty($p['enable']);
            if ($ver === '') return ['notice' => 'Invalid PHP version.'];
            $svc = "php{$ver}-fpm.service";
            $cmd = $turnOn
                ? 'sudo -n systemctl enable --now ' . escapeshellarg($svc) . ' 2>&1'
                : 'sudo -n systemctl disable --now ' . escapeshellarg($svc) . ' 2>&1';
            $out = trim((string)shell_exec($cmd));
            $state = trim((string)shell_exec('systemctl is-active ' . escapeshellarg($svc) . ' 2>/dev/null'));
            return ['notice' => "PHP {$ver} FPM is now: {$state}" . ($out ? "\n{$out}" : '')];
        },
        'php_save_ini' => function ($p, $ctx) {
            $ver = preg_replace('/[^0-9.]/', '', (string)($p['ver'] ?? ''));
            $iniPath = phpset_ini_path($ver);
            if (!is_file($iniPath)) return ['notice' => "php.ini not found for PHP {$ver}."];

            $validators = [
                'memory_limit'        => '/^(-1|[0-9]+[KMG]?)$/i',
                'upload_max_filesize' => '/^[0-9]+[KMG]?$/i',
                'post_max_size'       => '/^[0-9]+[KMG]?$/i',
                'max_execution_time'  => '/^[0-9]+$/',
                'max_input_vars'      => '/^[0-9]+$/',
                'display_errors'      => '/^(On|Off)$/i',
                'expose_php'          => '/^(On|Off)$/i',
                'allow_url_fopen'     => '/^(On|Off)$/i',
            ];
            $updates = [];
            $bad = [];
            foreach ($validators as $k => $rx) {
                if (!isset($p[$k])) continue;
                $v = trim((string)$p[$k]);
                if ($v === '') continue;
                if (preg_match($rx, $v)) $updates[$k] = $v;
                else $bad[] = "$k='$v'";
            }
            if (!empty($bad)) {
                return ['notice' => 'Invalid value(s) rejected: ' . implode(', ', $bad)];
            }
            if (empty($updates)) return ['notice' => 'No valid php.ini changes provided.'];

            $content = (string)shell_exec('sudo -n cat ' . escapeshellarg($iniPath) . ' 2>/dev/null');
            if ($content === '') return ['notice' => "Could not read {$iniPath}."];

            // Safety backup once per day
            $bak = $iniPath . '.bak-' . date('Ymd');
            if (!is_file($bak)) {
                shell_exec('sudo -n cp ' . escapeshellarg($iniPath) . ' ' . escapeshellarg($bak) . ' 2>/dev/null');
            }

            foreach ($updates as $k => $v) {
                if (preg_match('/^' . preg_quote($k, '/') . '\s*=.*$/m', $content)) {
                    $content = preg_replace('/^' . preg_quote($k, '/') . '\s*=.*$/m', "{$k} = {$v}", $content, 1);
                } else {
                    $content .= "\n{$k} = {$v}\n";
                }
            }

            $tmp = tempnam(sys_get_temp_dir(), 'panel-php-ini-');
            file_put_contents($tmp, $content);
            $cpOut = trim((string)shell_exec('sudo -n cp ' . escapeshellarg($tmp) . ' ' . escapeshellarg($iniPath) . ' 2>&1'));
            @unlink($tmp);
            if ($cpOut !== '') {
                return ['notice' => "Error: could not write {$iniPath}: {$cpOut}"];
            }

            return ['notice' => "Saved " . count($updates) . " directive(s) to {$iniPath}." . phpset_apply($ver)];
        },
        'php_save_raw' => function ($p, $ctx) {
            $ver = preg_replace('/[^0-9.]/', '', (string)($p['ver'] ?? ''));
            $iniPath = phpset_ini_path($ver);
            if (!is_file($iniPath)) return ['notice' => "php.ini not found for PHP {$ver}."];
            $raw = (string)($p['raw_ini'] ?? '');
            if (strlen($raw) < 20) return ['notice' => 'Refusing to save empty php.ini.'];
            $tmp = tempnam(sys_get_temp_dir(), 'panel-php-raw-');
            file_put_contents($tmp, str_replace("\r\n", "\n", $raw));
            // Refuse to install an ini file PHP cannot parse (a broken php.ini takes every site down)
            $check = (string)shell_exec('php -n -c ' . escapeshellarg($tmp) . ' -r "echo \'INI_OK\';" 2>&1');
            if (strpos($check, 'INI_OK') === false || stripos($check, 'syntax error') !== false) {
                @unlink($tmp);
                return ['notice' => "Error: php.ini NOT saved - PHP reports a problem:\n" . trim($check)];
            }
            // Keep the FIRST backup of the day (a second save must not overwrite the original)
            $bak = $iniPath . '.bak-' . date('Ymd');
            if (!is_file($bak)) {
                shell_exec('sudo -n cp ' . escapeshellarg($iniPath) . ' ' . escapeshellarg($bak) . ' 2>/dev/null');
            }
            $cpOut = trim((string)shell_exec('sudo -n cp ' . escapeshellarg($tmp) . ' ' . escapeshellarg($iniPath) . ' 2>&1'));
            @unlink($tmp);
            if ($cpOut !== '') {
                return ['notice' => "Error: could not write {$iniPath}: {$cpOut}"];
            }
            return ['notice' => "Raw php.ini saved for PHP {$ver}." . phpset_apply($ver)];
        },
    ],
    'render' => function (): string {
        $baseDir = panel_base_dir();
        $versions = phpset_discover();
        $counts = phpset_domain_counts($baseDir);
        $activeVer = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
        $selVer = isset($_GET['php_ver']) && isset($versions[$_GET['php_ver']]) ? (string)$_GET['php_ver'] : (isset($versions[panel_php_default()]) ? panel_php_default() : (array_key_first($versions) ?? $activeVer));
        $cur = $versions[$selVer] ?? ['ver' => $selVer, 'has_fpm' => false, 'active' => false, 'ini' => '', 'sapi' => 'CLI'];
        $iniVals = phpset_read_ini($cur['ini']);
        $exts = phpset_extensions($selVer);
        $rawIni = ($cur['ini'] !== '' && is_readable($cur['ini'])) ? (string)file_get_contents($cur['ini']) : '';

        $verTabs = '';
        foreach ($versions as $ver => $info) {
            $cls = ($ver === $selVer) ? 'ps-vtab active' : 'ps-vtab';
            $dot = $info['active'] ? '<span class="ps-dot on"></span>' : '<span class="ps-dot"></span>';
            $cnt = $counts[$ver] ?? 0;
            $verTabs .= '<a class="' . $cls . '" href="?tab=php&php_ver=' . urlencode($ver) . '">'
                . $dot . 'PHP ' . htmlspecialchars($ver)
                . '<span class="ps-pill">' . htmlspecialchars($info['sapi']) . ($cnt ? " &bull; {$cnt}" : '') . '</span></a>';
        }

        $extHtml = '';
        foreach ($exts as $ex) {
            $extHtml .= '<span class="ps-ext" data-ext="' . htmlspecialchars(strtolower($ex)) . '">' . htmlspecialchars($ex) . '</span>';
        }

        $optList = function (array $items, string $current): string {
            $h = '';
            $matched = false;
            foreach ($items as $val => $lbl) {
                $s = (strcasecmp($val, $current) === 0) ? ' selected' : '';
                if ($s !== '') $matched = true;
                $h .= '<option value="' . htmlspecialchars($val) . '"' . $s . '>' . htmlspecialchars($lbl) . '</option>';
            }
            if (!$matched && $current !== '') {
                $h = '<option value="' . htmlspecialchars($current) . '" selected>' . htmlspecialchars($current) . ' (current)</option>' . $h;
            }
            return $h;
        };

        $memOpts = $optList(['-1' => 'Unlimited (-1)', '128M' => '128 MB', '256M' => '256 MB', '512M' => '512 MB', '1G' => '1 GB', '2G' => '2 GB'], $iniVals['memory_limit'] ?: '256M');
        $upOpts  = $optList(['8M' => '8 MB', '32M' => '32 MB', '64M' => '64 MB', '128M' => '128 MB', '256M' => '256 MB', '512M' => '512 MB', '1G' => '1 GB'], $iniVals['upload_max_filesize'] ?: '64M');
        $postOpts = $optList(['16M' => '16 MB', '64M' => '64 MB', '128M' => '128 MB', '256M' => '256 MB', '512M' => '512 MB', '1G' => '1 GB'], $iniVals['post_max_size'] ?: '64M');
        $execOpts = $optList(['30' => '30 sec', '60' => '60 sec', '120' => '120 sec', '300' => '300 sec', '600' => '600 sec'], $iniVals['max_execution_time'] ?: '30');
        $varsOpts = $optList(['1000' => '1,000', '3000' => '3,000', '5000' => '5,000', '10000' => '10,000'], $iniVals['max_input_vars'] ?: '1000');

        $dispErrOn = strcasecmp($iniVals['display_errors'], 'On') === 0;
        $exposeOn  = strcasecmp($iniVals['expose_php'], 'On') === 0;
        $urlFopenOn = strcasecmp($iniVals['allow_url_fopen'], 'On') === 0 || $iniVals['allow_url_fopen'] === '';

        $fpmControl = $cur['has_fpm']
            ? '<form method="post" style="display:flex;align-items:center;gap:8px;margin:0">'
              . '<input type="hidden" name="action" value="php_toggle_fpm">'
              . '<input type="hidden" name="ver" value="' . htmlspecialchars($selVer) . '">'
              . '<input type="hidden" name="enable" value="' . ($cur['active'] ? '0' : '1') . '">'
              . '<button type="submit" class="ps-btn ' . ($cur['active'] ? 'ps-btn-muted" data-confirm="Websites that use PHP ' . htmlspecialchars($selVer) . ' FPM go offline. Continue?' : '') . '">'
              . ($cur['active'] ? 'Stop FPM' : 'Start FPM') . '</button></form>'
            : '<span class="ps-pill">CLI Only (no FPM unit)</span>';

        $css = '<style>
.ps-shell{background:#0f172a;border:1px solid rgba(148,163,184,0.16);border-radius:12px;overflow:hidden;color:#e2e8f0;font-size:13px;box-shadow:0 12px 32px rgba(0,0,0,.3)}
.ps-top{display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px;padding:14px 18px;background:#111827;border-bottom:1px solid rgba(148,163,184,0.14)}
.ps-vtabs{display:flex;gap:8px;flex-wrap:wrap}
.ps-vtab{display:inline-flex;align-items:center;gap:8px;padding:7px 12px;border-radius:8px;background:#0b1220;border:1px solid rgba(148,163,184,0.18);color:#cbd5e1!important;text-decoration:none!important;font-weight:600;font-size:12.5px}
.ps-vtab:hover{border-color:#38bdf8;color:#fff!important}
.ps-vtab.active{background:rgba(2,132,199,0.2);border-color:#0284c7;color:#38bdf8!important}
.ps-dot{width:8px;height:8px;border-radius:50%;background:#475569;display:inline-block}
.ps-dot.on{background:#22c55e;box-shadow:0 0 8px rgba(34,197,94,.7)}
.ps-pill{font-size:11px;padding:2px 7px;border-radius:999px;background:rgba(148,163,184,0.14);color:#94a3b8;font-weight:500}
.ps-subtabs{display:flex;gap:4px;padding:10px 18px 0;background:#0b1220;border-bottom:1px solid rgba(148,163,184,0.14)}
.ps-stab{background:none;border:0;border-bottom:2px solid transparent;color:#94a3b8;padding:9px 14px;cursor:pointer;font-size:13px;font-weight:600}
.ps-stab:hover{color:#e2e8f0}
.ps-stab.active{color:#38bdf8;border-bottom-color:#38bdf8}
.ps-pane{display:none;padding:18px}
.ps-pane.active{display:block}
.ps-presets{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:10px;margin-bottom:16px}
.ps-preset{position:relative;display:flex;flex-direction:column;gap:3px;padding:12px 14px;border-radius:8px;background:#0b1220;border:1px solid rgba(148,163,184,0.18);cursor:pointer;transition:border-color .15s,background .15s}
.ps-preset:hover{border-color:#38bdf8}
.ps-preset input{position:absolute;opacity:0;pointer-events:none}
.ps-preset.active{border-color:#0284c7;background:rgba(2,132,199,0.14)}
.ps-preset strong{font-size:13px;color:#f8fafc}
.ps-preset small{font-size:11px;color:#94a3b8}
.ps-acc{border:1px solid rgba(148,163,184,0.16);border-radius:8px;margin-bottom:10px;background:#0b1220;overflow:hidden}
.ps-acc summary{list-style:none;cursor:pointer;padding:12px 14px;font-weight:600;color:#e2e8f0;display:flex;justify-content:space-between;align-items:center}
.ps-acc summary::-webkit-details-marker{display:none}
.ps-acc summary::after{content:"?";color:#64748b;font-size:12px}
.ps-acc[open] summary{border-bottom:1px solid rgba(148,163,184,0.12);background:rgba(148,163,184,0.04)}
.ps-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:14px;padding:14px}
.ps-field{display:flex;flex-direction:column;gap:6px;font-size:12px;color:#94a3b8}
.ps-field select,.ps-search{background:#111827;border:1px solid rgba(148,163,184,0.25);color:#f8fafc;border-radius:6px;padding:8px 10px;font-size:13px}
.ps-field select:focus,.ps-search:focus{outline:none;border-color:#38bdf8}
.ps-tog{display:flex;align-items:center;justify-content:space-between;padding:10px 12px;border-radius:6px;background:#111827;border:1px solid rgba(148,163,184,0.14)}
.ps-tog span{font-size:12.5px;color:#e2e8f0}
.ps-tog small{display:block;font-size:11px;color:#64748b}
.ps-btn{background:#0284c7;color:#fff;border:0;border-radius:6px;padding:9px 18px;font-size:13px;font-weight:600;cursor:pointer}
.ps-btn:hover{background:#0369a1}
.ps-btn-muted{background:#1e293b;border:1px solid rgba(148,163,184,0.25)}
.ps-exts{display:flex;flex-wrap:wrap;gap:6px;margin-top:12px}
.ps-ext{padding:5px 10px;border-radius:6px;background:#0b1220;border:1px solid rgba(148,163,184,0.16);font-family:ui-monospace,Consolas,monospace;font-size:12px;color:#7dd3fc}
.ps-raw{width:100%;min-height:420px;box-sizing:border-box;background:#0b1220;color:#e2e8f0;border:1px solid rgba(148,163,184,0.22);border-radius:8px;padding:12px;font-family:ui-monospace,Consolas,monospace;font-size:12px;line-height:1.5}
.ps-toast{display:none;margin-top:10px;padding:10px 14px;border-radius:6px;background:rgba(34,197,94,0.14);border:1px solid rgba(34,197,94,0.4);color:#bbf7d0;font-size:12.5px}
.ps-toast.show{display:block}
</style>';

        $js = <<<'JS'
<script>
function psTab(id,btn){
  document.querySelectorAll(".ps-pane").forEach(function(p){p.classList.remove("active");});
  document.querySelectorAll(".ps-stab").forEach(function(b){b.classList.remove("active");});
  var pane=document.getElementById("ps-pane-"+id);
  if(pane)pane.classList.add("active");
  if(btn)btn.classList.add("active");
}
function psApplyPreset(card, cfg){
  document.querySelectorAll(".ps-preset").forEach(function(c){c.classList.remove("active");});
  card.classList.add("active");
  var r=card.querySelector("input[type=radio]");
  if(r)r.checked=true;
  if(!cfg)return;
  Object.keys(cfg).forEach(function(k){
    var el=document.getElementById("ps-in-"+k);
    if(el){
      var v=cfg[k];
      if(!Array.from(el.options).some(function(o){return o.value===v;})){
        var opt=document.createElement("option"); opt.value=v; opt.text=v; el.add(opt);
      }
      el.value=v;
    }
  });
}
function psFilterExt(q){
  q=q.trim().toLowerCase();
  document.querySelectorAll(".ps-ext").forEach(function(el){
    el.style.display=(!q || el.getAttribute("data-ext").indexOf(q)!==-1)?"inline-block":"none";
  });
}
</script>
JS;

        return $css . phpset_versions_card($counts) . '<h3>Settings for all websites</h3>'
            . '<div class="ps-shell">'
            . '<div class="ps-top">'
            . '<div class="ps-vtabs">' . $verTabs . '</div>'
            . '<div style="display:flex;align-items:center;gap:10px"><span class="ps-pill">' . htmlspecialchars($cur['ini'] ?: 'No ini') . '</span>' . $fpmControl . '</div>'
            . '</div>'
            . '<div class="ps-subtabs">'
            . '<button type="button" class="ps-stab active" onclick="psTab(\'limits\',this)">Limits &amp; Presets</button>'
            . '<button type="button" class="ps-stab" onclick="psTab(\'exts\',this)">Extensions (' . count($exts) . ')</button>'
            . '<button type="button" class="ps-stab" onclick="psTab(\'raw\',this)">Raw php.ini</button>'
            . '</div>'

            . '<div id="ps-pane-limits" class="ps-pane active">'
            . '<form method="post">'
            . '<input type="hidden" name="action" value="php_save_ini">'
            . '<input type="hidden" name="ver" value="' . htmlspecialchars($selVer) . '">'

            . '<div class="ps-presets">'
            . '<label class="ps-preset active" onclick="psApplyPreset(this,{memory_limit:\'256M\',upload_max_filesize:\'64M\',post_max_size:\'64M\',max_execution_time:\'120\',max_input_vars:\'3000\'})"><input type="radio" name="preset" value="wp" checked><strong>WordPress / Local Dev</strong><small>256M RAM &bull; 64M Upload &bull; 120s</small></label>'
            . '<label class="ps-preset" onclick="psApplyPreset(this,{memory_limit:\'512M\',upload_max_filesize:\'256M\',post_max_size:\'256M\',max_execution_time:\'300\',max_input_vars:\'5000\'})"><input type="radio" name="preset" value="woo"><strong>WooCommerce / Heavy</strong><small>512M RAM &bull; 256M Upload &bull; 300s</small></label>'
            . '<label class="ps-preset" onclick="psApplyPreset(this,{memory_limit:\'1G\',upload_max_filesize:\'512M\',post_max_size:\'512M\',max_execution_time:\'600\',max_input_vars:\'10000\'})"><input type="radio" name="preset" value="max"><strong>Migration / Import</strong><small>1G RAM &bull; 512M Upload &bull; 600s</small></label>'
            . '<label class="ps-preset" onclick="psApplyPreset(this,null)"><input type="radio" name="preset" value="custom"><strong>Custom</strong><small>Pick individual dropdown values</small></label>'
            . '</div>'

            . '<details class="ps-acc" open><summary>Memory &amp; Execution</summary><div class="ps-grid">'
            . '<label class="ps-field">memory_limit<select id="ps-in-memory_limit" name="memory_limit">' . $memOpts . '</select></label>'
            . '<label class="ps-field">max_execution_time<select id="ps-in-max_execution_time" name="max_execution_time">' . $execOpts . '</select></label>'
            . '<label class="ps-field">max_input_vars<select id="ps-in-max_input_vars" name="max_input_vars">' . $varsOpts . '</select></label>'
            . '</div></details>'

            . '<details class="ps-acc" open><summary>File Uploads</summary><div class="ps-grid">'
            . '<label class="ps-field">upload_max_filesize<select id="ps-in-upload_max_filesize" name="upload_max_filesize">' . $upOpts . '</select></label>'
            . '<label class="ps-field">post_max_size<select id="ps-in-post_max_size" name="post_max_size">' . $postOpts . '</select></label>'
            . '</div></details>'

            . '<details class="ps-acc"><summary>Error Reporting &amp; Security</summary><div class="ps-grid">'
            . '<div class="ps-tog"><div><span>display_errors</span><small>Show PHP errors in browser (Dev only)</small></div><select name="display_errors" style="background:#0b1220;color:#fff;border:1px solid #334155;border-radius:6px;padding:4px 8px"><option value="Off"' . (!$dispErrOn ? ' selected' : '') . '>Off</option><option value="On"' . ($dispErrOn ? ' selected' : '') . '>On</option></select></div>'
            . '<div class="ps-tog"><div><span>expose_php</span><small>Send X-Powered-By header</small></div><select name="expose_php" style="background:#0b1220;color:#fff;border:1px solid #334155;border-radius:6px;padding:4px 8px"><option value="Off"' . (!$exposeOn ? ' selected' : '') . '>Off</option><option value="On"' . ($exposeOn ? ' selected' : '') . '>On</option></select></div>'
            . '<div class="ps-tog"><div><span>allow_url_fopen</span><small>Allow remote URL reads</small></div><select name="allow_url_fopen" style="background:#0b1220;color:#fff;border:1px solid #334155;border-radius:6px;padding:4px 8px"><option value="On"' . ($urlFopenOn ? ' selected' : '') . '>On</option><option value="Off"' . (!$urlFopenOn ? ' selected' : '') . '>Off</option></select></div>'
            . '</div></details>'

            . '<div style="margin-top:14px;display:flex;align-items:center;gap:12px">'
            . '<button type="submit" class="ps-btn">Apply &amp; Reload PHP</button>'
            . '<span style="font-size:11.5px;color:#64748b">Auto-backs up php.ini before writing.</span>'
            . '</div></form></div>'

            . '<div id="ps-pane-exts" class="ps-pane">'
            . '<input type="text" class="ps-search" style="width:260px" placeholder="Filter extensions (e.g. curl, mbstring)..." oninput="psFilterExt(this.value)">'
            . '<div class="ps-exts">' . $extHtml . '</div>'
            . '</div>'

            . '<div id="ps-pane-raw" class="ps-pane">'
            . '<form method="post">'
            . '<input type="hidden" name="action" value="php_save_raw">'
            . '<input type="hidden" name="ver" value="' . htmlspecialchars($selVer) . '">'
            . '<textarea name="raw_ini" class="ps-raw" spellcheck="false">' . htmlspecialchars($rawIni) . '</textarea>'
            . '<div style="margin-top:12px"><button type="submit" class="ps-btn">Save Raw php.ini</button></div>'
            . '</form></div>'
            . '</div>' . $js;
    },
];
