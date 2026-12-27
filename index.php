<?php
require_once __DIR__ . "/auth.php";
panel_guard_request();
panel_require_auth();
// WSL Local Sites & Services - Fully Dynamic Plesk/aaPanel Core Shell + Live Python AJAX Telemetry
// Drop any *.php file into /modules/ returning an array with id, render, (optional) tabs, order, tab_meta, actions, on_get.

$modulesDir = __DIR__ . '/modules';
$modules = [];

// Core sidebar tabs (order: lower = higher in sidebar)
$tabs = [
    'home'      => ['label' => 'Home',               'order' => 10],
    'websites'  => ['label' => 'Websites & Domains', 'order' => 20],
    'databases' => ['label' => 'Databases',          'order' => 30],
    'backups'   => ['label' => 'Backups',            'order' => 40],
    'server'    => ['label' => 'Ubuntu Server',      'order' => 50],
    'logs'      => ['label' => 'Logs',               'order' => 60],
    'settings'  => ['label' => 'Settings',           'order' => 70],
];

// Fallback tab mapping for legacy modules that don't declare 'tabs'
$defaultTabs = [
    'stats'        => ['home'],
    'services'     => ['home', 'server'],
    'smartbot_ai'  => ['home'],
    'create-site'  => ['websites'],
    'sites'        => ['websites'],
    'vhosts'       => ['websites'],
    'db-admin'     => ['websites', 'databases', 'backups', 'logs'],
    'server-tools' => ['server'],
    'wslconfig'    => ['settings'],
    'tools'        => ['settings'],
];

$defaultOrder = [
    'create-site'  => 10,
    'sites'        => 20,
    'vhosts'       => 30,
    'stats'        => 10,
    'services'     => 20,
    'smartbot_ai'  => 30,
    'server-tools' => 30,
    'db-admin'     => 40,
    'wslconfig'    => 10,
    'tools'        => 20,
];

if (is_dir($modulesDir)) {
    $files = glob($modulesDir . '/*.php') ?: [];
    sort($files);
    foreach ($files as $file) {
        $mod = require $file;
        if (is_array($mod) && isset($mod['id'], $mod['render'])) {
            $modules[$mod['id']] = $mod;
            // Allow any module to register brand-new sidebar tabs dynamically
            if (!empty($mod['tab_meta']) && is_array($mod['tab_meta'])) {
                foreach ($mod['tab_meta'] as $tk => $meta) {
                    if (is_string($meta)) {
                        $tabs[$tk] = ['label' => $meta, 'order' => 80];
                    } elseif (is_array($meta) && !empty($meta['label'])) {
                        $tabs[$tk] = [
                            'label' => (string)$meta['label'],
                            'order' => (int)($meta['order'] ?? 80),
                        ];
                    }
                }
            }
        }
    }
}

// Sort sidebar tabs by order
uasort($tabs, function ($a, $b) {
    return ($a['order'] ?? 99) <=> ($b['order'] ?? 99);
});

$ctx = [
    'base_dir'   => panel_base_dir(),
    'sites_file' => panel_base_dir() . '/sites.json',
    'home'       => getenv('HOME') ?: '/home/' . get_current_user(),
];


function panel_notice_is_error(string $n): bool {
    return (bool)preg_match('/^(error|invalid|blocked)|fail|\bERROR\b|could not|PROBLEM|password is required|command not found|denied/i', $n);
}

$notice = '';
$noticeType = 'ok';
$panelTitle = '';
$panelContent = '';

$look = panel_look();
$ctx['tabs'] = array_map(fn($t) => $t['label'], $tabs);
$tab = (string)($_GET['tab'] ?? ($_POST['tab'] ?? $look['start']));
if (!isset($tabs[$tab])) {
    $tab = 'home';
}
$ctx['tab'] = $tab;

