#!/usr/bin/env python3
"""Full backup and restore. Started by the panel (modules/88-backups.php) with a job file.

input {"op": "site", "name": FOLDER}   files + database in one checked .tar.gz
      {"op": "db", "name": DATABASE}   one database as a checked .sql.gz
      {"op": "restore", "file": NAME}  put a .tar.gz or .sql.gz back

A restore never destroys anything: the current files move to backups/before-restore-... and the
current database is saved first. If the import fails, the old database is put back.
"""
import gzip, os, re, secrets, shutil, subprocess, sys, time

sys.dont_write_bytecode = True
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import add_site as add
import sites_sync as sync
from add_site import Job, Stop

BASE = sync.BASE
DIR = BASE + "/backups"
SQL = "_panel_database.sql"
SYSTEM_DBS = {"mysql", "sys", "information_schema", "performance_schema"}


def stamp():
    return time.strftime("%Y%m%d-%H%M%S")


def size(n):
    for u in ("B", "KB", "MB", "GB"):
        if n < 1024 or u == "GB":
            return f"{n:.1f} {u}"
        n /= 1024


def wp_config(path):
    """Database settings of a site folder, or {}."""
    for f in (path + "/wp-config.php", os.path.dirname(path) + "/" + os.path.basename(path) + "/public/wp-config.php"):
        if os.path.isfile(f):
            with open(f, encoding="utf-8", errors="replace") as h:
                text = h.read()
            out = {}
            for k in ("DB_NAME", "DB_USER", "DB_PASSWORD"):
                m = re.search(r"^\s*define\(\s*['\"]" + k + r"['\"]\s*,\s*(['\"])(.*?)\1\s*\)", text, re.M)
                out[k] = m.group(2) if m else ""
            return out
    return {}


def site_db(name):
    db = wp_config(f"{BASE}/{name}").get("DB_NAME")
    if not db:
        try:
            import json
            with open(f"{sync.DASH}/config/site-logins/{name}.json") as f:
                db = ((json.load(f) or {}).get("database") or {}).get("database")
        except (OSError, ValueError):
            db = None
    return db if db and db_exists(db) else None


def db_exists(db):
    return bool(re.fullmatch(r"[A-Za-z0-9_$-]+", db)) and add.sql(f"SELECT 1 FROM information_schema.schemata WHERE schema_name='{db}'") == "1"


def root(*cmd):
    return list(cmd) if os.geteuid() == 0 else ["sudo", "-n", *cmd]


def dump(db, target):
    """Database -> plain .sql file, checked for the closing line."""
    tool = shutil.which("mariadb-dump") or shutil.which("mysqldump") or "mysqldump"
    with open(target, "wb") as f:
        r = subprocess.run(root(tool, "--single-transaction", "--quick", "--routines", "--triggers", "--", db), stdout=f, stderr=subprocess.PIPE)
    with open(target, "rb") as f:
        f.seek(max(0, os.path.getsize(target) - 400))
        end = f.read()
    if r.returncode or b"Dump completed" not in end:
        raise Stop("The database could not be saved: " + r.stderr.decode(errors="replace").strip()[-300:])


def load(db, source):
    """Plain .sql file -> database, replacing everything in it."""
    add.sql(f"DROP DATABASE IF EXISTS `{db}`; CREATE DATABASE `{db}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;")
    with open(source, "rb") as f:
        r = subprocess.run(root("mariadb", db), stdin=f, stderr=subprocess.PIPE)
    if r.returncode:
        raise Stop("The database could not be put back: " + r.stderr.decode(errors="replace").strip()[-300:])


def replace_db(job, db, source, work):
    job.step("Saving the current database first")
    old = f"{work}/before.sql"
    dump(db, old)
    keep = f"{DIR}/{db}-{time.strftime('%Y-%m-%d_%H%M%S')}.sql.gz"
    pack(old, keep)
    job.step("Putting the database back")
    try:
        load(db, source)
    except Stop as e:
        load(db, old)
        raise Stop(f"{e} The database was returned to how it was.")
    return keep


def pack(source, target):
    with open(source, "rb") as a, gzip.open(target + ".part", "wb", 6) as b:
        shutil.copyfileobj(a, b, 1 << 20)
    os.chmod(target + ".part", 0o600)
    os.replace(target + ".part", target)


