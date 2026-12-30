#!/usr/bin/env python3
"""Backup Manager (the engine is restic): only changes are stored, everything is encrypted,
and every entry in the list is a complete restore point.

  vault.py JOBFILE      from the panel: {"op": "backup"|"restore"|"download"|"delete"|"check"|"test"|"refresh", ...}
  vault.py ls ID PLACE [PATH]   one folder inside a backup, as JSON

config/vault.json        places, what to include, how long to keep (written by the panel)
config/vault-key.txt     the encryption key. Without it the backups cannot be read.
config/vault-index.json  list of backups per place, so the page opens at once
"""
import fcntl, json, os, re, secrets, shutil, subprocess, sys

sys.dont_write_bytecode = True
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import backup as bk
import sites_sync as sync
from add_site import Job, Stop

BASE, DASH = sync.BASE, sync.DASH
CONF, KEY, INDEX = (f"{DASH}/config/{n}" for n in ("vault.json", "vault-key.txt", "vault-index.json"))
STAGE = f"{BASE}/.vault-stage"                    # always the same path, so unchanged databases cost nothing
NOT_SITES = {"smartpanel", "dashboard", "phpmyadmin", "backups", "lost+found"}
KEEP = {"last": 3, "daily": 7, "weekly": 4, "monthly": 6}


def read(path):
    try:
        with open(path, encoding="utf-8") as f:
            d = json.load(f)
        return d if isinstance(d, dict) else {}
    except (OSError, ValueError):
        return {}


def write_private(path, text):
    tmp = path + ".tmp"
    with open(os.open(tmp, os.O_CREAT | os.O_WRONLY | os.O_TRUNC, 0o600), "w", encoding="utf-8") as f:
        f.write(text)
    os.replace(tmp, path)


def settings():
    c = read(CONF)
    c.setdefault("include", ["files", "db", "apps", "settings"])
    c.setdefault("keep", dict(KEEP))
    c.setdefault("exclude", [])
    c["places"] = [{"id": "local", "type": "local", "name": "This computer"}] + [p for p in c.get("places", []) if p.get("id") != "local"]
    return c


def place(c, pid):
    p = next((x for x in c["places"] if x["id"] == pid), None)
    if not p:
        raise Stop("This storage place is not set up any more.")
    return p


# ---------------------------------------------------------------- restic
def environment(p):
    env = {"RESTIC_PASSWORD_FILE": KEY, "RESTIC_CACHE_DIR": f"{DASH}/config/restic-cache"}
    kind, path = p["type"], str(p.get("path", "")).strip()
    if kind == "local":
        repo = path or f"{BASE}/backups/vault"
    elif kind == "s3":
        end = p.get("endpoint", "").rstrip("/") or "https://s3.amazonaws.com"
        repo = "s3:" + "/".join(x for x in (end, p.get("bucket", ""), path.strip("/")) if x)
        env.update(AWS_ACCESS_KEY_ID=p.get("key", ""), AWS_SECRET_ACCESS_KEY=p.get("secret", ""))
        if p.get("region"):
            env["AWS_DEFAULT_REGION"] = p["region"]
    else:
        if not shutil.which("rclone"):
            raise Stop("This storage needs rclone. It was not found: run install.sh again.")
        if kind == "rclone":                                   # a name set up once with: rclone config
            repo = "rclone:" + path
            own = os.path.expanduser("~/.config/rclone/rclone.conf")
            if os.path.isfile(own):
                env["RCLONE_CONFIG"] = own
        else:                                                  # sftp / ftp: nothing to set up
            r = subprocess.run(["rclone", "obscure", "-"], input=p.get("password", ""), text=True, capture_output=True)
            env.update(RCLONE_CONFIG="/dev/null", RCLONE_CONFIG_SPB_TYPE=kind, RCLONE_CONFIG_SPB_HOST=p.get("host", ""),
                       RCLONE_CONFIG_SPB_USER=p.get("user", ""), RCLONE_CONFIG_SPB_PASS=r.stdout.strip())
            if p.get("port"):
                env["RCLONE_CONFIG_SPB_PORT"] = str(p["port"])
            if kind == "ftp" and p.get("tls"):
                env["RCLONE_CONFIG_SPB_EXPLICIT_TLS"] = "true"
            repo = "rclone:spb:" + (path or "smartpanel-backups")
    env["RESTIC_REPOSITORY"] = repo
    return env


