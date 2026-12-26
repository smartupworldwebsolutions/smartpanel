<?php
return [
    'id' => 'tools',
    'actions' => [
        'drop_cache' => function () {
            shell_exec('sync; echo 3 | sudo -n tee /proc/sys/vm/drop_caches >/dev/null 2>&1');
            return ['redirect' => '/?msg=cache'];
        },
        // scripts/update.sh does the work in its own service, because the panel restarts meanwhile
        'git_pull' => function () {
            $dir = dirname(__DIR__);
            @unlink(panel_config_dir() . '/update-skip');         // asked by hand: try a refused version again
            $t0 = time();
            shell_exec('sudo -n systemctl start --no-block smartpanel-update.service 2>&1');
            for ($i = 0; $i < 40; $i++) {
                usleep(250000);
                clearstatcache();
                $u = json_decode((string)@file_get_contents($dir . '/config/update.json'), true);
                if (is_array($u) && (int)($u['time'] ?? 0) >= $t0) {
                    if ($u['state'] === 'working') return ['notice' => $u['text'] . "\nThe panel restarts by itself. Reload the page in half a minute."];
                    return ['notice' => ($u['state'] === 'failed' ? 'Error: ' : '') . $u['text']];
                }
            }
            return ['notice' => 'Error: the update did not start. Repair: bash ' . $dir . '/scripts/apply.sh'];
        },
        'auto_update' => function (array $p) {
            $off = panel_config_dir() . '/auto-update-off';
            $on = !empty($p['on']);
            if ($on) @unlink($off); else file_put_contents($off, "1\n");
            $r = (string)shell_exec('sudo -n systemctl ' . ($on ? 'enable' : 'disable') . ' --now smartpanel-update.timer 2>&1; systemctl is-active smartpanel-update.timer');
            $ok = str_ends_with(trim($r), $on ? "active" : 'inactive') && ($on ? !str_ends_with(trim($r), 'inactive') : true);
            return ['notice' => $ok ? 'Automatic updates are ' . ($on ? 'on.' : 'off.') : 'Error: could not be changed: ' . trim($r)];
        },
    ],
    'on_get' => function ($g) {
        if (isset($g['view']) && $g['view'] === 'procs') {
            return [
                'title'   => 'Top 12 Processes by Memory',
                'content' => (string)shell_exec('ps aux --sort=-%mem | head -n 13 2>&1'),
            ];
        }
        return null;
    },
    'render' => function (array $ctx): string {
        $rows = ['Runs as' => panel_mode() === 'server' ? 'Real server (login, HTTPS)' : 'Local PC (WSL)', 'Websites folder' => $ctx['base_dir'],
            'Panel folder' => dirname(__DIR__), 'Version' => trim((string)shell_exec('git -C ' . escapeshellarg(dirname(__DIR__)) . ' log -1 --format="%h, %cd" --date=short 2>/dev/null')) ?: 'unknown',
            'PHP' => PHP_VERSION];
        $html = '';
        foreach ($rows as $k => $v) $html .= '<div class="stat">' . $k . '<b style="word-break:break-all">' . htmlspecialchars($v) . '</b></div>';
        if (($ctx['tab'] ?? '') !== 'settings') return '';
        $u = json_decode((string)@file_get_contents(panel_config_dir() . '/update.json'), true);
        $on = !is_file(panel_config_dir() . '/auto-update-off');
        $last = is_array($u) ? htmlspecialchars($u['text']) . ' <span style="color:#94a3b8">(' . date('Y-m-d H:i', (int)$u['time']) . ')</span>' : 'Not checked yet.';
        return '<h3>This panel</h3><div class="stats">' . $html . '</div><h3>Updates</h3><div class="card"><p style="margin:0 0 10px' . (($u['state'] ?? '') === 'failed' ? ';color:#fbbf24' : '') . '">' . $last . '</p>'
            . '<div class="row"><form method="post"><input type="hidden" name="action" value="git_pull"><button type="submit">Check now</button></form>'
            . '<form method="post"><input type="hidden" name="action" value="auto_update"><input type="hidden" name="on" value="' . ($on ? '' : '1') . '"><button type="submit">Automatic updates are ' . ($on ? 'on: switch off' : 'off: switch on') . '</button></form></div>'
            . '<p class="m">Checked every hour. A new version is tested first, and the old one comes back if the panel does not answer.</p></div>';
    },
];
