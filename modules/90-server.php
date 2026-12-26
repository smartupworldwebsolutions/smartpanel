<?php
// 90-server.php — Lightweight Ubuntu Server Control Module (Plesk/aaPanel style)

$srv_exec = function(string $cmd): string {
    return trim((string)shell_exec($cmd . ' 2>&1'));
};

return [
    'id' => 'server-tools',
    'actions' => [
        'kill_pid' => function(array $post) use ($srv_exec) {
            $pid = (int)($post['pid'] ?? 0);
            if ($pid <= 1) return ['notice' => 'Error: Invalid PID.'];
            $out = $srv_exec("kill -TERM {$pid}");
            return ['notice' => $out === '' ? "Sent SIGTERM to PID {$pid}." : "kill output: {$out}"];
        },
        'srv_reload_caddy' => function() use ($srv_exec) {
            $out = $srv_exec('if systemctl is-active -q caddy; then sudo -n systemctl reload caddy; else sudo -n systemctl restart caddy; fi');
            return ['notice' => $out === '' ? 'Caddy reloaded.' : "Caddy: {$out}"];
        },
        'srv_restart_pma' => function() use ($srv_exec) {
            $out = $srv_exec('sudo -n systemctl restart pma.service');
            $state = $srv_exec('systemctl is-active pma.service');
            return ['notice' => "phpMyAdmin (pma.service): {$state}" . ($out !== '' ? "\n{$out}" : '')];
        },
        'srv_apt_clean' => function() use ($srv_exec) {
            $out = $srv_exec('sudo -n apt-get clean');
            return ['notice' => $out === '' ? 'APT package cache cleared.' : "apt-get clean: {$out}"];
        },
    ],
    'render' => function(array $ctx) use ($srv_exec): string {
        if (($ctx['tab'] ?? '') !== 'server') return '';

        $os = $srv_exec("lsb_release -ds 2>/dev/null || grep PRETTY_NAME /etc/os-release | cut -d= -f2 | tr -d '\"'");
        $kernel = $srv_exec('uname -r');
        $uptime = $srv_exec('uptime -p');
        $load = $srv_exec("awk '{print $1\" \"$2\" \"$3}' /proc/loadavg");
        $cores = $srv_exec('nproc');
        $mem = $srv_exec('free -h');
        $base = escapeshellarg($ctx['base_dir'] ?? '/mnt/wsl-sites');
        $df = $srv_exec('df -h / ' . $base . ' 2>/dev/null');
        $mount = $srv_exec('mountpoint ' . $base . ' 2>/dev/null || echo "NOT MOUNTED"');
        $ports = $srv_exec('ss -tlnp 2>/dev/null | head -n 30');
        $procs = $srv_exec('ps -eo pid,user,%cpu,%mem,comm --sort=-%mem | head -n 16');
        $apt = panel_cached_cmd('apt', 'apt list --upgradable | tail -n +2 | head -n 20', 3600);
        $exts = implode(', ', get_loaded_extensions());

        ob_start();
        ?>
        <h3>System Overview</h3>
        <div class="stats">
          <div class="stat">OS<b><?= htmlspecialchars($os) ?></b></div>
          <div class="stat">Kernel<b><?= htmlspecialchars($kernel) ?></b></div>
          <div class="stat">CPU Cores<b><?= htmlspecialchars($cores) ?></b></div>
          <div class="stat">Load Avg<b><?= htmlspecialchars($load) ?></b></div>
          <div class="stat">Uptime<b><?= htmlspecialchars($uptime) ?></b></div>
          <?php if (panel_mode() === 'local'): ?><div class="stat">VHDX Mount<b><?= htmlspecialchars(strpos($mount, 'is a mountpoint') !== false ? 'Mounted' : 'Not Mounted') ?></b></div><?php endif; ?>
        </div>

        <h3>Quick Server Actions</h3>
        <div class="card">
          <div class="a">
            <form method="post" style="display:inline"><button name="action" value="srv_reload_caddy">Reload Caddy</button></form>
            <form method="post" style="display:inline"><button name="action" value="srv_restart_pma">Start / Check phpMyAdmin</button></form>
            <form method="post" style="display:inline"><button name="action" value="srv_apt_clean">Clear APT Cache</button></form>
            <form method="post" style="display:inline"><button name="action" value="drop_cache">Drop Page Cache</button></form>
          </div>
        </div>

        <h3>Memory &amp; Storage</h3>
        <div class="grid">
          <div class="panel" style="margin:0"><div class="top"><span>Memory / Swap (<code>free -h</code>)</span></div><pre><?= htmlspecialchars($mem) ?></pre></div>
          <div class="panel" style="margin:0"><div class="top"><span>Disk Usage (<code>df -h</code>)</span></div><pre><?= htmlspecialchars($df) ?></pre></div>
        </div>

        <h3>Top Processes (by RAM)</h3>
        <div class="card">
          <form method="post" class="row" style="margin-bottom:10px">
            <input type="hidden" name="action" value="kill_pid">
            <label>Kill PID<input type="text" name="pid" placeholder="e.g. 1234" style="width:110px" required></label>
            <button type="submit" class="btn-warn">Send SIGTERM</button>
          </form>
          <pre style="margin:0;font-size:12px;color:#cbd5e1;overflow-x:auto"><?= htmlspecialchars($procs) ?></pre>
        </div>

        <h3>Listening Ports (<code>ss -tlnp</code>)</h3>
        <div class="panel"><pre><?= htmlspecialchars($ports ?: 'No output') ?></pre></div>

        <h3>Ubuntu Upgradable Packages</h3>
        <div class="panel"><pre><?= htmlspecialchars($apt ?: 'All packages appear up to date.') ?></pre></div>

        <h3>PHP Runtime &amp; Extensions</h3>
        <div class="card m">
          <strong>PHP <?= htmlspecialchars(PHP_VERSION) ?></strong> &middot;
          Memory: <code><?= htmlspecialchars(ini_get('memory_limit')) ?></code> &middot;
          Upload: <code><?= htmlspecialchars(ini_get('upload_max_filesize')) ?></code> &middot;
          Post Max: <code><?= htmlspecialchars(ini_get('post_max_size')) ?></code>
          <div style="margin-top:8px;font-size:11px;opacity:.8"><?= htmlspecialchars($exts) ?></div>
        </div>
        <?php
        return ob_get_clean();
    },
];