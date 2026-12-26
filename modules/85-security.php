<?php
// Firewall (UFW / firewalld) & Fail2Ban Security Module
// Auto-registers a "Security" tab in the sidebar.
// Safe read-only preview in local WSL mode; full controls in server mode.

return [
    'id'       => 'security',
    'tabs'     => ['security'],
    'order'    => 10,
    'tab_meta' => [
        'security' => ['label' => 'Security', 'order' => 45],
    ],
    'actions'  => [
        'sec_ufw_allow' => function (array $post, array $ctx) {
            if (panel_mode() !== 'server') {
                return ['notice' => 'Blocked in local WSL mode. Switch to server mode on a VPS to modify firewall rules.'];
            }
            $port = trim((string)($post['port'] ?? ''));
            if (in_array($port, ['3306', '8090', '8091'], true)) return ['notice' => 'Error: the database and this panel must not be open to the internet.'];
            $proto = ($post['proto'] ?? 'tcp') === 'udp' ? 'udp' : 'tcp';
            if (!preg_match('/^\d{1,5}$/', $port) || (int)$port < 1 || (int)$port > 65535) {
                return ['notice' => 'Invalid port number.'];
            }
            if (trim((string)shell_exec('command -v ufw')) !== '') {
                $out = shell_exec('sudo -n ufw allow ' . escapeshellarg($port . '/' . $proto) . ' 2>&1');
            } elseif (trim((string)shell_exec('command -v firewall-cmd')) !== '') {
                $out = shell_exec('sudo -n firewall-cmd --permanent --add-port=' . escapeshellarg($port . '/' . $proto) . ' 2>&1 && sudo -n firewall-cmd --reload 2>&1');
            } else {
                return ['notice' => 'Neither UFW nor firewalld is installed.'];
            }
            return ['notice' => 'Firewall updated: ' . trim((string)$out)];
        },
        'sec_f2b_unban' => function (array $post, array $ctx) {
            if (panel_mode() !== 'server') {
                return ['notice' => 'Blocked in local WSL mode.'];
            }
            $jail = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)($post['jail'] ?? 'sshd'));
            $ip = trim((string)($post['ip'] ?? ''));
            if (!filter_var($ip, FILTER_VALIDATE_IP)) {
                return ['notice' => 'Invalid IP address.'];
            }
            $out = shell_exec('sudo -n fail2ban-client set ' . escapeshellarg($jail) . ' unbanip ' . escapeshellarg($ip) . ' 2>&1');
            return ['notice' => 'Fail2Ban unban: ' . trim((string)$out)];
        },
    ],
    'render'   => function (array $ctx) {
        $isServer = (function_exists('panel_mode') ? panel_mode() : 'local') === 'server';
        $hasUfw   = trim((string)shell_exec('command -v ufw 2>/dev/null')) !== '';
        $hasFwCmd = trim((string)shell_exec('command -v firewall-cmd 2>/dev/null')) !== '';
        $hasF2b   = trim((string)shell_exec('command -v fail2ban-client 2>/dev/null')) !== '';

        $fwType = $hasUfw ? 'UFW (Ubuntu/Debian)' : ($hasFwCmd ? 'firewalld (CentOS/Alma/Rocky)' : 'None detected');
        $fwStatus = 'Not installed';
        if ($hasUfw) {
            $fwStatus = trim((string)shell_exec('sudo -n ufw status 2>/dev/null')) ?: 'Installed (requires sudo in server mode)';
        } elseif ($hasFwCmd) {
            $fwStatus = trim((string)shell_exec('sudo -n firewall-cmd --list-all 2>/dev/null')) ?: 'Installed (requires sudo in server mode)';
        }

        $f2bStatus = 'Not installed';
        if ($hasF2b) {
            $f2bStatus = trim((string)shell_exec('sudo -n fail2ban-client status 2>/dev/null')) ?: 'Installed (requires sudo in server mode)';
        }
        ?>
        <div class="card" style="background:#1e293b;border:1px solid #334155;border-radius:10px;padding:20px;margin-bottom:16px;">
          <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px;">
            <h2 style="margin:0;font-size:18px;color:#f8fafc;">Firewall &amp; Intrusion Protection</h2>
            <span style="padding:4px 10px;border-radius:999px;font-size:12px;font-weight:600;background:<?= $isServer ? '#065f46' : '#1e3a8a' ?>;color:#f8fafc;">
              <?= $isServer ? 'SERVER MODE (ACTIVE)' : 'LOCAL WSL MODE (READ-ONLY)' ?>
            </span>
          </div>
          <p style="margin:0 0 12px;color:#94a3b8;font-size:13px;">
            Detected Firewall: <strong style="color:#e2e8f0;"><?= htmlspecialchars($fwType) ?></strong>
            &nbsp;|&nbsp;
            Fail2Ban: <strong style="color:#e2e8f0;"><?= $hasF2b ? 'Installed' : 'Not installed' ?></strong>
          </p>
          <pre style="background:#0f172a;border:1px solid #334155;border-radius:8px;padding:12px;color:#cbd5e1;font-size:12px;overflow:auto;max-height:220px;margin:0;"><?= htmlspecialchars($fwStatus) ?></pre>
        </div>

        <div class="card" style="background:#1e293b;border:1px solid #334155;border-radius:10px;padding:20px;margin-bottom:16px;">
          <h3 style="margin:0 0 10px;font-size:15px;color:#f8fafc;">Open Firewall Port</h3>
          <form method="post" style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;">
            <input type="hidden" name="action" value="sec_ufw_allow">
            <select name="port"><option value="22">22 (SSH)</option><option value="80">80 (HTTP)</option><option value="443" selected>443 (HTTPS)</option><option value="21">21 (FTP)</option><option value="8080">8080 (other app)</option><option value="8443">8443 (Alt HTTPS)</option></select>
            <select name="proto" style="padding:8px 12px;border-radius:6px;border:1px solid #334155;background:#0f172a;color:#f8fafc;">
              <option value="tcp">TCP</option>
              <option value="udp">UDP</option>
            </select>
            <button type="submit" <?= $isServer ? '' : 'disabled' ?>
              style="padding:8px 16px;border:0;border-radius:6px;background:<?= $isServer ? '#3b82f6' : '#475569' ?>;color:#fff;font-weight:600;cursor:<?= $isServer ? 'pointer' : 'not-allowed' ?>;">
              Allow Port
            </button>
          </form>
        </div>

        <div class="card" style="background:#1e293b;border:1px solid #334155;border-radius:10px;padding:20px;">
          <h3 style="margin:0 0 10px;font-size:15px;color:#f8fafc;">Fail2Ban Status</h3>
          <pre style="background:#0f172a;border:1px solid #334155;border-radius:8px;padding:12px;color:#cbd5e1;font-size:12px;overflow:auto;max-height:200px;margin:0 0 14px;"><?= htmlspecialchars($f2bStatus) ?></pre>
          <form method="post" style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;">
            <input type="hidden" name="action" value="sec_f2b_unban">
            <select name="jail"><option value="sshd" selected>sshd</option><option value="nginx-http-auth">nginx-http-auth</option><option value="caddy">caddy</option><option value="wordpress">wordpress</option><option value="phpmyadmin">phpmyadmin</option><option value="recidive">recidive</option></select>
            <input type="text" name="ip" placeholder="IP to unban" required
              style="padding:8px 12px;border-radius:6px;border:1px solid #334155;background:#0f172a;color:#f8fafc;width:180px;">
            <button type="submit" <?= $isServer ? '' : 'disabled' ?>
              style="padding:8px 16px;border:0;border-radius:6px;background:<?= $isServer ? '#10b981' : '#475569' ?>;color:#fff;font-weight:600;cursor:<?= $isServer ? 'pointer' : 'not-allowed' ?>;">
              Unban IP
            </button>
          </form>
        </div>
        <?php
    },
];
