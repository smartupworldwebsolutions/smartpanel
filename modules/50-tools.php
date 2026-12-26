<?php
return [
    'id' => 'tools',
    'actions' => [
        'drop_cache' => function () {
            shell_exec('sync; echo 3 | sudo -n tee /proc/sys/vm/drop_caches >/dev/null 2>&1');
            return ['redirect' => '/?msg=cache'];
        },
        'git_pull' => function () {
            $dir = escapeshellarg(dirname(__DIR__));
            $dirty = trim((string)shell_exec('git -C ' . $dir . ' status --porcelain --untracked-files=no 2>&1'));
            if ($dirty !== '') {
                return ['notice' => "Error: panel folder has unsaved local edits, not updating (commit or stash them first):\n" . $dirty];
            }
            $before = trim((string)shell_exec('git -C ' . $dir . ' rev-parse --short HEAD 2>/dev/null'));
            $out = trim((string)shell_exec('git -C ' . $dir . ' pull --ff-only origin main 2>&1'));
            $after = trim((string)shell_exec('git -C ' . $dir . ' rev-parse --short HEAD 2>/dev/null'));
            // Lint every PHP file after the update so a broken file is reported at once
            $bad = [];
            foreach (array_merge(glob(dirname(__DIR__) . '/*.php') ?: [], glob(__DIR__ . '/*.php') ?: []) as $f) {
                if (basename($f) === 'adminer.php') continue;
                $l = (string)shell_exec('php -l ' . escapeshellarg($f) . ' 2>&1');
                if (strpos($l, 'No syntax errors') === false) $bad[] = trim($l);
            }
            $msg = ($before === $after ? "Already up to date ({$after})." : "Updated {$before} -> {$after}.") . ($out !== '' ? "\n" . $out : '');
            // Services, Caddy and new tools follow the new code by themselves (own unit: the panel restarts)
            if (!$bad && $before !== $after) {
                $me = trim((string)shell_exec('id -un'));
                shell_exec('sudo -n systemd-run --collect --unit=smartpanel-apply --uid=' . escapeshellarg($me)
                    . ' bash ' . escapeshellarg(dirname(__DIR__) . '/scripts/apply.sh') . ' >/dev/null 2>&1');
                $msg .= "\nThe panel restarts now. Reload the page in half a minute.";
            }
            if ($bad) $msg = "Error: update pulled but PHP lint FAILED:\n" . implode("\n", $bad) . "\n\n" . $msg;
            return ['notice' => $msg];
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
        return ($ctx['tab'] ?? '') === 'settings' ? '<h3>This panel</h3><div class="stats">' . $html . '</div>' : '';
    },
];
