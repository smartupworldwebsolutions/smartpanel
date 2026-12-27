#!/usr/bin/env python3
"""One place that makes every local website reachable, now and after a restart.

  sites_sync.py                apply all: register folders, write Caddyfile, start sites
  sites_sync.py files          only sites.json + Caddyfile (no services; used by setup-caddy.sh)
  sites_sync.py start NAME     start a site and keep it starting at boot
  sites_sync.py stop NAME      stop a site and keep it stopped
  sites_sync.py remove NAME    take a site offline and forget its address (files stay)
  sites_sync.py php NAME JSON  own PHP version and settings of a site: {"php": "8.2", "ini": {...}}
  sites_sync.py serve NAME     run the PHP server of one site (only called by systemd)

sites.json is the source of truth.
local : each PHP site runs as wsl-site@<folder>.service, Caddy forwards <folder>.localhost to it
server: Caddy serves the folder itself with PHP-FPM, automatic HTTPS, compression and security headers
"type": "proxy" = an app (Node, Python...) that already listens on "port"; we only give it an address
Caddyfile: only the part between the BEGIN/END markers is rewritten. Everything written by
hand stays, except a plain "address -> port" block for a site we now manage (it moves inside).
"""
import contextlib, copy, fcntl, glob, json, os, re, shutil, socket, subprocess, sys, time

sys.dont_write_bytecode = True
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import panel_env

DASH = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
BASE = (os.environ.get("PANEL_BASE_DIR") or os.path.dirname(DASH)).rstrip("/")
MODE = panel_env.mode()
SITES, CADDY = BASE + "/sites.json", BASE + "/Caddyfile"
UNIT = "/etc/systemd/system/wsl-site@.service"
SKIP = {"smartpanel", "dashboard", "phpmyadmin", "backups", "lost+found"}
HOST = re.compile(r"^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$")
NAME = re.compile(r"^[A-Za-z0-9_][A-Za-z0-9._-]*$")
BEGIN, END = "# BEGIN smartpanel sites (automatic, do not edit)", "# END smartpanel sites"
OLD_MARKS = ("# BEGIN wsl-dashboard sites (automatic, do not edit)", "# END wsl-dashboard sites")  # name before 2026-12-27


def sudo(*cmd, data=None):
    pre = [] if os.geteuid() == 0 else (["sudo"] if sys.stdin.isatty() else ["sudo", "-n"])
    return subprocess.run(pre + list(cmd), input=data, text=True, capture_output=True)


def listening(port):
    with socket.socket() as s:
        s.settimeout(0.5)
        return s.connect_ex(("127.0.0.1", int(port))) == 0


def load():
    if not os.path.isfile(SITES):
        return []
    with open(SITES, encoding="utf-8-sig") as f:
        try:
            return json.load(f)
        except ValueError as e:      # a broken file must stop us, never be overwritten
            sys.exit(f"ERROR: {SITES} is damaged ({e}). Nothing changed. Restore {SITES}.bak-<date>")


def save(path, text):
    old = open(path, encoding="utf-8").read() if os.path.isfile(path) else None
    if old == text:
        return
    if old is not None:
        bak = path + ".bak-" + time.strftime("%Y%m%d")   # the first version of each day is kept
        if not os.path.exists(bak):
            shutil.copy2(path, bak)
    with open(path, "w", encoding="utf-8") as f:
        f.write(text)


def blocks(text):
    """Split a Caddyfile into (header, body, raw); header is None for text between blocks."""
    out, buf, head, depth = [], "", None, 0
    for line in text.splitlines(keepends=True):
        code = re.sub(r"(^|\s)#.*", "", line).strip()
        if depth == 0 and code.endswith("{"):
            if buf:
                out.append((None, "", buf))
            buf, head = "", code[:-1].strip()
        buf += line
        depth += len(re.findall(r"(?:^|\s)\{$", code)) - (1 if code == "}" else 0)
        if head is not None and depth == 0:
            out.append((head, "".join(buf.splitlines(keepends=True)[1:-1]).strip(), buf))
            buf, head = "", None
    if buf:
        out.append((None, "", buf))
    return out


