<?php
// Backups: the Backup Manager (scripts/vault.py, restic) and single files (scripts/backup.py).
// Long work runs in the background; index.php shows the progress.
if (!function_exists('vault_conf')) {
    define('VAULT_TYPES', ['sftp' => 'SFTP server', 'ftp' => 'FTP server', 's3' => 'S3 storage (Amazon, Backblaze, Wasabi, DigitalOcean...)', 'rclone' => 'Google Drive, Dropbox, OneDrive... (name from rclone config)', 'local' => 'Another folder or disk']);
    define('VAULT_INCLUDE', ['files' => 'Website files', 'db' => 'Databases', 'apps' => 'App data', 'settings' => 'Panel settings']);
    define('VAULT_KEEP', ['last' => ['Newest', 3], 'daily' => ['Daily', 7], 'weekly' => ['Weekly', 4], 'monthly' => ['Monthly', 6]]);

    function vault_json(string $name): array {
        $d = json_decode((string)@file_get_contents(panel_config_dir() . '/' . $name), true);
        return is_array($d) ? $d : [];
    }
    function vault_conf(): array {
        $c = vault_json('vault.json');
        $c += ['include' => array_keys(VAULT_INCLUDE), 'exclude' => [], 'skip_logs' => false, 'places' => [], 'keep' => array_map(fn($x) => $x[1], VAULT_KEEP)];
        $c['places'] = array_merge([['id' => 'local', 'type' => 'local', 'name' => 'This computer']], array_values(array_filter($c['places'], fn($p) => ($p['id'] ?? '') !== 'local')));
        return $c;
    }
    function vault_save(callable $change): bool {
        $f = panel_config_dir() . '/vault.json';
        $lk = @fopen($f . '.lock', 'c');
        if (!$lk) return false;
        flock($lk, LOCK_EX);
        $ok = file_put_contents($f . '.tmp', json_encode($change(vault_conf()), JSON_PRETTY_PRINT)) !== false && @chmod($f . '.tmp', 0600) && rename($f . '.tmp', $f);
        flock($lk, LOCK_UN);
        return $ok;
    }
    function vault_start(array $input): array {
        return panel_job_start('vault.py', $input);
    }
    function vault_what(string $what): string {
        [$kind, $name] = array_pad(explode(':', $what, 2), 2, '');
        return $kind === 'site' ? $name : ($kind === 'app' ? "App: $name" : 'Panel settings');
    }

    // The Backup Manager part of the page.
    function vault_page(array $ctx, array $sites): string {
        $h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES);
        $c = vault_conf();
        $index = vault_json('vault-index.json');
        $places = array_column($c['places'], null, 'id');
        $pid = (string)($_GET['bk_place'] ?? 'local');
        if (!isset($places[$pid])) $pid = 'local';
        $snaps = $index[$pid] ?? [];
        $task = vault_json('automation.json')['tasks']['vault'] ?? [];
        $last = vault_json('automation-state.json')['vault'] ?? [];
        $opt = function (array $list, $sel = null) use ($h) {
            $o = '';
            foreach ($list as $k => $v) $o .= '<option value="' . $h($k) . '"' . ((string)$sel === (string)$k ? ' selected' : '') . '>' . $h($v) . '</option>';
            return $o;
        };
        $checks = function (string $name, array $list, array $on) use ($h) {
            $o = '';
            foreach ($list as $k => $v) $o .= '<label style="flex-direction:row;gap:6px"><input type="checkbox" name="' . $name . '[]" value="' . $h($k) . '"' . (in_array($k, $on) ? ' checked' : '') . '> ' . $h($v) . '</label>';
            return $o;
        };
        $hidden = fn(array $v) => implode('', array_map(fn($k) => '<input type="hidden" name="' . $h($k) . '" value="' . $h($v[$k]) . '">', array_keys($v)));

        // ---- looking inside one backup
        $browse = (string)($_GET['bk_browse'] ?? '');
        if (preg_match('/^[0-9a-f]{8}$/', $browse)) {
            $path = trim((string)($_GET['bk_path'] ?? ''), '/');
            $cmd = 'PANEL_MODE=' . panel_mode() . ' PANEL_BASE_DIR=' . escapeshellarg(panel_base_dir()) . ' timeout 120 python3 ' . escapeshellarg(dirname(__DIR__) . '/scripts/vault.py')
                . ' ls ' . escapeshellarg($browse) . ' ' . escapeshellarg($pid) . ' ' . escapeshellarg($path) . ' 2>/dev/null';
            $r = json_decode((string)shell_exec($cmd), true) ?: ['error' => 'The backup could not be read.'];
            $link = fn(string $p) => '/?' . http_build_query(['tab' => 'backups', 'bk_place' => $pid, 'bk_browse' => $browse, 'bk_path' => $p]);
            $o = '<h3>Files inside the backup</h3><p><a href="/?tab=backups&bk_place=' . $h($pid) . '">&larr; All backups</a> &nbsp; <code>/' . $h($path) . '</code>'
                . ($path !== '' ? ' &nbsp; <a href="' . $h($link(str_contains($path, '/') ? dirname($path) : '')) . '">Up one folder</a>' : '') . '</p>';
            if (isset($r['error'])) return $o . '<div class="card">' . $h($r['error']) . '</div>';
            $o .= '<form method="post">' . $hidden(['action' => 'vault_restore', 'part' => 'pick', 'place' => $pid, 'id' => $browse]) . '<table class="tbl"><thead><tr><th></th><th>Name</th><th>Size</th></tr></thead><tbody>';
            foreach ($r['items'] as $x) {
                $full = ltrim("$path/{$x['name']}", '/');
                $o .= '<tr><td><input type="checkbox" name="paths[]" value="' . $h($full) . '" aria-label="' . $h($x['name']) . '"></td><td>'
                    . ($x['dir'] ? '&#128193; <a href="' . $h($link($full)) . '">' . $h($x['name']) . '</a>' : '&#128196; ' . $h($x['name']))
                    . '</td><td class="m">' . ($x['dir'] ? '' : $h(max(1, round($x['size'] / 1024)) . ' KB')) . '</td></tr>';
            }
            return $o . '</tbody></table><button data-confirm="Restore the ticked items? The current versions are saved first.">Restore ticked items</button></form>';
        }

        $o = '<style>.bk-tab{display:inline-block;border:1px solid #475569;border-radius:6px;padding:5px 11px;margin-right:6px;font-size:12px;text-decoration:none}.bk-tab.sel{border-color:var(--accent);color:var(--accent)}#bkPlace [hidden]{display:none}input[type=number]{background:var(--sidebar);color:var(--text);border:1px solid #475569;border-radius:6px;padding:6px 9px;font-size:12px}textarea{background:var(--sidebar);color:var(--text);border:1px solid #475569;border-radius:6px;padding:6px 9px}</style><h3>Back up now</h3><div class="card"><form method="post" class="row">' . $hidden(['action' => 'vault_backup'])
            . '<label>Website<select name="site"><option value="">Everything</option>' . implode('', array_map(fn($s) => '<option>' . $h($s) . '</option>', $sites)) . '</select></label>'
            . $checks('include', VAULT_INCLUDE, $c['include'])
            . (count($places) > 1 ? $checks('places', array_map(fn($p) => $p['name'], $places), array_keys($places)) : '')
            . '<label>Note (optional)<input type="text" name="note" maxlength="60" placeholder="before the update"></label><button>Back up</button></form>'
            . '<p class="m" style="margin:10px 0 0">Only what changed is stored, so later backups are small and fast. Every entry below restores completely. All of it is encrypted.</p></div>';

        $o .= '<h3>Schedule</h3><div class="card"><form method="post" class="row">' . $hidden(['action' => 'vault_schedule'])
            . '<label>Back up everything<select name="every">' . $opt(['off' => 'Not by itself', 'hour' => 'Every hour', 'day' => 'Every day', 'week' => 'Every week', 'month' => 'Every month (day 1)'], empty($task['on']) ? 'off' : $task['every']) . '</select></label>'
            . '<label>Day (weekly)<select name="dow">' . $opt(AUTO_DAYS, $task['dow'] ?? 0) . '</select></label>'
            . '<label>Time<input type="text" name="at" size="5" value="' . $h($task['at'] ?? '02:30') . '"></label>';
        foreach (VAULT_KEEP as $k => [$label, $def]) $o .= '<label>Keep: ' . $label . '<input type="number" name="keep_' . $k . '" min="0" max="999" style="width:5em" value="' . (int)($c['keep'][$k] ?? $def) . '"></label>';
        $o .= '<label style="flex-direction:row;gap:6px"><input type="checkbox" name="tell" value="1"' . (!empty($task['tell']) ? ' checked' : '') . '> Message me when it works too</label><button>Save schedule</button></form>'
            . '<p class="m" style="margin:10px 0 0">Old scheduled backups are removed by these numbers. Backups you make by hand stay until you delete them. Problem messages are set up on the Autopilot page.'
            . (!empty($last['last']) ? ' Last run: ' . date('Y-m-d H:i', (int)$last['last']) . ' &ndash; ' . (!empty($last['ok']) ? 'fine' : '<strong>' . $h($last['text'] ?? 'running') . '</strong>') . '.' : '') . '</p></div>';

        $o .= '<h3>Restore points</h3><p>';
        foreach ($places as $id => $p) $o .= '<a class="bk-tab' . ($id === $pid ? ' sel' : '') . '" href="/?tab=backups&bk_place=' . $h($id) . '">' . $h($p['name']) . ' (' . count($index[$id] ?? []) . ')</a> ';
        $o .= '</p><div class="row">';
        foreach (['vault_refresh' => 'Refresh list', 'vault_check' => 'Check the backups are healthy'] as $a => $label) $o .= '<form method="post">' . $hidden(['action' => $a, 'place' => $pid]) . '<button>' . $label . '</button></form>';
        $o .= '</div>';
        if (!$snaps) $o .= '<div class="card m">Nothing here yet.</div>';
        else {
            $o .= '<table class="tbl"><thead><tr><th>Date</th><th>What</th><th>How</th><th></th></tr></thead><tbody>';
            foreach ($snaps as $s) {
                $kind = explode(':', $s['what'])[0];
                $name = vault_what($s['what']);
                $o .= '<tr><td>' . $h(date('Y-m-d H:i', strtotime($s['time']))) . '</td><td>' . $h($name) . ($s['note'] !== '' ? '<br><span class="m">' . $h($s['note']) . '</span>' : '') . '</td><td class="m">' . ($s['auto'] ? 'Scheduled' : 'By hand') . '</td>'
                    . '<td><form method="post" class="a" style="margin:0">' . $hidden(['place' => $pid, 'id' => $s['id']]);
                if ($kind === 'site') {
                    foreach (['all' => 'Restore', 'files' => 'Files only', 'db' => 'Database only'] as $part => $label)
                        $o .= '<button name="part" value="' . $part . '" data-vault="vault_restore" data-confirm="' . $h("$label: $name as it was on " . substr($s['time'], 0, 10) . '? What is there now is saved first.') . '">' . $label . '</button>';
                    $o .= '<a href="/?' . $h(http_build_query(['tab' => 'backups', 'bk_place' => $pid, 'bk_browse' => $s['id']])) . '">Pick files</a>';
                } elseif ($kind === 'app') {
                    $o .= '<button data-vault="vault_restore">Get app data</button>';
                }
                $o .= '<button data-vault="vault_download">Download</button><button data-vault="vault_delete" class="btn-warn" data-confirm="Delete this backup for good?">Delete</button></form></td></tr>';
            }
            $o .= '</tbody></table>';
        }

        $o .= '<h3>Storage places</h3><div class="card">';
        foreach ($places as $id => $p) {
            $o .= '<form method="post" class="row">' . $hidden(['place' => $id]) . '<strong>' . $h($p['name']) . '</strong><span class="m">' . $h(($p['type'] === 'local' ? ($p['path'] ?? '') ?: $ctx['base_dir'] . '/backups/vault' : VAULT_TYPES[$p['type']] ?? $p['type'])) . '</span>'
                . '<button name="action" value="vault_test">Test</button>' . ($id !== 'local' ? '<button name="action" value="vault_place_remove" class="btn-warn" data-confirm="Forget this place? The backups stored there are not deleted.">Remove</button>' : '') . '</form>';
        }
        if (count($places) === 1) $o .= '<p class="m">These backups are on the same disk as your websites. Add a second place, so a broken disk cannot take both.</p>';
        $f = fn($n, $label, $types, $type = 'text', $ph = '') => '<label data-t="' . $types . '">' . $label . '<input type="' . $type . '" name="' . $n . '" placeholder="' . $h($ph) . '" autocomplete="off"></label>';
        $o .= '<details><summary>Add a place</summary><form method="post" class="row" id="bkPlace">' . $hidden(['action' => 'vault_place_add'])
            . '<label>Name<input type="text" name="name" required maxlength="30" placeholder="My server"></label><label>Type<select name="type">' . $opt(VAULT_TYPES) . '</select></label>'
            . $f('host', 'Server address', 'sftp ftp') . $f('port', 'Port', 'sftp ftp') . $f('user', 'User', 'sftp ftp') . $f('password', 'Password', 'sftp ftp', 'password')
            . '<label data-t="ftp" style="flex-direction:row;gap:6px"><input type="checkbox" name="tls" value="1" checked> Secure (FTPS)</label>'
            . $f('endpoint', 'Endpoint (empty = Amazon)', 's3', 'text', 'https://s3.eu-central-003.backblazeb2.com') . $f('bucket', 'Bucket', 's3') . $f('region', 'Region (optional)', 's3') . $f('key', 'Access key', 's3') . $f('secret', 'Secret key', 's3', 'password')
            . $f('path', 'Folder', 'sftp ftp s3 local rclone', 'text', 'backups') . '<button>Save and test</button></form></details></div>';

        $o .= '<h3>Leave out</h3><div class="card"><form method="post">' . $hidden(['action' => 'vault_exclude'])
            . '<textarea name="exclude" rows="3" style="width:100%" placeholder="one per line, for example  node_modules  or  *.zip">' . $h(implode("\n", $c['exclude'])) . '</textarea>'
            . '<label style="flex-direction:row;gap:6px"><input type="checkbox" name="skip_logs" value="1"' . ($c['skip_logs'] ? ' checked' : '') . '> Leave out log files</label><p class="m">The WordPress cache is always left out.</p><button>Save</button></form></div>';

        $key = trim((string)@file_get_contents(panel_config_dir() . '/vault-key.txt'));
        $o .= '<h3>Recovery key</h3><div class="card"><p><strong>Keep a copy of this key outside this computer.</strong> Without it nobody can open the backups, not even you.</p>'
            . ($key !== '' ? '<details><summary>Show the key</summary><p><code>' . $h($key) . '</code></p></details>' : '<p class="m">The key is made with your first backup.</p>')
            . '<details><summary>Use the key of older backups (new computer)</summary><form method="post" class="row">' . $hidden(['action' => 'vault_key'])
            . '<label>Recovery key<input type="password" name="key" required autocomplete="off"></label><button data-confirm="Replace the key of this panel? Keep the old one if it has backups.">Use this key</button></form></details></div>';

        return $o . <<<'JS'
<script>(()=>{
  const f = document.getElementById('bkPlace');
  if (f) { const show = () => f.querySelectorAll('[data-t]').forEach(x => x.hidden = !x.dataset.t.split(' ').includes(f.type.value)); f.elements.type.onchange = show; show(); }
  // one form per row, several actions: the button says which one
  document.querySelectorAll('[data-vault]').forEach(b => { b.addEventListener('click', () => {
    let i = b.form.querySelector('input[name=action]');
    if (!i) { i = document.createElement('input'); i.type = 'hidden'; i.name = 'action'; b.form.append(i); }
    i.value = b.dataset.vault;
  }); });
})();</script>
JS;
    }
}

