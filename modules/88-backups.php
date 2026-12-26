<?php
// Backups: full site (files + database) and single databases, with download and restore.
// The work is done by scripts/backup.py in the background; index.php shows the progress.
return [
    'id'       => 'backups',
    'tabs'     => ['backups'],
    'order'    => 10,
    'actions'  => [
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
        $opts = '';
        foreach (glob($base . '/*', GLOB_ONLYDIR) ?: [] as $d) {
            $n = basename($d);
            if (in_array($n, ['smartpanel', 'dashboard', 'phpmyadmin', 'backups', 'lost+found'], true)) continue;
            $opts .= '<option>' . htmlspecialchars($n) . '</option>';
        }
        $list = [];
        foreach (scandir(is_dir($dir) ? $dir : __DIR__) ?: [] as $f) {
            if (!is_dir($dir)) break;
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
        <h3>New backup</h3>
        <div class="card">
          <form method="post" class="row">
            <input type="hidden" name="action" value="backup_create_site">
            <label>Website<select name="site" required><?= $opts ?></select></label>
            <button type="submit" <?= $opts ? '' : 'disabled' ?>>Back up files + database</button>
          </form>
          <p class="m" style="margin:10px 0 0">Saved in <code><?= $h($dir) ?></code>. You can keep working while it runs. This folder is on the same disk as your websites, so download important backups to another place.</p>
        </div>
        <h3>Saved backups</h3>
        <?php if (!$list): ?>
          <div class="card m">No backups yet.</div>
        <?php else: ?>
          <table class="tbl">
            <thead><tr><th>Backup</th><th>Type</th><th>Size</th><th>Date</th><th></th></tr></thead>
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
        return (string)ob_get_clean();
    },
];
