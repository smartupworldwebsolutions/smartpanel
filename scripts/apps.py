#!/usr/bin/env python3
"""App store. Started by the panel (modules/70-apps.php) and by scripts/automation.py.
input {"op": "install", "id": APP, "domain": "", "ask": {...}}
      {"op": "update|remove|start|stop|restart|backup|lock", "id": APP}   remove: "data": true deletes its data too
      {"op": "restore", "id": APP, "file": NAME}

catalog:  apps/catalog.json        state: config/apps.json (mode 0600, holds the made-up passwords)
docker apps: containers sp-ID and sp-ID-NAME in network sp-ID, data in docker volumes sp-ID-..., the
port is open on 127.0.0.1 only and Caddy gives the app its address (a "proxy" entry in sites.json).
"""
import base64, fcntl, glob, json, os, re, secrets, shutil, subprocess, sys, time

sys.dont_write_bytecode = True
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import sites_sync as sync
from add_site import Job, Stop, names, server_checks

BASE, MODE = sync.BASE, sync.MODE
STATE = f"{sync.DASH}/config/apps.json"
BACK = f"{BASE}/backups/apps"
with open(f"{sync.DASH}/apps/catalog.json", encoding="utf-8") as _f:
    CATALOG = {a["id"]: a for a in json.load(_f)}


def load():
    try:
        with open(STATE, encoding="utf-8") as f:
            return json.load(f)
    except FileNotFoundError:
        return {}


def put(app_id, value):
    """Change one app in the state file; None forgets it."""
    with open(STATE + ".lock", "w") as lk:
        fcntl.flock(lk, fcntl.LOCK_EX)
        d = load()
        d.pop(app_id, None)
        if value is not None:
            d[app_id] = value
        with open(os.open(STATE + ".new", os.O_CREAT | os.O_WRONLY | os.O_TRUNC, 0o600), "w", encoding="utf-8") as f:
            json.dump(d, f, indent=1)
        os.replace(STATE + ".new", STATE)


def docker(*cmd, ok=False, data=None):
    r = sync.sudo("docker", *cmd, data=data)
    if r.returncode and not ok:
        lines = (r.stderr or r.stdout).strip().splitlines() or ["unknown problem"]
        raise Stop("Docker: " + next((x for x in lines if "rror" in x), lines[-1])[-400:])
    return r.stdout.strip() if not r.returncode else ""


def apt(*args):
    r = sync.sudo("env", "DEBIAN_FRONTEND=noninteractive", "LC_ALL=C.UTF-8", "apt-get", "-y", "-qq", "-o", "DPkg::Lock::Timeout=300", *args)
    if r.returncode:
        lines = [x for x in (r.stderr + r.stdout).splitlines() if x.startswith("E:")] or r.stderr.strip().splitlines()[-1:]
        raise Stop("Linux could not do it: " + " ".join(lines)[:400])


def need_docker(job):
    if not shutil.which("docker"):
        job.step("Installing Docker (once, about a minute)")
        if not shutil.which("apt-get"):
            raise Stop("Install Docker first: https://docs.docker.com/engine/install/")
        apt("update")
        apt("install", "--no-install-recommends", "docker.io")
        sync.sudo("systemctl", "enable", "--now", "docker.service")
    for _ in range(40):
        if docker("version", "--format", "{{.Server.Version}}", ok=True):
            return
        time.sleep(0.5)
    raise Stop("Docker is installed but not running. Start it: sudo systemctl start docker")


def box(a, name=""):
    return f"sp-{a['id']}" + (f"-{name}" if name else "")


def parts(a):
    """All containers of an app, helpers (database) first."""
    return [dict(e) for e in a.get("extra", [])] + [dict(a, name="")]


def volumes(a):
    return [(f"{box(a, p['name'])}-{i}", v) for p in parts(a) for i, v in enumerate(p.get("vol", []))]


def filled(text, st):
    vals = dict(st["secrets"], url=st["url"], host=st["host"], scheme=st["url"].split(":")[0], https=str(st["url"].startswith("https")).lower(),
                tz=time_zone(), base=BASE, uid=str(os.getuid()), gid=str(os.getgid()))
    return re.sub(r"\{(\w+)\}", lambda m: vals.get(m.group(1), m.group(0)), str(text))


def time_zone():
    p = os.path.realpath("/etc/localtime")
    return p.split("zoneinfo/")[1] if "zoneinfo/" in p else "UTC"


