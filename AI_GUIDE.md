# SmartPanel — Auto-Generated AI Guide

> Written by `python3 scripts/gen_ai_guide.py`. Do not edit by hand.

## Architecture & Paths
- **Repo:** `smartupworldwebsolutions/smartpanel`, installed at `<websites folder>/smartpanel`
- **Dashboard:** `http://127.0.0.1:8090/` (`http://panel.localhost/`)
- **phpMyAdmin:** `http://127.0.0.1:8091/` (`http://pma.localhost/`)
- **Installer:** `bash install.sh [--mode=local|server]` (idempotent; supports Ubuntu/Debian `apt` and CentOS/Alma/Rocky `dnf`)
- **Router:** `php -S 127.0.0.1:8090 -t <dir> <dir>/router.php` (host check + hides .git/, config/, scripts). Upgrade old units: `bash scripts/upgrade-service.sh`
- **Full blueprint:** `BLUEPRINT.md` (read it before changing code)

## Live Telemetry API (`api.py` / `api.php`)
- **Endpoint:** `GET /api.php?mode=<mode>`
- **Detected modes:** `anomalies`, `ports`, `procs`, `stats`, `sysinfo`

## Auto-Loaded Modules (`modules/*.php`)
| File | Module ID | Tabs | Order | POST Actions |
|---|---|---|---|---|
| `modules/10-stats.php` | `stats` | (default) | - | `render` |
| `modules/20-services.php` | `services` | (default) | - | `on_get, render` |
| `modules/30-sites.php` | `sites` | websites | 20 | `render, site_git_pull, site_php, site_wp_toggle` |
| `modules/40-wslconfig.php` | `wslconfig` | (default) | - | `render, save_wslconfig` |
| `modules/50-tools.php` | `tools` | (default) | - | `auto_update, drop_cache, git_pull, on_get, render` |
| `modules/60-smartbot-ai.php` | `smartbot_ai` | (default) | - | `ai_analyze_log, ai_scan_anomalies, render` |
| `modules/70-apps.php` | `apps` | apps | 10 | `app_do, app_log, render` |
| `modules/75-automation.php` | `automation` | autopilot | 10 | `auto_add, auto_alert, auto_all, auto_delete, auto_switch, render` |
| `modules/80-db-admin.php` | `db-admin` | (default) | - | `change_pma_pw, create_db, render, update_wp_url` |
| `modules/85-security.php` | `security` | security | 10 | `render, sec_f2b_unban, sec_ufw_allow` |
| `modules/88-backups.php` | `local` | backups | 10 | `backup_delete, render, vault_backup, vault_exclude, vault_key, vault_place_add, vault_place_remove, vault_schedule` |
| `modules/90-server.php` | `server-tools` | (default) | - | `kill_pid, render, srv_apt_clean, srv_reload_caddy, srv_restart_pma` |
| `modules/92-php-settings.php` | `php-settings` | php | 10 | `php_save_ini, php_save_raw, php_toggle_fpm, render` |
| `modules/95-add-site.php` | `add-site` | websites | 90 | `render, site_add` |
| `modules/97-files.php` | `files` | files | 10 | `fm_archive, fm_chmod, fm_copy, fm_delete, fm_extract, fm_mkdir, fm_move, fm_new_file, fm_rename, fm_save_file, fm_upload, render` |
| `modules/98-about.php` | `about` | about, settings | 5 | `look_save, render` |

## Rules for AI Sessions
1. On Windows, always use PowerShell 5.1 (never `&&` in PowerShell).
2. Keep `.sh`, `.py`, and `.php` files in Unix LF line endings.
3. Whenever adding a new feature, put it in `modules/*.php` (with `id`, `tabs`, `order`, `actions`, `render`) or `api.py` so this guide picks it up automatically.
4. Run `python3 scripts/gen_ai_guide.py` to regenerate this file.
5. Actions are `function (array $post, array $ctx): array` returning `['notice' => ...]` or `['redirect' => ...]` (never read `$_POST` inside, never return a bare string).
6. Every POST needs the CSRF token: index.php adds it to all forms and fetch() calls automatically. Never remove `panel_guard_request()` from an entry point.
7. Use `$ctx['base_dir']` / `panel_base_dir()` - never hard-code `/mnt/wsl-sites` (server mode uses `/var/www`). Use `panel_safe_name()` for folder names and `panel_next_free_port()` for ports.
8. Work on a branch, test every button in a real browser, then merge to main.
