# SmartPanel - Blueprint

Full map of the project. Read the section for the area you will touch, then the real code.
If code and this file disagree, trust the code and fix this file first.
Last checked against the code: 2026-12-27, sections 1, 4d and 6; the others 2026-12-26.

## Index
1. What it is and where it runs
2. Request flow and security (auth.php, router.php)
3. Module contract and how tabs work (index.php)
4. Modules one by one
5. Telemetry API (api.php / api.py)
6. Install, service, start/stop, bootstrap
7. Updates
8. Working on the code
9. Rules, traps and past mistakes

---

## 1. What it is and where it runs
- A Plesk/aaPanel-style control panel for WSL2 on a Windows PC and for a real Linux server.
- Pure PHP (built-in server, no Apache/nginx for the panel itself) + one Python helper (`api.py`) for live stats.
- **Repo:** `smartupworldwebsolutions/smartpanel`, branch `main`. Called wsl-dashboard before 2026-12-27.
- **Installed copy:** `/mnt/wsl-sites/smartpanel` (WSL) or `/var/www/smartpanel` (server), a normal git clone.
- **URLs:** `http://127.0.0.1:8090/` and `http://panel.localhost/` (via Caddy). phpMyAdmin `http://127.0.0.1:8091/` / `http://pma.localhost/`.
- **Sites it manages:** every folder in `/mnt/wsl-sites` (server mode: `/var/www`), plus `sites.json` and `Caddyfile` in that folder.
- **Modes:** `local` (WSL, no login) or `server` (login required). Recognised automatically: WSL (`/proc/sys/kernel/osrelease` contains microsoft/wsl) = local, everything else = server, so a wrong guess never opens a panel without login. Same rule in auth.php `panel_mode()` and scripts/panel_env.py; `PANEL_MODE` env overrides.

## 2. Request flow and security
- `router.php` (used as the php -S router since 2026-12-25) runs for EVERY request:
  - returns 404 for private paths: any dotfile/dot-folder (`.git`), `config/`, `scripts/`, `modules/`, `*.md/.sh/.py/.json/.key/.log/.sql/.gz...`, `auth.php`, `router.php`.
  - `adminer.php`: host check + panel login only (Adminer has its own CSRF).
  - everything else: `panel_guard_request()`.
- `panel_guard_request()` (auth.php), also called at the top of `index.php` and `api.php` so it works even on an old unit without the router:
  1. **Host allowlist**: `127.0.0.1:8090`, `localhost:8090`, `[::1]:8090`, `panel.localhost`, `127.0.0.1`, `localhost` + `PANEL_HOSTS` env (comma list). Blocks DNS-rebinding and public tunnels. In server mode it is skipped unless `PANEL_HOSTS` is set.
  2. **Origin check** on POST: a foreign `Origin` header is refused.
  3. **CSRF token** on every POST: `_csrf` field or `X-CSRF-Token` header. Local mode token = HMAC of `config/csrf.key` (one per install, no session needed). Server mode token is bound to the login session.
- `panel_csrf_head()` prints a meta tag + small script in `<head>` that stamps `_csrf` into every POST form (also forms added later, via MutationObserver) and adds the header to every non-GET `fetch()`. Modules do not need to do anything.
- `config/` (gitignored, 0700) holds `auth.json` (server-mode login hash) and `csrf.key`.
- Server-mode login: setup form on first visit, argon2id/bcrypt hash, max 5 failed tries per 10 min per session.
- Why: before 2026-12-25 local mode had no auth AND no CSRF, so any website open in the browser could POST to 127.0.0.1:8090 (file manager save, kill, php.ini, DB) = remote code execution. php -S also served `.git/` and `config/auth.json` to anyone who could reach it.