@contextlib.contextmanager
def lock():
    """Two windows adding a site at the same moment must not overwrite each other."""
    with open(BASE + "/.sites.lock", "w") as f:
        fcntl.flock(f, fcntl.LOCK_EX)
        yield


def host(addr):
    return re.sub(r"^https?://", "", addr.strip().lower()).split("/")[0]


def plain_port(body):
    m = re.fullmatch(r"reverse_proxy\s+(?:http://)?(?:127\.0\.0\.1|localhost):(\d+)", body)
    return int(m.group(1)) if m else None


INI = {  # settings a site may have for itself; everything else comes from php.ini
    "memory_limit": r"-1|\d{1,5}[MG]", "upload_max_filesize": r"\d{1,5}[MG]", "post_max_size": r"\d{1,5}[MG]",
    "max_execution_time": r"\d{1,5}", "max_input_vars": r"\d{3,6}", "display_errors": r"On|Off",
}


def php_of(s):
    """Version this site really gets: its own choice, or the default if that version is gone."""
    return s["php"] if s.get("php") in panel_env.php_installed(MODE) else panel_env.php_default()


def php_ini(s):
    return {k: v for k, v in (s.get("php_ini") or {}).items() if k in INI and re.fullmatch(INI[k], str(v))}


def pool_socket(s):
    return f"/run/php/wsl-{folder_of(s)}-{php_of(s)}.sock"


def own_pool(s):
    """A site with its own version or settings gets its own PHP-FPM pool (Plesk: dedicated FPM)."""
    return MODE == "server" and s.get("type") != "proxy" and bool(s.get("hosts")) and bool(s.get("php") or php_ini(s)) \
        and os.path.isdir(f"/etc/php/{php_of(s)}/fpm/pool.d")


def reload_fpm(paths):
    for ver in sorted({p.split("/")[3] for p in paths}):
        t = sudo(f"/usr/sbin/php-fpm{ver}", "-t")
        if t.returncode:
            return f"PHP {ver} refuses these settings: " + t.stderr.strip()[-300:]
        sudo("systemctl", "enable", f"php{ver}-fpm.service")
        r = sudo("systemctl", "reload-or-restart", f"php{ver}-fpm.service")
        if r.returncode:
            return f"PHP {ver} could not be reloaded: " + r.stderr.strip()[-300:]
    return ""


def write_pools(sites):
    """New and changed pools. Returns (undo function, error text, old files to remove later)."""
    have = {}
    for p in glob.glob("/etc/php/*/fpm/pool.d/wsl-*.conf"):
        with open(p) as f:
            have[p] = f.read()
    want = {}
    for s in sites:
        if own_pool(s):
            ver = php_of(s)
            main, conf = f"/etc/php/{ver}/fpm/pool.d/www.conf", ""
            if os.path.isfile(main):
                with open(main) as f:
                    conf = f.read()
            who = {}
            for k in ("user", "group"):
                m = re.search(rf"^\s*{k}\s*=\s*(\S+)", conf, re.M)
                who[k] = m.group(1) if m else "www-data"
            lines = ["; Written by the panel, do not edit", f"[wsl-{folder_of(s)}]", f"user = {who['user']}", f"group = {who['group']}",
                     f"listen = {pool_socket(s)}", f"listen.owner = {who['user']}", f"listen.group = {who['group']}", "pm = ondemand",
                     "pm.max_children = 10", "pm.process_idle_timeout = 60s", "pm.max_requests = 500"]
            lines += [f"php_flag[{k}] = {v}" if v in ("On", "Off") else f"php_value[{k}] = {v}" for k, v in php_ini(s).items()]
            want[f"/etc/php/{ver}/fpm/pool.d/wsl-{folder_of(s)}.conf"] = "\n".join(lines) + "\n"
    new = {p: t for p, t in want.items() if have.get(p) != t}

    def undo():
        for p in new:
            if p in have:
                sudo("tee", p, data=have[p])
            else:
                sudo("rm", "-f", p)
        reload_fpm(new)
    err = ""
    for p, t in new.items():
        r = sudo("tee", p, data=t)
        if r.returncode:
            err = "PHP settings could not be written: " + r.stderr.strip()
            break
    err = err or reload_fpm(new)
    if err:
        undo()
        return undo, err, []
    for s in sites:
        for _ in range(20):
            if not own_pool(s) or os.path.exists(pool_socket(s)):
                break
            time.sleep(0.25)
    return undo, "", [p for p in have if p not in want]


