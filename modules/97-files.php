<?php
// Module 97: Plesk-style Two-Pane File Manager with Drag-and-Drop (Move & Upload)
if (!function_exists('panel_base_dir')) {
    require_once dirname(__DIR__) . '/auth.php';
}

if (!function_exists('fm_protected')) {
    // The panel must not be able to delete or move itself
    function fm_protected(string $root, string $abs): bool {
        return in_array($abs, [$root . '/smartpanel', $root . '/dashboard', $root . '/phpmyadmin', $root . '/backups', dirname(__DIR__)], true);
    }
}

if (!function_exists('fm_safe_path')) {
    function fm_safe_path(string $root, string $rel): ?string {
        $rel = str_replace("\0", '', $rel);
        $rel = ltrim(str_replace('\\', '/', $rel), '/');
        if ($rel === '') return $root;
        $real = realpath($root . '/' . $rel);
        if ($real === false) return null;
        $rootNorm = rtrim($root, '/') . '/';
        return ($real === rtrim($root, '/') || str_starts_with($real, $rootNorm)) ? $real : null;
    }

    // A file name as a JavaScript text inside an HTML attribute (names may contain quotes)
    function fm_js(string $v): string {
        return htmlspecialchars((string)json_encode($v, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE), ENT_QUOTES);
    }

    function fm_rel_path(string $root, string $abs): string {
        $rootNorm = rtrim($root, '/');
        return $abs === $rootNorm ? '' : ltrim(substr($abs, strlen($rootNorm)), '/');
    }

    function fm_human_size(int $bytes): string {
        $units = ['B', 'KB', 'MB', 'GB'];
        $i = 0; $val = (float)$bytes;
        while ($val >= 1024 && $i < count($units) - 1) { $val /= 1024; $i++; }
        return ($i === 0 ? (string)(int)$val : number_format($val, 1)) . ' ' . $units[$i];
    }

    function fm_sym_perms(string $path): string {
        $p = @fileperms($path);
        if ($p === false) return '---------';
        $info  = (($p & 0x0100) ? 'r' : '-') . (($p & 0x0080) ? 'w' : '-') . (($p & 0x0040) ? 'x' : '-') . ' ';
        $info .= (($p & 0x0020) ? 'r' : '-') . (($p & 0x0010) ? 'w' : '-') . (($p & 0x0008) ? 'x' : '-') . ' ';
        $info .= (($p & 0x0004) ? 'r' : '-') . (($p & 0x0002) ? 'w' : '-') . (($p & 0x0001) ? 'x' : '-');
        return $info;
    }

    function fm_owner_group(string $path): array {
        $uid = @fileowner($path); $gid = @filegroup($path);
        $u = ($uid !== false && function_exists('posix_getpwuid')) ? (posix_getpwuid($uid)['name'] ?? (string)$uid) : (string)($uid ?: '-');
        $g = ($gid !== false && function_exists('posix_getgrgid')) ? (posix_getgrgid($gid)['name'] ?? (string)$gid) : (string)($gid ?: '-');
        return [$u, $g];
    }

    function fm_is_editable(string $path): bool {
        $name = strtolower(basename($path));
        if (in_array($name, ['.htaccess', '.env', 'caddyfile', 'makefile', 'dockerfile', 'robots.txt'], true)) return true;
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        return in_array($ext, [
            'php', 'phtml', 'html', 'htm', 'css', 'scss', 'js', 'mjs', 'ts',
            'json', 'xml', 'yml', 'yaml', 'ini', 'conf', 'cfg', 'env', 'txt',
            'md', 'sh', 'py', 'sql', 'log', 'csv', 'svg', 'toml', 'bk', 'old',
        ], true);
    }

    function fm_is_archive(string $path): bool {
        $n = strtolower(basename($path));
        return str_ends_with($n, '.zip') || str_ends_with($n, '.tar.gz') || str_ends_with($n, '.tgz') || str_ends_with($n, '.tar');
    }

    function fm_subdirs(string $abs, bool $any = false): array {
        $dirs = [];
        $h = @opendir($abs);
        while ($h && ($e = readdir($h)) !== false) {
            if ($e === '.' || $e === '..' || str_starts_with($e, '.restore-')) continue;
            if (is_dir($abs . '/' . $e) && !is_link($abs . '/' . $e)) {
                $dirs[] = $e;
                if ($any) break; // only asked whether there is one
            }
        }
        if ($h) closedir($h);
        natcasesort($dirs);
        return $dirs;
    }

    // One line of the sidebar. The arrow opens and closes, the name goes into the folder.
    function fm_node(string $rel, string $label, bool $active, ?bool $open): string {
        $h = htmlspecialchars($rel, ENT_QUOTES);
        return '<div class="fm-node fm-drop-target' . ($active ? ' fm-tree-active' : '') . '" data-dest="' . $h . '">'
            . ($open === null ? '<span class="fm-caret"></span>'
                : '<button type="button" class="fm-caret" aria-expanded="' . ($open ? 'true' : 'false') . '" aria-label="Open or close ' . htmlspecialchars($label, ENT_QUOTES) . '">&#9656;</button>')
            . '<a href="?tab=files&fm_dir=' . urlencode($rel) . '" draggable="false" title="' . htmlspecialchars($label, ENT_QUOTES) . '"><span class="fm-ficon">&#128193;</span><span class="fm-name">' . htmlspecialchars($label) . '</span></a></div>';
    }

    // Folders the user opened in the sidebar; the browser sends them with every request.
    function fm_open_set(string $current): array {
        $open = [];
        foreach (array_slice(explode(',', (string)($_SERVER['HTTP_X_FM_OPEN'] ?? '')), 0, 200) as $x) {
            if ($x !== '') $open[rawurldecode($x)] = true;
        }
        if (!isset($_SERVER['HTTP_X_FM_OPEN'])) $open[$current] = true;
        for ($up = dirname($current); $current !== '' && $up !== '.' && $up !== ''; $up = dirname($up)) $open[$up] = true;
        return $open;
    }

    function fm_build_tree(string $root, string $current, array $open, string $rel = ''): string {
        $html = '';
        foreach (fm_subdirs($rel === '' ? $root : $root . '/' . $rel) as $d) {
            $child = $rel === '' ? $d : $rel . '/' . $d;
            $has = (bool)fm_subdirs($root . '/' . $child, true);
            $is = $has && isset($open[$child]);
            $html .= '<li>' . fm_node($child, $d, $current === $child, $has ? $is : null)
                . ($has ? '<div class="fm-kids' . ($is ? ' open' : '') . '"><div>' . ($is ? fm_build_tree($root, $current, $open, $child) : '') . '</div></div>' : '')
                . '</li>';
        }
        return $html === '' ? '' : '<ul class="fm-tree-list">' . $html . '</ul>';
    }

    function fm_copy_recursive(string $src, string $dst): bool {
        if (is_file($src)) return @copy($src, $dst);
        if (!is_dir($src)) return false;
        if (!is_dir($dst) && !@mkdir($dst, 0755, true)) return false;
        foreach (@scandir($src) ?: [] as $e) {
            if ($e === '.' || $e === '..') continue;
            if (!fm_copy_recursive($src . '/' . $e, $dst . '/' . $e)) return false;
        }
        return true;
    }

    function fm_rrmdir(string $dir): bool {
        if (is_file($dir) || is_link($dir)) return @unlink($dir);
        if (!is_dir($dir)) return false;
        foreach (@scandir($dir) ?: [] as $e) {
            if ($e === '.' || $e === '..') continue;
            fm_rrmdir($dir . '/' . $e);
        }
        return @rmdir($dir);
    }
}

// Subfolders of one folder for the sidebar (asked when an arrow is clicked)
if (isset($_GET['fm_tree'])) {
    $tr_root = realpath(panel_base_dir()) ?: panel_base_dir();
    $tr_abs = fm_safe_path($tr_root, (string)$_GET['fm_tree']);
    header('Content-Type: text/html; charset=utf-8');
    if ($tr_abs !== null && is_dir($tr_abs)) {
        $tr_dir = (string)($_GET['fm_dir'] ?? '');
        echo fm_build_tree($tr_root, $tr_dir, fm_open_set($tr_dir), fm_rel_path($tr_root, $tr_abs));
    }
    exit;
}

// Direct file download
if (isset($_GET['fm_download'])) {
    $dl_root = realpath(panel_base_dir()) ?: panel_base_dir();
    $dl_abs = fm_safe_path($dl_root, (string)$_GET['fm_download']);
    if ($dl_abs !== null && is_file($dl_abs)) {
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . addcslashes(basename($dl_abs), "\"\\\r\n") . '"');
        header('Content-Length: ' . filesize($dl_abs));
        while (ob_get_level()) ob_end_clean();
        set_time_limit(0);
        readfile($dl_abs);
        exit;
    }
}

