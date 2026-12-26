<?php
$discover_services = function (): array {
    $units = [];
    // Discover custom units in /etc/systemd/system/
    foreach (glob('/etc/systemd/system/*.service') ?: [] as $f) {
        $name = basename($f);
        if (strpos($name, '@') !== false) continue;
        $units[$name] = true;
    }
    $units['mariadb.service'] = true;
    $found = panel_units(array_keys($units));
    ksort($found);
    return $found;
};
// Asked once per request and only by the pages that need it (it ran on every page before).
$services = function () use ($discover_services): array {
    static $list = null;
    return $list ??= $discover_services();
};
$do = function (string $verb) use ($services): callable {
    return function (array $p, array $ctx) use ($verb, $services): array {
        $u = (string)($p['unit'] ?? '');
        if (!isset($services()[$u])) return ['notice' => 'Error: unknown service.'];
        if ($u === 'smartpanel.service' && $verb !== 'enable') {
            if ($verb !== 'restart') return ['notice' => 'Error: that would switch off this panel itself.'];
            shell_exec('(sleep 1; sudo -n systemctl restart smartpanel.service) >/dev/null 2>&1 &');
            return ['notice' => 'The panel restarts now. Reload the page in a few seconds.'];
        }
        $out = trim((string)shell_exec('sudo -n systemctl ' . $verb . ' ' . escapeshellarg($u) . ' 2>&1 && echo OK'));
        return ['notice' => str_ends_with($out, 'OK') ? "{$u}: {$verb} done." : "Error: {$u} {$verb}: {$out}"];
    };
};

return [
    'id' => 'services',
    'actions' => [
        'svc_start'   => $do('start'),
        'svc_stop'    => $do('stop'),
        'svc_restart' => $do('restart'),
        'svc_enable'  => $do('enable'),
        'svc_disable' => $do('disable'),
    ],
    'on_get' => function ($g) use ($services) {
        if (isset($g['log']) && (isset($services()[$g['log']]) || preg_match('/^wsl-site@[A-Za-z0-9._-]+\.service$/', (string)$g['log']))) {
            $u = $g['log'];
            return [
                'title'   => "Logs: $u (last 60 lines)",
                'content' => (string)shell_exec('sudo -n journalctl -u ' . escapeshellarg($u) . ' -n 60 --no-pager 2>&1'),
            ];
        }
        return null;
    },
    'render' => function () use ($services): string {
        $html = '<h3>Systemd Services (Auto-discovered)</h3><div class="grid">';
        foreach ($services() as $u => $sv) {
            $run  = $sv['active'];
            $boot = $sv['boot'];
            $html .= '<div class="card"><div class="top"><span>' . htmlspecialchars($u) . '</span>'
                . '<span class="b ' . ($run ? 'on' : 'off') . '">' . ($run ? 'RUNNING' : 'STOPPED') . '</span></div>'
                . '<div class="m">' . htmlspecialchars($sv['desc']) . '<br>Auto-start on boot: <b>' . ($boot ? 'ON' : 'OFF') . '</b></div>'
                . '<div class="a"><form method="post" style="display:inline"><input type="hidden" name="unit" value="' . htmlspecialchars($u) . '">'
                . '<button name="action" value="' . ($run ? 'svc_stop' : 'svc_start') . '">' . ($run ? 'Stop' : 'Start') . '</button>'
                . ($run ? ' <button name="action" value="svc_restart" class="btn-warn">Restart</button>' : '')
                . ' <button name="action" value="' . ($boot ? 'svc_disable' : 'svc_enable') . '" class="' . ($boot ? 'btn-boot-on' : '') . '">' . ($boot ? 'Disable Boot' : 'Enable Boot') . '</button>'
                . '</form><a href="/?log=' . urlencode($u) . '">Logs</a></div></div>';
        }
        return $html . '</div>';
    },
];