def answer(s):
    """HTTP code of the home page, 0 = no answer. Used to see if a PHP change broke the site."""
    if not s.get("hosts"):
        return 0
    h = s["hosts"][0]
    if MODE == "server" and s.get("auto_ssl", True):
        where = ["-k", "--resolve", f"{h}:443:127.0.0.1", f"https://{h}/"]
    else:
        where = ["-H", f"Host: {h}", "http://127.0.0.1" + (f":{s['port']}" if MODE == "local" else "") + "/"]
    r = subprocess.run(["curl", "-s", "--noproxy", "*", "-o", "/dev/null", "-m", "30", "-w", "%{http_code}", *where], text=True, capture_output=True)
    return int(r.stdout or 0)


def set_php(name, wish):
    """Change version/settings of one site. If the site breaks, everything goes back by itself."""
    ver, ini = str(wish.get("php") or ""), {k: str(v) for k, v in dict(wish.get("ini") or {}).items() if str(v) != ""}
    if ver and ver not in panel_env.php_installed(MODE):
        sys.exit(f"ERROR: PHP {ver} is not installed. Install it on the PHP Settings page.")
    for k, v in ini.items():
        if k not in INI or not re.fullmatch(INI[k], v):
            sys.exit(f"ERROR: {v} is not a valid value for {k}.")
    mb = lambda v: int(v[:-1]) * (1024 if v.endswith("G") else 1)
    if "upload_max_filesize" in ini and "post_max_size" in ini and mb(ini["post_max_size"]) < mb(ini["upload_max_filesize"]):
        sys.exit("ERROR: the largest form (post_max_size) must be at least as large as the largest upload.")

    def put(values):
        with lock():
            sites = load()
            s = next((x for x in sites if folder_of(x) == name and x.get("type") != "proxy"), None)
            if not s:
                sys.exit(f"ERROR: {name} is not set up yet; press Set up this site first")
            old = copy.deepcopy({k: s.get(k) for k in ("php", "php_ini")})
            for k, v in values.items():
                s.pop(k, None)
                if v:
                    s[k] = v
            save(SITES, json.dumps(sites, indent=4, ensure_ascii=False) + "\n")
        return s, old

    def use(s):
        if MODE == "server":
            return apply()[1]
        if s.get("autostart") is False or not s.get("hosts"):
            return ""                                    # stopped: used at the next start
        install_unit()
        r = sudo("systemctl", "restart", f"wsl-site@{name}.service")
        if r.returncode:
            return r.stderr.strip() or "the website could not be restarted"
        for _ in range(60):
            if listening(s["port"]):
                break
            time.sleep(0.25)
        return ""

    before = answer(next((x for x in load() if folder_of(x) == name), {}))
    s, old = put({"php": ver, "php_ini": ini})
    err = use(s)
    after = answer(s) if not err else 0
    if err or (0 < before < 500 and (after == 0 or after >= 500)):
        tried = php_of(s)
        use(put(old)[0])
        sys.exit(f"ERROR: {name} was switched back, nothing changed. " + (err or f"With PHP {tried} it answers with "
                 + (f"error {after}" if after else "no page") + ": a plugin, the theme or the code does not support this version or setting."))
    print(f"{name} now uses PHP {php_of(s)}" + ("" if ver else " (default)") + (" with its own settings" if ini else "") + ".")