def have_admin():
    return os.geteuid() != 0 and subprocess.run(["sudo", "-n", "true"], capture_output=True).returncode == 0


def restic(p, *args, ok=(0,), **kw):
    """Runs restic as admin (website files can belong to the web server). Secrets go in the environment only."""
    env = environment(p)
    cmd = ["restic", *args]
    if have_admin():
        cmd = ["sudo", "-n", "--preserve-env=" + ",".join(env), *cmd]
    if "stdout" not in kw:
        kw["capture_output"] = True
    else:
        kw["stderr"] = subprocess.PIPE
    r = subprocess.run(cmd, env={**os.environ, **env}, text=True, **kw)
    if r.returncode not in ok:
        lines = [x for x in (r.stderr or "").strip().splitlines() if x]
        why = next((x for x in lines if "Fatal" in x or "rror" in x), lines[-1] if lines else "unknown problem")
        if "wrong password" in why:
            why = "This storage holds backups made with another key. Enter that key under Recovery key."
        raise Stop(why[-300:])
    return r


def ensure(p):
    """Makes the key on first use and prepares an empty storage place."""
    if not shutil.which("restic"):
        raise Stop("The backup engine (restic) is missing. Run install.sh again.")
    if not os.path.isfile(KEY):
        write_private(KEY, secrets.token_urlsafe(32) + "\n")
    r = restic(p, "cat", "config", ok=range(0, 256))
    if r.returncode:
        if "wrong password" in r.stderr:
            raise Stop("This storage holds backups made with another key. Enter that key under Recovery key.")
        restic(p, "init")
    else:
        restic(p, "unlock", ok=range(0, 256))          # left over after a power cut; live locks stay


def refresh(c, p):
    snaps = json.loads(restic(p, "snapshots", "--json", "--tag", "sp").stdout or "[]")
    out = []
    for s in snaps or []:
        tags = s.get("tags") or []
        what = next((t for t in tags if t.startswith(("site:", "app:")) or t == "settings"), "other")
        out.append({"id": s["short_id"], "time": s["time"][:19], "what": what, "auto": "auto" in tags,
                    "note": next((t[5:] for t in tags if t.startswith("note:")), "")})
    idx = read(INDEX)
    idx[p["id"]] = sorted(out, key=lambda x: x["time"], reverse=True)
    idx = {k: v for k, v in idx.items() if any(x["id"] == k for x in c["places"])}
    write_private(INDEX, json.dumps(idx))


# ---------------------------------------------------------------- backup
def site_folders():
    return sorted(n for n in os.listdir(BASE)
                  if not n.startswith(".") and n not in NOT_SITES and os.path.isdir(f"{BASE}/{n}") and sync.NAME.match(n))


