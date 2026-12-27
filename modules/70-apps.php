<?php
// Apps: one-click install of Linux and Docker apps. Catalogue: apps/catalog.json, work: scripts/apps.py.
if (!function_exists('apps_catalog')) {
    function apps_catalog(): array {
        return json_decode((string)file_get_contents(dirname(__DIR__) . '/apps/catalog.json'), true) ?: [];
    }
    function apps_state(): array {
        return json_decode((string)@file_get_contents(panel_config_dir() . '/apps.json'), true) ?: [];
    }
    function apps_open_url(array $a, array $st): string {
        return !empty($st['lock']) ? $st['url'] . '/_smartpanel?key=' . $st['lock'] : ($st['url'] ?? '') . ($a['path'] ?? '/');
    }
    function apps_job(string $op, array $p, array $more = []): array {
        $id = (string)($p['id'] ?? '');
        if (!in_array($id, array_column(apps_catalog(), 'id'), true)) return ['notice' => 'Error: this app is not in the list.'];
        return panel_job_start('apps.py', ['op' => $op, 'id' => $id] + $more);
    }
}
return [
    'id' => 'apps',
    'tabs' => ['apps'],
    'order' => 10,
    'tab_meta' => ['apps' => ['label' => 'Apps', 'order' => 22]],
    'actions' => [
        'app_install' => fn($p, $ctx) => apps_job('install', $p, ['domain' => (string)($p['domain'] ?? ''), 'ask' => array_filter((array)($p['ask'] ?? []), 'is_string')]),
        'app_do' => function ($p, $ctx) {
            $op = (string)($p['op'] ?? '');
            if (!in_array($op, ['update', 'start', 'stop', 'restart', 'backup', 'lock', 'remove'], true)) return ['notice' => 'Error: unknown task.'];
            return apps_job($op, $p);
        },
        'app_wipe' => fn($p, $ctx) => apps_job('remove', $p, ['data' => true]),
        'app_restore' => fn($p, $ctx) => apps_job('restore', $p, ['file' => basename((string)($p['file'] ?? ''))]),
        'app_log' => function ($p, $ctx) {
            $id = (string)($p['id'] ?? '');
            if (!in_array($id, array_column(apps_catalog(), 'id'), true)) return ['notice' => 'Error: this app is not in the list.'];
            $t = preg_replace('/\x1b\[[0-9;]*m/', '', (string)shell_exec('sudo -n docker logs --tail 40 ' . escapeshellarg('sp-' . $id) . ' 2>&1'));
            return ['notice' => "Last messages:\n" . (trim($t) !== '' ? mb_substr(trim(mb_scrub($t)), -4000) : 'none')];
        },
    ],
    'render' => function (array $ctx): string {
        $h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES);
        $all = apps_catalog();
        $state = apps_state();
        $server = panel_mode() === 'server';
        $cats = array_values(array_unique(array_column($all, 'cat')));
        sort($cats);
        $run = [];
        if (array_filter($state, fn($s) => isset($s['secrets'])))
            foreach (explode("\n", (string)shell_exec("sudo -n docker ps -a --filter label=smartpanel --format '{{.Names}} {{.State}}' 2>/dev/null")) as $l)
                if (preg_match('/^sp-(\S+) (\S+)$/', trim($l), $m)) $run[$m[1]] = $m[2];
        $btn = fn($id, $op, $label, $ask = '') => '<form method="post"><input type="hidden" name="action" value="app_do"><input type="hidden" name="id" value="' . $h($id) . '"><input type="hidden" name="op" value="' . $op . '"><button' . ($ask ? ' data-confirm="' . $h($ask) . '"' : '') . '>' . $label . '</button></form>';
        $color = fn($s) => 'hsl(' . (crc32($s) % 360) . ' 55% 38%)';
        $mine = $shop = '';
        foreach ($all as $a) {
            $id = $a['id'];
            $st = $state[$id] ?? null;
            $icon = '<span class="ap-ic" style="background:' . $color($id) . '">' . $h(mb_strtoupper(mb_substr($a['name'], 0, 1))) . '</span>';
            $web = '<a class="ap-l" href="' . $h($a['site'] ?? '') . '" target="_blank" rel="noopener">Website</a>';
            if ($st === null) {
                $form = '<form method="post" class="ap-form"><input type="hidden" name="action" value="app_install"><input type="hidden" name="id" value="' . $h($id) . '">';
                $more = '';
                if (!empty($a['port']) && $a['kind'] === 'docker')
                    $more .= '<label>Address<input type="text" name="domain" ' . ($server ? 'required placeholder="' . $h($id) . '.example.com"' : 'value="' . $h($id) . '.localhost"') . '></label>';
                foreach ($a['ask'] ?? [] as $q)
                    $more .= '<label>' . $h($q['label']) . '<input type="' . ($q['secret'] ? 'password' : 'text') . '" name="ask[' . $h($q['key']) . ']" autocomplete="off"' . (empty($a['optional']) && $q['secret'] ? ' required' : '') . '></label>';
                $need = array_filter([!empty($a['ram']) ? 'needs about ' . round($a['ram'] / 1000, 1) . ' GB memory' : '', !empty($a['disk']) ? $a['disk'] . ' GB disk' : '']);
                $warn = $server && !empty($a['open']) ? '<p class="m" style="color:var(--warn);margin:0">This app has no login of its own. Keep it locked.</p>' : '';
                $shop .= '<div class="card ap" data-cat="' . $h($a['cat']) . '"><div class="ap-h">' . $icon . '<div><b>' . $h($a['name']) . '</b><small>' . $h($a['cat']) . ' &middot; ' . $h($a['cost'] ?? 'Free') . '</small></div></div>'
                    . '<p class="m">' . $h($a['desc']) . ($need ? ' <i>' . ucfirst(implode(', ', $need)) . '.</i>' : '') . '</p>'
                    . ($more ? '<details><summary>Install</summary>' . $form . $more . $warn . '<button class="ap-go">Install ' . $h($a['name']) . '</button></form></details>' : $form . '<button class="ap-go">Install</button></form>')
                    . (!empty($a['site']) ? $web : '') . '</div>';
                continue;
            }
            $docker = $a['kind'] === 'docker';
            $on = $docker ? ($run[$id] ?? '') === 'running' : true;
            $body = '';
            if ($docker) {
                $login = '';
                foreach ($a['login'] ?? [] as $k => $v) {
                    $v = preg_replace_callback('/\{(\w+)\}/', fn($m) => $st['secrets'][$m[1]] ?? '', $v);
                    $login .= '<div class="ap-kv"><span>' . $h($k) . '</span><code>' . $h($v) . '</code></div>';
                }
                if (!empty($a['note'])) $login .= '<p class="m" style="margin:6px 0 0">' . $h($a['note']) . '</p>';
                $files = array_reverse(array_map('basename', glob($ctx['base_dir'] . '/backups/apps/' . $id . '-????????-??????.tar') ?: []));
                $body = '<div class="a">'
                    . (!empty($a['port']) ? '<a class="ap-open" href="' . $h(apps_open_url($a, $st)) . '" target="_blank" rel="noopener">Open</a>' : '')
                    . ($on ? $btn($id, 'restart', 'Restart') . $btn($id, 'stop', 'Stop') : $btn($id, 'start', 'Start'))
                    . $btn($id, 'update', 'Update')
                    . ($server && !empty($a['port']) ? $btn($id, 'lock', !empty($st['lock']) ? 'Unlock' : 'Lock', !empty($st['lock']) ? 'Everybody on the internet can then reach the page of this app. Did you make your own login in the app?' : '') : '') . '</div>'
                    . ($login ? '<details><summary>Login</summary>' . $login . '</details>' : '')
                    . '<details><summary>Backups, log, remove</summary><div class="a" style="margin-top:8px">' . (!empty($a['vol']) || !empty($a['extra']) ? $btn($id, 'backup', 'Back up now', $a['name'] . ' stops for a moment while it is copied. Continue?') : '')
                    . '<form method="post"><input type="hidden" name="action" value="app_log"><input type="hidden" name="id" value="' . $h($id) . '"><button>Show log</button></form>'
                    . $btn($id, 'remove', 'Remove, keep data', 'Remove ' . $a['name'] . '? Its data stays, so you can install it again later.')
                    . '<form method="post"><input type="hidden" name="action" value="app_wipe"><input type="hidden" name="id" value="' . $h($id) . '"><button class="btn-warn" data-confirm="' . $h('Delete ' . $a['name'] . ' AND ALL ITS DATA? This cannot be undone.') . '">Delete with data</button></form></div>'
                    . ($files ? '<form method="post" class="row" style="margin-top:8px"><input type="hidden" name="action" value="app_restore"><input type="hidden" name="id" value="' . $h($id) . '"><select name="file">' . implode('', array_map(fn($f) => '<option>' . $h($f) . '</option>', $files)) . '</select><button data-confirm="Put this backup back? The state of now is saved first.">Restore</button></form>' : '')
                    . '</details>';
            } else {
                $body = '<p class="m">' . $h($st['version'] ?? '') . '</p><div class="a">' . $btn($id, 'remove', 'Remove', 'Remove ' . $a['name'] . ' from this machine?') . '</div>';
            }
            $mine .= '<div class="card ap"><div class="ap-h">' . $icon . '<div><b>' . $h($a['name']) . '</b><small>' . $h(($st['host'] ?? '') ?: $a['cat']) . '</small></div><span class="b ' . ($on ? 'on' : 'off') . '">' . ($on ? (!empty($st['lock']) ? 'locked' : 'running') : 'stopped') . '</span></div>' . $body . '</div>';
        }
        $chips = '<button type="button" class="ap-chip sel" data-c="">All</button>';
        foreach ($cats as $c) $chips .= '<button type="button" class="ap-chip" data-c="' . $h($c) . '">' . $h($c) . '</button>';
        return '<style>
.ap{display:flex;flex-direction:column;gap:8px}.ap .m{margin:0;flex:1}.ap-h{display:flex;gap:10px;align-items:center}.ap-h>div{flex:1;min-width:0}.ap-h small{display:block;color:var(--muted);font-size:11px;overflow:hidden;text-overflow:ellipsis}
.ap-ic{width:36px;height:36px;border-radius:9px;display:grid;place-items:center;color:#fff;font-weight:700;font-size:17px;flex:none}
.ap-form{display:flex;flex-direction:column;gap:8px;margin-top:8px}.ap>.ap-form{margin-top:0}.ap-go,.ap-open{border-color:var(--accent);color:var(--accent)}.ap .ap-l{align-self:flex-start;border:0;background:none;padding:0;color:var(--muted);font-weight:500}
.ap summary{cursor:pointer;font-size:12px;font-weight:600;color:var(--accent)}.ap form{margin:0}.ap-chips{display:flex;flex-wrap:wrap;gap:6px;margin-bottom:12px}.ap-chip.sel{border-color:var(--accent);color:var(--accent)}
.ap-kv{display:flex;gap:8px;font-size:12px;margin-top:6px;color:var(--muted)}.ap-kv code{color:var(--text);user-select:all;word-break:break-all}</style>'
            . ($mine ? '<h3>Installed</h3><div class="grid">' . $mine . '</div>' : '')
            . '<h3>App store <span style="text-transform:none;letter-spacing:0">' . count($all) . ' apps</span></h3><div class="ap-chips">' . $chips . '</div><div class="grid" id="apShop">' . $shop . '</div>'
            . '<p class="m" style="margin-top:14px">Names and trademarks belong to their owners. Each app has its own licence. Apps run in Docker, separated from your websites; Docker is installed with the first app.</p>'
            . '<script>document.querySelectorAll(".ap-chip").forEach(c=>c.onclick=()=>{document.querySelectorAll(".ap-chip").forEach(x=>x.classList.toggle("sel",x===c));document.querySelectorAll("#apShop .ap").forEach(x=>x.style.display=!c.dataset.c||x.dataset.cat===c.dataset.c?"":"none")});</script>';
    },
];