## 3. Module contract and tabs (index.php)
- index.php: guard -> auth -> load every `modules/*.php` in name order -> resolve tab -> run POST action -> run GET sub-view -> render.
- A module file returns an array:
  - `id` (string, required), `render` (callable `(array $ctx): string`, required; it may also echo, but return is preferred)
  - `tabs` (array of tab keys), `order` (int, lower = higher on page), `tab_meta` (new sidebar tabs: `['key' => ['label' => .., 'order' => ..]]`)
  - `actions` (`'name' => function (array $post, array $ctx): array`) - return `['notice' => text]` or `['redirect' => '/?...']`. A bare string is tolerated (turned into a notice) but do not write new code that way.
  - `on_get` (`function (array $get, array $ctx): ?array` returning `['title','content']` shown in the output panel)
- `$ctx`: `base_dir`, `sites_file`, `home`, `tab`.
- Redirects starting with `/` keep the current tab automatically (forms post to the current URL, which has `?tab=`).
- Notices starting with "Error", "Invalid", "Blocked" or containing "fail" show red. Notices keep line breaks.
- Core tabs: home, websites, databases, backups, server, logs, settings. Modules add: security (45), files (25), php (65).
- Legacy modules without `tabs` use `$defaultTabs` in index.php (keys must match the module `id`, e.g. `smartbot_ai`).
- Front-end: live telemetry strip (polls `/api.php?mode=stats` every 4 s, home/server tabs only), quick filter (`/` key), SPA tab switching (swaps `#modContainer`, re-runs its scripts).
- Shared helpers in auth.php: `panel_safe_name()` (folder name, no leading dot), `panel_used_ports()`, `panel_next_free_port()` (reads sites.json, Caddyfile and live `ss` listeners).

## 4. Modules one by one
| File | id | Tab(s) | What it does | Notes |
|---|---|---|---|---|
| 10-stats | stats | home | RAM, swap, VHDX, root disk, load, uptime (server-side) | |
| 20-services | services | home, server | Auto-lists `/etc/systemd/system/*.service` + mariadb; start/stop/restart/boot; journal logs (`/?log=unit`) | Only listed units can be controlled. BOM removed 2026-12-25. |
| 30-sites | sites | websites | Accordion list of site folders, WP version/debug/cron/maintenance toggles, git pull (ff-only), WP plugins/themes drawer via `?sd_ajax=` (wp-cli) | `sd_ajax` runs during module load (after the guard). JS quoting bug fixed 2026-12-25. |
| 40-wslconfig | wslconfig | settings | Edits `/mnt/c/Users/*/.wslconfig` memory/swap/processors | Needs `wsl --shutdown` to apply. |
| 50-tools | tools | settings + header buttons | Drop page cache; "Update Panel" and automatic updates on/off (section 7); `/?view=procs` | |
| 60-smartbot-ai | smartbot_ai | home | Anomaly scan (api.py anomalies) + optional AI triage; analyze a unit's last 40 log lines via SmartBot `http://127.0.0.1:8080/v1/chat/completions` | |
| 70-apps | apps | apps | App store: install, open, update, back up, restore, lock, remove | 4e, catalogue `apps/catalog.json`, work `scripts/apps.py` |
| 75-automation | automation | autopilot | Scheduled tasks, self-repair, messages (Telegram, webhook, ntfy) | 4f, work `scripts/automation.py` |
| 80-db-admin | db-admin | websites (WP URL switcher), databases, backups, logs | Change pma password, create DB+user, DB backup `.sql.gz` (pipefail + "Dump completed" check + sha256), list backups, logs | Uses `sudo -n mariadb`. Its `server` block is dead code (tab not mapped). |
| 85-security | security | security | UFW/firewalld status + allow port, Fail2Ban status + unban | Write actions only in server mode. Signature bug fixed 2026-12-25. |
| 88-backups | backups | backups | Site backup (files + database), database backup, download, restore, delete | Work is done by scripts/backup.py, see 4c. |
| 90-server | server-tools | server | OS info, quick actions (reload Caddy, restart pma.service, apt clean, drop cache), kill PID, ports, apt upgradable, PHP info | |
| 92-php-settings | php-settings | php | Version table with Install (4d); PHP versions, FPM on/off, edit common php.ini keys (validated) or raw php.ini | Raw save is now syntax-checked first and keeps the FIRST backup of the day (`php.ini.bak-YYYYMMDD`). |
| 95-add-site | add-site | websites | The "+ Add Website" window: blank, WordPress, Git, ZIP, existing folder, running app | Starts scripts/add_site.py in the background; see 4a. |
| 98-about | about | about, settings | About page and the Look card | 4g |
| 97-files | files | files | Two-pane file manager inside base dir: browse, edit (CodeMirror), upload (50 MB/file), mkdir, rename, move, copy, chmod, delete, tar/zip, extract, download  Sidebar (2026-12-27): arrow opens/closes, name enters; subfolders load on demand (`?fm_tree=`); drag items onto any sidebar folder, holding over a closed one opens it. | All paths through `fm_safe_path()` (realpath must stay inside base dir). |