def backup(job, c, i, work):
    want = i.get("include") or c["include"]
    places = [p for p in c["places"] if p["id"] in (i.get("places") or [x["id"] for x in c["places"]])]
    one = i.get("site", "")
    if one and one not in site_folders():
        raise Stop("This website does not exist.")
    if not places:
        raise Stop("Choose where to save the backup.")
    bad, items = [], []
    skip = ["--exclude=wp-content/cache"] + [f"--exclude={x}" for x in c["exclude"]] + (["--exclude=*.log"] if c.get("skip_logs") else [])
    shutil.rmtree(STAGE, ignore_errors=True)
    os.makedirs(STAGE, 0o700)
    for name in [one] if one else site_folders():
        paths = [f"{BASE}/{name}"] if "files" in want else []
        db = bk.site_db(name) if "db" in want else None
        if db:
            job.step(f"Saving the database of {name}")
            os.makedirs(f"{STAGE}/{name}", 0o700)
            try:
                bk.dump(db, f"{STAGE}/{name}/{bk.SQL}")
                paths.append(f"{STAGE}/{name}/{bk.SQL}")
            except Stop as e:
                bad.append(f"{name}: {e}")
        if paths:
            items.append((name, "site:" + name, paths))
    if not one and "apps" in want:
        for app, state in read(f"{DASH}/config/apps.json").items():
            if not state.get("url"):
                continue
            job.step(f"Saving the data of the app {app}")
            ok, file = app_archive(app)
            if ok:
                os.makedirs(f"{STAGE}/app-{app}", 0o700)
                shutil.move(file, f"{STAGE}/app-{app}/data.tar")
                items.append(("app " + app, "app:" + app, [f"{STAGE}/app-{app}/data.tar"]))
            elif file:
                bad.append(f"app {app}: {file}")
    if not one and "settings" in want:
        paths = [x for x in (f"{BASE}/sites.json", f"{BASE}/Caddyfile", f"{DASH}/config") if os.path.exists(x)]
        if paths:
            items.append(("panel settings", "settings", paths))
    if not items:
        raise Stop("There is nothing to back up with these choices." + (" " + " ".join(bad) if bad else ""))
    note = re.sub(r"[,\n\r]+", " ", str(i.get("note", ""))).strip()[:60]
    done = 0
    for p in places:
        try:
            job.step(f"Opening {p['name']}")
            ensure(p)
        except Stop as e:
            bad.append(f"{p['name']}: {e}")
            continue
        for label, tag, paths in items:
            job.step(f"Saving {label} to {p['name']}")
            tags = ",".join(["sp", tag, "auto" if i.get("auto") else "manual"] + (["note:" + note] if note else []))
            extra = ["--exclude=jobs", "--exclude=restic-cache", "--exclude=vault-key.txt", "--exclude=*.lock"] if tag == "settings" else skip
            try:
                restic(p, "backup", "--tag", tags, *extra, "--", *paths, ok=(0, 3))
                done += 1
            except Stop as e:
                bad.append(f"{label} to {p['name']}: {e}")
        try:
            if i.get("auto"):
                job.step(f"Removing old backups from {p['name']}")
                keep = [f"--keep-{k}={int(v)}" for k, v in c["keep"].items() if k in KEEP and int(v) > 0] or ["--keep-last=1"]
                restic(p, "forget", "--tag", "sp,auto", "--group-by", "tags", *keep, "--prune")
            refresh(c, p)
        except Stop as e:
            bad.append(f"{p['name']}: {e}")
    text = f"{done} of {len(items) * len(places)} backups saved."
    if bad:
        raise Stop(text + " PROBLEM: " + " | ".join(bad))
    return text


def app_archive(app):
    """(True, file) with the app's own backup, (False, reason) or (False, '') when it has no data."""
    f = f"{DASH}/config/jobs/{secrets.token_hex(12)}.json"
    os.makedirs(os.path.dirname(f), mode=0o700, exist_ok=True)
    write_private(f, json.dumps({"state": "waiting", "steps": [], "input": {"op": "backup", "id": app}}))
    subprocess.run([sys.executable, f"{DASH}/scripts/apps.py", f], stdin=subprocess.DEVNULL, capture_output=True)
    r = read(f)
    os.remove(f)
    text = str(r.get("message", "it stopped without a message"))
    if "has no data to back up" in text:
        return False, ""
    found = re.search(r"([\w.-]+\.tar)", text)
    if r.get("state") == "done" and found:
        return True, f"{BASE}/backups/apps/{found.group(1)}"
    return False, text


# ---------------------------------------------------------------- restore and download
def entry(c, i):
    p = place(c, i.get("place", "local"))
    sid = str(i.get("id", ""))
    s = next((x for x in read(INDEX).get(p["id"], []) if x["id"] == sid), None)
    if not s:
        raise Stop("This backup is not in the list any more. Press Refresh.")
    return p, s


def fetch(p, sid, work, *paths):
    restic(p, "restore", sid, "--target", work, *[x for q in paths for x in ("--include", q)])