return [
    'id'       => 'backups',
    'tabs'     => ['backups'],
    'order'    => 10,
    'actions'  => [
        'vault_backup' => function ($p, $ctx) {
            $inc = array_values(array_intersect(array_keys(VAULT_INCLUDE), (array)($p['include'] ?? [])));
            if (!$inc) return ['notice' => 'Error: tick what to back up.'];
            $site = (string)($p['site'] ?? '');
            return vault_start(['op' => 'backup', 'site' => $site === '' ? '' : panel_safe_name($site), 'include' => $inc,
                'places' => array_values(array_map('strval', (array)($p['places'] ?? []))), 'note' => (string)($p['note'] ?? '')]);
        },
        'vault_restore' => fn($p, $ctx) => vault_start(['op' => 'restore', 'place' => (string)($p['place'] ?? ''), 'id' => (string)($p['id'] ?? ''),
            'part' => in_array($p['part'] ?? '', ['files', 'db', 'pick'], true) ? $p['part'] : 'all', 'paths' => array_values(array_map('strval', (array)($p['paths'] ?? [])))]),
        'vault_download' => fn($p, $ctx) => vault_start(['op' => 'download', 'place' => (string)($p['place'] ?? ''), 'id' => (string)($p['id'] ?? '')]),
        'vault_delete'   => fn($p, $ctx) => vault_start(['op' => 'delete', 'place' => (string)($p['place'] ?? ''), 'id' => (string)($p['id'] ?? '')]),
        'vault_check'    => fn($p, $ctx) => vault_start(['op' => 'check', 'place' => (string)($p['place'] ?? '')]),
        'vault_test'     => fn($p, $ctx) => vault_start(['op' => 'test', 'place' => (string)($p['place'] ?? '')]),
        'vault_refresh'  => fn($p, $ctx) => vault_start(['op' => 'refresh', 'place' => (string)($p['place'] ?? '')]),
        'vault_schedule' => function ($p, $ctx) {
            $every = (string)($p['every'] ?? 'off');
            if (!in_array($every, ['off', 'hour', 'day', 'week', 'month'], true)) return ['notice' => 'Error: choose how often.'];
            if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string)($p['at'] ?? ''))) return ['notice' => 'Error: the time must look like 02:30.'];
            $keep = [];
            foreach (VAULT_KEEP as $k => $x) $keep[$k] = max(0, min(999, (int)($p["keep_$k"] ?? $x[1])));
            $task = ['kind' => 'vault', 'name' => 'Backup Manager', 'on' => $every !== 'off', 'every' => $every === 'off' ? 'day' : $every,
                'at' => $p['at'], 'dow' => max(0, min(6, (int)($p['dow'] ?? 0))), 'tell' => !empty($p['tell']), 'since' => time()];
            $ok = vault_save(function ($c) use ($keep) { $c['keep'] = $keep; return $c; })
                && auto_save(function ($d) use ($task) { $d['tasks']['vault'] = $task; return $d; });
            return ['notice' => $ok ? ($task['on'] ? 'Schedule saved.' : 'Saved: no backups by themselves.') : 'Error: could not be saved.'];
        },
        'vault_exclude' => function ($p, $ctx) {
            $lines = array_slice(array_values(array_filter(array_map('trim', explode("\n", (string)($p['exclude'] ?? ''))), 'strlen')), 0, 50);
            $ok = vault_save(function ($c) use ($lines, $p) { $c['exclude'] = $lines; $c['skip_logs'] = !empty($p['skip_logs']); return $c; });
            return ['notice' => $ok ? 'Saved.' : 'Error: could not be saved.'];
        },
        'vault_place_add' => function ($p, $ctx) {
            $type = (string)($p['type'] ?? '');
            $new = ['id' => bin2hex(random_bytes(4)), 'type' => $type, 'name' => trim(mb_substr((string)($p['name'] ?? ''), 0, 30)), 'tls' => !empty($p['tls'])];
            foreach (['host', 'port', 'user', 'password', 'endpoint', 'bucket', 'region', 'key', 'secret', 'path'] as $k) $new[$k] = trim((string)($p[$k] ?? ''));
            $need = ['sftp' => ['host', 'user', 'password'], 'ftp' => ['host', 'user', 'password'], 's3' => ['bucket', 'key', 'secret'], 'rclone' => ['path'], 'local' => ['path']];
            if (!isset($need[$type]) || $new['name'] === '') return ['notice' => 'Error: give the place a name and a type.'];
            foreach ($need[$type] as $k) if ($new[$k] === '') return ['notice' => "Error: fill in the $k."];
            if ($type === 'rclone' && !preg_match('/^[\w][\w -]*:/', $new['path'])) return ['notice' => 'Error: the folder must look like gdrive:backups.'];
            if ($type === 'local' && ($new['path'][0] !== '/' || str_starts_with($new['path'] . '/', $ctx['base_dir'] . '/'))) return ['notice' => 'Error: give a full folder path outside the websites folder.'];
            if (!vault_save(function ($c) use ($new) { $c['places'][] = $new; return $c; })) return ['notice' => 'Error: could not be saved.'];
            return vault_start(['op' => 'test', 'place' => $new['id']]);
        },
        'vault_place_remove' => function ($p, $ctx) {
            $id = (string)($p['place'] ?? '');
            $ok = $id !== 'local' && vault_save(function ($c) use ($id) { $c['places'] = array_values(array_filter($c['places'], fn($x) => $x['id'] !== $id)); return $c; });
            return ['notice' => $ok ? 'Removed. The files there were not touched.' : 'Error: could not be removed.'];
        },
        'vault_key' => function ($p, $ctx) {
            $key = trim((string)($p['key'] ?? ''));
            if (!preg_match('/^\S{8,100}$/', $key)) return ['notice' => 'Error: that does not look like a recovery key.'];
            $f = panel_config_dir() . '/vault-key.txt';
            $old = @file_get_contents($f);
            if ($old !== false && trim($old) !== $key) { @file_put_contents("$f." . date('Ymd-His'), $old); @chmod("$f." . date('Ymd-His'), 0600); }
            $ok = file_put_contents($f, "$key\n") !== false && chmod($f, 0600);
            return ['notice' => $ok ? 'Key saved. Press Test on the storage place.' : 'Error: could not be saved.'];
        },
        'backup_create_site' => fn(array $post, array $ctx) => panel_job_start('backup.py', ['op' => 'site', 'name' => panel_safe_name((string)($post['site'] ?? ''))]),
        'backup_db'          => fn(array $post, array $ctx) => panel_job_start('backup.py', ['op' => 'db', 'name' => (string)($post['backup_db_name'] ?? '')]),
        'backup_restore'     => fn(array $post, array $ctx) => panel_job_start('backup.py', ['op' => 'restore', 'file' => basename((string)($post['file'] ?? ''))]),
        'backup_delete' => function (array $post, array $ctx) {
            $dir = realpath($ctx['base_dir'] . '/backups');
            $file = basename((string)($post['file'] ?? ''));
            $target = $dir ? $dir . '/' . $file : '';
            if ($dir && preg_match('/^[a-zA-Z0-9_][a-zA-Z0-9._-]*\.(tar\.gz|sql\.gz|sql)$/', $file) && is_file($target)) {
                return ['notice' => @unlink($target) ? "Deleted {$file}." : "Error: could not delete {$file}."];
            }
            if ($dir && preg_match('/^before-restore-[a-zA-Z0-9._-]+-\d{8}-\d{6}$/', $file) && is_dir($target) && !is_link($target)) {
                $q = escapeshellarg($target);
                shell_exec("rm -rf -- {$q} 2>/dev/null || sudo -n rm -rf -- {$q} 2>/dev/null");
                clearstatcache();
                return ['notice' => is_dir($target) ? "Error: could not delete {$file}." : "Deleted {$file}."];
            }
            return ['notice' => 'Error: backup not found.'];
        },
    ],
    'render'   => function (array $ctx): string {
        $base = $ctx['base_dir'];
        $dir = $base . '/backups';
        $sites = [];
        foreach (glob($base . '/*', GLOB_ONLYDIR) ?: [] as $d) {
            $n = basename($d);
            if (!in_array($n, ['smartpanel', 'dashboard', 'phpmyadmin', 'backups', 'lost+found'], true)) $sites[] = $n;
        }
        $top = vault_page($ctx, $sites);
        if (isset($_GET['bk_browse'])) return $top;
        $list = [];
        foreach (is_dir($dir) ? scandir($dir) : [] as $f) {
            $full = "{$dir}/{$f}";
            $old = str_starts_with($f, 'before-restore-') && is_dir($full);
            if (!$old && !preg_match('/\.(tar\.gz|sql|sql\.gz)$/', $f)) continue;
            $list[] = ['f' => $f, 'old' => $old, 't' => (int)filemtime($full),
                'size' => $old ? panel_dir_size($full) : (($n = filesize($full)) >= 1048576 ? round($n / 1048576, 1) . ' MB' : max(1, round($n / 1024)) . ' KB'),
                'kind' => $old ? 'Files before a restore' : (str_ends_with($f, '.tar.gz') ? 'Website' : 'Database')];
        }
        usort($list, fn($a, $b) => $b['t'] <=> $a['t']);
        $h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES);
        ob_start();
        ?>
        <h3>Single files</h3>
        <p class="m">Downloads, files you uploaded to <code><?= $h($dir) ?></code>, database copies, and what was there before a restore.</p>
        <div class="card">
          <form method="post" class="row">
            <input type="hidden" name="action" value="backup_create_site">
            <label>Website<select name="site" required><?php foreach ($sites as $s): ?><option><?= $h($s) ?></option><?php endforeach ?></select></label>
            <button type="submit" <?= $sites ? '' : 'disabled' ?>>Make one .tar.gz file</button>
          </form>
        </div>
        <?php if (!$list): ?>
          <div class="card m">No files yet.</div>
        <?php else: ?>
          <table class="tbl">
            <thead><tr><th>File</th><th>Type</th><th>Size</th><th>Date</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($list as $a): ?>
              <tr>
                <td><code><?= $h($a['f']) ?></code></td><td><?= $a['kind'] ?></td><td><?= $h($a['size']) ?></td><td><?= date('Y-m-d H:i', $a['t']) ?></td>
                <td><form method="post" class="a" style="margin:0"><input type="hidden" name="file" value="<?= $h($a['f']) ?>">
                  <?php if (!$a['old']): ?><a href="/?tab=files&fm_download=<?= urlencode('backups/' . $a['f']) ?>" download>Download</a>
                  <button name="action" value="backup_restore" data-confirm="Restore <?= $h($a['f']) ?>? It replaces what is there now. The current version is saved first.">Restore</button><?php endif; ?>
                  <button name="action" value="backup_delete" class="btn-warn" data-confirm="Delete <?= $h($a['f']) ?> for good?">Delete</button></form></td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        <?php endif;
        return $top . ob_get_clean();
    },
];
