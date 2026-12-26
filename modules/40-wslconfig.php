<?php
$find_cfg = function (): ?string {
    $hits = glob('/mnt/c/Users/*/.wslconfig') ?: [];
    if ($hits) return $hits[0];
    // none yet: use the Windows user this WSL belongs to (the only profile we may write in)
    foreach (glob('/mnt/c/Users/*', GLOB_ONLYDIR) ?: [] as $d) {
        if (!in_array(basename($d), ['Public', 'Default', 'All Users', 'Default User'], true) && is_dir("$d/AppData") && is_writable($d)) return "$d/.wslconfig";
    }
    return null;
};
$update_key = function (string $text, string $key, string $value): string {
    $pattern = '/^(\s*' . preg_quote($key, '/') . '\s*=).*$/mi';
    if ($value === '') return preg_replace('/^\s*' . preg_quote($key, '/') . '\s*=.*\r?\n?/mi', '', $text);
    if (preg_match($pattern, $text)) return preg_replace($pattern, '${1}' . $value, $text, 1); // not \$1: "\$1" + "10GB" reads as group 110
    if (preg_match('/^\[wsl2\]\s*$/mi', $text)) return preg_replace('/^(\[wsl2\]\s*\r?\n)/mi', "\${1}$key=$value\n", $text, 1);
    return "[wsl2]\n$key=$value\n" . $text;
};

return [
    'id' => 'wslconfig',
    'actions' => [
        'save_wslconfig' => function ($p) use ($find_cfg, $update_key) {
            $path = $find_cfg();
            if (!$path) return ['notice' => 'Error: no Windows user folder found.'];
            $raw = $old = is_file($path) ? (string)file_get_contents($path) : "[wsl2]\n";
            foreach (['memory', 'swap'] as $k) {
                $v = strtoupper(trim((string)($p[$k] ?? '')));
                if ($v === '') continue;
                if (!preg_match('/^(0|\d+(GB|MB))$/', $v)) return ['notice' => "Error: {$v} is not a valid size for {$k}."];
                $raw = $update_key($raw, $k, $v);
            }
            $raw = $update_key($raw, 'processors', preg_replace('/[^0-9]/', '', (string)($p['processors'] ?? '')));
            // a line without "=" outside a section is what the old bug left behind
            $raw = preg_replace('/^\d*(GB|MB)\s*\r?\n/mi', '', $raw);
            if ($raw !== $old) {
                if (is_file($path)) @copy($path, $path . '.bak-' . date('Ymd-His'));
                if (@file_put_contents($path, $raw) === false) return ['notice' => "Error: could not write {$path}."];
            }
            return ['notice' => 'Saved. To use it, run "wsl --shutdown" in PowerShell and start WSL again. This stops all local websites for a moment.'];
        },
    ],
    'render' => function () use ($find_cfg): string {
        $path = $find_cfg();
        if (!$path) return '';
        $text = is_file($path) ? (string)file_get_contents($path) : '';
        // keep a value that is not in the list, otherwise saving would silently change it
        $with = fn(array $list, string $cur) => $cur === '' || array_filter($list, fn($v) => !strcasecmp($v, $cur)) ? $list : array_merge([$cur], $list);
        $mem  = preg_match('/^\s*memory\s*=\s*(\S+)/mi', $text, $m) ? $m[1] : '';
        $swap = preg_match('/^\s*swap\s*=\s*(\S+)/mi', $text, $m) ? $m[1] : '';
        $cpu  = preg_match('/^\s*processors\s*=\s*(\d+)/mi', $text, $m) ? $m[1] : '';
        return '<h3>WSL2 Resource Config (' . htmlspecialchars($path) . ')</h3><div class="card">'
            . '<form method="post" class="row"><input type="hidden" name="action" value="save_wslconfig">'
            . '<label>Memory<select name="memory">' . ($mem === '' ? '<option value="">Windows decides</option>' : '') . implode('', array_map(fn($v) => '<option value="' . $v . '"' . (strcasecmp($mem, $v) === 0 ? ' selected' : '') . '>' . $v . '</option>', $with(['4GB','6GB','8GB','9GB','10GB','12GB','16GB','24GB','32GB'], $mem))) . '</select></label>'
            . '<label>Swap<select name="swap">' . ($swap === '' ? '<option value="">Windows decides</option>' : '') . implode('', array_map(fn($v) => '<option value="' . $v . '"' . (strcasecmp($swap, $v) === 0 ? ' selected' : '') . '>' . ($v === '0' ? '0 (Disabled)' : $v) . '</option>', $with(['0','1GB','2GB','4GB','6GB','8GB','12GB','16GB'], $swap))) . '</select></label>'
            . '<label>Processors<select name="processors">' . implode('', array_map(fn($v) => '<option value="' . $v . '"' . (($cpu === '' && $v === 'auto') || $cpu === $v ? ' selected' : '') . '>' . ($v === 'auto' ? 'auto (all cores)' : $v . ' cores') . '</option>', $with(['auto','2','4','6','8','12','16','20'], $cpu))) . '</select></label>'
            . '<button type="submit">Save .wslconfig</button>'
            . '<span style="font-size:12px;color:#94a3b8">Requires <code>wsl --shutdown</code> in PowerShell to apply.</span>'
            . '</form></div>';
    },
];