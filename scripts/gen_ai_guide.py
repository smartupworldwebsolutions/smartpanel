#!/usr/bin/env python3
import glob
import os
import re

DASH = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
OUT = os.path.join(DASH, "AI_GUIDE.md")


modules = []
for path in sorted(glob.glob(os.path.join(DASH, "modules", "*.php"))):
    name = os.path.basename(path)
    with open(path, "r", encoding="utf-8", errors="ignore") as f:
        txt = f.read()
    mid = re.search(r"['\"]id['\"]\s*=>\s*['\"]([^'\"]+)['\"]", txt)
    tabs = re.search(r"['\"]tabs['\"]\s*=>\s*\[([^\]]*)\]", txt)
    order = re.search(r"['\"]order['\"]\s*=>\s*(\d+)", txt)
    actions = re.findall(r"['\"]([a-z0-9_]+)['\"]\s*=>\s*function", txt)
    modules.append({
        "file": f"modules/{name}",
        "id": mid.group(1) if mid else name,
        "tabs": tabs.group(1).replace("'", "").replace('"', "").strip() if tabs else "(default)",
        "order": order.group(1) if order else "-",
        "actions": ", ".join(sorted(set(actions))) if actions else "-",
    })

api_modes = []
api_py = os.path.join(DASH, "api.py")
if os.path.exists(api_py):
    with open(api_py, "r", encoding="utf-8", errors="ignore") as f:
        txt = f.read()
    api_modes = sorted(set(re.findall(r"""(?<![\w])mode\s*==\s*['"]([^'"]+)['"]""", txt)))

mod_rows = "\n".join(
    f"| `{m['file']}` | `{m['id']}` | {m['tabs']} | {m['order']} | `{m['actions']}` |"
    for m in modules
) or "| (none) | - | - | - | - |"

lines = [
    "# SmartPanel — Auto-Generated AI Guide",
    "",
    "> Written by `python3 scripts/gen_ai_guide.py`. Do not edit by hand.",
    "",
    "## Architecture & Paths",
    "- **Repo:** `smartupworldwebsolutions/smartpanel`, installed at `<websites folder>/smartpanel`",
    "- **Dashboard:** `http://127.0.0.1:8090/` (`http://panel.localhost/`)",
    "- **phpMyAdmin:** `http://127.0.0.1:8091/` (`http://pma.localhost/`)",
    "- **Installer:** `bash install.sh [--mode=local|server]` (idempotent; supports Ubuntu/Debian `apt` and CentOS/Alma/Rocky `dnf`)",
    "- **Router:** `php -S 127.0.0.1:8090 -t <dir> <dir>/router.php` (host check + hides .git/, config/, scripts). Upgrade old units: `bash scripts/upgrade-service.sh`",
    "- **Full blueprint:** `BLUEPRINT.md` (read it before changing code)",
    "",
    "## Live Telemetry API (`api.py` / `api.php`)",
    "- **Endpoint:** `GET /api.php?mode=<mode>`",
    f"- **Detected modes:** {', '.join(f'`{m}`' for m in api_modes) if api_modes else '`(none)`'}",
    "",
    "## Auto-Loaded Modules (`modules/*.php`)",
    "| File | Module ID | Tabs | Order | POST Actions |",
    "|---|---|---|---|---|",
    mod_rows,
    "",
    "## Rules for AI Sessions",
    "1. On Windows, always use PowerShell 5.1 (never `&&` in PowerShell).",
    "2. Keep `.sh`, `.py`, and `.php` files in Unix LF line endings.",
    "3. Whenever adding a new feature, put it in `modules/*.php` (with `id`, `tabs`, `order`, `actions`, `render`) or `api.py` so this guide picks it up automatically.",
    "4. Run `python3 scripts/gen_ai_guide.py` to regenerate this file.",
    "5. Actions are `function (array $post, array $ctx): array` returning `['notice' => ...]` or `['redirect' => ...]` (never read `$_POST` inside, never return a bare string).",
    "6. Every POST needs the CSRF token: index.php adds it to all forms and fetch() calls automatically. Never remove `panel_guard_request()` from an entry point.",
    "7. Use `$ctx['base_dir']` / `panel_base_dir()` - never hard-code `/mnt/wsl-sites` (server mode uses `/var/www`). Use `panel_safe_name()` for folder names and `panel_next_free_port()` for ports.",
    "8. Work on a branch, test every button in a real browser, then merge to main.",
    "",
]

with open(OUT, "w", encoding="utf-8", newline="\n") as f:
    f.write("\n".join(lines))
print(f"Updated {OUT} ({len(modules)} modules, {len(api_modes)} api modes)")