def make_secrets(a, st):
    """One made-up value per name that the catalogue uses; kept over updates."""
    for k in set(re.findall(r"\{(password|dbpass|secret2?|key32)\}", json.dumps(a))):
        st["secrets"].setdefault(k, base64.b64encode(secrets.token_bytes(32)).decode() if k == "key32"
                                 else secrets.token_hex(32) if k.startswith("secret") else secrets.token_hex(12))


def start_all(a, st, images=None):
    """(Re)create the containers. images: use exactly these versions (going back after a bad update)."""
    images = images or {}
    docker("network", "create", box(a), ok=True)
    for p in parts(a):
        name = box(a, p["name"])
        docker("rm", "-f", "-v", name, ok=True)
        cmd = ["create", "--name", name, "--restart", "unless-stopped", "--label", f"smartpanel={a['id']}",
               "--log-opt", "max-size=10m", "--log-opt", "max-file=3"]
        cmd += ["--network", "host"] if p.get("host") else ["--network", box(a)] + (["--network-alias", p["name"]] if p["name"] else [])
        if not p["name"]:
            if not p.get("host"):
                cmd += ["--add-host", "host.docker.internal:host-gateway"]
            if a["port"]:
                cmd += ["-p", f"127.0.0.1:{st['port']}:{a['port']}"]
            for x in a.get("ports", []):
                cmd += ["-p", x]
        for i, v in enumerate(p.get("vol", [])):
            cmd += ["-v", f"{name}-{i}:{v}"]
            if p.get("own"):                       # app runs as a normal user, a new volume belongs to root
                docker("run", "--rm", "-v", f"{name}-{i}:/v", "busybox:stable", "chown", filled(p["own"], st), "/v")
        for m in p.get("mount", []):
            cmd += ["-v", filled(m, st)]
        for c in p.get("caps", []):
            cmd += ["--cap-add", c]
        if p.get("pid"):
            cmd += ["--pid", "host"]
        if p.get("user"):
            cmd += ["--user", filled(p["user"], st)]
        env = {k: filled(v, st) for k, v in p.get("env", {}).items()}
        if p.get("env_home"):
            env["HOME"] = p["env_home"]
        if not p["name"]:
            env.update(st.get("ask", {}))
        # values go through a private file, so passwords never show up in the process list
        envfile = f"{sync.DASH}/config/.env-{secrets.token_hex(6)}"
        with open(os.open(envfile, os.O_CREAT | os.O_WRONLY | os.O_EXCL, 0o600), "w") as f:
            f.write("".join(f"{k}={v}\n" for k, v in env.items()))
        try:
            docker(*cmd, "--env-file", envfile, images.get(name) or p["image"], *p.get("cmd", []))
        finally:
            os.remove(envfile)
        docker("start", name)
        for _ in range(120):
            if not p.get("ready") or sync.sudo("docker", "exec", name, "sh", "-c", p["ready"]).returncode == 0:
                break
            time.sleep(1)


def link_up():
    """Apps that use each other (Open WebUI uses Ollama) get a common network, whichever came first."""
    have = load()
    for x in CATALOG.values():
        for y in x.get("links", []):
            if x["id"] in have and y in have:
                docker("network", "connect", "--alias", y, box(x), box(CATALOG[y]), ok=True)


def answers(a, st, seconds=240):
    """'' when the app works, else the reason."""
    name, code, end = box(a), "000", time.time() + seconds
    while time.time() < end:
        state = docker("inspect", "-f", "{{.State.Status}} {{.RestartCount}}", name, ok=True).split() or ["gone", "0"]
        if state[0] not in ("running", "restarting", "created") or int(state[1]) > 6:
            break
        if not a["port"]:                          # agents have no page: they must simply keep running
            time.sleep(12)
            state = docker("inspect", "-f", "{{.State.Status}} {{.RestartCount}}", name, ok=True).split() or ["gone", "0"]
            if state == ["running", "0"]:
                return ""
            break
        code = subprocess.run(["curl", "-s", "--noproxy", "*", "-o", "/dev/null", "-m", "10", "-w", "%{http_code}", "-H", "Host: " + st["host"],
                               f"http://127.0.0.1:{st['port']}{a.get('path', '/')}"], text=True, capture_output=True).stdout
        if code != "000" and int(code) < 500:
            return ""
        time.sleep(2)
    log = sync.sudo("docker", "logs", "--tail", "14", name)
    return (f"it answers with error {code}" if code != "000" else "it does not start") + ". Its last messages: " + re.sub(r"\x1b\[[0-9;]*m", "", log.stdout + log.stderr).strip()[-700:]


