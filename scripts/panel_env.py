"""Shared by all panel scripts: where are we, and in which style do we work?

local  = Windows WSL: addresses end in .localhost, no login, PHP's own small server per site
server = every other Linux machine: real domains, HTTPS, PHP-FPM, login required
A wrong guess must fail safe, so anything that is not clearly WSL counts as a real server.
PANEL_MODE=local|server overrides it. auth.php panel_mode() uses the same rule.
"""
import glob, os, re


def is_wsl():
    try:
        with open("/proc/sys/kernel/osrelease") as f:
            return any(w in f.read().lower() for w in ("microsoft", "wsl"))
    except OSError:
        return False


def mode():
    m = os.environ.get("PANEL_MODE")
    return m if m in ("local", "server") else ("local" if is_wsl() else "server")


def php_default():
    """Version of /usr/bin/php: used by the panel and by every site without its own choice."""
    m = re.search(r"(\d+\.\d+)$", os.path.realpath("/usr/bin/php"))
    return m.group(1) if m else ""


def php_installed(where):
    """Versions a site can use. A real server needs the FPM part as well."""
    found = [os.path.basename(b)[3:] for b in glob.glob("/usr/bin/php[0-9].[0-9]")]
    if where == "server":
        found = [v for v in found if os.path.isdir(f"/etc/php/{v}/fpm/pool.d")]
    return sorted(found, reverse=True)


def fpm_socket():
    """The shared pool. The default version first: installing a newer PHP must not switch sites to it."""
    socks = [s for s in glob.glob("/run/php/php[0-9]*-fpm.sock")]
    socks.sort(key=lambda s: [int(n) for n in os.path.basename(s)[3:].split("-")[0].split(".")])
    socks += [s for s in ("/run/php-fpm/www.sock", f"/run/php/php{php_default()}-fpm.sock") if os.path.exists(s)]
    return socks[-1] if socks else None
