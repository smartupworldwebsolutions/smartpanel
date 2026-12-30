#!/usr/bin/env python3
"""Autopilot: everything that happens by itself.
  automation.py tick       every 5 minutes (smartpanel-tasks.timer): starts the tasks that are due
  automation.py run ID     one task now
  automation.py JOBFILE    from the panel: {"op": "run", "id": ID} or {"op": "test"} (test message)

config/automation.json        what the user wants (written by the panel only)
config/automation-state.json  last run, result, files made (written here only)
"""
import fcntl, json, os, re, secrets, shutil, subprocess, sys, time, urllib.error, urllib.request

sys.dont_write_bytecode = True
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import sites_sync as sync
from add_site import Job, Stop

BASE, MODE, DASH = sync.BASE, sync.MODE, sync.DASH
CONF, STATE = f"{DASH}/config/automation.json", f"{DASH}/config/automation-state.json"


def read(path):
    try:
        with open(path, encoding="utf-8") as f:
            d = json.load(f)
        return d if isinstance(d, dict) else {}
    except (FileNotFoundError, ValueError):
        return {}


def remember(tid, **new):
    with open(STATE + ".lock", "w") as lk:
        fcntl.flock(lk, fcntl.LOCK_EX)
        d = read(STATE)
        d.setdefault(tid, {}).update(new)
        with open(os.open(STATE + ".new", os.O_CREAT | os.O_WRONLY | os.O_TRUNC, 0o600), "w", encoding="utf-8") as f:
            json.dump(d, f, indent=1)
        os.replace(STATE + ".new", STATE)


# ---------------------------------------------------------------- time
def last_planned(t, now):
    """The newest moment at or before now when this task should have run."""
    every = t.get("every", "day")
    if every in ("5min", "hour"):
        step = 300 if every == "5min" else 3600
        return now - now % step
    h, m = (int(x) for x in t.get("at", "03:10").split(":"))
    for back in range(0, 63):
        d = time.localtime(now - back * 86400)
        if every == "week" and (d.tm_wday + 1) % 7 != int(t.get("dow", 0)):
            continue
        if every == "month" and d.tm_mday != 1:
            continue
        at = time.mktime((d.tm_year, d.tm_mon, d.tm_mday, h, m, 0, 0, 0, -1))
        if at <= now:
            return at
    return 0


def tick():
    now, st = time.time(), read(STATE)
    for tid, t in read(CONF).get("tasks", {}).items():
        if t.get("on") and last_planned(t, now) > max(st.get(tid, {}).get("last", 0), t.get("since", 0)):
            subprocess.Popen([sys.executable, os.path.abspath(__file__), "run", tid], start_new_session=True,
                             stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)


# ---------------------------------------------------------------- messages
def alert(text):
    a = read(CONF).get("alert", {})
    kind, url, body, head = a.get("kind"), a.get("url", ""), None, {"Content-Type": "application/json"}
    text = f"SmartPanel on {os.uname().nodename}: {text}"[:1800]
    if kind == "telegram":
        url, body = f"https://api.telegram.org/bot{a.get('token', '')}/sendMessage", {"chat_id": a.get("chat", ""), "text": text}
    elif kind == "webhook":
        body = {"content": text, "text": text}             # Discord reads "content", Slack and most others "text"
    elif kind == "ntfy":
        body, head = text, {"Title": "SmartPanel"}
    else:
        return "No way to send messages is set."
    data = body.encode() if isinstance(body, str) else json.dumps(body).encode()
    try:
        urllib.request.urlopen(urllib.request.Request(url, data=data, headers={**head, "User-Agent": "SmartPanel"}), timeout=20).read()
        return ""
    except urllib.error.HTTPError as e:
        return f"The service answered with error {e.code}. Check the address, token and chat number."
    except (OSError, ValueError) as e:
        return f"The message could not be sent: {getattr(e, 'reason', e)}".replace(a.get("token") or "\0", "***")


# ---------------------------------------------------------------- helpers
def sub(script, data):
    """Runs another panel job and waits. Its file is in config/jobs, so a panel update waits for it."""
    os.makedirs(f"{DASH}/config/jobs", mode=0o700, exist_ok=True)
    f = f"{DASH}/config/jobs/{secrets.token_hex(12)}.json"
    with open(os.open(f, os.O_CREAT | os.O_WRONLY, 0o600), "w") as h:
        json.dump({"state": "waiting", "steps": [], "input": data}, h)
    subprocess.run([sys.executable, f"{DASH}/scripts/{script}", f], stdin=subprocess.DEVNULL, capture_output=True)
    r = read(f)
    os.remove(f)
    return r.get("state") == "done", str(r.get("message", "it stopped without a message"))