def server_block(s, hosts):
    """A production website: HTTPS is automatic because the address has no http:// in front."""
    main, port = hosts[0], s.get("port")
    scheme = "" if s.get("auto_ssl", True) else "http://"
    out = [f"{scheme}{main} {{", "    encode zstd gzip", "    header {", "        X-Content-Type-Options nosniff",
           "        X-Frame-Options SAMEORIGIN", "        Referrer-Policy strict-origin-when-cross-origin", "        -Server", "    }"]
    if s.get("autostart") is False:
        out.append('    respond "This website is switched off." 503')
    elif s.get("type") == "proxy" and re.fullmatch(r"[a-f0-9]{40}", str(s.get("lock") or "")):
        # new app: only the Open button of the panel gets in (it brings the key, which becomes a cookie)
        out += ["    @key {", "        path /_smartpanel", f"        query key={s['lock']}", "    }",
                "    handle @key {", f'        header Set-Cookie "sp_lock={s["lock"]}; Path=/; Max-Age=2592000; Secure; HttpOnly; SameSite=Lax"', "        redir * / 302", "    }",
                f"    @out not header_regexp Cookie (^|;\\s*)sp_lock={s['lock']}(;|$)",
                "    handle @out {", '        respond "This app is locked. Open it with the button in SmartPanel." 403', "    }",
                "    handle {", f"        reverse_proxy 127.0.0.1:{port}", "    }"]
    elif s.get("type") == "proxy":
        out.append(f"    reverse_proxy 127.0.0.1:{port}")
    else:
        sock = pool_socket(s) if own_pool(s) else panel_env.fpm_socket()
        if not sock:
            sys.exit("ERROR: PHP-FPM is not running on this server. Install it with: bash " + DASH + "/install.sh")
        root = f"{BASE}/{folder_of(s)}" + (f"/{s['root']}" if s.get("root") else "")
        out += [f'    root * "{root}"',
                "    @private {", "        path_regexp (?i)(/\\.|\\.(sql|bak|log|ini|sh|env)$|^/wp-content/uploads/.*\\.php$)",
                "        not path /.well-known/*", "    }", "    respond @private 404",
                f"    php_fastcgi unix/{sock}", "    file_server"]
    out.append("}")
    for h in hosts[1:]:
        out.append(f"{scheme}{h} {{\n    redir {'https' if not scheme else 'http'}://{main}{{uri}} permanent\n}}")
    return "\n".join(out)


def panel_domain():
    """Address of the panel itself on a real server (install.sh --domain=...)."""
    f = os.path.join(os.path.dirname(os.path.dirname(os.path.abspath(__file__))), "config", "panel-domain.txt")
    dom = open(f).read().strip().lower() if os.path.isfile(f) else ""
    return dom if HOST.match(dom) else ""