### Trap: sites folder on its own disk (2026-12-28)
If `/etc/fstab` puts the websites folder on a separate disk (WSL: a .vhdx attached with `wsl --mount`) and it is not connected, `smartpanel.service` and `pma.service` fail with "A dependency job failed" and the browser says "refused to connect". The installer now stops before writing anything in that case. Windows forgets an attached disk at restart or `wsl --shutdown`, so it has to be attached again at sign-in.

## 4a. Adding a website (2026-12-25)
- Flow: window -> POST `site_add` -> `config/jobs/<id>.json` (0600) -> `scripts/add_site.py` in the background -> window polls `/api.php?mode=job&id=` twice a second -> result with address, login and notes. A failed run removes the folder and database it created. Logins are kept in `config/site-logins/` (gitignored, never served).
- **Local style:** "shop.com" becomes folder `shop.com`, address `http://shop.com.localhost`, own service `wsl-site@shop.com`. A live domain is never taken over on the PC, no Windows hosts file needed.
- **Real-server style:** real domain required, Caddy serves the folder with PHP-FPM, automatic HTTPS, www redirect (main domains only, also .com.bd), zstd/gzip, security headers, blocks dotfiles/backups/PHP in uploads, file rights for PHP, DNS check with the exact A record to add, opens 80/443 if ufw is on.
- Git/ZIP projects with a `public`, `web`, `dist`... folder: only that folder is served (`root` in sites.json).
- sites.json fields: name, domain, path, port, type (php|proxy), php, php_ini, root, www, auto_ssl, mapped, autostart, removed, hosts (written by sites_sync.py).
- Not yet tested on a real public server (certificate from Let's Encrypt, ufw). Tested in the cloud with real Caddy, PHP-FPM, MariaDB and WordPress and a local certificate.

## 4b. Speed and front-end rules
- Every simple POST form is sent in the background (index.php): the server answers JSON when `X-Panel-Ajax` is set, the page part is refreshed, a toast shows the result. Opt out with `data-noajax`; ask first with `data-confirm="..."` on the button. The file manager keeps its own code.
- Menu pages are fetched when the mouse reaches them.
- Plain browser JavaScript on purpose. No jQuery or framework: it would add weight and do nothing new here (D-entry 2026-12-25).
- Measured in the cloud, old -> new: home 60 -> 17 ms, websites 113 -> 3 ms, server 1051 -> about 55 ms, live stats 119 -> 39 ms.

## 4c. Backup and restore (single files 2026-12-26, Backup Manager 2026-12-30)
- `scripts/backup.py JOBFILE` with input op `site`, `db` or `restore`; progress through the same job system as Add Website (`panel_job_start()` in auth.php, `panelJob()` in index.php).
- Site archive `<folder>-YYYYmmdd-HHMMSS.tar.gz` = the folder (without wp-content/cache) + `_panel_database.sql`. Database `<db>-YYYY-MM-DD_HHMMSS.sql.gz`. Both are checked (gzip test, "Dump completed") and mode 0600.
- Restore: checks the archive first, saves the current database, moves the current files to `backups/before-restore-<folder>-<time>`, then switches. A failed import puts the old database back. On an empty machine it also creates the database and user from wp-config.php, so it moves a site to a new PC.
- **Backup Manager** = `scripts/vault.py` (engine restic; rclone for SFTP/FTP/cloud), page part in modules/88-backups.php. Modelled on Plesk's Backup Manager. One restore point per website (files + `_panel_database.sql`), per app and one for panel settings, tagged `sp`, `site:NAME|app:ID|settings`, `auto|manual`, `note:...`. Each is complete; restic stores only changes and always encrypts.
- Files: `config/vault.json` (places, include, exclude, keep; 0600, written by PHP), `config/vault-key.txt` (encryption key, made on first use; shown on the page), `config/vault-index.json` (list cache, so the page never waits for a remote). Local repository `<base>/backups/vault`.
- Schedule = task id `vault` in config/automation.json (kind `vault`), so the Autopilot timer, state and problem messages are reused. Retention (`forget --group-by tags`) applies to `auto` only.
- restic runs through sudo when there is admin right (website files can belong to www-data); secrets go in the environment, never on the command line. Single-file restore checks and moves as admin too (a folder can be closed to the panel user) and refuses paths that a link leads out of the website.
- Single-file names with `* ? [ ] \` cannot be picked (restic reads them as patterns).
- Not built: restore of panel settings (download only), restore of app data in one click (lands in backups/apps), e-mail messages, restore onto a test copy.


## 4d. PHP version per website (2026-12-27, tested local + server style with PHP 7.4, 8.3, 8.4; installer also tested on Ubuntu 26.04 with PHP 8.5)
- Where: Websites & Domains > website > PHP tab (action `site_php`), also a select in Add Website. Installing versions: PHP Settings page (action `php_install` -> job `scripts/php_versions.py`, source packages.sury.org; NOT ppa:ondrej/php, which has no packages for Ubuntu 26.04).
- Stored in sites.json: `php` ("8.2", missing = default) and `php_ini` (6 allowed keys, validated by `INI` in sites_sync.py). A chosen version that is no longer installed falls back to the default and the PHP tab says so.
- Engine: `sites_sync.py php NAME JSON`. It loads the home page before and after; if the site answered before and gives 5xx or nothing after, the old choice is put back and the message says why.
- Local: `sites_sync.py serve` runs `/usr/bin/php<version> -d key=value -S ...`. Server: own PHP-FPM pool `/etc/php/<version>/fpm/pool.d/wsl-<folder>.conf` (user from www.conf, `ondemand`), only for sites with their own version or settings; all others share the default pool. Files are tested with `php-fpm -t` and undone on failure; unused pools are removed after Caddy is reloaded.
- TRAP: installing a newer PHP package moves `/usr/bin/php` to it, which would switch the panel and every default site. `php_versions.py` puts the default back in `finally`, and `panel_env.fpm_socket()` prefers the default version. Never "apt install phpX" by hand without `update-alternatives --set php`.
- wp-cli calls of a site run under the PHP version of that site.

## 4e. App store (2026-12-27)
- `apps/catalog.json`: one entry per app. `kind: docker` (image, port, vol, env, extra = helper containers such as a database, ask = keys the user must give, mount, own, user, cmd, path, login, note, open = has no login of its own, links = shares a network with another app, fixed = always this port) or `kind: linux` (pkg, php = PHP extension, service, check).
- Placeholders in env: `{url} {host} {scheme} {https} {tz} {base} {uid} {gid}` and made-up secrets `{password} {dbpass} {secret} {secret2} {key32}`. Secrets are kept in `config/apps.json` (0600) and reach Docker through a private env file, never through the process list.
- Containers `sp-ID`, helpers `sp-ID-NAME`, network `sp-ID`, volumes `sp-ID-0`... Ports are open on 127.0.0.1 only (Docker would go around ufw otherwise). The address is a `proxy` entry `app-ID` in sites.json with `app: ID`, so Caddy and HTTPS work like for a website.
- **Lock (real server):** a new app shows its first-run page to whoever comes first. So it starts locked: Caddy lets only a cookie in, which the Open button sets with a key (`/_smartpanel?key=`). No basic auth, because many apps use the Authorization header themselves.
- Update: pull -> backup of the volumes (app stopped) -> new containers -> answers? If not: volumes and old image come back. Failed install: everything it made is removed.
- "Remove, keep data" keeps the volumes and their passwords (`config/app-kept-ID.json`), a new install finds them again.
- New app in the catalogue: install it for real (`scripts/apps.py`), open the page, remove it. Never add an untested one without saying so.

## 4f. Autopilot (2026-12-27)
- `smartpanel-tasks.timer` runs `automation.py tick` every 5 minutes; each due task is its own process (`KillMode=process`). A missed time (PC was off) is caught up at the next tick. Units come from upgrade-service.sh.
- `config/automation.json` = wishes (written by the panel), `config/automation-state.json` = results (written by the engine). Two files on purpose, so they never overwrite each other.
- Tasks: backup (keeps the newest N of its OWN backups, never deletes one made by hand; optional rclone copy), wordpress (backup, update, open the site, put the backup back if it broke), health (repairs once, reports only changes), clean, apps, command.
- The ready-made set has no WordPress updates on a PC: a local copy should stay equal to the live website.

## 4g. Look (2026-12-27)
- `config/look.json`, `panel_look()` and `panel_look_css()` in auth.php. Light theme = one CSS filter over the dark page, so every module works in it; logos and pictures are turned back. Use the CSS variables (`--card`, `--accent`...) in new code.
- Ctrl+K (`panelFind()` in index.php): pages, websites, apps, frequent tasks. New tabs appear by themselves.

## 5. Telemetry API
- `GET /api.php?mode=stats|sysinfo|ports|procs|anomalies` -> runs `python3 api.py <mode>` -> JSON.
- `anomalies`: failed systemd units, RAM >=80/90 %, disk >=80/90 % (root + base), load vs cores, journal errors last 2 h. RAM/disk checks never fired before 2026-12-25 (wrong dict keys) - fixed.
- Adding a mode: add it to `api.py main()` AND to `$allowed` in `api.php`.

## 6. Install, service, start/stop, bootstrap
- `install.sh [--mode=local|server] [--domain=panel.example.com] [--allow-admin]` = install, update and move from the old name, always the same command. Run from a fresh clone (or through curl), it puts the code in `<base>/smartpanel` itself and only then starts work there.
  - Installs only packages that are missing. TRAP: `apt install php-cli` on a machine with the sury source would move the default PHP to the newest version, so with PHP present it asks for `php<version>-...` packages.
  - An old `<base>/dashboard` + `wsl-dashboard.service` is moved: settings (`config/`) are copied, the old folder goes to `<base>/backups/old-dashboard-<time>`. If SmartPanel does not answer afterwards, everything is put back.
  - Admin rights: many buttons use `sudo -n`. If the user has no passwordless sudo, the installer asks once and writes `/etc/sudoers.d/smartpanel` (checked with visudo). Without a terminal it only does so with `--allow-admin`.
  - `--domain` (server): saved in `config/panel-domain.txt`; sites_sync.py gives the panel its own HTTPS address in Caddy.
  - WSL without systemd: it switches systemd on in /etc/wsl.conf and says to restart WSL and run the command again.
- `scripts/setup-caddy.sh [base] [mode]` (2026-12-25, called at the end of install.sh, safe to re-run as a repair): installs Caddy (official repo if the distro has none), adds panel/pma.localhost to `<base>/Caddyfile`, makes Caddy's main config import that file, validates before use and restores on failure, adds a systemd drop-in (retry every 5 s, waits for the sites disk), then tests both addresses. Tested in 6 situations: new PC, re-run, old copy, symlink, unmergeable, no config.
- `scripts/sites_sync.py` (2026-12-25) is the ONE place that makes sites reachable. sites.json is the source of truth. It registers every folder with index.php/index.html (free port), writes the marked part of `<base>/Caddyfile`, installs the template unit `wsl-site@.service` and starts each site (`php -S`, 4 workers, uses the site's own `router.php` if present). Commands: none = all, `files`, `start NAME`, `stop NAME` (remembered as `autostart` in sites.json). Also `setup NAME`, `remove NAME` (address only, files stay). Called by setup-caddy.sh, add_site.py and the Start/Stop/Set up/Remove buttons.
- `domain` in sites.json can be the LIVE name (shop.com). It is served locally only with `mapped: true`; otherwise the site gets `<folder>.localhost` plus any address it already had. `hosts[0]` is what the panel links to.
- install.sh local mode also installs MariaDB if no database server exists and creates the first `pma` user; its password is in `config/pma-login.txt` (0600, gitignored, 404 over web). An existing `pma` user is never touched.
- Database links: always `panel_db_url($db)` from auth.php (local = http://127.0.0.1:8091/, server = /adminer.php). Never write `pma.localhost` in a link.
- **`scripts/apply.sh` = the one command after every update** (panel service, wp-cli, Caddy, all sites). The Update Panel button and install.sh run it too.
- `scripts/upgrade-service.sh`: one-time switch of an existing unit to router.php (backs up the unit, restarts, prints 4 test results).
- `start.sh` / `stop.sh`: manual start/stop; start prefers the systemd unit.
- `scripts/gen_ai_guide.py` regenerates `AI_GUIDE.md` (module table, api modes). Run it after changing a module.

## 7. Updates
- **Pushing to `main` = release: every installed panel takes it within about 80 minutes.** Work on a branch, merge only what was tested.
- `scripts/update.sh`, started by `smartpanel-update.timer` (hourly) and by the "Update Panel" / "Check now" buttons (they start `smartpanel-update.service`). Units are written by upgrade-service.sh, so apply.sh repairs them.
- Order: only on branch main -> no local edits -> fetch -> no running job (backup, new site) -> lint and start the new version on a spare port -> ff-only merge -> apply.sh -> panel answers? If not: back to the old commit, and this version is skipped (`config/update-skip`) until a newer one comes or somebody presses the button.
- State: `config/update.json`, shown on Settings. Off switch: `config/auto-update-off`.
- `main` may never be rewritten (force push): installed panels refuse a different history.
- setup-caddy.sh only reloads a running Caddy, so an update does not take websites offline.

## 8. Working on the code
- Branch, lint (`php -l`, `bash -n`, `py_compile`), test in a real browser in both modes, then merge to main (ff-only).
- This repo is meant to be public: never commit client names, addresses, IPs, logins or paths of one PC. Project status, issue history and private notes are kept outside this repo.

## 9. Rules, traps and past mistakes
- Click every button in a real browser before saying it works (I-13, I-14, I-15 were all "finished" features that never worked).
- Never restart a running Caddy to apply a change, only reload.
- No slow command inside a page render: use `panel_cached_cmd()`.
- Never hard-code `/mnt/wsl-sites`; use `$ctx['base_dir']` / `panel_base_dir()`.
- Never read `$_POST` inside an action; use the `$post` argument. (85/88 had `function (array $ctx)` and silently got $_POST.)
- Keep files UTF-8 without BOM and LF (`.gitattributes` enforces). A BOM in a module is output before headers and breaks redirects.
- Do not write em-dashes/arrows as raw UTF-8 in PHP strings edited by tools that re-encode; several labels had turned into "?". Use HTML entities (`&#9656;`, `&rarr;`) or plain ASCII.
- PHP strings that build JavaScript: inside a PHP single-quoted string, a JS `\'` must be written `\\\'`. Writing `\'\'` once broke the whole Websites drawer script. Always syntax-check rendered inline scripts (`node --check`).
- Every new POST endpoint is covered by the guard automatically; never call module code from a new entry file without `panel_guard_request()`.
- `sudo` in modules must be `sudo -n` (never wait for a password inside a web request).
- Backups: DB dumps must end with "Dump completed".