def online():
    return [s for s in sync.load() if s.get("hosts") and not s.get("removed") and s.get("autostart") is not False]


def folders(t):
    all_ = [sync.folder_of(s) for s in sync.load() if s.get("hosts") and not s.get("removed") and s.get("type") != "proxy"
            and os.path.isdir(f"{BASE}/{sync.folder_of(s)}")]
    one = t.get("site")
    if one and one not in all_:
        raise Stop(f"The website {one} does not exist any more.")
    return [one] if one else all_


# ---------------------------------------------------------------- tasks: return (text, list of problems)
def task_backup(tid, t, step):
    good, bad, made = 0, [], []
    to = t.get("to", "")
    if to and not shutil.which("rclone"):
        raise Stop("The copy to another place needs rclone. Install it on the Apps page, then set it up once with: rclone config")
    work = [("backup.py", {"op": "site", "name": f}, f, f"{BASE}/backups") for f in folders(t)]
    if not t.get("site"):
        work += [("apps.py", {"op": "backup", "id": a}, "app " + a, f"{BASE}/backups/apps")
                 for a, s in read(f"{DASH}/config/apps.json").items() if s.get("url")]
    for script, data, label, where in work:
        step("Backing up " + label)
        ok, text = sub(script, data)
        name = re.search(r"([\w.-]+\.tar(?:\.gz)?)", text)
        if "has no data to back up" in text:          # not: "this site has no database"
            continue
        if not ok or not name:
            bad.append(f"{label}: {text}")
            continue
        file = f"{where}/{name.group(1).rstrip('.')}"
        made.append([label, file])
        good += 1
        if to:
            step(f"Copying {label} to {to}")
            r = subprocess.run(["rclone", "copy", file, to], text=True, capture_output=True)
            if r.returncode:
                bad.append(f"{label}: saved here, but the copy to {to} failed: " + (r.stderr.strip().splitlines() or ["?"])[-1][-200:])
    # only backups made by this task are thrown away, never the ones made by hand
    files, keep = read(STATE).get(tid, {}).get("files", []) + made, max(1, int(t.get("keep", 3)))
    left = []
    for label in {x[0] for x in files}:
        mine = [x for x in files if x[0] == label and os.path.isfile(x[1])]
        for x in mine[:-keep]:
            os.remove(x[1])
        left += mine[-keep:]
    remember(tid, files=left)
    return f"{good} backup(s) made, the newest {keep} of each are kept.", bad


def task_vault(tid, t, step):
    import vault

    class Progress:
        def step(self, text, status="run"):
            step(text)
    try:
        text = vault.execute(Progress(), {"op": "backup", "auto": True})
    except Stop as e:
        return "", [str(e)]
    if t.get("tell"):
        alert(f"{t.get('name', tid)}: {text}")
    return text, []


def page(s):
    """(code, bytes, says it is broken)"""
    code, h = sync.answer(s), s["hosts"][0]
    where = ["-k", "--resolve", f"{h}:443:127.0.0.1", f"https://{h}/"] if MODE == "server" and s.get("auto_ssl", True) \
        else ["-H", f"Host: {h}", "http://127.0.0.1" + (f":{s['port']}" if MODE == "local" else "") + "/"]
    b = subprocess.run(["curl", "-sL", "--noproxy", "*", "-m", "30", *where], capture_output=True).stdout
    return code, len(b), b"There has been a critical error" in b


