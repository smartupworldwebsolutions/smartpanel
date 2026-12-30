<?php
// Autopilot: scheduled tasks, self-repair and messages. Work: scripts/automation.py (every 5 minutes by smartpanel-tasks.timer).
if (!function_exists('auto_conf')) {
    function auto_conf(): array {
        $d = json_decode((string)@file_get_contents(panel_config_dir() . '/automation.json'), true);
        return (is_array($d) ? $d : []) + ['tasks' => [], 'alert' => []];
    }
    function auto_save(callable $change): bool {
        $f = panel_config_dir() . '/automation.json';
        $lk = fopen($f . '.lock', 'c');
        if (!$lk) return false;
        flock($lk, LOCK_EX);
        $d = $change(auto_conf());
        $d['tasks'] = (object)$d['tasks'];
        $d['alert'] = (object)$d['alert'];
        $ok = file_put_contents($f . '.new', json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) !== false && chmod($f . '.new', 0600) && rename($f . '.new', $f);
        fclose($lk);
        return $ok;
    }
    define('AUTO_KINDS', ['backup' => 'Back up websites and apps', 'wordpress' => 'Update WordPress safely', 'health' => 'Watch and repair', 'clean' => 'Clean up', 'apps' => 'Update apps', 'command' => 'Run a command', 'vault' => 'Backup Manager (set up on the Backups page)']);
    define('AUTO_EVERY', ['5min' => 'Every 5 minutes', 'hour' => 'Every hour', 'day' => 'Every day', 'week' => 'Every week', 'month' => 'Every month (day 1)']);
    define('AUTO_DAYS', ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday']);
    // Ready-made set. On a PC no WordPress updates: a local copy should stay equal to the live website.
    function auto_ready(): array {
        $server = panel_mode() === 'server';
        $t = [
            'autohealth' => ['kind' => 'health', 'name' => 'Watch and repair', 'every' => '5min'],
            'autobackup' => ['kind' => 'backup', 'name' => 'Back up everything', 'every' => $server ? 'day' : 'week', 'at' => '03:10', 'dow' => 0, 'keep' => $server ? 5 : 2],
            'autoclean' => ['kind' => 'clean', 'name' => 'Clean up', 'every' => 'week', 'at' => '04:40', 'dow' => 1],
        ];
        if ($server) $t['autowp'] = ['kind' => 'wordpress', 'name' => 'Update WordPress safely', 'every' => 'week', 'at' => '04:00', 'dow' => 2];
        return $t;
    }
}
return [
    'id' => 'automation',
    'tabs' => ['autopilot'],
    'order' => 10,
    'tab_meta' => ['autopilot' => ['label' => 'Autopilot', 'order' => 42]],
    'actions' => [
        'auto_all' => function ($p, $ctx) {
            $ok = auto_save(function ($d) {
                foreach (auto_ready() as $id => $t) $d['tasks'][$id] = ($d['tasks'][$id] ?? []) + $t + ['since' => time()];
                foreach (auto_ready() as $id => $t) $d['tasks'][$id]['on'] = true;
                return $d;
            });
            return ['notice' => $ok ? 'Autopilot is on.' : 'Error: could not be saved.'];
        },
        'auto_add' => function ($p, $ctx) {
            $kind = (string)($p['kind'] ?? '');
            $every = (string)($p['every'] ?? '');
            $cmd = trim((string)($p['command'] ?? ''));
            $to = trim((string)($p['to'] ?? ''));
            if (!isset(AUTO_KINDS[$kind]) || !isset(AUTO_EVERY[$every])) return ['notice' => 'Error: choose what to do and when.'];
            if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string)($p['at'] ?? ''))) return ['notice' => 'Error: the time must look like 03:10.'];
            if ($kind === 'command' && $cmd === '') return ['notice' => 'Error: type the command.'];
            if (in_array($kind, ['backup', 'wordpress', 'clean', 'apps', 'vault'], true) && $every === '5min') return ['notice' => 'Error: this task is too heavy for every 5 minutes.'];
            if ($to !== '' && !preg_match('/^[\w][\w -]*:[^\n]*$/', $to)) return ['notice' => 'Error: the other place must look like gdrive:backups (a name from rclone config).'];
            $t = ['kind' => $kind, 'every' => $every, 'at' => $p['at'], 'dow' => max(0, min(6, (int)($p['dow'] ?? 0))), 'on' => true, 'since' => time()];
            $site = (string)($p['site'] ?? '');
            if (in_array($kind, ['backup', 'wordpress'], true) && $site !== '') $t['site'] = panel_safe_name($site);
            if ($kind === 'backup') $t += ['keep' => max(1, min(60, (int)($p['keep'] ?? 3))), 'to' => $to];
            if ($kind === 'command') $t['command'] = $cmd;
            $t['name'] = trim(mb_substr((string)($p['name'] ?? ''), 0, 60)) ?: AUTO_KINDS[$kind] . (isset($t['site']) ? ': ' . $t['site'] : '');
            $ok = auto_save(function ($d) use ($t) { $d['tasks'][bin2hex(random_bytes(5))] = $t; return $d; });
            return ['notice' => $ok ? 'Saved: ' . $t['name'] . '.' : 'Error: could not be saved.'];
        },
        'auto_switch' => function ($p, $ctx) {
            $id = (string)($p['id'] ?? '');
            $on = !empty($p['on']);
            $ok = auto_save(function ($d) use ($id, $on) {
                if (isset($d['tasks'][$id])) { $d['tasks'][$id]['on'] = $on; $d['tasks'][$id]['since'] = time(); }
                return $d;
            });
            return ['notice' => $ok ? ($on ? 'Switched on.' : 'Switched off.') : 'Error: could not be saved.'];
        },
        'auto_delete' => function ($p, $ctx) {
            $ok = auto_save(function ($d) use ($p) { unset($d['tasks'][(string)($p['id'] ?? '')]); return $d; });
            return ['notice' => $ok ? 'Deleted. Backups it made are kept.' : 'Error: could not be saved.'];
        },
        'auto_run' => fn($p, $ctx) => panel_job_start('automation.py', ['op' => 'run', 'id' => (string)($p['id'] ?? '')]),
        'auto_test' => fn($p, $ctx) => panel_job_start('automation.py', ['op' => 'test']),
        'auto_alert' => function ($p, $ctx) {
            $kind = (string)($p['kind'] ?? '');
            $old = auto_conf()['alert'];
            $a = ['kind' => $kind];
            if ($kind === 'telegram') {
                $a['token'] = trim((string)($p['token'] ?? '')) ?: (string)($old['token'] ?? '');       // empty = keep the saved one
                $a['chat'] = trim((string)($p['chat'] ?? ''));
                if (!preg_match('/^\d+:[\w-]{20,}$/', $a['token']) || !preg_match('/^(-?\d+|@\w+)$/', $a['chat'])) return ['notice' => 'Error: check the bot token and the chat number.'];
            } elseif ($kind === 'webhook' || $kind === 'ntfy') {
                $a['url'] = trim((string)($p['url'] ?? '')) ?: (($old['kind'] ?? '') === $kind ? (string)($old['url'] ?? '') : '');
                if (!preg_match('#^https?://\S+$#', $a['url'])) return ['notice' => 'Error: the address must start with https://'];
            } elseif ($kind !== '') return ['notice' => 'Error: unknown way.'];
            $ok = auto_save(function ($d) use ($a) { $d['alert'] = $a['kind'] === '' ? [] : $a; return $d; });
            return ['notice' => $ok ? ($kind === '' ? 'No messages will be sent.' : 'Saved. Send a test message now.') : 'Error: could not be saved.'];
        },
    ],
    'render' => function (array $ctx): string {
        $h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES);
        $c = auto_conf();
        $st = json_decode((string)@file_get_contents(panel_config_dir() . '/automation-state.json'), true) ?: [];
        $sites = '<option value="">All</option>';
        foreach (panel_sites() as $n => $s) if (!empty($s['hosts']) && ($s['type'] ?? '') !== 'proxy') $sites .= '<option>' . $h(basename((string)($s['path'] ?? $n))) . '</option>';
        $opt = fn($list, $sel = null) => implode('', array_map(fn($k, $v) => '<option value="' . $h($k) . '"' . ((string)$k === (string)$sel ? ' selected' : '') . '>' . $h($v) . '</option>', array_keys($list), $list));
        $rows = '';
        $btn = fn($a, $id, $label, $x = '', $q = '') => '<form method="post" style="margin:0"><input type="hidden" name="action" value="' . $a . '"><input type="hidden" name="id" value="' . $h($id) . '">' . $x . '<button' . ($q ? ' data-confirm="' . $h($q) . '"' : '') . '>' . $label . '</button></form>';
        foreach ($c['tasks'] as $id => $t) {
            $s = $st[$id] ?? [];
            $busy = !empty($s['running']) && is_dir('/proc/' . (int)$s['running']);
            $when = AUTO_EVERY[$t['every']] ?? '';
            if ($t['every'] === 'week') $when = 'Every ' . AUTO_DAYS[(int)($t['dow'] ?? 0)];
            if (!in_array($t['every'], ['5min', 'hour'], true)) $when .= ', ' . ($t['at'] ?? '03:10');
            if (!empty($t['keep'])) $when .= ', keeps ' . (int)$t['keep'];
            $res = $busy ? 'Working...' : (isset($s['text']) ? '<span style="color:' . (!empty($s['ok']) ? 'var(--ok)' : 'var(--warn)') . '">' . date('Y-m-d H:i', (int)$s['last']) . '</span> ' . $h(mb_strimwidth($s['text'], 0, 400, '...')) : 'Not yet');
            $rows .= '<tr' . (empty($t['on']) ? ' style="opacity:.55"' : '') . '><td><b>' . $h($t['name'] ?? $id) . '</b><br><span style="color:var(--muted);font-size:12px">' . $h($when) . (!empty($t['to']) ? ', copy to ' . $h($t['to']) : '') . '</span></td><td style="font-size:12px;word-break:break-word">' . $res . '</td><td><div class="a" style="flex-wrap:nowrap">'
                . $btn('auto_run', $id, 'Run now') . $btn('auto_switch', $id, empty($t['on']) ? 'Switch on' : 'Switch off', '<input type="hidden" name="on" value="' . (empty($t['on']) ? '1' : '') . '">') . $btn('auto_delete', $id, 'Delete', '', 'Delete this task?') . '</div></td></tr>';
        }
        $ready = array_filter(auto_ready(), fn($k) => !empty($c['tasks'][$k]['on']), ARRAY_FILTER_USE_KEY);
        $all = count($ready) === count(auto_ready());
        $a = $c['alert'];
        $kind = (string)($a['kind'] ?? '');
        $list = implode(', ', array_map(fn($t) => strtolower($t['name']) . ' (' . strtolower($t['every'] === 'week' ? 'every week' : AUTO_EVERY[$t['every']]) . ')', auto_ready()));
        return '<style>.au-f label{min-width:150px}.au-f [hidden]{display:none}.au-f{align-items:flex-end}</style>'
            . '<div class="card" style="display:flex;gap:16px;align-items:center;flex-wrap:wrap"><div style="flex:1;min-width:240px"><b style="font-size:15px">' . ($all ? 'Autopilot is on' : 'Let the panel look after itself') . '</b><p class="m" style="margin:4px 0 0">' . $h(ucfirst($list)) . '.</p></div>'
            . ($all ? '<span class="b on">on</span>' : '<form method="post"><input type="hidden" name="action" value="auto_all"><button style="border-color:var(--accent);color:var(--accent);padding:10px 18px">Switch on Autopilot</button></form>') . '</div>'
            . ($rows ? '<h3>Tasks</h3><table class="tbl"><thead><tr><th>Task</th><th>Last result</th><th></th></tr></thead><tbody>' . $rows . '</tbody></table>' : '')
            . '<h3>New task</h3><div class="card"><form method="post" class="row au-f" id="auNew"><input type="hidden" name="action" value="auto_add">'
            . '<label>What<select name="kind">' . $opt(array_diff_key(AUTO_KINDS, ['vault' => 1])) . '</select></label><label>When<select name="every">' . $opt(AUTO_EVERY, 'day') . '</select></label>'
            . '<label data-e="week">Day<select name="dow">' . $opt(AUTO_DAYS) . '</select></label><label data-e="day week month">Time<input type="text" name="at" value="03:10" size="5"></label>'
            . '<label data-k="backup wordpress">Website<select name="site">' . $sites . '</select></label><label data-k="backup">Keep the newest<input type="text" name="keep" value="3" size="3"></label>'
            . '<label data-k="backup">Also copy to (optional, needs rclone)<input type="text" name="to" placeholder="gdrive:backups"></label><label data-k="command" style="flex:1">Command<input type="text" name="command" placeholder="bash /path/to/script.sh"></label>'
            . '<label>Name (optional)<input type="text" name="name"></label><button>Save task</button></form>'
            . '<p class="m" id="auHelp" style="margin:12px 0 0"></p></div>'
            . '<h3>Messages when something goes wrong</h3><div class="card"><form method="post" class="row au-f" id="auMsg"><input type="hidden" name="action" value="auto_alert">'
            . '<label>Send to<select name="kind">' . $opt(['' => 'Nobody', 'telegram' => 'Telegram', 'webhook' => 'Slack, Discord or other webhook', 'ntfy' => 'ntfy (phone app)'], $kind) . '</select></label>'
            . '<label data-k="telegram">Bot token (from @BotFather)<input type="password" name="token" autocomplete="off" placeholder="' . (!empty($a['token']) ? 'saved' : '') . '"></label><label data-k="telegram">Chat number (from @userinfobot)<input type="text" name="chat" value="' . $h($a['chat'] ?? '') . '"></label>'
            . '<label data-k="webhook ntfy" style="flex:1">Address<input type="password" name="url" autocomplete="off" placeholder="' . (!empty($a['url']) ? 'saved' : 'https://') . '"></label><button>Save</button></form>'
            . ($kind !== '' ? '<form method="post" style="margin-top:10px"><input type="hidden" name="action" value="auto_test"><button>Send a test message</button></form>' : '') . '</div>'
            . '<script>(()=>{const help={backup:"Files and database of every website, and the data of your apps. Only backups made by this task are deleted when newer ones exist.",wordpress:"Makes a backup, updates plugins, themes and small WordPress versions, then opens the website. If it broke, the backup is put back by itself.",health:"Opens every website and checks the database and web server. What is down is started again. You get a message only when something changes.",clean:"Old system logs, downloaded packages and unused app versions.",apps:"Backs up each app, installs its newest version and goes back if it does not work.",command:"Runs as the user of the panel, in the websites folder, one hour at most."};'
            . 'for(const f of [auNew,auMsg]){const show=()=>{const k=f.elements.kind.value,e=f.elements.every?.value;f.querySelectorAll("[data-k],[data-e]").forEach(x=>x.hidden=x.dataset.k!==undefined?!x.dataset.k.split(" ").includes(k):!x.dataset.e.split(" ").includes(e));if(f===auNew)auHelp.textContent=help[k]};f.addEventListener("change",show);show()}})()</script>';
    },
];