def need_space(where, wanted):
    free = shutil.disk_usage(where).free
    if free < wanted + (200 << 20):
        raise Stop(f"Not enough free disk space: this needs up to {size(wanted)}, and {size(free)} is free.")


def folder_size(path):
    r = subprocess.run(["du", "-sb", path], text=True, capture_output=True)
    return int((r.stdout.split() or ["0"])[0])


def backup_site(job, name, work):
    path = f"{BASE}/{name}"
    if not sync.NAME.match(name) or name in sync.SKIP or not os.path.isdir(path):
        raise Stop("Choose a website first.")
    job.step("Checking free disk space")
    need_space(DIR, folder_size(path))
    db = site_db(name)
    extra = []
    if db:
        job.step(f"Saving the database {db}")
        dump(db, f"{work}/{SQL}")
        extra = ["-C", work, SQL]
    job.step("Packing all files (large sites take some minutes)")
    out = f"{DIR}/{name}-{stamp()}.tar.gz"
    zipper = "pigz" if shutil.which("pigz") else "gzip"
    cmd = ["tar", f"--use-compress-program={zipper}", f"--exclude={name}/wp-content/cache", "-cf", out + ".part", "-C", BASE, name, *extra]
    try:
        r = subprocess.run(cmd, text=True, capture_output=True)
        if r.returncode > 1:                               # files of the web server user: read them as admin
            r = subprocess.run(root(*cmd), text=True, capture_output=True)
            subprocess.run(root("chown", str(os.getuid()), out + ".part"), capture_output=True)
        if r.returncode > 1:                               # 1 = a file changed while reading, still usable
            raise Stop("The files could not be packed: " + r.stderr.strip()[-300:])
        job.step("Checking that the backup can be read")
        if subprocess.run(["gzip", "-t", out + ".part"], capture_output=True).returncode:
            raise Stop("The backup file is damaged. Is the disk full?")
        os.chmod(out + ".part", 0o600)
        os.replace(out + ".part", out)
    finally:
        if os.path.exists(out + ".part"):
            os.remove(out + ".part")
    return f"Backup ready: {os.path.basename(out)} ({size(os.path.getsize(out))}, files" + (f" + database {db})" if db else ", this site has no database)")


def restore_site(job, file, name, work):
    archive = f"{DIR}/{file}"
    job.step("Checking the backup")
    r = subprocess.run(["tar", "-tzf", archive], text=True, capture_output=True)
    if r.returncode:
        raise Stop("This backup is damaged, nothing was changed.")
    members = r.stdout.splitlines()
    if any(m != SQL and m.split("/")[0] != name for m in members) or any(".." in m.split("/") for m in members):
        raise Stop("This backup contains files that do not belong to this website, nothing was changed.")
    raw = subprocess.run(["gzip", "-l", archive], text=True, capture_output=True).stdout.split()
    need_space(BASE, max(os.path.getsize(archive), int(raw[5]) if len(raw) > 5 and raw[5].isdigit() else 0))
    job.step("Unpacking (large sites take some minutes)")
    r = subprocess.run(["tar", "-xzf", archive, "-C", work], text=True, capture_output=True)
    if r.returncode:
        raise Stop("The backup could not be unpacked, nothing was changed: " + r.stderr.strip()[-200:])
    sql = f"{work}/{SQL}"
    return switch_site(job, name, f"{work}/{name}", sql if os.path.isfile(sql) else None, work)