def task_wordpress(tid, t, step):
    done, bad = [], []
    for f in folders(t):
        path = f"{BASE}/{f}"
        s = next((x for x in online() if sync.folder_of(x) == f), None)
        if not os.path.isfile(path + "/wp-config.php") or not s:
            continue
        php = f"/usr/bin/php{sync.php_of(s)}"
        wp = [php if os.path.exists(php) else "php", shutil.which("wp") or "/usr/local/bin/wp", f"--path={path}", "--skip-plugins", "--skip-themes"]
        if os.geteuid() == 0:
            wp.append("--allow-root")

        def call(*a):
            return subprocess.run([*wp, *a], text=True, capture_output=True, timeout=1200)
        step(f"Looking for updates of {f}")
        want = {}
        for kind in ("plugin", "theme"):
            r = call(kind, "list", "--update=available", "--field=name")
            if r.returncode:
                bad.append(f"{f}: WordPress does not answer: " + (r.stderr.strip().splitlines() or ["?"])[-1][:200])
                break
            want[kind] = r.stdout.split()
        else:
            core = call("core", "check-update", "--minor", "--field=version").stdout.split()
            n = len(want["plugin"]) + len(want["theme"]) + bool(core)
            if not n:
                continue
            before = page(s)
            if before[0] == 0 or before[0] >= 500 or before[2]:
                bad.append(f"{f}: not updated, because the website already has a problem (code {before[0]}).")
                continue
            step(f"Backing up {f} first")
            ok, text = sub("backup.py", {"op": "site", "name": f})
            file = re.search(r"([\w.-]+\.tar\.gz)", text)
            if not ok or not file:
                bad.append(f"{f}: not updated, because the backup failed: {text}")
                continue
            step(f"Updating {n} item(s) of {f}")
            errs = []
            for kind in ("plugin", "theme"):
                if want[kind]:
                    r = call(kind, "update", *want[kind])
                    if r.returncode:
                        errs.append((r.stderr.strip().splitlines() or ["?"])[-1][:200])
            if core:
                call("core", "update", "--minor")
            call("core", "update-db")
            time.sleep(3)                                   # PHP keeps old code for 2 seconds
            after = page(s)
            if after[0] == 0 or after[0] >= 500 or after[2] or (before[1] > 500 and after[1] < 50):
                step(f"{f} broke: putting the backup back")
                ok, text = sub("backup.py", {"op": "restore", "file": file.group(1)})
                bad.append(f"{f}: an update broke the website, " + ("so the backup was put back and it works as before." if ok else f"and the backup could not be put back: {text}"))
                continue
            done.append(f"{f} ({n})")
            files = read(STATE).get(tid, {}).get("files", []) + [[f, f"{BASE}/backups/{file.group(1)}"]]
            mine = [x for x in files if x[0] == f and os.path.isfile(x[1])]
            for x in mine[:-2]:
                os.remove(x[1])
            remember(tid, files=[x for x in files if x[0] != f] + mine[-2:])
            if errs:
                bad.append(f"{f}: some items were not updated: " + "; ".join(errs))
    return ("Updated: " + ", ".join(done) + "." if done else "" if bad else "Everything was up to date."), bad


def task_health(tid, t, step):
    """Repairs quietly, tells the user only when something changes."""
    old, now, fixed = read(STATE).get(tid, {}).get("down", {}), {}, []
    apps = read(f"{DASH}/config/apps.json")
    for unit in ("mariadb.service", "caddy.service"):
        r = subprocess.run(["systemctl", "show", "-p", "LoadState,UnitFileState,ActiveState", unit], text=True, capture_output=True).stdout
        if "LoadState=loaded" in r and "UnitFileState=enabled" in r and "ActiveState=active" not in r and "ActiveState=activating" not in r:
            sync.sudo("systemctl", "restart", unit)
            if subprocess.run(["systemctl", "is-active", "-q", unit]).returncode:
                now[unit] = f"{unit[:-8]} is down and could not be started"
            else:
                fixed.append(unit[:-8] + " was down and is started again")
    for s in online():
        name = sync.folder_of(s)
        if s.get("app") and apps.get(s["app"], {}).get("stopped"):
            continue
        code = sync.answer(s)
        if 0 < code < 500:
            continue
        if name not in old:                                 # one repair, not one every 5 minutes
            step("Repairing " + name)
            if s.get("app"):
                sync.sudo("docker", "restart", "sp-" + s["app"])
            elif s.get("type") != "proxy":
                sync.sudo("systemctl", "restart", f"wsl-site@{name}.service" if MODE == "local" else f"php{sync.php_of(s)}-fpm.service")
            for _ in range(15):
                time.sleep(2)
                code = sync.answer(s)
                if 0 < code < 500:
                    break
        if 0 < code < 500:
            fixed.append(f"{name} did not work and is repaired")
        else:
            now[name] = f"{name} does not work (" + (f"error {code}" if code else "no answer") + ")"
    d = shutil.disk_usage(BASE)
    if d.used / d.total > 0.92:
        now["disk"] = f"the disk is {round(100 * d.used / d.total)}% full"
    remember(tid, down=now)
    news = [v for k, v in now.items() if k not in old] + fixed + [f"{k} works again" for k in old if k not in now and not any(x.startswith(k) for x in fixed)]
    if news:
        alert("; ".join(news) + ".")
    text = "; ".join(fixed) + "." if fixed else "All websites and services answer."
    return (text if not now else "; ".join(now.values()) + "."), None if now else []


