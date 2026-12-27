<?php
// About page and the "Look" settings (config/look.json, used by index.php through panel_look()).
return [
    'id' => 'about',
    'tabs' => ['about', 'settings'],
    'order' => 5,
    'tab_meta' => ['about' => ['label' => 'About', 'order' => 99]],
    'actions' => [
        'look_save' => function ($p, $ctx) {
            $new = [
                'name' => trim(mb_substr(preg_replace('/[\x00-\x1f]/', '', (string)($p['name'] ?? '')), 0, 40)),
                'theme' => in_array($p['theme'] ?? '', ['dark', 'black', 'light', 'auto'], true) ? $p['theme'] : 'dark',
                'accent' => preg_match('/^#[0-9a-f]{6}$/i', (string)($p['accent'] ?? '')) ? strtolower($p['accent']) : '#38bdf8',
                'size' => in_array($p['size'] ?? '', ['small', 'normal', 'large'], true) ? $p['size'] : 'normal',
                'start' => preg_match('/^[a-z]+$/', (string)($p['start'] ?? '')) ? $p['start'] : 'home',
                'hide' => array_values(array_diff(array_filter((array)($p['hide'] ?? []), fn($t) => is_string($t) && preg_match('/^[a-z]+$/', $t)), ['home', 'settings', 'about'])),
            ];
            $f = panel_config_dir() . '/look.json';
            $ok = file_put_contents($f . '.new', json_encode($new, JSON_UNESCAPED_UNICODE)) !== false && rename($f . '.new', $f);
            return $ok ? ['notice' => 'Saved.', 'redirect' => '/?tab=settings&view=look'] : ['notice' => 'Error: could not be saved.'];
        },
    ],
    'render' => function (array $ctx): string {
        $h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES);
        if ($ctx['tab'] === 'settings') {
            $l = panel_look();
            $opt = fn($list, $sel) => implode('', array_map(fn($k, $v) => '<option value="' . $h($k) . '"' . ($k === $sel ? ' selected' : '') . '>' . $h($v) . '</option>', array_keys($list), $list));
            $tabs = $ctx['tabs'] ?? [];
            $hide = '';
            foreach ($tabs as $k => $label) if (!in_array($k, ['home', 'settings', 'about'], true))
                $hide .= '<label style="flex-direction:row;align-items:center;gap:6px"><input type="checkbox" name="hide[]" value="' . $h($k) . '"' . (in_array($k, $l['hide'], true) ? ' checked' : '') . '>' . $h($label) . '</label>';
            return '<h3>Look</h3><div class="card"><form method="post" class="row"><input type="hidden" name="action" value="look_save">'
                . '<label>Name of the panel<input type="text" name="name" maxlength="40" value="' . $h($l['name']) . '" placeholder="SmartPanel"></label>'
                . '<label>Theme<select name="theme">' . $opt(['dark' => 'Dark blue', 'black' => 'Black', 'light' => 'Light', 'auto' => 'Same as my computer'], $l['theme']) . '</select></label>'
                . '<label>Colour<input type="color" name="accent" value="' . $h($l['accent']) . '" style="height:31px;padding:2px;background:var(--sidebar);border:1px solid #475569;border-radius:6px"></label>'
                . '<label>Size<select name="size">' . $opt(['small' => 'Small', 'normal' => 'Normal', 'large' => 'Large'], $l['size']) . '</select></label>'
                . '<label>First page<select name="start">' . $opt($tabs, $l['start']) . '</select></label><button>Save</button>'
                . '<div style="flex-basis:100%;display:flex;gap:14px;flex-wrap:wrap"><span style="font-size:12px;color:var(--muted)">Hide from the menu:</span>' . $hide . '</div></form></div>';
        }
        $rev = trim((string)shell_exec('git -C ' . escapeshellarg(dirname(__DIR__)) . ' log -1 --format="%h, %cd" --date=short 2>/dev/null'));
        return '<style>.ab{max-width:760px}.ab p{font-size:14px;line-height:1.65;color:var(--text)}.ab p a{border:0;padding:0;background:none;color:var(--accent);font-size:inherit}</style><div class="card ab">'
            . '<h2 style="margin:0 0 4px">SmartPanel</h2><div class="m">Version ' . $h($rev ?: 'unknown') . '</div>'
            . '<p>A fast control panel for websites, databases, apps and servers. It works on a Windows PC and on a real Linux server.</p>'
            . '<h3>Developed by SmartUp World</h3><p><a href="https://smartupworld.com/" target="_blank" rel="noopener">SmartUp World</a> is a web development and SEO company from Dhaka, Bangladesh. It builds, speeds up and looks after websites for customers all over the world.</p>'
            . '<div class="a"><a href="https://smartupworld.com/" target="_blank" rel="noopener">Visit smartupworld.com</a><a href="https://github.com/smartupworldwebsolutions/smartpanel" target="_blank" rel="noopener">Source code</a></div>'
            . '<h3>Built with the help of Claude</h3><p>SmartPanel was designed, written and tested together with <a href="https://claude.com/product/overview" target="_blank" rel="noopener">Claude</a>, the AI assistant made by <a href="https://www.anthropic.com/" target="_blank" rel="noopener">Anthropic</a>. SmartPanel is an independent project of SmartUp World; Anthropic does not run or support it.</p>'
            . '<h3>Thanks to</h3><p>PHP, Python, Caddy, MariaDB, Docker, phpMyAdmin, Adminer, WP-CLI, CodeMirror and everyone who makes free software. Names and trademarks belong to their owners.</p></div>';
    },
];