// Handle POST actions from any loaded module
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $action = (string)$_POST['action'];
    foreach ($modules as $mod) {
        if (!empty($mod['actions'][$action]) && is_callable($mod['actions'][$action])) {
            $res = $mod['actions'][$action]($_POST, $ctx);
            if (is_string($res) && $res !== '') {
                $res = ['notice' => $res]; // tolerate modules that return a plain message
            }
            if (!empty($_SERVER['HTTP_X_PANEL_AJAX'])) {
                $n = is_array($res) ? (string)($res['notice'] ?? '') : '';
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['notice' => $n, 'err' => panel_notice_is_error($n), 'job' => $res['job'] ?? null, 'redirect' => $res['redirect'] ?? null],
                    JSON_INVALID_UTF8_SUBSTITUTE);
                exit;
            }
            if (is_array($res) && !empty($res['redirect'])) {
                $loc = (string)$res['redirect'];
                // Stay on the tab the form was posted from (forms post to the current URL)
                if ($loc[0] === '/' && strpos($loc, 'tab=') === false && $tab !== 'home') {
                    $loc .= (strpos($loc, '?') === false ? '?' : '&') . 'tab=' . urlencode($tab);
                }
                header('Location: ' . $loc, true, 303);
                exit;
            }
            if (is_array($res) && !empty($res['notice'])) {
                $notice = (string)$res['notice'];
                if (panel_notice_is_error($notice)) $noticeType = 'err';
            }
            break;
        }
    }
}

// Handle GET sub-views (e.g. /?view=procs) from any loaded module
if (!empty($_GET)) {
    foreach ($modules as $mod) {
        if (!empty($mod['on_get']) && is_callable($mod['on_get'])) {
            $res = $mod['on_get']($_GET, $ctx);
            if (is_array($res) && !empty($res['content'])) {
                $panelTitle = $res['title'] ?? 'Output';
                $panelContent = (string)$res['content'];
                break;
            }
        }
    }
}

if (isset($_GET['msg'])) {
    $map = [
        'cache'     => 'Linux page cache cleared.',
        'wslconfig' => 'Saved .wslconfig. Run "wsl --shutdown" in PowerShell to apply new limits.',
        'git_ok'    => 'Updated dashboard from GitHub origin/main.',
    ];
    if (isset($map[$_GET['msg']])) {
        $notice = $map[$_GET['msg']];
    }
}