def task_clean(tid, t, step):
    before = shutil.disk_usage("/").free
    step("Cleaning up")
    sync.sudo("journalctl", "--vacuum-size=200M")
    if shutil.which("apt-get"):
        sync.sudo("apt-get", "clean")
    if shutil.which("docker"):
        sync.sudo("docker", "image", "prune", "-f")          # only versions that nothing uses any more
    return f"{max(0, shutil.disk_usage('/').free - before) // 1048576} MB freed (old logs, downloaded packages, old app versions).", []


def task_apps(tid, t, step):
    n, bad = 0, []
    for a, s in read(f"{DASH}/config/apps.json").items():
        if "secrets" in s and not s.get("stopped"):
            step("Updating " + a)
            ok, text = sub("apps.py", {"op": "update", "id": a})
            n += ok and "was updated" in text
            if not ok:
                bad.append(text)
    return f"{n} app(s) updated.", bad


def task_command(tid, t, step):
    step("Running the command")
    try:
        r = subprocess.run(["bash", "-c", t.get("command", "")], text=True, errors="replace", capture_output=True, stdin=subprocess.DEVNULL, timeout=3600, cwd=BASE)
    except subprocess.TimeoutExpired:
        return "", ["it ran longer than an hour and was stopped"]
    out = (r.stdout + r.stderr).strip()[-600:]
    return out or "Done, the command said nothing.", [f"exit code {r.returncode}: {out}"] if r.returncode else []


KINDS = {"vault": task_vault, "backup": task_backup, "wordpress": task_wordpress, "health": task_health, "clean": task_clean, "apps": task_apps, "command": task_command}


def run(tid, step=lambda text: None):
    t = read(CONF).get("tasks", {}).get(tid)
    if not t or t.get("kind") not in KINDS:
        raise Stop("This task does not exist any more.")
    with open(f"{DASH}/config/task-{re.sub(r'[^a-z0-9]', '', tid)}.lock", "w") as lk:
        try:
            fcntl.flock(lk, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            raise Stop("This task is already running.")
        start = time.time()
        remember(tid, last=start, running=os.getpid())
        try:
            text, bad = KINDS[t["kind"]](tid, t, step)
        except Stop as e:
            text, bad = "", [str(e)]
        except Exception as e:                              # noqa: BLE001 - a task must never die silently
            text, bad = "", [f"Unexpected problem: {type(e).__name__}: {e}"]
        full = " ".join(x for x in (text, "PROBLEM: " + " | ".join(bad) if bad else "") if x)
        remember(tid, running=0, ok=bad == [], text=full[:1500], took=round(time.time() - start))
        if bad:                                             # health sends its own message (None)
            alert(f"{t.get('name', tid)}: " + " | ".join(bad))
        return bad == [], full


def main():
    arg = sys.argv[1] if len(sys.argv) > 1 else ""
    if arg == "tick":
        return tick()
    if arg == "run":
        try:
            print(run(sys.argv[2])[1])
        except Stop as e:
            sys.exit("ERROR: " + str(e))
        return
    job = Job(arg)
    try:
        if job.data["input"].get("op") == "test":
            job.step("Sending a test message")
            why = alert("this is a test. Messages work.")
            job.end("failed" if why else "done", why or "The message was sent. Look at your phone or channel.")
        else:
            ok, text = run(str(job.data["input"].get("id", "")), job.step)
            job.end("done" if ok else "failed", text)
    except Stop as e:
        job.end("failed", str(e))
    except Exception as e:                                  # noqa: BLE001 - always tell the browser
        job.end("failed", f"Unexpected problem: {type(e).__name__}: {e}")


if __name__ == "__main__":
    main()