def safe_inside(path):
    parts = str(path).strip("/").split("/")
    if not parts or any(x in ("", ".", "..") for x in parts) or re.search(r"[*?\[\]\\\n]", str(path)):
        raise Stop(f"This file name cannot be restored on its own: {path}. Restore the whole website instead.")
    return "/".join(parts)


def restore(job, c, i, work):
    p, s = entry(c, i)
    kind, _, name = s["what"].partition(":")
    part = i.get("part", "all")
    job.step("Getting the backup")
    if kind == "site":
        if not sync.NAME.match(name) or name in NOT_SITES:
            raise Stop("This backup does not belong to a website.")
        files, sql = f"{BASE}/{name}", f"{STAGE}/{name}/{bk.SQL}"
        if part == "pick":
            return restore_files(job, p, s["id"], name, i.get("paths") or [], work)
        fetch(p, s["id"], work, *([files] if part != "db" else []), *([sql] if part != "files" else []))
        fresh = work + files if os.path.isdir(work + files) else None
        dbfile = work + sql if os.path.isfile(work + sql) else None
        if part == "db" and not dbfile:
            raise Stop("This backup has no database.")
        if part == "files" and not fresh:
            raise Stop("This backup has no files.")
        if dbfile:                                   # restored by admin: make it readable for the checks
            subprocess.run(bk.root("chown", "-R", str(os.getuid()), work + STAGE), capture_output=True)
        return bk.switch_site(job, name, fresh, dbfile, work)
    if kind == "app":
        tar = f"{STAGE}/app-{name}/data.tar"
        fetch(p, s["id"], work, tar)
        os.makedirs(f"{BASE}/backups/apps", 0o750, exist_ok=True)
        out = f"{name}-{bk.stamp()}.tar"
        bk.move(work + tar, f"{BASE}/backups/apps/{out}")
        return f"The data of {name} is ready. On the Apps page open {name} > Backups and choose Restore for {out}."
    raise Stop("Panel settings cannot be restored automatically yet. Use Download and take the file you need.")


def restore_files(job, p, sid, name, picked, work):
    wanted = [safe_inside(x) for x in picked]
    if not wanted:
        raise Stop("Tick the files or folders first.")
    fetch(p, sid, work, *[f"{BASE}/{name}/{x}" for x in wanted])
    kept = f"{bk.DIR}/before-restore-{name}-{bk.stamp()}"
    # every check and move as admin: website folders can be closed to the panel's own user
    def admin(*cmd):
        return subprocess.run(bk.root(*cmd) if os.geteuid() and have_admin() else list(cmd), capture_output=True, text=True)

    site = admin("realpath", "-m", "--", f"{BASE}/{name}").stdout.strip()
    for x in wanted:
        source, target = f"{work}{BASE}/{name}/{x}", f"{BASE}/{name}/{x}"
        there = lambda p: admin("test", "-e", p).returncode == 0 or admin("test", "-L", p).returncode == 0
        if not there(source):
            raise Stop(f"{x} is not in this backup.")
        job.step("Restoring " + x)
        # never write through a link that leads out of the website
        parent = admin("realpath", "-m", "--", os.path.dirname(target)).stdout.strip()
        if parent != site and not parent.startswith(site + "/"):
            raise Stop(f"{x} points outside the website, nothing more was changed.")
        steps = [["mkdir", "-p", "--", os.path.dirname(target)]]
        if there(target):
            steps += [["mkdir", "-p", "--", os.path.dirname(f"{kept}/{x}")], ["mv", "--", target, f"{kept}/{x}"]]
        for cmd in [*steps, ["mv", "--", source, target]]:
            r = admin(*cmd)
            if r.returncode:
                raise Stop(f"{x} could not be restored: {r.stderr.strip()[-200:]}")
    before = " The files as they were are in " + os.path.basename(kept) + "." if os.path.isdir(kept) else ""
    return f"{len(wanted)} item(s) restored into {name}." + before