return [
    'id' => 'files',
    'tabs' => ['files'],
    'order' => 10,
    'tab_meta' => [
        'files' => ['label' => 'Files', 'order' => 25],
    ],
    'actions' => [
        'fm_save_file' => function ($p, $ctx) {
            $root = realpath(panel_base_dir()) ?: panel_base_dir();
            $file_abs = fm_safe_path($root, (string)($p['fm_file'] ?? ''));
            if ($file_abs === null || !is_file($file_abs)) return ['notice' => 'Error: file not found or outside base directory.'];
            if (!is_writable($file_abs)) return ['notice' => 'Error: file is not writable by the web server user.'];
            $content = (string)($p['fm_content'] ?? '');
            // Browsers send every line end as CRLF, which breaks shell scripts: keep what the file had
            $head = (string)file_get_contents($file_abs, false, null, 0, 1048576);
            if (!mb_check_encoding($head, 'UTF-8')) return ['notice' => 'Error: this file is not UTF-8 text, saving here would damage it.'];
            if (!str_contains($head, "\r\n")) $content = str_replace("\r\n", "\n", $content);
            return file_put_contents($file_abs, $content) !== false
                ? ['notice' => 'Saved ' . basename($file_abs) . ' (' . fm_human_size(strlen($content)) . ').']
                : ['notice' => 'Failed to write file.'];
        },
        'fm_mkdir' => function ($p, $ctx) {
            $root = realpath(panel_base_dir()) ?: panel_base_dir();
            $dir = fm_safe_path($root, (string)($p['fm_dir'] ?? '')) ?: $root;
            $name = trim((string)($p['fm_name'] ?? ''));
            if ($name === '' || str_contains($name, '/') || str_contains($name, '\\') || str_contains($name, '..')) return ['notice' => 'Invalid folder name.'];
            if (file_exists($dir . '/' . $name)) return ['notice' => 'Folder or file already exists.'];
            return @mkdir($dir . '/' . $name, 0755) ? ['notice' => "Created folder $name."] : ['notice' => 'Could not create folder.'];
        },
        'fm_new_file' => function ($p, $ctx) {
            $root = realpath(panel_base_dir()) ?: panel_base_dir();
            $dir = fm_safe_path($root, (string)($p['fm_dir'] ?? '')) ?: $root;
            $name = trim((string)($p['fm_name'] ?? ''));
            if ($name === '' || str_contains($name, '/') || str_contains($name, '\\') || str_contains($name, '..')) return ['notice' => 'Invalid file name.'];
            if (file_exists($dir . '/' . $name)) return ['notice' => 'File or folder already exists.'];
            return @file_put_contents($dir . '/' . $name, '') !== false ? ['notice' => "Created file $name."] : ['notice' => 'Could not create file.'];
        },
        'fm_rename' => function ($p, $ctx) {
            $root = realpath(panel_base_dir()) ?: panel_base_dir();
            $src = fm_safe_path($root, (string)($p['fm_target'] ?? ''));
            $new = trim((string)($p['fm_new_name'] ?? ''));
            if ($src === null || $src === $root || fm_protected($root, $src)) return ['notice' => 'Invalid source path (or a protected folder).'];
            if ($new === '' || str_contains($new, '/') || str_contains($new, '\\') || str_contains($new, '..')) return ['notice' => 'Invalid new name.'];
            $dst = dirname($src) . '/' . $new;
            if (file_exists($dst)) return ['notice' => 'Target name already exists.'];
            return @rename($src, $dst) ? ['notice' => "Renamed to $new."] : ['notice' => 'Rename failed.'];
        },
        'fm_move' => function ($p, $ctx) {
            $root = realpath(panel_base_dir()) ?: panel_base_dir();
            $dest_dir = fm_safe_path($root, (string)($p['fm_dest'] ?? ''));
            if ($dest_dir === null || !is_dir($dest_dir)) return ['notice' => 'Destination folder is invalid.'];
            $targets = isset($p['fm_targets']) && is_array($p['fm_targets']) ? $p['fm_targets'] : [($p['fm_target'] ?? '')];
            $ok = 0; $bad = [];
            foreach ($targets as $t) {
                $src = fm_safe_path($root, (string)$t);
                $nm = basename((string)$t);
                if ($src === null || $src === $root) { $bad[] = "{$nm}: not found"; continue; }
                $dst = rtrim($dest_dir, '/') . '/' . basename($src);
                if (fm_protected($root, $src)) $bad[] = "{$nm}: this folder is protected";
                elseif ($src === $dst) $bad[] = "{$nm}: is already there";
                elseif (str_starts_with($dest_dir . '/', $src . '/')) $bad[] = "{$nm}: a folder cannot go into itself";
                elseif (file_exists($dst)) $bad[] = "{$nm}: that folder already has something with this name";
                elseif (@rename($src, $dst)) $ok++;
                else $bad[] = "{$nm}: no permission";
            }
            $to = fm_rel_path($root, $dest_dir) ?: 'Home directory';
            return ['notice' => ($bad ? "Error: not moved\n" . implode("\n", $bad) . ($ok ? "\n" : '') : '') . ($ok ? "Moved {$ok} item(s) to {$to}." : '')];
        },
        'fm_copy' => function ($p, $ctx) {
            $root = realpath(panel_base_dir()) ?: panel_base_dir();
            $dest_dir = fm_safe_path($root, (string)($p['fm_dest'] ?? ''));
            if ($dest_dir === null || !is_dir($dest_dir)) return ['notice' => 'Destination folder is invalid.'];
            $targets = isset($p['fm_targets']) && is_array($p['fm_targets']) ? $p['fm_targets'] : [];
            $ok = 0; $fail = 0;
            foreach ($targets as $t) {
                $src = fm_safe_path($root, (string)$t);
                if ($src === null || $src === $root) { $fail++; continue; }
                $dst = rtrim($dest_dir, '/') . '/' . basename($src);
                if ($src === $dst) $dst = rtrim($dest_dir, '/') . '/copy-' . basename($src);
                if (file_exists($dst)) { $fail++; continue; }
                fm_copy_recursive($src, $dst) ? $ok++ : $fail++;
            }
            return ['notice' => "Copied $ok item(s)" . ($fail ? " ($fail failed)." : '.')];
        },
        'fm_chmod' => function ($p, $ctx) {
            $root = realpath(panel_base_dir()) ?: panel_base_dir();
            $src = fm_safe_path($root, (string)($p['fm_target'] ?? ''));
            $modeStr = trim((string)($p['fm_mode'] ?? ''));
            if ($src === null || $src === $root) return ['notice' => 'Invalid target path.'];
            if (!preg_match('/^[0-7]{3,4}$/', $modeStr)) return ['notice' => 'Mode must be octal (e.g. 0644 or 0755).'];
            return @chmod($src, octdec($modeStr)) ? ['notice' => "Changed permissions of " . basename($src) . " to $modeStr."] : ['notice' => 'chmod failed.'];
        },
        'fm_delete' => function ($p, $ctx) {
            $root = realpath(panel_base_dir()) ?: panel_base_dir();
            $targets = isset($p['fm_targets']) && is_array($p['fm_targets']) ? $p['fm_targets'] : [($p['fm_target'] ?? '')];
            $ok = 0; $fail = 0;
            foreach ($targets as $t) {
                $abs = fm_safe_path($root, (string)$t);
                if ($abs === null || $abs === $root || fm_protected($root, $abs)) { $fail++; continue; }
                // A link is removed as a link: the real folder behind it stays
                $link = $root . '/' . trim((string)$t, '/');
                if (is_link($link) && !str_contains((string)$t, '..')) { @unlink($link) ? $ok++ : $fail++; continue; }
                fm_rrmdir($abs) ? $ok++ : $fail++;
            }
            return ['notice' => "Removed $ok item(s)" . ($fail ? " ($fail failed; the folders dashboard, phpmyadmin and backups are protected)." : '.')];
        },
        'fm_archive' => function ($p, $ctx) {
            $root = realpath(panel_base_dir()) ?: panel_base_dir();
            $dir = fm_safe_path($root, (string)($p['fm_dir'] ?? '')) ?: $root;
            $targets = isset($p['fm_targets']) && is_array($p['fm_targets']) ? $p['fm_targets'] : [];
            if (empty($targets)) return ['notice' => 'Select at least one file/folder to archive.'];
            $safeNames = [];
            foreach ($targets as $t) {
                $abs = fm_safe_path($root, (string)$t);
                if ($abs !== null && $abs !== $root) $safeNames[] = escapeshellarg(basename($abs));
            }
            if (empty($safeNames)) return ['notice' => 'No valid items selected.'];
            $arc = 'archive-' . date('Ymd-His') . '.tar.gz';
            $cmd = 'tar -czf ' . escapeshellarg($dir . '/' . $arc) . ' -C ' . escapeshellarg($dir) . ' -- ' . implode(' ', $safeNames) . ' 2>&1';
            $out = trim((string)shell_exec($cmd));
            return is_file($dir . '/' . $arc) ? ['notice' => "Created archive $arc."] : ['notice' => "Archive failed: $out"];
        },
        'fm_extract' => function ($p, $ctx) {
            $root = realpath(panel_base_dir()) ?: panel_base_dir();
            $src = fm_safe_path($root, (string)($p['fm_target'] ?? ''));
            if ($src === null || !is_file($src)) return ['notice' => 'Archive not found.'];
            $dest = dirname($src);
            $n = strtolower(basename($src));
            if (str_ends_with($n, '.zip')) {
                $cmd = 'unzip -oq ' . escapeshellarg($src) . ' -d ' . escapeshellarg($dest);
            } else {
                $cmd = 'tar -xf ' . escapeshellarg($src) . ' -C ' . escapeshellarg($dest);
            }
            exec($cmd . ' 2>&1', $lines, $code);
            $out = trim(implode("\n", array_slice($lines, 0, 15)));
            return ['notice' => ($code === 0 ? 'Extracted ' : 'Error: could not extract ') . basename($src) . ($out !== '' ? ":\n$out" : '.')];
        },
        'fm_upload' => function ($p, $ctx) {
            $root = realpath(panel_base_dir()) ?: panel_base_dir();
            $dir = fm_safe_path($root, (string)($p['fm_dir'] ?? '')) ?: $root;
            if (!isset($_FILES['fm_upload'])) return ['notice' => 'No file uploaded.'];
            $files = $_FILES['fm_upload'];
            $ok = 0; $fail = 0;
            if (is_array($files['name'])) {
                foreach ($files['name'] as $i => $nm) {
                    if (($files['error'][$i] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) { $fail++; continue; }
                    // full_path keeps the subfolders of an uploaded directory
                    $parts = array_filter(explode('/', str_replace('\\', '/', (string)($files['full_path'][$i] ?? $nm))), fn($x) => $x !== '' && $x !== '.' && $x !== '..');
                    $base = (string)array_pop($parts);
                    $to = rtrim($dir . '/' . implode('/', $parts), '/');
                    if ($base === '' || (!is_dir($to) && !@mkdir($to, 0755, true))) { $fail++; continue; }
                    $real = realpath($to);
                    if ($real === false || !str_starts_with($real . '/', rtrim($root, '/') . '/')) { $fail++; continue; }
                    move_uploaded_file((string)$files['tmp_name'][$i], $real . '/' . $base) ? $ok++ : $fail++;
                }
            } else {
                if (($files['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) return ['notice' => 'Upload failed (code ' . (int)($files['error'] ?? -1) . ').'];
                $base = basename((string)$files['name']);
                move_uploaded_file((string)$files['tmp_name'], $dir . '/' . $base) ? $ok++ : $fail++;
            }
            return ['notice' => "Uploaded $ok file(s)" . ($fail ? " ($fail failed)." : '.')];
        },
    ],
    'render' => function (): string {
        $root = realpath(panel_base_dir()) ?: panel_base_dir();
        $max_edit = 1024 * 1024;
        $dir_rel = isset($_REQUEST['fm_dir']) ? (string)$_REQUEST['fm_dir'] : '';
        $dir = fm_safe_path($root, $dir_rel);
        if ($dir === null || !is_dir($dir)) $dir = $root;
        $dir_rel = fm_rel_path($root, $dir);

        $search = trim((string)($_GET['fm_q'] ?? ''));

        $edit_rel = isset($_GET['fm_edit']) ? (string)$_GET['fm_edit'] : '';
        $edit_abs = $edit_rel !== '' ? fm_safe_path($root, $edit_rel) : null;
        $edit_content = null;
        if ($edit_abs !== null && is_file($edit_abs)) {
            $sz = filesize($edit_abs);
            if ($sz !== false && $sz <= $max_edit && fm_is_editable($edit_abs) && mb_check_encoding((string)file_get_contents($edit_abs), 'UTF-8')) {
                $edit_content = file_get_contents($edit_abs);
                $dir = dirname($edit_abs);
                $dir_rel = fm_rel_path($root, $dir);
            }
        }

        // Breadcrumbs
        $crumbs = '<a class="fm-drop-target" data-dest="" href="?tab=files&fm_dir=">Home directory</a>';
        if ($dir_rel !== '') {
            $acc = '';
            foreach (explode('/', $dir_rel) as $seg) {
                $acc = $acc === '' ? $seg : $acc . '/' . $seg;
                $crumbs .= ' <span class="fm-sep">&gt;</span> <a class="fm-drop-target" data-dest="' . htmlspecialchars($acc) . '" href="?tab=files&fm_dir=' . urlencode($acc) . '">' . htmlspecialchars($seg) . '</a>';
            }
        }

        // Directory listing
        $entries = @scandir($dir) ?: [];
        $dirs = []; $files = [];
        foreach ($entries as $name) {
            if ($name === '.' || $name === '..') continue;
            if ($search !== '' && stripos($name, $search) === false) continue;
            if (is_dir($dir . '/' . $name)) $dirs[] = $name; else $files[] = $name;
        }
        natcasesort($dirs); natcasesort($files);

        $rows = '';
        if ($dir_rel !== '') {
            $parent = dirname($dir_rel); if ($parent === '.') $parent = '';
            $rows .= '<tr class="fm-row-up fm-drop-target" data-dest="' . htmlspecialchars($parent) . '"><td></td><td colspan="7"><a class="fm-up" href="?tab=files&fm_dir=' . urlencode($parent) . '" title="Up one folder" aria-label="Up one folder"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 14 4 9l5-5"/><path d="M4 9h11a5 5 0 0 1 5 5v6"/></svg></a></td></tr>';
        }
        foreach ($dirs as $d) {
            $full = $dir . '/' . $d;
            $rel = fm_rel_path($root, $full);
            $mtime = date('M j, Y g:i A', @filemtime($full) ?: time());
            $permSym = fm_sym_perms($full);
            $permOct = substr(sprintf('%o', @fileperms($full) ?: 0), -4);
            [$owner, $group] = fm_owner_group($full);
            $rows .= '<tr class="fm-draggable fm-drop-target" draggable="true" data-rel="' . htmlspecialchars($rel) . '" data-dest="' . htmlspecialchars($rel) . '">'
                . '<td><input type="checkbox" class="fm-chk" name="fm_targets[]" value="' . htmlspecialchars($rel) . '" form="fm-bulk-form"></td>'
                . '<td><span class="fm-ficon">&#128193;</span> <a href="?tab=files&fm_dir=' . urlencode($rel) . '">' . htmlspecialchars($d) . '</a></td>'
                . '<td class="fm-muted">' . $mtime . '</td>'
                . '<td class="fm-muted"></td>'
                . '<td class="fm-perm"><a href="#" onclick="fmChmod(' . fm_js($rel) . ',\'' . $permOct . '\');return false" title="Click to change permissions (' . $permOct . ')">' . $permSym . '</a></td>'
                . '<td class="fm-muted">' . htmlspecialchars($owner) . '</td>'
                . '<td class="fm-muted">' . htmlspecialchars($group) . '</td>'
                . '<td class="fm-act"><details class="fm-menu"><summary>&#8801;</summary><div class="fm-drop">'
                . '<button type="button" onclick="fmRename(' . fm_js($rel) . ',' . fm_js($d) . ')">Rename</button>'
                . '<button type="button" onclick="fmChmod(' . fm_js($rel) . ',\'' . $permOct . '\')">Permissions</button>'
                . '<button type="button" onclick="fmDeleteOne(' . fm_js($rel) . ',' . fm_js($d) . ')" class="fm-danger">Remove</button>'
                . '</div></details></td></tr>';
        }
        foreach ($files as $f) {
            $full = $dir . '/' . $f;
            $rel = fm_rel_path($root, $full);
            $sz = (int)(@filesize($full) ?: 0);
            $mtime = date('M j, Y g:i A', @filemtime($full) ?: time());
            $permSym = fm_sym_perms($full);
            $permOct = substr(sprintf('%o', @fileperms($full) ?: 0), -4);
            [$owner, $group] = fm_owner_group($full);
            $can_edit = fm_is_editable($full) && $sz <= $max_edit;
            $can_ext = fm_is_archive($full);
            $nameLink = $can_edit
                ? '<a href="?tab=files&fm_dir=' . urlencode($dir_rel) . '&fm_edit=' . urlencode($rel) . '">' . htmlspecialchars($f) . '</a>'
                : htmlspecialchars($f);
            $rows .= '<tr class="fm-draggable" draggable="true" data-rel="' . htmlspecialchars($rel) . '">'
                . '<td><input type="checkbox" class="fm-chk" name="fm_targets[]" value="' . htmlspecialchars($rel) . '" form="fm-bulk-form"></td>'
                . '<td><span class="fm-ficon">&#128196;</span> ' . $nameLink . '</td>'
                . '<td class="fm-muted">' . $mtime . '</td>'
                . '<td class="fm-muted">' . fm_human_size($sz) . '</td>'
                . '<td class="fm-perm"><a href="#" onclick="fmChmod(' . fm_js($rel) . ',\'' . $permOct . '\');return false" title="Click to change permissions (' . $permOct . ')">' . $permSym . '</a></td>'
                . '<td class="fm-muted">' . htmlspecialchars($owner) . '</td>'
                . '<td class="fm-muted">' . htmlspecialchars($group) . '</td>'
                . '<td class="fm-act"><details class="fm-menu"><summary>&#8801;</summary><div class="fm-drop">'
                . ($can_edit ? '<a href="?tab=files&fm_dir=' . urlencode($dir_rel) . '&fm_edit=' . urlencode($rel) . '">Edit in Code Editor</a>' : '')
                . ($can_ext ? '<button type="button" onclick="fmExtract(' . fm_js($rel) . ')">Extract Here</button>' : '')
                . '<a href="?tab=files&fm_download=' . urlencode($rel) . '">Download</a>'
                . '<button type="button" onclick="fmRename(' . fm_js($rel) . ',' . fm_js($f) . ')">Rename</button>'
                . '<button type="button" onclick="fmChmod(' . fm_js($rel) . ',\'' . $permOct . '\')">Permissions</button>'
                . '<button type="button" onclick="fmDeleteOne(' . fm_js($rel) . ',' . fm_js($f) . ')" class="fm-danger">Remove</button>'
                . '</div></details></td></tr>';
        }
        if ($rows === '') {
            $rows = '<tr><td colspan="8" style="padding:26px;text-align:center;color:#94a3b8">No files here. Drag files from your computer to upload.</td></tr>';
        }

        $treeHtml = fm_build_tree($root, $dir_rel, fm_open_set($dir_rel));

        $siteOpts = '<option value=""' . ($dir_rel === '' ? ' selected' : '') . '>All sites (' . htmlspecialchars(basename($root)) . ')</option>';
        foreach (@scandir($root) ?: [] as $sd) {
            if ($sd === '.' || $sd === '..' || !is_dir($root . '/' . $sd)) continue;
            $sel = ($dir_rel === $sd || str_starts_with($dir_rel, $sd . '/')) ? ' selected' : '';
            $siteOpts .= '<option value="' . htmlspecialchars($sd) . '"' . $sel . '>' . htmlspecialchars($sd) . '</option>';
        }
        $switcher = '<div style="display:flex;align-items:center;gap:10px;margin:0 0 10px 0">'
            . '<h3 style="margin:0;font-size:18px;font-weight:600">File Manager for</h3>'
            . '<select onchange="location.href=\'?tab=files&fm_dir=\'+encodeURIComponent(this.value)" '
            . 'style="background:#1e293b;color:#38bdf8;border:1px solid #334155;border-radius:4px;padding:4px 8px;font-size:15px;font-weight:600;cursor:pointer">'
            . $siteOpts . '</select>'
            . '<span style="margin-left:auto;font-size:11px;color:#94a3b8">Drag rows onto folders to move &bull; Drop files from PC to upload</span></div>';

        $css = '<style>
.fm-wrap,.fm-wrap *{box-sizing:border-box}
.fm-wrap a{border:0!important;background:transparent!important;box-shadow:none!important;border-radius:4px!important;padding:0!important;outline:none!important;text-decoration:none!important;color:#38bdf8}
.fm-wrap a:hover{text-decoration:underline!important;color:#7dd3fc}
.fm-wrap{display:flex;gap:0;background:#0f172a;border:1px solid rgba(148,163,184,0.16);border-radius:10px;overflow:visible;font-size:13px;color:#e2e8f0;min-height:580px;position:relative;box-shadow:0 12px 32px rgba(0,0,0,.35)}
.fm-side{width:230px;flex-shrink:0;background:#0b1220;border-right:1px solid rgba(148,163,184,0.14);padding:12px 8px;overflow:auto;border-radius:10px 0 0 10px}
.fm-tree-list{list-style:none;margin:0;padding:0}
.fm-kids .fm-tree-list{padding-left:14px}
.fm-node{display:flex;align-items:center;border-radius:6px;margin:1px 0;color:#cbd5e1;font-size:12.5px}
.fm-node:hover{background:rgba(148,163,184,0.10)}
.fm-wrap .fm-node a,.fm-wrap .fm-node a:hover{flex:1;min-width:0;display:flex;align-items:center;gap:6px;padding:6px 8px 6px 2px!important;color:inherit;text-decoration:none!important}
.fm-node:hover{color:#f8fafc}
.fm-node.fm-tree-active{background:rgba(56,189,248,0.14);color:#38bdf8;font-weight:600}
.fm-name{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.fm-wrap .fm-caret{flex:none;width:22px;height:26px;padding:0;margin:0;border:0;background:none;color:#94a3b8;font-size:11px;line-height:1;display:grid;place-items:center;border-radius:5px;transition:transform .16s}
.fm-wrap button.fm-caret{cursor:pointer}
.fm-wrap button.fm-caret:hover{color:#38bdf8;background:rgba(148,163,184,0.18)}
.fm-wrap .fm-caret[aria-expanded=true]{transform:rotate(90deg)}
.fm-kids{display:grid;grid-template-rows:0fr;transition:grid-template-rows .18s ease}
.fm-kids.open{grid-template-rows:1fr}
.fm-kids>div{overflow:hidden;min-height:0;visibility:hidden;transition:visibility .18s}
.fm-kids.open>div{visibility:visible}
.fm-wrap .fm-up{display:inline-flex;padding:4px!important;color:#94a3b8}
.fm-wrap .fm-up:hover{color:#38bdf8}
@media(prefers-reduced-motion:reduce){.fm-kids,.fm-kids>div,.fm-wrap .fm-caret{transition:none}}
.fm-ficon{font-size:13px;line-height:1;opacity:.9}
.fm-main{flex:1;min-width:0;display:flex;flex-direction:column;background:#0f172a;position:relative;border-radius:0 10px 10px 0}
.fm-bar{display:flex;align-items:center;gap:6px;padding:10px 14px;background:#111827;border-bottom:1px solid rgba(148,163,184,0.14);flex-wrap:wrap;border-radius:0 10px 0 0}
.fm-btn{background:#1e293b;color:#e2e8f0;border:1px solid rgba(148,163,184,0.22);border-radius:6px;padding:6px 12px;cursor:pointer;font-size:12.5px;font-weight:500;transition:background .12s,border-color .12s}
.fm-btn:hover{background:#293548;border-color:rgba(148,163,184,0.38)}
.fm-plus{background:#0284c7!important;border-color:#0284c7!important;color:#fff!important;font-weight:700;padding:6px 12px}
.fm-plus:hover{background:#0369a1!important}
.fm-plus-wrap{position:relative;display:inline-block}
.fm-plus-menu{display:none;position:absolute;left:0;top:calc(100% + 6px);min-width:190px;background:#111827;border:1px solid rgba(148,163,184,0.22);border-radius:8px;box-shadow:0 14px 36px rgba(0,0,0,.6);z-index:80;padding:5px 0}
.fm-plus-menu.open{display:flex;flex-direction:column}
.fm-plus-menu button{background:none;border:0;color:#e2e8f0;text-align:left;padding:9px 14px;cursor:pointer;font-size:12.5px}
.fm-plus-menu button:hover{background:rgba(56,189,248,0.12);color:#fff}
.fm-menu-sep{height:1px;background:rgba(148,163,184,0.14);margin:4px 0}
.fm-search{margin-left:auto;display:flex;gap:5px}
.fm-search input{background:#0b1220;border:1px solid rgba(148,163,184,0.22);color:#e2e8f0;border-radius:6px;padding:6px 10px;width:200px;font-size:12.5px}
.fm-search input:focus{outline:none;border-color:#38bdf8}
.fm-crumbs{padding:9px 14px;border-bottom:1px solid rgba(148,163,184,0.10);color:#94a3b8;font-size:12.5px;display:flex;align-items:center;gap:4px;flex-wrap:wrap}
.fm-crumbs a{color:#38bdf8!important;padding:2px 4px!important}
.fm-crumbs a:hover{background:rgba(56,189,248,0.10)!important;text-decoration:none!important}
.fm-sep{color:#475569;margin:0 2px}
.fm-tbl{width:100%;border-collapse:collapse}
.fm-tbl th{text-align:left;padding:9px 12px;border-bottom:1px solid rgba(148,163,184,0.16);color:#94a3b8;font-weight:600;background:#111827;font-size:11.5px;letter-spacing:.02em;text-transform:uppercase;white-space:nowrap}
.fm-tbl td{padding:9px 12px;border-bottom:1px solid rgba(148,163,184,0.08);vertical-align:middle;font-size:13px}
.fm-tbl tr.fm-draggable{cursor:grab}
.fm-tbl tr.fm-draggable:active{cursor:grabbing}
.fm-tbl tr:hover td{background:rgba(56,189,248,0.08)}
.fm-tbl tr.fm-row-link{cursor:pointer}
.fm-tbl td a{color:#38bdf8!important;font-weight:500}
.fm-tbl td a:hover{color:#7dd3fc!important;text-decoration:underline!important}
.fm-muted{color:#94a3b8;white-space:nowrap;font-size:12.5px}
.fm-perm a{color:#38bdf8!important;font-family:ui-monospace,SFMono-Regular,Consolas,monospace;font-size:12px;white-space:nowrap}
.fm-perm a:hover{color:#7dd3fc!important}
.fm-act{text-align:right;position:relative;width:44px}
.fm-menu summary{list-style:none;cursor:pointer;display:inline-block;padding:3px 9px;background:rgba(148,163,184,0.08);border:1px solid rgba(148,163,184,0.18);border-radius:5px;color:#cbd5e1;font-size:13px}
.fm-menu summary:hover{background:rgba(148,163,184,0.18);color:#fff}
.fm-menu summary::-webkit-details-marker{display:none}
.fm-drop{position:absolute;right:0;top:calc(100% + 4px);z-index:70;background:#111827;border:1px solid rgba(148,163,184,0.22);border-radius:8px;min-width:165px;display:flex;flex-direction:column;box-shadow:0 14px 36px rgba(0,0,0,.6);padding:4px 0}
.fm-drop a,.fm-drop button{text-align:left;background:none;border:0;color:#e2e8f0!important;padding:8px 14px!important;cursor:pointer;text-decoration:none!important;font-size:12.5px}
.fm-drop a:hover,.fm-drop button:hover{background:rgba(56,189,248,0.12)!important;color:#fff!important}
.fm-danger{color:#fca5a5!important}
.fm-drop-over{outline:2px dashed #38bdf8!important;background:rgba(56,189,248,0.14)!important}
.fm-upload-overlay{display:none;position:absolute;inset:0;background:rgba(14,165,233,0.16);border:3px dashed #38bdf8;z-index:90;align-items:center;justify-content:center;font-size:18px;font-weight:600;color:#e0f2fe;pointer-events:none;border-radius:0 10px 10px 0}
.fm-upload-overlay.show{display:flex}
.fm-modal-bg{display:none;position:fixed;inset:0;background:rgba(2,6,23,.72);backdrop-filter:blur(3px);z-index:200;align-items:center;justify-content:center}
.fm-modal-bg.open{display:flex}
.fm-modal{background:#111827;border:1px solid rgba(148,163,184,0.22);border-radius:10px;width:min(440px,92vw);box-shadow:0 24px 64px rgba(0,0,0,.7);color:#e2e8f0;font-size:13px;overflow:hidden}
.fm-modal-hdr{display:flex;justify-content:space-between;align-items:center;padding:14px 18px;border-bottom:1px solid rgba(148,163,184,0.14);font-weight:600;font-size:15px}
.fm-modal-hdr button{background:none;border:0;color:#94a3b8;font-size:20px;cursor:pointer;line-height:1}
.fm-modal-hdr button:hover{color:#fff}
.fm-modal-body{padding:18px}
.fm-modal-body label{display:block;font-size:12px;color:#94a3b8;margin-bottom:6px}
.fm-modal-body input[type="text"]{width:100%;box-sizing:border-box;background:#0b1220;border:1px solid rgba(148,163,184,0.25);color:#fff;padding:9px 12px;border-radius:6px;font-size:13px}
.fm-modal-body input[type="text"]:focus{outline:none;border-color:#38bdf8}
.fm-modal-ftr{display:flex;justify-content:flex-end;gap:8px;padding:12px 18px;border-top:1px solid rgba(148,163,184,0.14);background:#0b1220}
.fm-chmod-grid{display:grid;grid-template-columns:repeat(3,1fr);gap:8px;margin-top:12px}
.fm-chmod-col{background:#0b1220;border:1px solid rgba(148,163,184,0.16);border-radius:6px;padding:10px}
.fm-chmod-col strong{display:block;font-size:11px;color:#94a3b8;margin-bottom:6px;text-transform:uppercase}
.fm-chmod-col label{display:flex;align-items:center;gap:6px;color:#e2e8f0;margin:4px 0;font-size:12px;cursor:pointer}

.fm-editor-full{position:relative;display:flex;flex-direction:column;background:#0b1220;border:1px solid rgba(148,163,184,0.2);border-radius:10px;overflow:hidden;min-height:calc(100vh - 150px);margin-bottom:14px;box-shadow:0 16px 40px rgba(0,0,0,.45)}
.fm-ed-hdr{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:10px 16px;background:#111827;border-bottom:1px solid rgba(148,163,184,0.16);flex-wrap:wrap}
.fm-ed-title{font-size:14px;font-weight:600;color:#f8fafc;display:flex;align-items:center;gap:6px}
.fm-ed-title span{color:#38bdf8}
.fm-ed-actions{display:flex;align-items:center;gap:8px}
.fm-ed-actions button,.fm-ed-actions a{padding:6px 13px;border-radius:6px;font-size:12.5px;font-weight:600;cursor:pointer;text-decoration:none!important;border:1px solid rgba(148,163,184,0.25);background:#1e293b;color:#e2e8f0}
.fm-ed-actions button.primary{background:#0284c7;border-color:#0284c7;color:#fff}
.fm-ed-actions button.primary:hover{background:#0369a1}
.fm-ed-actions button.resume{background:#0f766e;border-color:#0f766e;color:#fff}
.fm-ed-body{flex:1;display:flex;flex-direction:column;min-height:520px}
.fm-ed-body textarea{flex:1;width:100%;min-height:520px;background:#0b1220;color:#e2e8f0;border:0;padding:14px 16px;font-family:ui-monospace,SFMono-Regular,Consolas,monospace;font-size:13px;line-height:1.55;resize:none;outline:none}
.CodeMirror{flex:1;height:calc(100vh - 230px)!important;min-height:520px;font-family:ui-monospace,SFMono-Regular,Consolas,monospace!important;font-size:13px!important;line-height:1.55!important;background:#0b1220!important;color:#e2e8f0!important}
.CodeMirror-gutters{background:#0f172a!important;border-right:1px solid rgba(148,163,184,0.14)!important}
.CodeMirror-linenumber{color:#64748b!important}
.fm-ed-status{font-size:11.5px;color:#94a3b8;padding:6px 16px;background:#0f172a;border-top:1px solid rgba(148,163,184,0.12);display:flex;justify-content:space-between}

.fm-ed-tabs{display:flex;align-items:center;gap:2px;background:#0f172a;border-bottom:1px solid rgba(148,163,184,0.16);padding:4px 8px 0;overflow-x:auto}
.fm-ed-tab{display:inline-flex;align-items:center;gap:7px;padding:6px 12px;font-size:12px;font-weight:500;color:#94a3b8;background:#111827;border:1px solid rgba(148,163,184,0.14);border-bottom:0;border-radius:6px 6px 0 0;cursor:pointer;white-space:nowrap;text-decoration:none!important}
.fm-ed-tab:hover{color:#e2e8f0;background:#1e293b}
.fm-ed-tab.active{color:#f8fafc;background:#0b1220;border-color:rgba(56,189,248,0.4);border-bottom:2px solid #0284c7}
.fm-ed-tab .fm-tab-x{font-size:13px;line-height:1;color:#64748b;padding:0 2px;border-radius:3px}
.fm-ed-tab .fm-tab-x:hover{color:#f87171;background:rgba(248,113,113,0.15)}

.fm-ed-bar-fix{display:flex!important;align-items:center!important;justify-content:space-between!important;gap:12px!important;padding:10px 16px!important;background:#111827!important;border-bottom:1px solid rgba(148,163,184,0.16)!important}
.fm-ed-bar-fix strong{font-size:13px!important;font-weight:600!important;color:#f8fafc!important;letter-spacing:.01em}
.fm-ed-bar-fix a{display:inline-flex;align-items:center;padding:6px 13px!important;border-radius:6px!important;border:1px solid rgba(148,163,184,0.28)!important;background:#1e293b!important;color:#e2e8f0!important;font-size:12.5px!important;font-weight:600!important;text-decoration:none!important}
.fm-ed-bar-fix a:hover{border-color:#38bdf8!important;color:#38bdf8!important}
.fm-ed-bar-fix button[type=submit]{padding:6px 16px!important;border-radius:6px!important;font-size:12.5px!important;font-weight:600!important}
.cm-s-material-darker span.cm-comment{color:#8fa3bf!important;font-style:italic}
.CodeMirror{padding-top:6px!important}
.CodeMirror-linenumber{padding:0 10px 0 6px!important;color:#64748b!important}

.fm-editor-full > form > div:first-of-type,
.fm-ed-bar-fix{
  display:flex!important;
  align-items:center!important;
  justify-content:space-between!important;
  gap:12px!important;
  padding:10px 16px!important;
  min-height:46px!important;
  background:#111827!important;
  border-bottom:1px solid rgba(148,163,184,0.16)!important;
  margin:0!important;
}
.fm-editor-full > form > div:first-of-type > div,
.fm-ed-bar-fix > div{
  display:flex!important;
  align-items:center!important;
  gap:8px!important;
}
.fm-editor-full > form > div:first-of-type a,
.fm-ed-bar-fix a{
  display:inline-flex!important;
  align-items:center!important;
  justify-content:center!important;
  height:32px!important;
  padding:0 14px!important;
  line-height:1!important;
  border-radius:6px!important;
  border:1px solid rgba(148,163,184,0.28)!important;
  background:#1e293b!important;
  color:#e2e8f0!important;
  font-size:12.5px!important;
  font-weight:600!important;
  text-decoration:none!important;
  box-sizing:border-box!important;
}
.fm-editor-full > form > div:first-of-type a:hover,
.fm-ed-bar-fix a:hover{
  border-color:#38bdf8!important;
  color:#38bdf8!important;
}
.fm-editor-full > form > div:first-of-type button[type=submit],
.fm-ed-bar-fix button[type=submit]{
  display:inline-flex!important;
  align-items:center!important;
  justify-content:center!important;
  height:32px!important;
  padding:0 16px!important;
  line-height:1!important;
  border-radius:6px!important;
  background:#0284c7!important;
  border:1px solid #0284c7!important;
  color:#fff!important;
  font-size:12.5px!important;
  font-weight:600!important;
  box-sizing:border-box!important;
  margin:0!important;
  vertical-align:middle!important;
}
.fm-editor-full .CodeMirror-scroll{overflow-x:hidden!important;overflow-y:auto!important}
</style>';

        $editor = '';
        if ($edit_abs !== null && $edit_content !== null) {
            $rel_edit = fm_rel_path($root, $edit_abs);
            $editor = '<div style="padding:10px;border-bottom:1px solid #333;background:#141518">'
                . '<form method="post">'
                . '<input type="hidden" name="action" value="fm_save_file">'
                . '<input type="hidden" name="tab" value="files"><input type="hidden" name="fm_dir" value="' . htmlspecialchars($dir_rel) . '">'
                . '<input type="hidden" name="fm_file" value="' . htmlspecialchars($rel_edit) . '">'
                . '<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:6px">'
                . '<strong>Editing: <code>' . htmlspecialchars($rel_edit) . '</code></strong>'
                . '<div style="display:flex;gap:6px">'
                . '<a class="fm-btn" style="text-decoration:none" href="?tab=files&fm_dir=' . urlencode($dir_rel) . '">Cancel</a>'
                . '<button type="submit" class="fm-btn fm-plus">Save</button></div></div>'
                . '<textarea name="fm_content" spellcheck="false" style="width:100%;min-height:420px;font-family:monospace;font-size:12px;background:#0f172a;color:#e2e8f0;border:1px solid #475569;border-radius:4px;padding:10px;box-sizing:border-box">'
                . htmlspecialchars($edit_content) . '</textarea></form></div>';
        }

        $js = <<<'JS'
<script>
function fmTogglePlus(e){e.stopPropagation();document.getElementById("fm-plus-menu").classList.toggle("open");}
function fmClosePlus(){var m=document.getElementById("fm-plus-menu");if(m)m.classList.remove("open");}
document.addEventListener("click",function(e){if(!e.target.closest(".fm-plus-wrap"))fmClosePlus();});
function fmModalOpen(title, bodyHtml, okLabel, okClass, onOk){
  document.getElementById("fm-m-title").textContent = title;
  document.getElementById("fm-m-body").innerHTML = bodyHtml;
  var btn = document.getElementById("fm-m-ok");
  btn.textContent = okLabel || "OK";
  btn.className = "fm-btn " + (okClass || "fm-plus");
  btn.onclick = function(){ onOk(); };
  document.getElementById("fm-modal-bg").classList.add("open");
  var inp = document.querySelector("#fm-m-body input[type='text']");
  if(inp){ setTimeout(function(){ inp.focus(); inp.select(); }, 20); inp.onkeydown = function(e){ if(e.key==="Enter"){ e.preventDefault(); onOk(); } }; }
}
function fmModalClose(){ document.getElementById("fm-modal-bg").classList.remove("open"); }
function fmEsc(t){ var d=document.createElement("div"); d.textContent=t; return d.innerHTML; }
function fmCreatePrompt(act,title,ph){
  fmClosePlus();
  fmModalOpen(title, '<label>Name</label><input type="text" id="fm-m-inp" placeholder="'+fmEsc(ph)+'">', 'Create', 'fm-plus', function(){
    var n = document.getElementById("fm-m-inp").value.trim();
    if(!n) return;
    document.getElementById("fm-cr-act").value = act;
    document.getElementById("fm-cr-name").value = n;
    document.getElementById("fm-create-form").requestSubmit();
  });
}
document.addEventListener("keydown",function(e){ if(e.key==="Escape"){ fmModalClose(); fmClosePlus(); } });
function fmToggle(id){ var el=document.getElementById(id); if(el) el.classList.toggle("open"); }
function fmAll(cb){ document.querySelectorAll(".fm-chk").forEach(function(x){ x.checked=cb.checked; }); }
function fmBulk(act,msg){
  var n=document.querySelectorAll(".fm-chk:checked").length;
  if(!n){
    fmModalOpen("Nothing selected", '<p style="margin:0;color:#cbd5e1">Select at least one file or folder first.</p>', 'Close', '', fmModalClose);
    return;
  }
  if(act==="fm_move"||act==="fm_copy"){
    var label = act==="fm_move" ? "Move" : "Copy";
    fmModalOpen(label+" "+n+" item(s)", '<label>Destination folder (relative to root; blank = root)</label><input type="text" id="fm-m-inp" value="'+fmEsc("")+'"><p style="margin:8px 0 0;font-size:11px;color:#94a3b8">Example: <code>my-site.com/wp-content</code></p>', label, 'fm-plus', function(){
      document.getElementById("fm-bulk-dest").value = document.getElementById("fm-m-inp").value.trim();
      document.getElementById("fm-bulk-act").value = act;
      document.getElementById("fm-bulk-form").requestSubmit();
    });
    return;
  }
  if(act==="fm_delete"){
    fmModalOpen("Remove "+n+" item(s)", '<p style="margin:0;color:#fecaca">Remove <strong>'+n+'</strong> selected item(s) and any contents inside folders?</p>', 'Remove', 'fm-danger', function(){
      document.getElementById("fm-bulk-act").value = act;
      document.getElementById("fm-bulk-form").requestSubmit();
    });
    return;
  }
  document.getElementById("fm-bulk-act").value = act;
  document.getElementById("fm-bulk-form").requestSubmit();
}
function fmRename(rel,oldName){
  fmModalOpen("Rename", '<label>New name for <strong>'+fmEsc(oldName)+'</strong></label><input type="text" id="fm-m-inp" value="'+fmEsc(oldName)+'">', 'Rename', 'fm-plus', function(){
    var n = document.getElementById("fm-m-inp").value.trim();
    if(!n||n===oldName){ fmModalClose(); return; }
    document.getElementById("fm-rn-target").value = rel;
    document.getElementById("fm-rn-name").value = n;
    document.getElementById("fm-rn-form").requestSubmit();
  });
}
function fmChmodCalc(){
  var val = [0,0,0];
  document.querySelectorAll(".fm-cb-bit").forEach(function(cb){
    if(cb.checked) val[+cb.getAttribute("data-g")] += +cb.getAttribute("data-b");
  });
  var inp = document.getElementById("fm-m-inp");
  if(inp) inp.value = "0"+val.join("");
}
function fmChmod(rel,cur){
  var c = (cur||"0644").padStart(4,"0").slice(-3);
  var d = [+c[0]||0, +c[1]||0, +c[2]||0];
  var names = ["Owner","Group","Public"];
  var grid = '<div class="fm-chmod-grid">';
  for(var g=0;g<3;g++){
    grid += '<div class="fm-chmod-col"><strong>'+names[g]+'</strong>'
      + '<label><input type="checkbox" class="fm-cb-bit" data-g="'+g+'" data-b="4"'+(d[g]&4?' checked':'')+' onchange="fmChmodCalc()"> Read (4)</label>'
      + '<label><input type="checkbox" class="fm-cb-bit" data-g="'+g+'" data-b="2"'+(d[g]&2?' checked':'')+' onchange="fmChmodCalc()"> Write (2)</label>'
      + '<label><input type="checkbox" class="fm-cb-bit" data-g="'+g+'" data-b="1"'+(d[g]&1?' checked':'')+' onchange="fmChmodCalc()"> Exec (1)</label>'
      + '</div>';
  }
  grid += '</div>';
  fmModalOpen("Change Permissions", '<label>Octal mode for <code>'+fmEsc(rel)+'</code></label><input type="text" id="fm-m-inp" value="'+fmEsc("0"+c)+'">'+grid, 'Apply', 'fm-plus', function(){
    var m = document.getElementById("fm-m-inp").value.trim();
    if(!/^[0-7]{3,4}$/.test(m)) return;
    document.getElementById("fm-cm-target").value = rel;
    document.getElementById("fm-cm-mode").value = m;
    document.getElementById("fm-cm-form").requestSubmit();
  });
}
function fmExtract(rel){
  fmModalOpen("Extract Archive", '<p style="margin:0;color:#cbd5e1">Extract <strong>'+fmEsc(rel)+'</strong> into the current folder?</p>', 'Extract', 'fm-plus', function(){
    document.getElementById("fm-ex-target").value = rel;
    document.getElementById("fm-ex-form").requestSubmit();
  });
}
function fmDeleteOne(rel,name){
  fmModalOpen("Remove Item", '<p style="margin:0;color:#fecaca">Remove <strong>'+fmEsc(name)+'</strong> (and all contents if it is a folder)?</p>', 'Remove', 'fm-danger', function(){
    document.getElementById("fm-del-target").value = rel;
    document.getElementById("fm-del-form").requestSubmit();
  });
}
(function(){
  var rootEl = document.getElementById("fm-ajax-root");
  if(!rootEl) return;

  // ---- sidebar: which folders are open (kept for this browser tab)
  var KEY = "wsl_fm_open", open;
  try { open = JSON.parse(sessionStorage.getItem(KEY) || "null"); } catch(e){ open = null; }
  if(!Array.isArray(open)) open = null;
  function openNow(){
    return Array.prototype.map.call(rootEl.querySelectorAll(".fm-caret[aria-expanded=true]"), function(c){ return c.parentNode.getAttribute("data-dest"); });
  }
  function keepOpen(){
    // folders below a closed one are remembered too, so they come back when it is opened again
    var shown = openNow(), all = Array.prototype.map.call(rootEl.querySelectorAll("button.fm-caret"), function(c){ return c.parentNode.getAttribute("data-dest"); });
    open = shown.concat((open || []).filter(function(x){ return all.indexOf(x) === -1; })).slice(0,200);
    try { sessionStorage.setItem(KEY, JSON.stringify(open)); } catch(e){}
  }
  function openHeader(){ return {"X-Fm-Open": (open || []).map(encodeURIComponent).join(",")}; }
  function curDir(){ return new URLSearchParams(location.search).get("fm_dir") || ""; }
  function toggleNode(node, want){
    var c = node.querySelector("button.fm-caret"), kids = node.nextElementSibling;
    if(!c || !kids) return;
    var on = c.getAttribute("aria-expanded") !== "true";
    if(want !== undefined && want !== on) return;
    function show(){ c.setAttribute("aria-expanded", on); requestAnimationFrame(function(){ kids.classList.toggle("open", on); }); keepOpen(); }
    if(!on || kids.firstChild.childElementCount){ show(); return; }
    fetch("?tab=files&fm_tree=" + encodeURIComponent(node.getAttribute("data-dest")) + "&fm_dir=" + encodeURIComponent(curDir()), {headers: openHeader(), credentials:"same-origin"})
      .then(function(r){ if(!r.ok) throw 0; return r.text(); })
      .then(function(html){ kids.firstChild.innerHTML = html; show(); })
      .catch(function(){ if(window.panelToast) panelToast("This folder could not be opened.", true); });
  }

  function fmSwap(url, opts, push){
    if(window.fmDirty && !opts && !confirm("Leave without saving your changes?")) return;
    var wrap = rootEl.querySelector(".fm-wrap");
    if(wrap) wrap.style.opacity = "0.55";
    // going into a folder also opens it in the sidebar
    var into = opts ? null : new URLSearchParams(url.split("?")[1] || "").get("fm_dir");
    if(into && open.indexOf(into) === -1 && push) open.push(into);
    var side = rootEl.querySelector(".fm-side"), top = side ? side.scrollTop : 0;
    opts = Object.assign({credentials:"same-origin"}, opts || {}, {headers: openHeader()});
    fetch(url, opts)
      .then(function(r){ return r.text(); })
      .then(function(html){
        var doc = new DOMParser().parseFromString(html, "text/html");
        var next = doc.getElementById("fm-ajax-root");
        if(!next){ location.href = url; return; }
        rootEl.innerHTML = next.innerHTML;
        side = rootEl.querySelector(".fm-side"); if(side) side.scrollTop = top;
        keepOpen();
        window.fmDirty = false;
        // the message of the server is outside this part of the page: show it
        var note = doc.querySelector("main.main > .notice");
        if(note && window.panelToast) panelToast(note.textContent, note.classList.contains("err"));
        if(push && history.pushState){
          history.pushState({fm:true}, "", url);
        }
        fmBindDynamic();
      })
      .catch(function(){ location.href = url; });
  }

  window.fmSwap = fmSwap;

  function fmBindDynamic(){
    if(window.fmEnhanceEditor) window.fmEnhanceEditor();
    rootEl.querySelectorAll("tbody tr").forEach(function(tr){
      if(tr.querySelector("td a[href^='?tab=files']")) tr.classList.add("fm-row-link");
    });
    var main = rootEl.querySelector("#fm-main-drop");
    var ov = rootEl.querySelector("#fm-upload-ov");
    if(main && ov){
      var depth = 0;
      main.addEventListener("dragenter",function(e){
        if(!dragged && e.dataTransfer && e.dataTransfer.types && e.dataTransfer.types.indexOf("Files") !== -1){
          depth++; ov.classList.add("show");
        }
      });
      main.addEventListener("dragover",function(e){
        if(!dragged && e.dataTransfer && e.dataTransfer.types && e.dataTransfer.types.indexOf("Files") !== -1){
          e.preventDefault(); e.dataTransfer.dropEffect = "copy";
        }
      });
      main.addEventListener("dragleave",function(){
        if(--depth <= 0){ depth = 0; ov.classList.remove("show"); }
      });
      main.addEventListener("drop",function(e){
        depth = 0; ov.classList.remove("show");
        if(dragged) return;
        if(e.dataTransfer && e.dataTransfer.files && e.dataTransfer.files.length){
          e.preventDefault();
          var form = rootEl.querySelector("#fm-auto-upload-form");
          var fd = new FormData(form);
          for(var i=0;i<e.dataTransfer.files.length;i++) fd.append("fm_upload[]", e.dataTransfer.files[i]);
          fmSwap(location.href, {method:"POST", body:fd, credentials:"same-origin"}, false);
        }
      });
    }

    var sel = rootEl.querySelector("select");
    if(sel){
      sel.onchange = function(){
        fmSwap("?tab=files&fm_dir=" + encodeURIComponent(this.value), null, true);
      };
    }

    var f1 = rootEl.querySelector("#fm-auto-upload-input");
    if(f1) f1.onchange = function(){
      if(!this.files.length) return;
      fmSwap(location.href, {method:"POST", body:new FormData(this.form), credentials:"same-origin"}, false);
    };
    var f2 = rootEl.querySelector("#fm-dir-upload-input");
    if(f2) f2.onchange = function(){
      if(!this.files.length) return;
      fmSwap(location.href, {method:"POST", body:new FormData(this.form), credentials:"same-origin"}, false);
    };
  }

  // ---- drag and drop: one set of handlers for the list and the whole sidebar
  var dragged = null, over = null, timer = 0;
  function parentOf(x){ return x.indexOf("/") === -1 ? "" : x.slice(0, x.lastIndexOf("/")); }
  function target(e){
    var el = dragged && e.target.closest ? e.target.closest(".fm-drop-target") : null;
    if(!el) return null;
    var dest = el.getAttribute("data-dest");
    // not into itself, not into its own subfolder, not where it already is
    var ok = dragged.some(function(x){ return x !== dest && dest.indexOf(x + "/") !== 0 && parentOf(x) !== dest; });
    return {el: el, dest: dest, ok: ok};
  }
  function mark(el){
    if(over === el) return;
    if(over) over.classList.remove("fm-drop-over");
    clearTimeout(timer);
    over = el;
  }
  rootEl.addEventListener("dragstart", function(e){
    var row = e.target.closest(".fm-draggable");
    if(!row) return;
    var rel = row.getAttribute("data-rel");
    var picked = Array.prototype.map.call(rootEl.querySelectorAll(".fm-chk:checked"), function(c){ return c.value; });
    dragged = picked.indexOf(rel) !== -1 ? picked : [rel];
    e.dataTransfer.effectAllowed = "move";
    e.dataTransfer.setData("text/plain", dragged.join("\n"));
    var pill = document.createElement("div");
    pill.textContent = dragged.length > 1 ? "Move " + dragged.length + " items" : "Move: " + rel.split("/").pop();
    pill.style.cssText = "position:fixed;top:-9999px;left:-9999px;background:#0284c7;color:#fff;padding:6px 12px;border-radius:6px;font:600 12px system-ui,sans-serif;white-space:nowrap;z-index:9999;";
    document.body.appendChild(pill);
    e.dataTransfer.setDragImage(pill,14,14);
    setTimeout(function(){ pill.remove(); },0);
  });
  rootEl.addEventListener("dragend", function(){ mark(null); dragged = null; });
  rootEl.addEventListener("dragover", function(e){
    var t = target(e);
    if(!t){ mark(null); return; }
    if(over !== t.el){
      mark(t.el);
      // wait a moment on a closed folder and it opens, so a file can go deep in one drag
      if(t.el.classList.contains("fm-node")) timer = setTimeout(function(){ toggleNode(t.el, true); }, 600);
    }
    if(t.ok){ e.preventDefault(); e.dataTransfer.dropEffect = "move"; t.el.classList.add("fm-drop-over"); }
  });
  rootEl.addEventListener("dragleave", function(e){ if(!rootEl.contains(e.relatedTarget)) mark(null); });
  rootEl.addEventListener("drop", function(e){
    var t = target(e);
    mark(null);
    if(!t || !t.ok) return;
    e.preventDefault(); e.stopPropagation();
    var items = dragged; dragged = null;
    if(items.some(function(x){ return x.indexOf("/") === -1; }) && !confirm("You are moving something out of the home directory. If it is a website folder, that website stops working. Move it?")) return;
    var fd = new FormData();
    fd.append("action","fm_move");
    fd.append("tab","files");
    items.forEach(function(x){ fd.append("fm_targets[]", x); });
    fd.append("fm_dest", t.dest);
    fmSwap(location.href, {method:"POST", body:fd}, false);
  });

  rootEl.addEventListener("click", function(e){
    var caret = e.target.closest("button.fm-caret");
    if(caret){ toggleNode(caret.parentNode); return; }
    var name = e.target.closest(".fm-node.fm-tree-active a");
    // the folder you are already in: its name works like the arrow
    if(name && name.parentNode.querySelector("button.fm-caret") && !rootEl.querySelector("textarea[name=fm_content]")){ e.preventDefault(); toggleNode(name.parentNode); return; }
    var a = e.target.closest("a");
    if(a){
      var href = a.getAttribute("href") || "";
      if(href.indexOf("?tab=files") === 0 && href.indexOf("fm_download=") === -1){
        e.preventDefault();
        fmSwap(href, null, true);
      }
      return;
    }
    if(e.target.closest("input, button, summary, .fm-drop, .fm-perm, .fm-act, .fm-menu")) return;
    var tr = e.target.closest("tbody tr");
    if(!tr) return;
    var link = tr.querySelector("td a[href^='?tab=files']");
    if(link){
      var lhref = link.getAttribute("href") || "";
      if(lhref && lhref.indexOf("fm_download=") === -1){
        e.preventDefault();
        fmSwap(lhref, null, true);
      }
    }
  });

  rootEl.addEventListener("submit", function(e){
    var form = e.target;
    if(!form || form.tagName !== "FORM") return;
    e.preventDefault();
    var method = (form.getAttribute("method") || "GET").toUpperCase();
    if(method === "GET"){
      var qs = new URLSearchParams(new FormData(form)).toString();
      fmSwap("?" + qs, null, true);
    } else {
      fmSwap(location.href, {method:"POST", body:new FormData(form), credentials:"same-origin"}, false);
    }
  });

  window.addEventListener("popstate", function(){
    if(location.search.indexOf("tab=files") !== -1){
      fmSwap(location.href, null, false);
    }
  });

  if(open === null) keepOpen();
  else {
    // after a full page load: bring back the folders that were open
    if(curDir() && open.indexOf(curDir()) === -1) open.push(curDir());
    var box = rootEl.querySelector(".fm-side > .fm-tree-list");
    if(box) fetch("?tab=files&fm_tree=&fm_dir=" + encodeURIComponent(curDir()), {headers: openHeader(), credentials:"same-origin"})
      .then(function(r){ return r.ok ? r.text() : ""; })
      .then(function(html){ if(html && box.isConnected){ box.outerHTML = html; keepOpen(); } });
  }
  fmBindDynamic();
})();

// Plesk-style Full-Height Code Editor Enhancer (CodeMirror 5 + Ctrl+S + Save & Continue)
(function(){
  function fmModeFor(name){
    var ext = (name.split('.').pop() || '').toLowerCase();
    if(ext==='php'||ext==='phtml'||ext==='inc') return 'application/x-httpd-php';
    if(ext==='js'||ext==='mjs'||ext==='json') return 'javascript';
    if(ext==='css'||ext==='scss') return 'css';
    if(ext==='html'||ext==='htm'||ext==='shtml'||ext==='svg'||ext==='xml') return 'xml';
    if(ext==='sh'||ext==='bash') return 'shell';
    return 'text/plain';
  }
  function fmLoadCM(cb){
    if(window.CodeMirror){ cb(); return; }
    var css = document.createElement('link');
    css.rel = 'stylesheet';
    css.href = 'https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/codemirror.min.css';
    document.head.appendChild(css);
    var th = document.createElement('link');
    th.rel = 'stylesheet';
    th.href = 'https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/theme/material-darker.min.css';
    document.head.appendChild(th);
    var js = document.createElement('script');
    js.src = 'https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/codemirror.min.js';
    js.onload = function(){
      var modes = ['xml','javascript','css','clike','php','shell'];
      var done = 0;
      modes.forEach(function(m){
        var ms = document.createElement('script');
        ms.src = 'https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/mode/'+m+'/'+m+'.min.js';
        ms.onload = ms.onerror = function(){ if(++done === modes.length) cb(); };
        document.head.appendChild(ms);
      });
    };
    js.onerror = function(){ cb(); };
    document.head.appendChild(js);
  }
  window.fmEnhanceEditor = function(){
    var ta = document.querySelector('#fm-ajax-root textarea[name="fm_content"]');
    if(!ta || ta.dataset.cmInit) return;
    ta.dataset.cmInit = '1';
    var form = ta.closest('form');
    if(!form) return;
    var wrap = form.closest('.fm-edit-box, .card, div') || form;
    var fname = (form.querySelector('input[name="fm_file"]') || {}).value || 'file.txt';
    wrap.classList.add('fm-editor-full');
    var fmDirVal = (form.querySelector('input[name="fm_dir"]') || {}).value || '';
    var fmTabKey = 'wsl_fm_open_tabs';
    var tabs = [];
    try { tabs = JSON.parse(localStorage.getItem(fmTabKey) || '[]'); } catch(e){ tabs = []; }
    if(!Array.isArray(tabs)) tabs = [];
    var curEntry = { dir: fmDirVal, file: fname, url: '?tab=files&fm_dir=' + encodeURIComponent(fmDirVal) + '&fm_edit=' + encodeURIComponent(fname) };
    if(!tabs.some(function(t){ return t.dir === curEntry.dir && t.file === curEntry.file; })){
      tabs.push(curEntry);
      if(tabs.length > 10) tabs.shift();
      try { localStorage.setItem(fmTabKey, JSON.stringify(tabs)); } catch(e){}
    }
    var oldBar = wrap.querySelector('.fm-ed-tabs');
    if(oldBar) oldBar.remove();
    var bar = document.createElement('div');
    bar.className = 'fm-ed-tabs';
    tabs.forEach(function(t, idx){
      var isAct = (t.dir === curEntry.dir && t.file === curEntry.file);
      var el = document.createElement('a');
      el.className = 'fm-ed-tab' + (isAct ? ' active' : '');
      el.href = t.url;
      el.innerHTML = '<span>' + fmEsc(t.file.split('/').pop()) + '</span><span class="fm-tab-x" title="Close tab">&times;</span>';
      el.addEventListener('click', function(e){
        if(e.target.classList.contains('fm-tab-x')){
          e.preventDefault(); e.stopPropagation();
          tabs.splice(idx, 1);
          try { localStorage.setItem(fmTabKey, JSON.stringify(tabs)); } catch(err){}
          if(isAct){
            var target = tabs.length ? tabs[tabs.length - 1].url : ('?tab=files&fm_dir=' + encodeURIComponent(fmDirVal));
            if(window.fmSwap) window.fmSwap(target, null, true); else location.href = target;
          } else {
            el.remove();
          }
          return;
        }
        e.preventDefault();
        if(!isAct){
          if(window.fmSwap) window.fmSwap(t.url, null, true); else location.href = t.url;
        }
      });
      bar.appendChild(el);
    });
    wrap.insertBefore(bar, wrap.firstChild);
    var tbl = document.querySelector('#fm-ajax-root .fm-tbl');
    if(tbl) tbl.style.display = 'none';
    fmLoadCM(function(){
      if(!window.CodeMirror) return;
      var cm = CodeMirror.fromTextArea(ta, {
        lineNumbers: true,
        theme: 'material-darker',
        mode: fmModeFor(fname),
        indentUnit: 4,
        tabSize: 4,
        lineWrapping: true,
        extraKeys: {
          'Ctrl-S': function(){ cm.save(); form.requestSubmit ? form.requestSubmit() : form.submit(); },
          'Cmd-S': function(){ cm.save(); form.requestSubmit ? form.requestSubmit() : form.submit(); }
        }
      });
      cm.on('change', function(){ cm.save(); window.fmDirty = true; });
      form.addEventListener('submit', function(){ cm.save(); });
      setTimeout(function(){ cm.refresh(); cm.focus(); }, 60);
    });
  };
  window.onbeforeunload = function(){ if(window.fmDirty && document.getElementById('fm-ajax-root')) return true; };
  document.addEventListener('DOMContentLoaded', function(){ if(window.fmEnhanceEditor) window.fmEnhanceEditor(); });
  if(document.readyState !== 'loading' && window.fmEnhanceEditor) window.fmEnhanceEditor();
})();
</script>
JS;

        return $css
            . '<div id="fm-ajax-root">'
            . $switcher
            . '<div class="fm-wrap">'
            . '<div class="fm-side">' . fm_node('', 'Home directory', $dir_rel === '', null) . $treeHtml . '</div>'
            . '<div class="fm-main" id="fm-main-drop">'
            . '<div id="fm-upload-ov" class="fm-upload-overlay">Drop files here to upload</div>'
            . '<div class="fm-bar">'
            . '<div class="fm-plus-wrap">'
            . '<button type="button" class="fm-btn fm-plus" onclick="fmTogglePlus(event)" title="Create / Upload">+</button>'
            . '<div id="fm-plus-menu" class="fm-plus-menu">'
            . '<button type="button" onclick="document.getElementById(\'fm-auto-upload-input\').click();fmClosePlus()">Upload File</button>'
            . '<button type="button" onclick="document.getElementById(\'fm-dir-upload-input\').click();fmClosePlus()">Upload Directory</button>'
            . '<div class="fm-menu-sep"></div>'
            . '<button type="button" onclick="fmCreatePrompt(\'fm_new_file\',\'Create File\',\'new-file.php\')">Create File</button>'
            . '<button type="button" onclick="fmCreatePrompt(\'fm_mkdir\',\'Create Directory\',\'new-folder\')">Create Directory</button>'
            . '</div></div>'
            . '<button type="button" class="fm-btn" onclick="fmBulk(\'fm_copy\')">Copy</button>'
            . '<button type="button" class="fm-btn" onclick="fmBulk(\'fm_move\')">Move</button>'
            . '<button type="button" class="fm-btn" onclick="fmBulk(\'fm_archive\')">Archive</button>'
            . '<button type="button" class="fm-btn" onclick="fmBulk(\'fm_delete\',\'Remove %d selected item(s)?\')">Remove</button>'
            . '<form method="get" class="fm-search">'
            . '<input type="hidden" name="tab" value="files"><input type="hidden" name="fm_dir" value="' . htmlspecialchars($dir_rel) . '">'
            . '<input type="text" name="fm_q" value="' . htmlspecialchars($search) . '" placeholder="Search in filename">'
            . '<button type="submit" class="fm-btn">&#128269;</button></form>'
            . '</div>'
            . '<div class="fm-crumbs">' . $crumbs . '</div>'
            . $editor
            . '<div style="overflow:auto;flex:1"><table class="fm-tbl">'
            . '<thead><tr><th style="width:26px"><input type="checkbox" onclick="fmAll(this)"></th><th>Name</th><th>Modified</th><th>Size</th><th>Permissions</th><th>User</th><th>Group</th><th></th></tr></thead>'
            . '<tbody>' . $rows . '</tbody></table></div>'
            . '</div></div>'
            . '<form id="fm-bulk-form" method="post" style="display:none"><input type="hidden" id="fm-bulk-act" name="action" value=""><input type="hidden" id="fm-bulk-dest" name="fm_dest" value=""><input type="hidden" name="tab" value="files"><input type="hidden" name="fm_dir" value="' . htmlspecialchars($dir_rel) . '"></form>'
            . '<form id="fm-mv-form" method="post" style="display:none"><input type="hidden" name="action" value="fm_move"><input type="hidden" name="tab" value="files"><input type="hidden" name="fm_dir" value="' . htmlspecialchars($dir_rel) . '"><input type="hidden" id="fm-mv-target" name="fm_target"><input type="hidden" id="fm-mv-dest" name="fm_dest"></form>'
            . '<form id="fm-rn-form" method="post" style="display:none"><input type="hidden" name="action" value="fm_rename"><input type="hidden" name="tab" value="files"><input type="hidden" name="fm_dir" value="' . htmlspecialchars($dir_rel) . '"><input type="hidden" id="fm-rn-target" name="fm_target"><input type="hidden" id="fm-rn-name" name="fm_new_name"></form>'
            . '<form id="fm-cm-form" method="post" style="display:none"><input type="hidden" name="action" value="fm_chmod"><input type="hidden" name="tab" value="files"><input type="hidden" name="fm_dir" value="' . htmlspecialchars($dir_rel) . '"><input type="hidden" id="fm-cm-target" name="fm_target"><input type="hidden" id="fm-cm-mode" name="fm_mode"></form>'
            . '<form id="fm-ex-form" method="post" style="display:none"><input type="hidden" name="action" value="fm_extract"><input type="hidden" name="tab" value="files"><input type="hidden" name="fm_dir" value="' . htmlspecialchars($dir_rel) . '"><input type="hidden" id="fm-ex-target" name="fm_target"></form>'
            . '<form id="fm-del-form" method="post" style="display:none"><input type="hidden" name="action" value="fm_delete"><input type="hidden" name="tab" value="files"><input type="hidden" name="fm_dir" value="' . htmlspecialchars($dir_rel) . '"><input type="hidden" id="fm-del-target" name="fm_target"></form>'
            . '<form id="fm-auto-upload-form" method="post" enctype="multipart/form-data" style="display:none"><input type="hidden" name="action" value="fm_upload"><input type="hidden" name="tab" value="files"><input type="hidden" name="fm_dir" value="' . htmlspecialchars($dir_rel) . '"><input id="fm-auto-upload-input" type="file" name="fm_upload[]" multiple></form>'
            . '<form id="fm-dir-upload-form" method="post" enctype="multipart/form-data" style="display:none"><input type="hidden" name="action" value="fm_upload"><input type="hidden" name="tab" value="files"><input type="hidden" name="fm_dir" value="' . htmlspecialchars($dir_rel) . '"><input id="fm-dir-upload-input" type="file" name="fm_upload[]" webkitdirectory multiple></form>'
            . '<form id="fm-create-form" method="post" style="display:none"><input type="hidden" id="fm-cr-act" name="action" value=""><input type="hidden" name="tab" value="files"><input type="hidden" name="fm_dir" value="' . htmlspecialchars($dir_rel) . '"><input type="hidden" id="fm-cr-name" name="fm_name" value=""></form>'
            . '<div id="fm-modal-bg" class="fm-modal-bg" onclick="if(event.target===this)fmModalClose()">'
            . '<div class="fm-modal">'
            . '<div class="fm-modal-hdr"><span id="fm-m-title">Action</span><button type="button" onclick="fmModalClose()">&times;</button></div>'
            . '<div class="fm-modal-body" id="fm-m-body"></div>'
            . '<div class="fm-modal-ftr"><button type="button" class="fm-btn" onclick="fmModalClose()">Cancel</button><button type="button" id="fm-m-ok" class="fm-btn fm-plus">OK</button></div>'
            . '</div></div>'
            . '</div>'
            . $js;
    },
];
