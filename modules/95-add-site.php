<?php
// Module 95: "+ Add Website" window. One form for every kind of site, in local or server style.
// The work is done by scripts/add_site.py in the background; the window shows each step live.
return [
    'id' => 'add-site',
    'tabs' => ['websites'],
    'order' => 90,
    'actions' => [
        'site_add' => function (array $post, array $ctx): array {
            $in = [];
            foreach (['type', 'domain', 'folder', 'git_url', 'git_branch', 'port', 'wp_title', 'wp_user', 'wp_email', 'php'] as $k) {
                $in[$k] = trim((string)($post[$k] ?? ''));
            }
            $in['www'] = !empty($post['www']);
            $in['make_db'] = !empty($post['make_db']);
            $dir = panel_config_dir() . '/jobs';
            if (!is_dir($dir) && !@mkdir($dir, 0700, true)) {
                return ['notice' => "Error: cannot write in {$dir}."];
            }
            $id = bin2hex(random_bytes(12));
            if ($in['type'] === 'upload') {
                $up = $_FILES['archive'] ?? null;
                if (!$up || $up['error'] !== UPLOAD_ERR_OK) {
                    $why = in_array($up['error'] ?? 0, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
                        ? 'The file is larger than ' . ini_get('upload_max_filesize') . '.' : 'Choose a .zip or .tar.gz file first.';
                    return ['notice' => "Error: {$why}"];
                }
                move_uploaded_file($up['tmp_name'], "{$dir}/{$id}.upload");
                $in['file'] = "{$dir}/{$id}.upload";
            }
            return panel_job_start('add_site.py', $in, $id);
        },
    ],
    'render' => function (array $ctx): string {
        $server = panel_mode() === 'server';
        $folders = '';
        foreach (glob(panel_base_dir() . '/*', GLOB_ONLYDIR) ?: [] as $d) {
            $b = basename($d);
            if (in_array($b, ['smartpanel', 'dashboard', 'phpmyadmin', 'backups', 'lost+found'], true)) continue;
            $folders .= '<option>' . htmlspecialchars($b) . '</option>';
        }
        $types = [
            'blank'     => ['&#128196;', 'Blank website', 'Starter page, ready for your files'],
            'wordpress' => ['&#127760;', 'WordPress', 'Installed for you, with database and login'],
            'git'       => ['&#128260;', 'From Git', 'Copy a project from GitHub or GitLab'],
            'upload'    => ['&#128228;', 'Upload ZIP', 'Unpack a .zip or .tar.gz file'],
            'existing'  => ['&#128193;', 'Folder I already have', 'Give an existing folder an address'],
            'proxy'     => ['&#9881;', 'Running app', 'Node.js, Python or other app on a port'],
        ];
        ob_start();
        ?>
<style>
.as-bg{display:none;position:fixed;inset:0;background:rgba(2,6,23,.7);z-index:998;align-items:flex-start;justify-content:center;padding:5vh 14px;overflow:auto}
.as-bg.open{display:flex}
.as-box{width:100%;max-width:640px;background:#0f172a;border:1px solid var(--border);border-radius:12px;box-shadow:0 24px 60px rgba(0,0,0,.55)}
.as-box>header{margin:0;padding:16px 20px;border-bottom:1px solid #1e293b;flex-wrap:nowrap}
.as-box h2{font-size:16px}
.as-body{padding:18px 20px;display:flex;flex-direction:column;gap:14px}
.as-body[hidden]{display:none}
.as-types{display:grid;grid-template-columns:repeat(auto-fill,minmax(180px,1fr));gap:8px}
.as-types label{flex-direction:row;gap:9px;align-items:flex-start;padding:10px;border:1px solid var(--border);border-radius:8px;background:var(--card);cursor:pointer}
.as-types input{position:absolute;opacity:0}
.as-types label:has(:checked){border-color:var(--accent);background:#14304a}
.as-types label:has(:focus-visible){outline:2px solid var(--accent)}
.as-types strong{display:block;color:#f8fafc;font-size:13px}
.as-body [data-for]{display:none}
.as-body input:not([type=checkbox]):not([type=radio]),.as-body select{padding:9px 11px;font-size:13px;width:100%;background:#0b1220;border:1px solid #475569;color:var(--text);border-radius:6px}
.as-two{display:grid;grid-template-columns:1fr 1fr;gap:10px}
.as-check{flex-direction:row;align-items:center;gap:8px;color:var(--text)}
.as-go{background:#0284c7;border-color:#0284c7;color:#fff;padding:10px 18px;font-size:13px}
.as-go:hover{background:#0369a1;color:#fff}
.as-url{color:var(--accent);font-weight:600;word-break:break-all}
.as-steps{list-style:none;margin:0;padding:0;font-size:13.5px;display:flex;flex-direction:column;gap:8px}
.as-steps li::before{content:"\2713";color:var(--ok);display:inline-block;width:22px;font-weight:700}
.as-steps li.run::before{content:"\25CF";color:var(--accent);animation:asp 1s infinite alternate}
.as-steps li.fail::before{content:"\2717";color:var(--err)}
.as-kv{display:grid;grid-template-columns:110px 1fr;gap:6px 12px;font-size:13px;background:#0b1220;border-radius:8px;padding:12px}
.as-kv b{user-select:all;word-break:break-all}
@keyframes asp{from{opacity:.3}}
@media(prefers-reduced-motion:reduce){.as-steps li.run::before{animation:none}}
@media(max-width:520px){.as-two{grid-template-columns:1fr}}
</style>
<div class="as-bg" id="asBg">
  <div class="as-box" role="dialog" aria-modal="true" aria-labelledby="asTitle">
    <header><h2 id="asTitle">Add a website</h2><button type="button" id="asX" aria-label="Close">&times;</button></header>
    <form class="as-body" id="asForm" method="post" enctype="multipart/form-data" data-noajax>
      <input type="hidden" name="action" value="site_add">
      <div class="as-types">
        <?php foreach ($types as $k => [$icon, $name, $text]): ?>
        <label><input type="radio" name="type" value="<?= $k ?>" <?= $k === 'blank' ? 'checked' : '' ?>><span><?= $icon ?></span><span><strong><?= $name ?></strong><?= $text ?></span></label>
        <?php endforeach; ?>
      </div>
      <label data-for="existing">Folder<select name="folder"><?= $folders ?></select></label>
      <label><span id="asDomLabel"><?= $server ? 'Domain name' : 'Name or domain' ?></span>
        <input name="domain" id="asDomain" autocomplete="off" autocapitalize="off" spellcheck="false" placeholder="<?= $server ? 'example.com' : 'myshop' ?>"></label>
      <div class="m" style="margin:-6px 0 0">Address: <span class="as-url" id="asUrl"></span></div>
      <div data-for="git" class="as-two">
        <label>Git address<input name="git_url" placeholder="https://github.com/name/project.git"></label>
        <label>Branch (empty = main one)<input name="git_branch"></label>
      </div>
      <label data-for="upload">ZIP or TAR.GZ file (max <?= htmlspecialchars((string)ini_get('upload_max_filesize')) ?>)<input type="file" name="archive" accept=".zip,.gz,.tgz"></label>
      <label data-for="proxy">Port of your app<input type="number" name="port" min="1" max="65535" placeholder="3000"></label>
      <div data-for="wordpress" class="as-two">
        <label>Site title<input name="wp_title" placeholder="My website"></label>
        <label>Login name<input name="wp_user" value="admin" pattern="[A-Za-z0-9_.@\-]{3,60}"></label>
        <label style="grid-column:1/-1">Your email<input type="email" name="wp_email" placeholder="you@example.com"></label>
      </div>
      <?php if (count(panel_php_installed()) > 1): ?><label data-for="blank wordpress git upload existing">PHP version<select name="php"><option value="">Default (PHP <?= panel_php_default() ?>)</option><?php foreach (panel_php_installed() as $v): ?><option value="<?= $v ?>">PHP <?= $v ?></option><?php endforeach; ?></select></label><?php endif; ?>
      <label class="as-check" data-for="blank git upload existing"><input type="checkbox" name="make_db" value="1"> Also create a database for it</label>
      <?php if ($server): ?><label class="as-check"><input type="checkbox" name="www" value="1" checked> Also accept www. and send it to the main address</label><?php endif; ?>
      <p class="m" style="margin:0"><?= $server
          ? 'Real server: HTTPS certificate, www redirect, compression and security settings are done for you.'
          : 'Local PC: the address ends in .localhost, so it opens only on this computer and never mixes with the live site.' ?></p>
      <div><button class="as-go" type="submit">Add website</button></div>
    </form>
    <div class="as-body" id="asRun" hidden></div>
  </div>
</div>
<script>
(function(){
  const $ = id => document.getElementById(id), bg = $('asBg'), form = $('asForm'), run = $('asRun');
  const server = <?= $server ? 'true' : 'false' ?>;
  let busy = false, changed = false;
  const el = (tag, text, cls) => { const e = document.createElement(tag); if (text != null) e.textContent = text; if (cls) e.className = cls; return e; };

  function show(){
    const type = form.elements.type.value;
    form.querySelectorAll('[data-for]').forEach(e => {
      const on = e.dataset.for.split(' ').includes(type);
      e.style.display = on ? (e.classList.contains('as-two') ? 'grid' : 'flex') : 'none';
      e.querySelectorAll('input,select').forEach(i => i.disabled = !on);
    });
    let d = form.elements.domain.value.trim().toLowerCase().replace(/^[a-z]+:\/\//, '').split('/')[0].replace(/^www\./, '').replace(/\.localhost$/, '');
    if (!d && type === 'existing') d = form.elements.folder.value.toLowerCase();
    $('asUrl').textContent = d ? (server ? 'https://' + d : 'http://' + d + '.localhost') : '...';
  }
  function open(type){
    if (!busy && form.hidden) { form.reset(); form.hidden = false; run.hidden = true; }
    if (type) form.elements.type.value = type;
    show(); bg.classList.add('open'); if (!busy) $('asDomain').focus();
  }
  function close(){
    bg.classList.remove('open');
    if (changed) { changed = false; window.panelLoad ? panelLoad('/?tab=websites') : location.reload(); }
  }
  window.sdAddOpen = open;
  $('asX').onclick = close;
  bg.onclick = e => { if (e.target === bg) close(); };
  bg.onkeydown = e => { if (e.key === 'Escape') close(); };
  form.oninput = show;

  function draw(job){
    const ul = el('ul', null, 'as-steps');
    (job.steps || []).forEach(s => ul.append(el('li', s.text, s.status)));
    run.replaceChildren(ul);
    if (job.state === 'failed') {
      run.append(el('div', job.message, 'notice err'));
      const b = el('button', 'Back to the form'); b.onclick = () => { form.hidden = false; run.hidden = true; }; run.append(b);
    }
    if (job.state === 'done') {
      const r = job.result || {}, kv = el('div', null, 'as-kv');
      const add = (k, v) => { if (v) kv.append(el('span', k), el('b', v)); };
      add('Address', r.url);
      if (r.login) { add('Login name', r.login.user); add('Password', r.login.password); }
      if (r.database) { add('Database', r.database.database); add('DB user', r.database.user); add('DB password', r.database.password); }
      run.append(el('strong', job.message), kv);
      (r.notes || []).forEach(n => run.append(el('div', n, 'm')));
      const row = el('div', null, 'a');
      [['Open website', r.url], ['Open WordPress login', r.admin]].forEach(([t, u]) => { if (u) { const a = el('a', t); a.href = u; a.target = '_blank'; a.rel = 'noopener'; row.append(a); } });
      const c = el('button', 'Close'); c.onclick = close; row.append(c); run.append(row);
    }
  }
  form.onsubmit = async e => {
    e.preventDefault();
    if (busy) return;
    busy = true;
    form.hidden = true; run.hidden = false;
    draw({ steps: [{ text: form.elements.type.value === 'upload' ? 'Sending your file' : 'Starting', status: 'run' }] });
    try {
      const res = await fetch('/?tab=websites', { method: 'POST', body: new FormData(form), headers: { 'X-Panel-Ajax': '1' } });
      const start = await res.json();
      if (!start.job) throw new Error((start.notice || 'The panel gave no answer.').replace(/^Error: /, ''));
      let lost = 0;
      for (;;) {
        await new Promise(r => setTimeout(r, 500));
        let job;
        try { job = await (await fetch('/api.php?mode=job&id=' + start.job, { cache: 'no-store' })).json(); lost = 0; }
        catch (x) { if (++lost > 20) throw new Error('The panel stopped answering. Reload the page to see if the site was added.'); continue; }
        if (!job.ok) throw new Error(job.error);
        if (job.steps.length) draw(job);
        if (job.state === 'done') changed = true;
        if (job.state === 'done' || job.state === 'failed') break;
      }
    } catch (x) { draw({ state: 'failed', message: x.message }); }
    busy = false;
  };
  show();
})();
</script>
        <?php
        return (string)ob_get_clean();
    },
];