def download(job, c, i, work):
    p, s = entry(c, i)
    kind, _, name = s["what"].partition(":")
    label = name or "panel-settings"
    job.step("Getting the backup")
    fetch(p, s["id"], work)
    subprocess.run(bk.root("chown", "-R", str(os.getuid()), work), capture_output=True)
    out = f"{bk.DIR}/{label}-{bk.stamp()}.tar.gz"
    if kind == "site":
        cmd = ["tar", "-czf", out]
        if os.path.isdir(f"{work}{BASE}/{name}"):
            cmd += ["-C", work + BASE, name]
        if os.path.isfile(f"{work}{STAGE}/{name}/{bk.SQL}"):
            cmd += ["-C", f"{work}{STAGE}/{name}", bk.SQL]
    else:
        cmd = ["tar", "-czf", out, "-C", work, "."]
    job.step("Packing one file")
    r = subprocess.run(cmd, capture_output=True, text=True)
    if r.returncode > 1:
        raise Stop("The file could not be packed: " + r.stderr.strip()[-200:])
    os.chmod(out, 0o600)
    return f"Ready: {os.path.basename(out)}. Download it from the list 'Single files' below."


def ls(pid, sid, path=""):
    c = settings()
    p, s = entry(c, {"place": pid, "id": sid})
    kind, _, name = s["what"].partition(":")
    if kind != "site":
        raise Stop("Only website backups can be browsed.")
    rel = safe_inside(path) if path.strip("/") else ""
    top = f"{BASE}/{name}" + (f"/{rel}" if rel else "")
    r = restic(p, "ls", "--json", sid, top)
    out = []
    for line in r.stdout.splitlines():
        n = json.loads(line)
        if n.get("struct_type") == "node" and os.path.dirname(n["path"]) == top:
            out.append({"name": n["name"], "dir": n["type"] == "dir", "size": n.get("size", 0)})
    return sorted(out, key=lambda x: (not x["dir"], x["name"].lower()))


# ---------------------------------------------------------------- entry
def run(job, i, work):
    c, op = settings(), i.get("op")
    if op == "backup":
        return backup(job, c, i, work)
    if op == "restore":
        return restore(job, c, i, work)
    if op == "download":
        return download(job, c, i, work)
    p = place(c, i.get("place", "local"))
    job.step(f"Opening {p['name']}")
    ensure(p)
    if op == "delete":
        entry(c, i)
        job.step("Deleting and freeing the space")
        restic(p, "forget", str(i["id"]), "--prune")
        refresh(c, p)
        return "The backup is deleted."
    if op == "check":
        job.step("Reading back a part of the backups (can take some minutes)")
        restic(p, "check", "--read-data-subset=10%")
        refresh(c, p)
        return f"{p['name']}: the backups are healthy."
    refresh(c, p)
    return f"{p['name']} works. {len(read(INDEX).get(p['id'], []))} backup(s) there."


def execute(job, i):
    """One operation at a time; used by the panel and by Autopilot."""
    os.makedirs(bk.DIR, mode=0o750, exist_ok=True)
    with open(f"{DASH}/config/vault.lock", "w") as lk:
        try:
            fcntl.flock(lk, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except OSError:
            job.step("Waiting for the backup that is running now")
            fcntl.flock(lk, fcntl.LOCK_EX)
        work = f"{BASE}/.restore-{secrets.token_hex(6)}"
        os.mkdir(work, 0o700)
        try:
            return run(job, i, work)
        finally:
            for d in (work, STAGE):
                subprocess.run(bk.root("rm", "-rf", "--", d), capture_output=True)


def main():
    if sys.argv[1] == "ls":
        try:
            print(json.dumps({"items": ls(sys.argv[3], sys.argv[2], sys.argv[4] if len(sys.argv) > 4 else "")}))
        except (Stop, ValueError) as e:
            print(json.dumps({"error": str(e)}))
        return
    job = Job(sys.argv[1])
    try:
        job.end("done", execute(job, job.data["input"]))
    except Stop as e:
        job.end("failed", str(e))
    except Exception as e:                                  # noqa: BLE001 - always tell the browser
        import traceback
        traceback.print_exc()
        job.end("failed", f"Unexpected problem: {type(e).__name__}: {e}")


if __name__ == "__main__":
    main()