def switch_site(job, name, fresh, sqlfile, work):
    """Puts an unpacked website in place. fresh = folder with its files (or None: database only),
    sqlfile = its database (or None: files only). The current state is kept first."""
    path, notes = f"{BASE}/{name}", []
    cfg = wp_config(fresh or path)
    if sqlfile:
        db = cfg.get("DB_NAME") or site_db(name)
        if not db or not re.fullmatch(r"[A-Za-z0-9_]+", db) or db in SYSTEM_DBS:
            notes.append("The backup has a database, but its name is unknown, so the database was not restored.")
        elif db_exists(db):
            notes.append("Previous database: " + os.path.basename(replace_db(job, db, sqlfile, work)))
        else:
            job.step("Creating the database again")
            load(db, sqlfile)
            user, pw = cfg.get("DB_USER", ""), cfg.get("DB_PASSWORD", "")
            if re.fullmatch(r"[A-Za-z0-9_]+", user) and user not in ("root", "pma", "mysql"):
                q = pw.replace("\\", "\\\\").replace("'", "\\'")
                add.sql(f"CREATE USER IF NOT EXISTS '{user}'@'localhost' IDENTIFIED BY '{q}'; GRANT ALL PRIVILEGES ON `{db}`.* TO '{user}'@'localhost'; FLUSH PRIVILEGES;")
    elif cfg and fresh:
        notes.append("Only the files were restored, the database was left as it is.")
    if fresh:
        job.step("Switching to the restored files")
        if os.path.isdir(path):
            before = f"{DIR}/before-restore-{name}-{stamp()}"
            move(path, before)
            notes.append("Previous files: " + os.path.basename(before) + " (delete it on this page when you do not need it)")
        move(fresh, path)
        if sync.MODE == "server":
            add.set_rights(path)
    job.step("Starting the website")
    with sync.lock():
        sites = sync.load()
        known = next((s for s in sites if sync.folder_of(s) == name), None)
    subprocess.run(root("systemctl", "try-restart", f"wsl-site@{name}.service"), capture_output=True)
    if sync.MODE == "local" or known:
        subprocess.run([sys.executable, sync.DASH + "/scripts/sites_sync.py", "setup", name], capture_output=True)
    return "\n".join([f"{name} is restored."] + notes)


def move(a, b):
    try:
        os.rename(a, b)
    except PermissionError:
        r = subprocess.run(root("mv", "--", a, b), text=True, capture_output=True)
        if r.returncode:
            raise Stop("The folder could not be moved: " + r.stderr.strip())


def run(job, work):
    i = job.data["input"]
    if i.get("op") == "site":
        return backup_site(job, i.get("name", ""), work)
    if i.get("op") == "db":
        db = i.get("name", "")
        if not db_exists(db) or db in SYSTEM_DBS:
            raise Stop("This database does not exist.")
        job.step(f"Saving the database {db}")
        dump(db, work + "/db.sql")
        out = f"{DIR}/{db}-{time.strftime('%Y-%m-%d_%H%M%S')}.sql.gz"
        pack(work + "/db.sql", out)
        return f"Backup ready: {os.path.basename(out)} ({size(os.path.getsize(out))})"
    file = os.path.basename(i.get("file", ""))
    if not os.path.isfile(f"{DIR}/{file}"):
        raise Stop("This backup does not exist any more.")
    m = re.fullmatch(r"(.+)-\d{8}-\d{6}\.tar\.gz", file)
    if m and sync.NAME.match(m.group(1)) and m.group(1) not in sync.SKIP:
        return restore_site(job, file, m.group(1), work)
    m = re.fullmatch(r"([A-Za-z0-9_]+)-\d{4}-\d{2}-\d{2}_\d{6}\.sql\.gz", file)
    if m and m.group(1) not in SYSTEM_DBS:
        job.step("Checking the backup")
        try:
            with gzip.open(f"{DIR}/{file}", "rb") as a, open(work + "/db.sql", "wb") as b:
                shutil.copyfileobj(a, b, 1 << 20)
        except (OSError, EOFError):
            raise Stop("This backup is damaged, nothing was changed.")
        if not db_exists(m.group(1)):
            add.sql(f"CREATE DATABASE `{m.group(1)}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;")
        keep = replace_db(job, m.group(1), work + "/db.sql", work)
        return f"Database {m.group(1)} is restored.\nPrevious database: {os.path.basename(keep)}"
    raise Stop("The panel does not know this kind of backup.")


def main():
    job = Job(sys.argv[1])
    work = f"{BASE}/.restore-{secrets.token_hex(6)}"
    try:
        os.makedirs(DIR, mode=0o750, exist_ok=True)
        os.mkdir(work, 0o700)
        job.end("done", run(job, work))
    except Stop as e:
        job.end("failed", str(e))
    except Exception as e:                                  # noqa: BLE001 - always tell the browser
        import traceback
        traceback.print_exc()
        job.end("failed", f"Unexpected problem: {type(e).__name__}: {e}")
    finally:
        if os.path.isdir(work):
            shutil.rmtree(work, ignore_errors=True)


if __name__ == "__main__":
    main()