def sync_files():
    sites = load()
    raw = open(CADDY, encoding="utf-8-sig").read() if os.path.isfile(CADDY) else ""
    everything = blocks(raw)         # our own part included, so older addresses keep working
    for a, b in ((BEGIN, END), OLD_MARKS):
        raw = re.sub(re.escape(a) + r".*?" + re.escape(b) + r"\n?", "", raw, flags=re.S)
    parts = blocks(raw)
    by_port = {}
    for head, body, _ in everything:
        if head and plain_port(body):
            by_port.setdefault(plain_port(body), []).extend(host(h) for h in head.split(","))

    # 1. every folder with a website in it is registered with its own port
    known = {s.get("name") for s in sites} | {os.path.basename((s.get("path") or "").rstrip("/")) for s in sites}
    used = {8080, 8090, 8091} | set(by_port) | {int(s["port"]) for s in sites if s.get("port")}
    if MODE == "local":
        for name in sorted(os.listdir(BASE)):
            path = f"{BASE}/{name}"
            if name in SKIP or name in known or not NAME.match(name) or not os.path.isdir(path):
                continue
            if not any(os.path.isfile(f"{path}/{f}") for f in ("index.php", "index.html")):
                continue
            port = next((p for p, hs in by_port.items() if f"{name.lower()}.localhost" in hs), None)
            if not port or any(int(s.get("port") or 0) == port for s in sites):
                port = 8084
                while port in used or listening(port):
                    port += 1
            used.add(port)
            sites.append({"name": name, "label": name, "domain": f"{name.lower()}.localhost",
                          "path": path, "port": port, "auto_ssl": False})

    # 2. the addresses of each site
    managed = {}
    for s in sites:
        folder = os.path.basename((s.get("path") or s.get("name") or "").rstrip("/"))
        s.pop("hosts", None)
        if s.get("removed") or not NAME.match(folder):
            continue
        if s.get("type") != "proxy" and not os.path.isdir(f"{BASE}/{folder}"):
            continue
        if not s.get("port") and MODE == "local":
            continue
        dom, port = str(s.get("domain") or "").lower(), int(s.get("port") or 0)
        hosts = []
        if MODE == "local":
            # "domain" can be the LIVE name (shop.com): only serve it here if it was mapped on purpose
            if dom and (dom.endswith(".localhost") or s.get("mapped") or dom in by_port.get(port, [])):
                hosts.append(dom)
            hosts += by_port.get(port, []) + ([] if s.get("app") else [f"{folder.lower()}.localhost"])
        elif dom:
            hosts.append(dom)
            if s.get("www"):
                hosts.append("www." + dom)
        hosts = [h for h in dict.fromkeys(hosts) if h and HOST.match(h) and h not in managed]
        for h in hosts:
            managed[h] = port
        if hosts:
            s["hosts"] = hosts

    # 3. Caddyfile: keep hand-written blocks, rewrite only our own part
    core = {"panel.localhost": 8090}
    if MODE == "local":
        core["pma.localhost"] = 8091
    keep, taken = "", set()
    for head, body, text in parts:
        hs = [host(h) for h in head.split(",")] if head else []
        if hs and plain_port(body) and all(h in managed or core.get(h) == plain_port(body) for h in hs):
            continue
        taken.update(hs)
        keep += text
    lines = [BEGIN]
    for h, port in {**core, **(managed if MODE == "local" else {})}.items():
        if h not in taken:
            lines.append(f"http://{h} {{\n    reverse_proxy 127.0.0.1:{port}\n}}")
    if MODE == "server":
        dom = panel_domain()
        if dom and dom not in taken and dom not in managed:
            lines.append(f"{dom} {{\n    encode zstd gzip\n    header -Server\n    reverse_proxy 127.0.0.1:8090\n}}")
        for s in sites:
            free = [h for h in s.get("hosts", []) if h not in taken]
            if free:
                lines.append(server_block(s, free))
    if MODE == "local" and "*.localhost" not in taken:
        # Without this Caddy answers an unknown address with an empty white page
        lines.append('http://*.localhost, http://*.*.localhost {\n    respond "No local website uses this address. '
                     'Open http://127.0.0.1:8090/?tab=websites to see the right one." 404\n}')
    lines.append(END)
    keep = re.sub(r"\n{3,}", "\n\n", keep).strip()
    save(CADDY, (keep + "\n\n" if keep else "") + "\n".join(lines) + "\n")
    os.chmod(CADDY, os.stat(CADDY).st_mode | 0o044)
    save(SITES, json.dumps(sites, indent=4, ensure_ascii=False) + "\n")
    return sites


def folder_of(s):
    return os.path.basename((s.get("path") or s.get("name") or "").rstrip("/"))