def wipe(a, data):
    for p in reversed(parts(a)):
        docker("rm", "-f", "-v", box(a, p["name"]), ok=True)      # -v: only unnamed volumes
    docker("network", "rm", box(a), ok=True)
    if data:
        for v, _ in volumes(a):
            docker("volume", "rm", v, ok=True)


# ---------------------------------------------------------------- address
def address(a, st, on=True):
    """The app's entry in sites.json. Returns an error text or ''."""
    name = "app-" + a["id"]
    with sync.lock():
        sites = [s for s in sync.load() if sync.folder_of(s) != name]
        before = json.dumps(sync.load(), indent=4, ensure_ascii=False) + "\n"
        if on:
            e = {"name": name, "label": a["name"], "domain": st["host"], "path": f"{BASE}/{name}", "mapped": True, "type": "proxy",
                 "auto_ssl": MODE == "server", "port": st["port"], "app": a["id"]}
            if st.get("lock"):
                e["lock"] = st["lock"]
            sites.append(e)
        sync.save(sync.SITES, json.dumps(sites, indent=4, ensure_ascii=False) + "\n")
    err = sync.apply()[1]
    if err:
        with sync.lock():
            sync.save(sync.SITES, before)
        sync.apply()
    return err


# ---------------------------------------------------------------- operations
def install_linux(job, a):
    job.step("Installing " + a["name"])
    if not shutil.which("apt-get"):
        raise Stop("These packages can be installed on Ubuntu and Debian only.")
    apt("update")
    php = [f"php{v}-{a['php']}" for v in sync.panel_env.php_installed(MODE)] if a.get("php") else []
    php = [p for p in php if re.search(r"Candidate: (?!\(none\))\S", subprocess.run(["apt-cache", "policy", p], text=True, capture_output=True, env=dict(os.environ, LC_ALL="C")).stdout)]
    apt("install", "--no-install-recommends", *a["pkg"], *php)
    if a.get("service"):
        sync.sudo("systemctl", "enable", "--now", a["service"])
    job.step("Checking it")
    for _ in range(15):                            # a service needs a moment to start
        r = subprocess.run(a["check"], shell=True, text=True, capture_output=True, timeout=60)
        if not r.returncode:
            break
        time.sleep(1)
    if r.returncode:
        raise Stop("It is installed but does not answer: " + (r.stderr or r.stdout).strip()[-300:])
    if php:                                        # websites see a new PHP part only after a restart
        if MODE == "server":
            for v in sync.panel_env.php_installed(MODE):
                sync.sudo("systemctl", "reload", f"php{v}-fpm.service")
        else:
            subprocess.run([sys.executable, f"{sync.DASH}/scripts/sites_sync.py", "restart"], capture_output=True)
    put(a["id"], {"installed": int(time.time()), "version": (r.stdout or r.stderr).strip().splitlines()[0][:80], "added": a["pkg"]})
    return f"{a['name']} is ready."