// Group & sort modules for the active tab
$activeMods = [];
foreach ($modules as $id => $mod) {
    $modTabs = $mod['tabs'] ?? ($defaultTabs[$id] ?? ['home']);
    if (in_array($tab, (array)$modTabs, true)) {
        $mod['_sort'] = $mod['order'] ?? ($defaultOrder[$id] ?? 50);
        $activeMods[] = $mod;
    }
}
usort($activeMods, function ($a, $b) {
    return ($a['_sort'] ?? 50) <=> ($b['_sort'] ?? 50);
});
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= htmlspecialchars($tabs[$tab]['label']) ?> · <?= htmlspecialchars($look['name'] ?: 'SmartPanel') ?></title>
<?= panel_csrf_head() ?>
<style>
:root{
  --bg:#0b1120;--sidebar:#0f172a;--card:#1e293b;--border:#334155;
  --text:#e2e8f0;--muted:#94a3b8;--accent:#38bdf8;--ok:#34d399;--err:#f87171;--warn:#f59e0b;
}
*{box-sizing:border-box}
html,body{color-scheme:dark;background:var(--bg);color:var(--text);margin:0;padding:0;font-family:system-ui,-apple-system,sans-serif}
body{display:flex;min-height:100vh}
.sidebar{width:230px;flex-shrink:0;background:var(--sidebar);border-right:1px solid #1e293b;padding:18px 12px;display:flex;flex-direction:column;gap:4px;position:sticky;top:0;height:100vh;overflow-y:auto}
.brand{font-size:15px;font-weight:700;color:#f8fafc;padding:4px 10px 16px;border-bottom:1px solid #1e293b;margin-bottom:8px}
.brand small{display:block;font-size:11px;font-weight:500;color:#64748b;margin-top:2px}
.nav-link{display:flex;justify-content:space-between;align-items:center;padding:8px 12px;border-radius:7px;color:var(--muted);text-decoration:none;font-size:13px;font-weight:600;border:1px solid transparent;transition:all .12s ease}
.nav-link:hover{background:var(--card);color:var(--text)}
.nav-link.active{background:var(--card);color:var(--accent);border-color:var(--border)}
.sidebar-foot{margin-top:auto;padding-top:12px;border-top:1px solid #1e293b;display:flex;flex-direction:column;gap:6px}
.main{flex:1;min-width:0;padding:22px 28px;overflow-x:hidden}
header{display:flex;justify-content:space-between;align-items:center;margin-bottom:14px;flex-wrap:wrap;gap:12px}
header h2{margin:0;font-size:20px;font-weight:700}
.search-wrap{display:flex;align-items:center;gap:8px;flex-wrap:wrap}
#quickFilter{background:var(--sidebar);border:1px solid var(--border);color:var(--text);border-radius:7px;padding:6px 11px;font-size:12px;width:210px}
#quickFilter:focus{outline:none;border-color:var(--accent)}
.stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:10px;margin-bottom:18px}
.stat{background:var(--card);border:1px solid var(--border);border-radius:8px;padding:10px 12px;font-size:12px;color:var(--muted)}
.stat b{display:block;color:var(--text);font-size:14px;margin-top:2px}
.notice{background:#064e3b;border:1px solid #059669;color:#d1fae5;padding:10px 14px;border-radius:8px;font-size:13px;margin-bottom:16px;white-space:pre-wrap;word-break:break-word}
.notice.err{background:#3d1418;border-color:#f85149;color:#ffdcd7}
h3{font-size:12px;text-transform:uppercase;letter-spacing:.08em;color:var(--muted);margin:20px 0 10px;display:flex;justify-content:space-between;align-items:center}
.grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(300px,1fr));gap:14px}
.card{background:var(--card);border:1px solid var(--border);border-radius:10px;padding:15px}
.top{display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;font-weight:700;gap:8px}
.b{font-size:11px;padding:2px 8px;border-radius:99px;white-space:nowrap}.on{background:#064e3b;color:var(--ok)}.off{background:var(--border);color:var(--muted)}
.m{font-size:13px;color:var(--muted);line-height:1.5;margin-bottom:10px}.a{display:flex;gap:6px;flex-wrap:wrap}
a,button{font-size:12px;font-weight:600;padding:6px 11px;border-radius:6px;text-decoration:none;border:1px solid #475569;background:var(--sidebar);color:var(--text);cursor:pointer;transition:border-color .12s,color .12s}
a:hover,button:hover{border-color:var(--accent);color:var(--accent)}
.btn-warn:hover{border-color:var(--warn);color:var(--warn)}
.btn-boot-on{border-color:#065f46;color:var(--ok)}
.panel{background:#020617;border:1px solid var(--border);border-radius:10px;padding:14px;margin:14px 0}
.panel pre{margin:8px 0 0;font-size:12px;color:#cbd5e1;overflow-x:auto;max-height:420px;white-space:pre-wrap}
.row{display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end}
label{font-size:12px;color:var(--muted);display:flex;flex-direction:column;gap:4px}
input[type=text],input[type=password],select{background:var(--sidebar);border:1px solid #475569;color:var(--text);border-radius:6px;padding:6px 9px;font-size:12px;color-scheme:dark}
input:-webkit-autofill{box-shadow:0 0 0 30px var(--sidebar) inset !important;-webkit-text-fill-color:var(--text) !important}
.tbl{width:100%;border-collapse:collapse;font-size:13px;background:var(--card);border:1px solid var(--border);border-radius:10px;overflow:hidden}
.tbl th,.tbl td{padding:9px 12px;text-align:left;border-bottom:1px solid var(--border)}
.tbl th{color:var(--muted);font-size:11px;text-transform:uppercase}
.hidden-filter{display:none !important}
#toasts{position:fixed;right:18px;bottom:18px;z-index:2000;display:flex;flex-direction:column;gap:8px;max-width:min(440px,calc(100vw - 36px))}
.toast{background:#064e3b;border:1px solid #059669;color:#d1fae5;padding:10px 14px;border-radius:8px;font-size:13px;white-space:pre-wrap;word-break:break-word;box-shadow:0 10px 30px rgba(0,0,0,.45);cursor:pointer;max-height:50vh;overflow:auto}
.toast.err{background:#3d1418;border-color:#f85149;color:#ffdcd7}
button.busy{opacity:.6;pointer-events:none}
@media(max-width:760px){body{flex-direction:column}.sidebar{width:100%;height:auto;position:static}}

/* Global scrollbar & form polish */
::-webkit-scrollbar{width:8px;height:8px}
::-webkit-scrollbar-track{background:#0b1120}
::-webkit-scrollbar-thumb{background:#334155;border-radius:99px}
::-webkit-scrollbar-thumb:hover{background:#475569}
select,input[type=text],input[type=password],input[type=number]{transition:border-color .15s,box-shadow .15s}
select:focus,input:focus{outline:none;border-color:#38bdf8!important;box-shadow:0 0 0 2px rgba(56,189,248,0.18)}
.side-pill{font-size:11px;color:#94a3b8;background:#0b1220;border:1px solid #1e293b;border-radius:6px;padding:5px 8px;display:flex;justify-content:space-between;align-items:center;margin-bottom:4px}
.side-pill b{color:#34d399;font-weight:600}

.foot{margin-top:34px;padding-top:12px;border-top:1px solid var(--card);font-size:12px;color:var(--muted)}.foot a{border:0;background:none;padding:0;font-size:inherit;color:var(--text)}
#cmd{border:1px solid var(--border);border-radius:12px;background:var(--sidebar);color:var(--text);padding:0;width:min(600px,92vw);margin-top:12vh;box-shadow:0 20px 60px rgba(0,0,0,.5)}#cmd::backdrop{background:rgba(0,0,0,.5)}
#cmd input{width:100%;border:0!important;box-shadow:none!important;background:none;color:var(--text);padding:15px 18px;font-size:16px;border-bottom:1px solid var(--border)!important;border-radius:0}
#cmdList{max-height:50vh;overflow:auto;padding:6px}#cmdList div{padding:9px 12px;border-radius:7px;cursor:pointer;font-size:14px;display:flex;justify-content:space-between;gap:10px}#cmdList div.on{background:var(--card);color:var(--accent)}#cmdList small{color:var(--muted)}
</style>
<?= panel_look_css() ?>
</head>
<body>
<aside class="sidebar">
  <div class="brand">
    <?= htmlspecialchars($look['name'] ?: 'SmartPanel') ?>
    <small><?= panel_mode() === 'server' ? 'Real server' : 'Local PC (WSL)' ?> &middot; <?= count($modules) ?> modules<?php
      $rev = trim((string)@shell_exec('git -C ' . escapeshellarg(__DIR__) . ' rev-parse --short HEAD 2>/dev/null'));
      echo $rev !== '' ? ' &middot; ' . htmlspecialchars($rev) : '';
    ?></small>
  </div>
  <?php foreach ($tabs as $k => $meta): if (in_array($k, $look['hide'], true) && $k !== $tab) continue; ?>
    <a class="nav-link <?= $tab === $k ? 'active' : '' ?>" href="/?tab=<?= urlencode($k) ?>">
      <span><?= htmlspecialchars($meta['label']) ?></span>
    </a>
  <?php endforeach; ?>
  <div class="sidebar-foot">
    <a href="<?= htmlspecialchars(panel_db_url()) ?>" target="_blank">phpMyAdmin &rarr;</a>
    <a href="/adminer.php?server=127.0.0.1" target="_blank">Adminer &rarr;</a>
    <a href="/?view=procs&tab=<?= urlencode($tab) ?>">Top Processes</a>
    <?php if (panel_mode() === 'server'): ?><a href="/?logout=1">Log out</a><?php endif; ?>
  </div>
</aside>

<main class="main">
  <header>
    <h2><?= htmlspecialchars($tabs[$tab]['label']) ?></h2>
    <div class="search-wrap">
      <button type="button" onclick="panelFind()" title="Find a page, website or button (Ctrl+K)">Find &nbsp;<small>Ctrl K</small></button>
      <input type="text" id="quickFilter" placeholder="Filter cards / rows ( / )">
      <form method="post" style="display:inline"><button name="action" value="drop_cache">Clear Cache</button></form>
      <form method="post" style="display:inline"><button name="action" value="git_pull">Update Panel</button></form>
      <a href="/?tab=<?= urlencode($tab) ?>">Refresh</a>
    </div>
  </header>

  <?php if ($notice): ?>
    <div class="notice <?= $noticeType === 'err' ? 'err' : '' ?>"><?= htmlspecialchars($notice) ?></div>
  <?php endif; ?>

  <?php if ($panelContent !== ''): ?>
    <div class="panel">
      <div class="top"><span><?= htmlspecialchars($panelTitle) ?></span><a href="/?tab=<?= urlencode($tab) ?>">Close</a></div>
      <pre><?= htmlspecialchars($panelContent) ?></pre>
    </div>
  <?php endif; ?>

  <div id="modContainer">
    <?php
    if (empty($activeMods)) {
        echo '<div class="card m">No modules are assigned to this tab yet.</div>';
    } else {
        foreach ($activeMods as $mod) {
            echo (string)$mod['render']($ctx);
        }
    }
    ?>
  </div>
  <footer class="foot">Developed by <a href="https://smartupworld.com/" target="_blank" rel="noopener">SmartUp World</a> &middot; <a href="/?tab=about">About</a></footer>
</main>

<dialog id="cmd"><input type="text" placeholder="Where do you want to go?" autocomplete="off" aria-label="Find"><div id="cmdList"></div></dialog>
<script id="cmdData" type="application/json"><?php
  $find = [];
  foreach ($tabs as $k => $meta) $find[] = [$meta['label'], 'Page', '/?tab=' . $k];
  foreach (panel_sites() as $n => $s) if (!empty($s['hosts'])) {
      $url = (panel_mode() === 'server' && ($s['auto_ssl'] ?? true) ? 'https://' : 'http://') . $s['hosts'][0] . '/';
      if (!empty($s['lock'])) $url .= '_smartpanel?key=' . $s['lock'];
      $find[] = [(!empty($s['app']) ? $s['label'] : $n), !empty($s['app']) ? 'Open app' : 'Open website', $url];
      if (empty($s['app']) && ($s['type'] ?? '') !== 'proxy') $find[] = [$n . ': files', 'Files', '/?tab=files&fm_dir=' . rawurlencode($n)];
  }
  foreach ([['Add a website', 'websites'], ['Create a database', 'databases'], ['Back up a website', 'backups'], ['Install an app', 'apps'], ['Schedule a task', 'autopilot'], ['PHP versions', 'php'], ['Theme, colour and name', 'settings'], ['Updates of this panel', 'settings']] as [$t, $k]) $find[] = [$t, 'Do', '/?tab=' . $k];
  $find[] = ['phpMyAdmin', 'Open', panel_db_url()];
  echo json_encode($find, JSON_HEX_TAG | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
?></script>

<script>
// 1. Live filter across .card, .stat, and table rows (press / to focus)
(function(){
  const input = document.getElementById('quickFilter');
  if (!input) return;
  document.addEventListener('keydown', e => {
    if (e.key === '/' && !['INPUT','TEXTAREA','SELECT'].includes(document.activeElement.tagName)) {
      e.preventDefault();
      input.focus();
    }
  });
  input.addEventListener('input', () => {
    const q = input.value.trim().toLowerCase();
    document.querySelectorAll('#modContainer .card, #modContainer .stat, #modContainer tbody tr').forEach(el => {
      if (!q) {
        el.classList.remove('hidden-filter');
      } else {
        el.classList.toggle('hidden-filter', !el.textContent.toLowerCase().includes(q));
      }
    });
  });
})();

// 2. Live Python + Vanilla JS AJAX Telemetry Strip (polls every 4s only while tab is visible)
(function(){
  const main = document.querySelector('main.main');
  if (!main) return;

  const bar = document.createElement('div');
  bar.id = 'pyLiveBar';
  bar.style.cssText = 'display:grid;grid-template-columns:repeat(auto-fit,minmax(145px,1fr));gap:8px;margin-bottom:14px;';
  bar.innerHTML = [
    ['RAM', 'pyRam'],
    ['Swap', 'pySwap'],
    ['Sites VHDX', 'pyDisk'],
    ['CPU Load', 'pyLoad'],
    ['Uptime', 'pyUp'],
    ['Services', 'pySvc']
  ].map(([label, id]) => `
    <div style="background:#111827;border:1px solid #334155;border-radius:8px;padding:8px 11px;font-size:11px;color:#94a3b8;">
      <div style="display:flex;justify-content:space-between;"><span>${label}</span><span style="color:#34d399;">● live</span></div>
      <b id="${id}" style="display:block;color:#e2e8f0;font-size:13px;margin-top:2px;">...</b>
      <div id="${id}Bar" style="height:3px;background:#1e293b;border-radius:99px;margin-top:5px;overflow:hidden;"></div>
    </div>
  `).join('');

  const header = main.querySelector('header');
  if (header && header.nextSibling) {
    main.insertBefore(bar, header.nextSibling);
  } else {
    main.prepend(bar);
  }

  function setMeter(id, pct, color) {
    const el = document.getElementById(id + 'Bar');
    if (!el) return;
    const c = pct > 85 ? '#f87171' : (pct > 65 ? '#f59e0b' : (color || '#38bdf8'));
    el.innerHTML = `<div style="width:${Math.min(100, Math.max(0, pct))}%;height:100%;background:${c};transition:width .35s ease;"></div>`;
  }

  function syncLiveBarVisibility(url) {
    const u = new URL(url || location.href, location.origin);
    const t = u.searchParams.get('tab') || 'home';
    const show = (t === 'home' || t === 'server');
    bar.style.display = show ? 'grid' : 'none';
    return show;
  }
  window.__syncLiveBar = syncLiveBarVisibility;
  syncLiveBarVisibility(location.href);

  async function refreshTelemetry() {
    if (document.hidden || bar.style.display === 'none') return;
    try {
      const res = await fetch('/api.php?mode=stats', { cache: 'no-store' });
      const d = await res.json();
      if (!d.ok) return;

      document.getElementById('pyRam').textContent  = `${d.mem.ram_used_gb} / ${d.mem.ram_total_gb} GB (${d.mem.ram_pct}%)`;
      setMeter('pyRam', d.mem.ram_pct);

      document.getElementById('pySwap').textContent = `${d.mem.swap_used_gb} / ${d.mem.swap_total_gb} GB (${d.mem.swap_pct}%)`;
      setMeter('pySwap', d.mem.swap_pct, '#a78bfa');

      document.getElementById('pyDisk').textContent = d.vhdx_mounted
        ? `${d.disk_sites.used_gb} / ${d.disk_sites.total_gb} GB (${d.disk_sites.pct}%)`
        : 'NOT MOUNTED';
      setMeter('pyDisk', d.vhdx_mounted ? d.disk_sites.pct : 100, '#34d399');

      document.getElementById('pyLoad').textContent = `${d.load} (${d.cores}T)`;
      document.getElementById('pyUp').textContent   = d.uptime;

      const up = (d.services || []).filter(s => s.state === 'active').length;
      document.getElementById('pySvc').textContent  = `${up} / ${(d.services || []).length} active`;
      setMeter('pySvc', (d.services.length ? (up / d.services.length) * 100 : 0), '#34d399');
    } catch (e) {}
  }

  refreshTelemetry();
  setInterval(refreshTelemetry, 4000);
})();

// 3. Global Zero-Reload SPA Router (swaps #modContainer + header + active nav without reloading #pyLiveBar)
(function(){
  const modBox = document.getElementById('modContainer');
  const h2 = document.querySelector('main.main header h2');
  const refreshBtn = document.querySelector('.search-wrap a[href^="/?tab="]');
  if (!modBox) return;

  function runScripts(container) {
    container.querySelectorAll('script').forEach(old => {
      const s = document.createElement('script');
      Array.from(old.attributes).forEach(a => s.setAttribute(a.name, a.value));
      s.textContent = old.textContent;
      old.parentNode.replaceChild(s, old);
    });
  }

  function setActiveNav(url) {
    const u = new URL(url, location.origin);
    const t = u.searchParams.get('tab') || 'home';
    document.querySelectorAll('aside.sidebar .nav-link').forEach(a => {
      const au = new URL(a.href, location.origin);
      a.classList.toggle('active', (au.searchParams.get('tab') || 'home') === t);
    });
    if (refreshBtn) refreshBtn.href = '/?tab=' + encodeURIComponent(t);
  }

  const fetchPage = url => fetch(url, { credentials: 'same-origin' }).then(async r => ({ html: await r.text(), url: r.url }));
  // A page is fetched when the mouse reaches its menu item, so the click itself feels instant
  const ready = new Map();
  document.querySelector('aside.sidebar').addEventListener('pointerover', e => {
    const a = e.target.closest('.nav-link');
    if (!a || ready.has(a.href) || document.hidden) return;
    const p = fetchPage(a.href); p.catch(() => {});
    ready.set(a.href, p);
    setTimeout(() => ready.delete(a.href), 4000);
  });
  let turn = 0;

  async function spaLoad(url, push = true) {
    const mine = ++turn, full = new URL(url, location.origin).href;
    // keep the opened websites open when only the data is refreshed
    const open = push ? [] : [...modBox.querySelectorAll('.sd-drawer.open,.sd-caret.open')].map(e => e.id);
    const phpTabs = push ? [] : [...modBox.querySelectorAll('.sd-tab.active[data-tab=php]')].map(e => e.closest('.sd-drawer').id.slice(2));
    modBox.style.opacity = '0.55';
    modBox.style.transition = 'opacity .12s ease';
    try {
      const { html } = await (ready.get(full) || fetchPage(url));
      ready.delete(full);
      if (mine !== turn) return; // a newer click won
      const doc = new DOMParser().parseFromString(html, 'text/html');
      const nextMod = doc.getElementById('modContainer');
      if (!nextMod) { location.href = url; return; }
      modBox.innerHTML = nextMod.innerHTML;
      runScripts(modBox);
      open.forEach(id => { const e = document.getElementById(id); if (e) e.classList.add('open'); });
      phpTabs.forEach(id => { if (window.sdPhp && open.includes('d-' + id)) sdPhp(id); });

      const nextH2 = doc.querySelector('main.main header h2');
      if (h2 && nextH2) h2.textContent = nextH2.textContent;
      if (doc.title) document.title = doc.title;

      // Sync notices & panels if present
      document.querySelectorAll('main.main > .notice, main.main > .panel').forEach(el => el.remove());
      const nextNotice = doc.querySelector('main.main > .notice');
      if (nextNotice) modBox.parentNode.insertBefore(nextNotice, modBox);
      const nextPanel = doc.querySelector('main.main > .panel');
      if (nextPanel) modBox.parentNode.insertBefore(nextPanel, modBox);

      setActiveNav(url);
      if (window.__syncLiveBar) window.__syncLiveBar(url);
      if (push && history.pushState) history.pushState({ spa: true }, '', url);

      // Reset quick filter on tab switch
      const qf = document.getElementById('quickFilter');
      if (qf && qf.value) qf.dispatchEvent(new Event('input'));
    } catch (e) {
      location.href = url;
    } finally {
      modBox.style.opacity = '1';
    }
  }

  document.addEventListener('click', e => {
    const a = e.target.closest('aside.sidebar .nav-link, .foot a[href^="/?tab="], .search-wrap a[href^="/?tab="]');
    if (!a || e.metaKey || e.ctrlKey || e.shiftKey || a.target === '_blank') return;
    const href = a.getAttribute('href') || '';
    if (!href.startsWith('/?tab=')) return;
    e.preventDefault();
    spaLoad(href, true);
  });

  window.addEventListener('popstate', () => {
    spaLoad(location.href, false);
  });
  window.panelGo = url => spaLoad(url, true);
  window.panelLoad = url => { ready.clear(); return spaLoad(url, false); };

  const toasts = document.body.appendChild(Object.assign(document.createElement('div'), { id: 'toasts' }));
  toasts.setAttribute('role', 'status');
  window.panelToast = (text, bad) => {
    const t = Object.assign(document.createElement('div'), { className: 'toast' + (bad ? ' err' : ''), textContent: text, title: 'Click to close' });
    t.onclick = () => t.remove();
    toasts.append(t);
    if (!bad) setTimeout(() => t.remove(), Math.min(20000, 4000 + text.length * 40));
  };

  // Long tasks: one message that follows the steps. It also continues after changing the page part.
  window.panelJob = async id => {
    const t = Object.assign(document.createElement('div'), { className: 'toast', textContent: 'Starting...' });
    toasts.append(t);
    for (let lost = 0; lost < 30;) {
      await new Promise(r => setTimeout(r, 1000));
      let j;
      try { j = await (await fetch('/api.php?mode=job&id=' + id, { cache: 'no-store' })).json(); lost = 0; } catch (x) { lost++; continue; }
      if (!j.ok || j.state === 'done' || j.state === 'failed') {
        t.remove();
        panelToast(j.message || j.error, j.state !== 'done');
        if (/[?&]tab=(backups|databases|websites|php|apps|autopilot)/.test(location.search)) panelLoad(location.pathname + location.search);
        return;
      }
      const s = j.steps[j.steps.length - 1];
      if (s) t.textContent = s.text + '...';
    }
    t.remove();
    panelToast('The panel does not answer. The task may still be running: look at this page again in a minute.', true);
  };

  // Every simple button works without reloading the page. The file manager and uploads have their own code.
  document.addEventListener('submit', async e => {
    const f = e.target, b = e.submitter;
    if (e.defaultPrevented || (f.getAttribute('method') || '').toLowerCase() !== 'post') return;
    if (f.hasAttribute('data-noajax') || f.enctype === 'multipart/form-data' || new URLSearchParams(location.search).get('tab') === 'files') return;
    e.preventDefault();
    if (b && b.dataset.confirm && !confirm(b.dataset.confirm)) return;
    const body = new FormData(f);
    if (b && b.name) body.set(b.name, b.value);
    if (b) b.classList.add('busy');
    try {
      const res = await fetch(location.pathname + location.search, { method: 'POST', body, headers: { 'X-Panel-Ajax': '1' } });
      const text = await res.text();
      let d;
      try { d = JSON.parse(text); } catch (x) { throw new Error(res.ok ? 'The panel did not know this button.' : text.slice(0, 400)); }
      if (d.redirect && /[?&](view|log|tab)=/.test(d.redirect)) { location.href = d.redirect; return; }
      if (d.job) { panelJob(d.job); return; }
      if (d.notice || !d.err) panelToast(d.notice || 'Done', d.err);
      const tab = new URLSearchParams(location.search).get('tab') || 'home';
      await window.panelLoad('/?tab=' + encodeURIComponent(tab));
    } catch (x) {
      panelToast(x.message, true);
    } finally {
      if (b) b.classList.remove('busy');
    }
  });
})();

// 4. Ctrl+K: go to any page, website or app
(function(){
  const box = document.getElementById('cmd'), inp = box.querySelector('input'), list = document.getElementById('cmdList');
  const all = JSON.parse(document.getElementById('cmdData').textContent);
  let hits = [], at = 0;
  const open = x => {
    box.close();
    if (x[2].startsWith('/?tab=files')) location.href = x[2];
    else if (x[2].startsWith('/?tab=')) panelGo(x[2]);
    else window.open(x[2], '_blank', 'noopener');
  };
  const draw = () => {
    const q = inp.value.toLowerCase().split(/\s+/).filter(Boolean);
    hits = all.filter(x => q.every(w => (x[0] + ' ' + x[1]).toLowerCase().includes(w))).slice(0, 30);
    at = Math.min(at, Math.max(0, hits.length - 1));
    list.replaceChildren(...hits.map((x, i) => {
      const d = document.createElement('div'), s = document.createElement('small');
      d.className = i === at ? 'on' : ''; d.textContent = x[0]; s.textContent = x[1]; d.append(s);
      d.onclick = () => open(x);
      return d;
    }));
    if (!hits.length) list.textContent = 'Nothing found';
  };
  window.panelFind = () => { inp.value = ''; at = 0; draw(); if (!box.open) box.showModal(); inp.focus(); };
  inp.addEventListener('input', () => { at = 0; draw(); });
  inp.addEventListener('keydown', e => {
    if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
      e.preventDefault(); at = (at + (e.key === 'ArrowDown' ? 1 : -1) + hits.length) % (hits.length || 1); draw();
      if (list.children[at]) list.children[at].scrollIntoView({ block: 'nearest' });
    } else if (e.key === 'Enter' && hits[at]) { e.preventDefault(); open(hits[at]); }
  });
  box.addEventListener('click', e => { if (e.target === box) box.close(); });
  document.addEventListener('keydown', e => { if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') { e.preventDefault(); panelFind(); } });
})();
</script>
</body>
</html>