def install_unit():
    user = subprocess.run(["stat", "-c", "%U", DASH], text=True, capture_output=True).stdout.strip()
    text = f"""[Unit]
Description=Local website %i
After=network.target mariadb.service
RequiresMountsFor={BASE}
StartLimitIntervalSec=0

[Service]
User={user}
Environment=PANEL_MODE={MODE}
Environment=PANEL_BASE_DIR={BASE}
ExecStart=/usr/bin/python3 {DASH}/scripts/sites_sync.py serve %i
Restart=always
RestartSec=5

[Install]
WantedBy=multi-user.target
"""
    if os.path.isfile(UNIT) and open(UNIT).read() == text:
        return
    r = sudo("tee", UNIT, data=text)
    if r.returncode:
        sys.exit("ERROR: cannot install the site service: " + r.stderr.strip())
    sudo("systemctl", "daemon-reload")


def reload_caddy():
    """Use the new addresses. A running Caddy is only reloaded, never restarted: if it refuses the
    change it simply keeps serving, while a restart would take every website offline."""
    up = subprocess.run(["systemctl", "is-active", "caddy"], text=True, capture_output=True).stdout.strip() == "active"
    r = sudo("systemctl", "reload" if up else "restart", "caddy")
    return "" if r.returncode == 0 else (r.stderr.strip() or "Caddy did not accept the new addresses")


def apply():
    """sites.json + Caddyfile + reload. If Caddy refuses, both files go back. Returns (sites, error text)."""
    with lock():
        old = [(p, open(p, encoding="utf-8").read() if os.path.isfile(p) else None) for p in (SITES, CADDY)]
        sites = sync_files()
        undo, err, unused = write_pools(sites) if MODE == "server" else (lambda: None, "", [])
        pools_new, main = not err, "/etc/caddy/Caddyfile"
        if not err and shutil.which("caddy"):
            v = subprocess.run(["caddy", "validate", "--adapter", "caddyfile", "--config", main if os.access(main, os.R_OK) else CADDY],
                               text=True, capture_output=True)
            if v.returncode:
                err = "Caddy refuses this address: " + (v.stderr.strip().splitlines() or ["unknown reason"])[-1][:300]
        err = err or reload_caddy()
        if not err and unused:           # pools of removed sites or of the version used before
            for p in unused:
                sudo("rm", "-f", p)
            reload_fpm(unused)
        if err:
            if pools_new:
                undo()
            for p, text in old:
                if text is not None:
                    with open(p, "w", encoding="utf-8") as f:
                        f.write(text)
        return sites, err


def start(s):
    unit, port = f"wsl-site@{folder_of(s)}.service", int(s["port"])
    active = subprocess.run(["systemctl", "is-active", unit], text=True, capture_output=True).stdout.strip() == "active"
    if not active and listening(port):
        print(f"{folder_of(s)}: port {port} is already used by another program; left as it is")
        sudo("systemctl", "enable", unit)
        return True
    r = sudo("systemctl", "enable", "--now", unit)
    if r.returncode:
        print(f"{folder_of(s)}: PROBLEM {r.stderr.strip()}")
        return False
    for _ in range(20):
        if listening(port):
            break
        time.sleep(0.5)
    ok = listening(port)
    print(f"{folder_of(s)}: port {port} {'running' if ok else 'PROBLEM, not answering'}"
          + (f", http://{s['hosts'][0]}/" if s.get("hosts") else ""))
    return ok