def install(job, a, i):
    if a["id"] in load():
        raise Stop(a["name"] + " is already installed.")
    if a["kind"] == "linux":
        return install_linux(job, a)
    given = {}
    for q in a.get("ask", []):
        v = str((i.get("ask") or {}).get(q["key"], "")).strip()
        if "\n" in v or len(v) > 4000:
            raise Stop(q["label"] + ": this value is not valid.")
        if not v and not a.get("optional") and q["secret"]:
            raise Stop("Fill in: " + q["label"])
        if v:
            given[q["key"]] = v
    st = {"secrets": {}, "ask": given, "port": 0, "host": "", "url": "", "installed": int(time.time())}
    free = shutil.disk_usage("/var/lib").free / 1e9
    if free < a.get("disk", 2) + 1:
        raise Stop(f"{a['name']} needs about {a.get('disk', 2)} GB, but only {free:.1f} GB is free.")
    if a["port"]:
        typed = i.get("domain", "").strip() or (a["id"] if MODE == "local" else "")
        if not typed:
            raise Stop(f"Type an address for it, for example {a['id']}.example.com.")
        st["host"] = names(typed)[0]
        for s in sync.load():
            if not s.get("removed") and st["host"] in s.get("hosts", []):
                raise Stop(f"{st['host']} is already used by {sync.folder_of(s)}.")
        st["url"] = ("https://" if MODE == "server" else "http://") + st["host"]
        used = {int(s["port"]) for s in sync.load() if s.get("port")} | {int(x.get("port") or 0) for x in load().values()}
        st["port"] = a.get("fixed") or next(p for p in range(18100, 19000) if p not in used and not sync.listening(p))
        if a.get("fixed") and sync.listening(a["fixed"]):
            raise Stop(f"Port {a['fixed']} is in use. {a['name']} may already run on this machine.")
    make_secrets(a, st)
    need_docker(job)
    left = [v for v, _ in volumes(a) if docker("volume", "inspect", "-f", "x", v, ok=True)]
    if left:                                       # removed before with "keep data": the old passwords belong to it
        try:
            with open(f"{sync.DASH}/config/app-kept-{a['id']}.json") as f:
                st["secrets"].update(json.load(f))
        except FileNotFoundError:
            raise Stop("Old data of this app exists, but its passwords do not. Remove it: " + " ".join(["docker volume rm", *left]))
    try:
        for p in parts(a):
            job.step("Downloading " + p["image"].split("/")[-1].split(":")[0])
            docker("pull", "-q", p["image"])
        if any(p.get("own") for p in parts(a)):
            docker("pull", "-q", "busybox:stable")
        job.step("Starting " + a["name"])
        start_all(a, st)
        job.step("Waiting until it answers")
        why = answers(a, st)
        if why:
            raise Stop(f"{a['name']} could not be started: {why}")
        notes = []
        if a["port"]:
            job.step("Giving it an address")
            if MODE == "server":                   # nobody else may reach the first-run page
                st["lock"] = secrets.token_hex(20)
            err = address(a, st)
            if err:
                raise Stop(err)
            if MODE == "server":
                notes = server_checks(job, st["host"], False)
                notes.append("It is locked: only the Open button of this panel gets in. Make your own login in the app, then press Unlock.")
    except BaseException:
        wipe(a, data=not left)
        raise
    put(a["id"], st)
    link_up()
    kept = f"{sync.DASH}/config/app-kept-{a['id']}.json"
    if os.path.exists(kept):
        os.remove(kept)
    return " ".join([f"{a['name']} is ready" + (f": {st['url']}{a.get('path', '/')}" if st["url"] else ".")] + notes)


def backup(job, a, st):
    vols = volumes(a)
    if not vols:
        raise Stop(a["name"] + " has no data to back up.")
    job.step(f"Backing up {a['name']}")
    os.makedirs(BACK, mode=0o750, exist_ok=True)
    name = f"{a['id']}-{time.strftime('%Y%m%d-%H%M%S')}.tar"
    docker("pull", "-q", "busybox:stable")
    run = [box(a, p["name"]) for p in parts(a) if docker("inspect", "-f", "{{.State.Running}}", box(a, p["name"]), ok=True) == "true"]
    for c in reversed(run):                        # a database file copied while it is written to is useless
        docker("stop", "-t", "60", c)
    try:
        cmd = ["run", "--rm", "-v", f"{BACK}:/out"]
        for v, _ in vols:
            cmd += ["-v", f"{v}:/v/{v}:ro"]
        docker(*cmd, "busybox:stable", "sh", "-c", f"umask 077; tar -cf /out/{name}.part -C /v . && tar -tf /out/{name}.part >/dev/null && chown {os.getuid()}:{os.getgid()} /out/{name}.part && mv /out/{name}.part /out/{name}")
    except Stop:
        sync.sudo("rm", "-f", f"{BACK}/{name}.part")
        raise
    finally:
        for c in run:
            docker("start", c, ok=True)
    return name


def put_back(a, name):
    """Volumes = exactly what is in the backup. The containers must be stopped."""
    cmd = ["run", "--rm", "-v", f"{BACK}:/in:ro"]
    for v, _ in volumes(a):
        cmd += ["-v", f"{v}:/v/{v}"]
    docker(*cmd, "busybox:stable", "sh", "-c", f"tar -tf /in/{name} >/dev/null && for d in /v/*; do find $d -mindepth 1 -delete; done && tar -xf /in/{name} -C /v")


def stop_all(a):
    for p in reversed(parts(a)):
        docker("stop", "-t", "60", box(a, p["name"]), ok=True)


def update(job, a, st):
    old = {}
    job.step(f"Looking for a new version of {a['name']}")
    new = False
    for p in parts(a):
        name = box(a, p["name"])
        old[name] = docker("inspect", "-f", "{{.Image}}", name)
        docker("pull", "-q", p["image"])
        new = new or docker("image", "inspect", "-f", "{{.Id}}", p["image"]) != old[name]
    if not new:
        return f"{a['name']} is already the newest version."
    file = backup(job, a, st) if volumes(a) else ""
    job.step("Starting the new version")
    try:
        start_all(a, st)
        why = answers(a, st)
    except Stop as e:
        why = str(e)
    if why:
        job.step("It does not work: going back to the old version")
        stop_all(a)
        if file:
            put_back(a, file)
        start_all(a, st, old)
        back = answers(a, st)
        raise Stop(f"The new version of {a['name']} did not work, " + ("the old one is back with all data. " if not back else "and the old one does not answer either. ") + "Reason: " + why)
    keep_newest(a, 5)
    link_up()
    for x in set(old.values()):
        docker("image", "rm", x, ok=True)          # refused by Docker when something still uses it
    put(a["id"], dict(st, updated=int(time.time())))
    return f"{a['name']} was updated."


