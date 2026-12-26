<?php
// 80-db-admin.php — Grouped Plesk/aaPanel module (DBs, Backups, WP URLs, Ubuntu Server, Logs)

$mod80_exec = function(string $cmd): string {
    return trim((string)shell_exec($cmd . ' 2>&1'));
};

$mod80_sql = function(string $sql) use ($mod80_exec): string {
    // through stdin: a password on the command line is visible in the process list
    $p = proc_open(['sudo', '-n', 'mariadb', '-N', '-B'], [['pipe', 'r'], ['pipe', 'w'], ['redirect', 1]], $io);
    if (!$p) return 'Error: could not start MariaDB.';
    fwrite($io[0], $sql);
    fclose($io[0]);
    $out = trim((string)stream_get_contents($io[1]));
    proc_close($p);
    return $out;
};

return [
    'id' => 'db-admin',
    'actions' => [
        'change_pma_pw' => function(array $post, array $ctx) use ($mod80_sql) {
            $pw = $post['pma_new_pw'] ?? '';
            if (strlen($pw) < 4) {
                return ['notice' => 'Error: Password must be at least 4 characters.'];
            }
            $s = addslashes($pw);
            $out = $mod80_sql("CREATE USER IF NOT EXISTS 'pma'@'localhost'; CREATE USER IF NOT EXISTS 'pma'@'127.0.0.1'; ALTER USER 'pma'@'localhost' IDENTIFIED BY '{$s}'; ALTER USER 'pma'@'127.0.0.1' IDENTIFIED BY '{$s}'; GRANT ALL PRIVILEGES ON *.* TO 'pma'@'localhost' WITH GRANT OPTION; GRANT ALL PRIVILEGES ON *.* TO 'pma'@'127.0.0.1' WITH GRANT OPTION; FLUSH PRIVILEGES;");
            return ['notice' => $out === '' ? "Updated password for phpMyAdmin user 'pma'." : "MariaDB: {$out}"];
        },
        'create_db' => function(array $post, array $ctx) use ($mod80_sql) {
            $db = preg_replace('/[^a-zA-Z0-9_]/', '', $post['new_db_name'] ?? '');
            $user = preg_replace('/[^a-zA-Z0-9_]/', '', $post['new_db_user'] ?? '') ?: $db;
            $pw = $post['new_db_pw'] ?? '';
            if ($db === '' || strlen($pw) < 4) {
                return ['notice' => 'Error: Enter a valid DB name and password (4+ chars).'];
            }
            if (in_array(strtolower($user), ['root', 'pma', 'mysql'], true) || $mod80_sql("SELECT 1 FROM mysql.user WHERE User='{$user}' LIMIT 1") !== '') {
                return ['notice' => "Error: the user {$user} already exists. Type another user name."];
            }
            if ($mod80_sql("SELECT 1 FROM information_schema.schemata WHERE schema_name='{$db}'") !== '') {
                return ['notice' => "Error: the database {$db} already exists."];
            }
            $s = addslashes($pw);
            $out = $mod80_sql("CREATE DATABASE IF NOT EXISTS `{$db}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci; CREATE USER IF NOT EXISTS '{$user}'@'localhost' IDENTIFIED BY '{$s}'; GRANT ALL PRIVILEGES ON `{$db}`.* TO '{$user}'@'localhost'; CREATE USER IF NOT EXISTS '{$user}'@'127.0.0.1' IDENTIFIED BY '{$s}'; GRANT ALL PRIVILEGES ON `{$db}`.* TO '{$user}'@'127.0.0.1'; FLUSH PRIVILEGES;");
            return ['notice' => $out === '' ? "Created database '{$db}' and user '{$user}'." : "MariaDB: {$out}"];
        },
        'update_wp_url' => function(array $post, array $ctx) use ($mod80_sql) {
            $db = preg_replace('/[^a-zA-Z0-9_]/', '', $post['wp_db_name'] ?? '');
            $prefix = preg_replace('/[^a-zA-Z0-9_]/', '', $post['wp_prefix'] ?? 'wp_');
            $url = rtrim(trim($post['wp_new_url'] ?? ''), '/');
            if ($db === '' || !preg_match('#^https?://#', $url)) {
                return ['notice' => 'Error: Provide a valid DB name and http:// or https:// URL.'];
            }
            $u = addslashes($url);
            $out = $mod80_sql("UPDATE `{$db}`.`{$prefix}options` SET option_value='{$u}' WHERE option_name IN ('siteurl','home');");
            return ['notice' => $out === '' ? "Updated {$db} ({$prefix}options) siteurl & home -> {$url}" : "MariaDB: {$out}"];
        },
    ],
    'render' => function(array $ctx) use ($mod80_exec, $mod80_sql): string {
        $tab = $ctx['tab'] ?? 'databases';
        ob_start();

        if ($tab === 'websites') {
            ?>
            <h3>WordPress URL Switcher</h3>
            <div class="card">
              <form method="post" class="row">
                <input type="hidden" name="action" value="update_wp_url">
                <label>Database<input type="text" name="wp_db_name" placeholder="shop_db" style="width:160px" required></label>
                <label>Prefix<select name="wp_prefix" style="width:90px"><option value="wp_" selected>wp_</option><option value="wp2_">wp2_</option><option value="dev_">dev_</option><option value="suw_">suw_</option><option value="grd_">grd_</option><option value="app_">app_</option></select></label>
                <label>New URL<input type="text" name="wp_new_url" placeholder="http://shop.localhost" style="width:240px" required></label>
                <button type="submit">Update siteurl &amp; home</button>
              </form>
            </div>
            <?php
        }

        if ($tab === 'databases') {
            $raw = $mod80_sql("SELECT s.schema_name, ROUND(COALESCE(SUM(t.data_length + t.index_length), 0)/1024/1024, 2) FROM information_schema.schemata s LEFT JOIN information_schema.tables t ON t.table_schema = s.schema_name WHERE s.schema_name NOT IN ('information_schema','performance_schema','mysql','sys') GROUP BY s.schema_name ORDER BY s.schema_name;");
            $dbs = [];
            if ($raw !== '' && stripos($raw, 'ERROR') === false) {
                foreach (explode("\n", $raw) as $line) {
                    $p = explode("\t", $line);
                    if (count($p) === 2) $dbs[] = ['name' => $p[0], 'mb' => $p[1]];
                }
            }
            ?>
            <h3>phpMyAdmin &amp; New Database</h3>
            <div class="grid">
              <form method="post" class="card">
                <input type="hidden" name="action" value="change_pma_pw">
                <div class="top">Change phpMyAdmin Password (<code>pma</code>)</div>
                <div class="row" style="margin-top:8px">
                  <label style="flex:1">New Password<input type="password" name="pma_new_pw" placeholder="Enter new password" required></label>
                  <button type="submit">Update</button>
                </div>
              </form>
              <form method="post" class="card">
                <input type="hidden" name="action" value="create_db">
                <div class="top">Create Database + User</div>
                <div class="row" style="margin-top:8px">
                  <label>DB Name<input type="text" name="new_db_name" placeholder="site_dev" style="width:120px" required></label>
                  <label>User<input type="text" name="new_db_user" placeholder="auto" style="width:100px"></label>
                  <label>Password<input type="password" name="new_db_pw" placeholder="Password" style="width:120px" required></label>
                  <button type="submit">Create</button>
                </div>
              </form>
            </div>
            <h3>MariaDB Databases</h3>
            <table class="tbl">
              <thead><tr><th>Database</th><th>Size</th><th>Tools</th></tr></thead>
              <tbody>
              <?php foreach ($dbs as $d): ?>
                <tr>
                  <td><code><?= htmlspecialchars($d['name']) ?></code></td>
                  <td><?= htmlspecialchars($d['mb']) ?> MB</td>
                  <td>
                    <a href="<?= htmlspecialchars(panel_db_url((string)$d['name'])) ?>" target="_blank">Open in phpMyAdmin</a>
                    <form method="post" style="display:inline;margin-left:6px">
                      <input type="hidden" name="action" value="backup_db">
                      <input type="hidden" name="backup_db_name" value="<?= htmlspecialchars($d['name']) ?>">
                      <button type="submit">Back up</button>
                    </form>
                  </td>
                </tr>
              <?php endforeach; ?>
              </tbody>
            </table>
            <?php
        }

        if ($tab === 'logs') {
            $pmaLog = $mod80_exec("sudo -n journalctl -u pma -n 30 --no-pager 2>/dev/null");
            $caddyLog = $mod80_exec("sudo -n journalctl -u caddy -n 30 --no-pager 2>/dev/null");
            $sbLog = $mod80_exec("sudo -n journalctl -u smartbot -n 30 --no-pager 2>/dev/null");
            ?>
            <h3>phpMyAdmin Log</h3>
            <div class="panel"><pre><?= htmlspecialchars($pmaLog ?: '(empty)') ?></pre></div>
            <h3>Caddy Service Log</h3>
            <div class="panel"><pre><?= htmlspecialchars($caddyLog ?: '(no entries)') ?></pre></div>
            <?php if ($sbLog !== ''): ?><h3>SmartBot Service Log</h3>
            <div class="panel"><pre><?= htmlspecialchars($sbLog) ?></pre></div><?php endif; ?>
            <?php
        }

        return ob_get_clean();
    },
];