def main():
    cmd = sys.argv[1] if len(sys.argv) > 1 else "all"
    if cmd == "serve":
        s = next((x for x in load() if folder_of(x) == sys.argv[2] and x.get("port")), None)
        path = f"{BASE}/{sys.argv[2]}" + (f"/{s['root']}" if s and s.get("root") else "")
        if not s or not os.path.isdir(path):
            sys.exit(f"site {sys.argv[2]} not found in {SITES}")
        os.chdir(path)
        os.environ["PHP_CLI_SERVER_WORKERS"] = "4"   # WordPress calls itself: one worker would hang
        php = f"/usr/bin/php{s['php']}" if s.get("php") in panel_env.php_installed(MODE) else "php"
        if s.get("php") and php == "php":
            print(f"PHP {s['php']} is not installed any more, using the default version", file=sys.stderr)
        # own setting of the site, then php.ini; only PHP's tiny factory values are raised for WordPress
        better = {"memory_limit": ("-1", "128M", "512M"), "upload_max_filesize": ("2M", "2M", "256M"), "post_max_size": ("8M", "8M", "256M")}
        now = subprocess.run([php, "-r", "echo ini_get('memory_limit'),' ',ini_get('upload_max_filesize'),' ',ini_get('post_max_size');"],
                             text=True, capture_output=True).stdout.split()
        values = {**{k: v[2] for (k, v), n in zip(better.items(), now) if n in v[:2]}, **php_ini(s)}
        args = [php, "-d", "opcache.enable_cli=1", *(x for k, v in values.items() for x in ("-d", f"{k}={v}")),
                "-S", f"127.0.0.1:{int(s['port'])}", "-t", path]
        if os.path.isfile(path + "/router.php"):
            args.append(path + "/router.php")
        os.execvp(php, args)
    if cmd == "php":
        set_php(sys.argv[2], json.loads(sys.argv[3]))
        return
    if cmd in ("start", "stop", "remove"):
        name = sys.argv[2]
        with lock():
            sites = load()
            s = next((x for x in sites if folder_of(x) == name), None)
            if not s:
                sys.exit(f"ERROR: {name} is not registered; press Set up this site first")
            s["autostart"] = cmd == "start"
            if cmd == "remove":
                s["removed"] = True
            save(SITES, json.dumps(sites, indent=4, ensure_ascii=False) + "\n")
        unit = f"wsl-site@{name}.service"
        if MODE == "local" and s.get("type") != "proxy":
            if cmd == "start":
                install_unit()
                sys.exit(0 if start(s) else 1)
            r = sudo("systemctl", "disable", "--now", unit)
            if r.returncode and os.path.isfile(UNIT):
                sys.exit("ERROR: " + r.stderr.strip())
        if cmd == "remove" or MODE == "server":
            _, err = apply()
            if err:
                sys.exit("ERROR: " + err)
        print(f"{name}: " + {"start": "online", "stop": "stopped", "remove": "address removed, files kept in " + BASE + "/" + name}[cmd])
        return
    if cmd == "restart":                    # after a PHP setting changed
        for s in load():
            if s.get("hosts") and s.get("type") != "proxy" and s.get("autostart", True) and MODE == "local":
                sudo("systemctl", "try-restart", f"wsl-site@{folder_of(s)}.service")
        return
    if cmd == "setup":                      # bring back a site that was removed or never registered
        with lock():
            sites = load()
            for x in sites:
                if folder_of(x) == sys.argv[2]:
                    x.pop("removed", None)
                    x.pop("autostart", None)
            save(SITES, json.dumps(sites, indent=4, ensure_ascii=False) + "\n")
    if cmd == "files":
        with lock():
            sync_files()
        return
    sites, err = apply()
    ok = not err
    if err:
        print("Caddy: PROBLEM " + err)
    if MODE == "local":
        install_unit()
        for s in sites:
            if s.get("hosts") and s.get("type") != "proxy" and s.get("autostart", True) \
                    and (cmd != "setup" or folder_of(s) == sys.argv[2]):
                ok = start(s) and ok
    else:
        for s in sites:
            if s.get("hosts") and (cmd != "setup" or folder_of(s) == sys.argv[2]):
                print(f"{folder_of(s)}: https://{s['hosts'][0]}/")
    sys.exit(0 if ok else 1)


if __name__ == "__main__":
    main()