def keep_newest(a, n):
    for f in sorted(glob.glob(f"{BACK}/{a['id']}-????????-??????.tar"))[:-n]:
        os.remove(f)


def run(job):
    i = job.data["input"]
    a = CATALOG.get(str(i.get("id", "")))
    if not a:
        raise Stop("This app is not in the list.")
    op, st = i.get("op"), load().get(a["id"])
    if op == "install":
        return install(job, a, i)
    if not st:
        raise Stop(a["name"] + " is not installed.")
    if a["kind"] == "linux":
        if op != "remove":
            raise Stop("Linux updates this one together with the system.")
        job.step("Removing " + a["name"])
        apt("remove", *st.get("added", a["pkg"]))
        put(a["id"], None)
        return f"{a['name']} was removed. Its settings and data files stay on the machine."
    if op == "update":
        return update(job, a, st)
    if op == "backup":
        name = backup(job, a, st)
        why = answers(a, st)
        return f"Backup saved: backups/apps/{name}." + (f" But the app has a problem now: {why}" if why else "")
    if op == "restore":
        f = str(i.get("file", ""))
        if not re.fullmatch(re.escape(a["id"]) + r"-\d{8}-\d{6}\.tar", f) or not os.path.isfile(f"{BACK}/{f}"):
            raise Stop("Choose a backup of this app.")
        safety = backup(job, a, st)
        job.step("Putting the backup back")
        stop_all(a)
        put_back(a, f)
        start_all(a, st)
        why = answers(a, st)
        if why:
            stop_all(a)
            put_back(a, safety)
            start_all(a, st)
            raise Stop("The backup did not work, so everything was put back as it was. " + why)
        return f"{a['name']} was restored from {f}. The state before is saved as {safety}."
    if op in ("start", "restart"):
        job.step("Starting " + a["name"])
        for p in parts(a):
            docker(op, box(a, p["name"]))
        why = answers(a, st)
        if why:
            raise Stop(f"{a['name']} has a problem: {why}")
        put(a["id"], {k: v for k, v in st.items() if k != "stopped"})
        return a["name"] + " is running."
    if op == "stop":
        job.step("Stopping " + a["name"])
        stop_all(a)
        put(a["id"], dict(st, stopped=True))
        return a["name"] + " is stopped."
    if op == "lock":                               # only visitors with the key of the panel, on or off
        st = {k: v for k, v in st.items() if k != "lock"} if st.get("lock") else dict(st, lock=secrets.token_hex(20))
        err = address(a, st)
        if err:
            raise Stop(err)
        put(a["id"], st)
        return a["name"] + (" is locked: only the Open button of this panel gets in." if st.get("lock") else " is open: everybody can reach its page now.")
    if op == "remove":
        data = bool(i.get("data"))
        job.step("Removing " + a["name"])
        if a["port"]:
            err = address(a, st, on=False)
            if err:
                raise Stop(err)
        if not data and volumes(a):
            with open(os.open(f"{sync.DASH}/config/app-kept-{a['id']}.json", os.O_CREAT | os.O_WRONLY | os.O_TRUNC, 0o600), "w") as f:
                json.dump(st["secrets"], f)
        wipe(a, data)
        for p in parts(a):
            docker("image", "rm", p["image"], ok=True)
        put(a["id"], None)
        return f"{a['name']} was removed" + (" with all its data." if data or not volumes(a) else ". Its data is kept: install it again and everything is back.")
    raise Stop("Unknown task.")


def main():
    job = Job(sys.argv[1])
    try:
        with open(f"{sync.DASH}/config/apps.busy", "w") as lk:
            fcntl.flock(lk, fcntl.LOCK_EX)         # one app at a time
            job.end("done", run(job))
    except Stop as e:
        job.end("failed", str(e))
    except Exception as e:                                  # noqa: BLE001 - always tell the browser
        import traceback
        traceback.print_exc()
        job.end("failed", f"Unexpected problem: {type(e).__name__}: {e}")


if __name__ == "__main__":
    main()
