#!/usr/bin/env python3
"""Adds one website from start to finish. Started by the panel (modules/95-add-site.php).

  add_site.py JOBFILE     JOBFILE holds {"input": {...}}; progress is written back into it,
                          the browser reads it through /api.php?mode=job&id=...

local  (WSL)   : "shop" or "shop.com" becomes http://shop.localhost / http://shop.com.localhost
server (Linux) : real domain, automatic HTTPS, www redirect, PHP-FPM, DNS and firewall check
If a step fails, everything this run created (folder, database) is removed again.
"""
import glob, grp, json, os, re, secrets, shutil, socket, stat, subprocess, sys, tarfile, time, traceback
import urllib.request, zipfile

sys.dont_write_bytecode = True
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import sites_sync as sync

BASE, MODE = sync.BASE, sync.MODE
HOST = sync.HOST


class Stop(Exception):
    """A problem explained in plain words for the user."""


class Job:
    def __init__(self, path):
        self.path = path
        with open(path, encoding="utf-8") as f:
            self.data = json.load(f)
        self.data.update(state="running", steps=[], result={})

    def write(self):
        tmp = self.path + ".tmp"
        with open(os.open(tmp, os.O_CREAT | os.O_WRONLY | os.O_TRUNC, 0o600), "w", encoding="utf-8") as f:
            json.dump(self.data, f, ensure_ascii=False)
        os.replace(tmp, self.path)

    def step(self, text, status="run"):
        for s in self.data["steps"]:
            if s["status"] == "run":
                s["status"] = "ok"
        self.data["steps"].append({"text": text, "status": status})
        self.write()

    def end(self, state, message, **result):
        for s in self.data["steps"]:
            if s["status"] == "run":
                s["status"] = "ok" if state == "done" else "fail"
        self.data.pop("input", None)
        self.data.update(state=state, message=message, result=result)
        self.write()


def names(typed, folder=""):
    """What the user typed -> (domain, folder), in the style of this machine."""
    d = re.sub(r"^[a-z]+://", "", typed.strip().lower()).split("/")[0].split(":")[0].strip(".")
    d = d[4:] if d.startswith("www.") else d
    try:
        d = d.encode("idna").decode()
    except UnicodeError:
        raise Stop("That domain name is not valid.")
    if not d or not HOST.match(d):
        raise Stop("Type a name with letters, numbers, dots and dashes only.")
    if MODE == "local":
        d = d[:-10] if d.endswith(".localhost") else d
        return d + ".localhost", folder or d
    if "." not in d or d.endswith((".localhost", ".local", ".test")) or re.fullmatch(r"[\d.]+", d):
        raise Stop("This is a real server, so it needs a real domain, for example example.com.")
    return d, folder or d


def is_main_domain(d):
    """www. makes sense for example.com and example.com.bd, not for shop.example.com."""
    p = d.split(".")
    return len(p) == 2 or (len(p) == 3 and len(p[2]) == 2 and p[1] in ("co", "com", "org", "net", "gov", "edu", "ac", "info"))


def download(url, dest):
    req = urllib.request.Request(url, headers={"User-Agent": "smartpanel"})
    with urllib.request.urlopen(req, timeout=60) as r, open(dest, "wb") as f:
        shutil.copyfileobj(r, f)


def unpack(archive, target):
    """ZIP or TAR.GZ into target; one extra top folder is removed. Never writes outside target."""
    tmp = target + "/.unpack"
    os.mkdir(tmp)
    if zipfile.is_zipfile(archive):
        with zipfile.ZipFile(archive) as z:
            z.extractall(tmp)
    elif tarfile.is_tarfile(archive):
        with tarfile.open(archive) as t:
            t.extractall(tmp, filter="data")
    else:
        raise Stop("The file must be a .zip or .tar.gz file.")
    src, items = tmp, [i for i in os.listdir(tmp) if i != "__MACOSX"]
    if len(items) == 1 and os.path.isdir(f"{tmp}/{items[0]}"):
        src = f"{tmp}/{items[0]}"
    for i in os.listdir(src):
        if i != "__MACOSX":
            shutil.move(f"{src}/{i}", f"{target}/{i}")
    shutil.rmtree(tmp)


def sql(text):
    r = sync.sudo("mariadb", "-N", "-B", data=text)
    if r.returncode:
        raise Stop("The database server refused: " + (r.stderr.strip() or "is MariaDB running?"))
    return r.stdout.strip()


def make_db(folder):
    name = re.sub(r"[^a-z0-9]+", "_", folder.lower()).strip("_")[:48] or "site"
    base, n = name, 1
    while sql(f"SELECT 1 FROM information_schema.schemata WHERE schema_name='{name}' UNION SELECT 1 FROM mysql.user WHERE User='{name}'"):
        n += 1
        name = f"{base}_{n}"
    pw = secrets.token_urlsafe(18)
    try:
        sql(f"CREATE DATABASE `{name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
            f"CREATE USER '{name}'@'localhost' IDENTIFIED BY '{pw}';"
            f"GRANT ALL PRIVILEGES ON `{name}`.* TO '{name}'@'localhost'; FLUSH PRIVILEGES;")
    except Stop:
        drop_db(name)
        raise
    return name, pw


def drop_db(name):
    sync.sudo("mariadb", data=f"DROP DATABASE IF EXISTS `{name}`; DROP USER IF EXISTS '{name}'@'localhost';")


WP_SETUP = r"""
define('WP_INSTALLING', true);
$_SERVER['HTTP_HOST'] = parse_url(getenv('P_URL'), PHP_URL_HOST);
function wp_new_blog_notification() {}
require getenv('P_DIR') . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/upgrade.php';
$r = wp_install(getenv('P_TITLE'), getenv('P_USER'), getenv('P_MAIL'), getenv('P_PUBLIC') === '1', '', getenv('P_PASS'));
if (is_wp_error($r) || empty($r['user_id'])) { fwrite(STDERR, 'WordPress setup failed'); exit(1); }
update_option('siteurl', getenv('P_URL')); update_option('home', getenv('P_URL'));
update_option('permalink_structure', '/%postname%/');
echo 'WP_OK';
"""


def wordpress(path, url, i, db, pw):
    php = open(path + "/wp-config-sample.php", encoding="utf-8").read()
    for a, b in (("database_name_here", db), ("username_here", db), ("password_here", pw)):
        php = php.replace(a, b)
    php = re.sub(r"put your unique phrase here", lambda _: secrets.token_urlsafe(48), php)
    extra = "define( 'FS_METHOD', 'direct' );\ndefine( 'DISALLOW_FILE_EDIT', true );\n" if MODE == "server" \
        else "define( 'FS_METHOD', 'direct' );\ndefine( 'WP_ENVIRONMENT_TYPE', 'local' );\n"
    mark = "/* That's all, stop editing!"
    if mark not in php:
        raise Stop("This WordPress version has an unknown settings file.")
    php = php.replace(mark, extra + mark)
    with open(os.open(path + "/wp-config.php", os.O_CREAT | os.O_WRONLY | os.O_TRUNC, 0o640), "w", encoding="utf-8") as f:
        f.write(php)
    login = {"user": i.get("wp_user") or "admin", "password": secrets.token_urlsafe(14)}
    env = dict(os.environ, P_DIR=path, P_URL=url, P_TITLE=i.get("wp_title") or i["domain"], P_USER=login["user"],
               P_PASS=login["password"], P_MAIL=i.get("wp_email") or "admin@example.com", P_PUBLIC="1" if MODE == "server" else "0")
    r = subprocess.run(["php", "-d", "display_errors=0", "-r", WP_SETUP], env=env, text=True, capture_output=True, timeout=120)
    if "WP_OK" not in r.stdout:
        raise Stop("WordPress could not be set up: " + (r.stderr.strip() or r.stdout.strip())[-300:])
    return login


def set_rights(path):
    """Owner = panel user, group = PHP: WordPress can update itself, other users cannot write."""
    sock = sync.panel_env.fpm_socket()
    if not sock:
        raise Stop("PHP-FPM is not running on this server. Run install.sh once.")
    group = grp.getgrgid(os.stat(sock).st_gid).gr_name
    if group == "root":
        group = next(g for g in ("www-data", "apache", "nginx", "root") if any(x.gr_name == g for x in grp.getgrall()))
    sync.sudo("chgrp", "-R", group, path)
    sync.sudo("chmod", "-R", "u+rwX,g+rwX,o-w", path)
    sync.sudo("find", path, "-type", "d", "-exec", "chmod", "g+s", "{}", "+")


def docroot(path):
    """Frameworks keep their public files in a subfolder; serving the project itself would expose its code."""
    if not any(os.path.isfile(f"{path}/{f}") for f in ("index.php", "index.html")) or os.path.isfile(path + "/artisan"):
        for sub in ("public", "web", "public_html", "dist", "build", "htdocs"):
            if any(os.path.isfile(f"{path}/{sub}/{f}") for f in ("index.php", "index.html")):
                return sub
    return ""


def server_checks(job, domain, www):
    """DNS and firewall: the two reasons why a new domain does not open or gets no HTTPS."""
    notes = []
    try:
        with urllib.request.urlopen("https://api.ipify.org", timeout=8) as r:
            ip = r.read().decode().strip()
    except OSError:
        ip = ""
    for h in [domain] + (["www." + domain] if www else []):
        try:
            found = {a[4][0] for a in socket.getaddrinfo(h, 80, socket.AF_INET)}
        except OSError:
            found = set()
        if ip and ip not in found:
            notes.append(f"DNS: at your domain company, add an A record for {h} with the value {ip}"
                         + (f" (now it is {', '.join(sorted(found))}; that is fine if you use Cloudflare)" if found else "")
                         + ". HTTPS switches on by itself after that.")
    if shutil.which("ufw") and "Status: active" in sync.sudo("ufw", "status").stdout:
        for p in ("80/tcp", "443/tcp"):
            sync.sudo("ufw", "allow", p)
    return notes


def opens(url_host):
    """Ask Caddy for the page the way a browser does. Returns (ok, http code)."""
    code = 0
    for _ in range(20):
        r = subprocess.run(["curl", "-s", "-o", "/dev/null", "-m", "15", "-w", "%{http_code} %{size_download}", "-H", "Host: " + url_host,
                            "http://127.0.0.1/"], text=True, capture_output=True)
        code, size = (r.stdout.split() + ["0", "0"])[:2]
        # an empty 200 is Caddy's answer for an unknown address, so it does not count
        if code in ("301", "302", "303", "307", "308", "401", "403") or (code == "200" and size != "0"):
            return True, code
        time.sleep(0.5)
    return False, code


def run(job):
    i = job.data["input"]
    kind = i.get("type", "blank")
    if kind not in ("blank", "wordpress", "git", "upload", "existing", "proxy"):
        raise Stop("Choose what kind of website you want.")
    job.step("Checking the name")
    wanted = i.get("folder", "") if kind == "existing" else ""
    domain, folder = names(i.get("domain") or wanted, wanted)
    path = f"{BASE}/{folder}"
    if not sync.NAME.match(folder) or folder in sync.SKIP:
        raise Stop(f"The name {folder} is reserved, choose another one.")
    known = sync.load()
    for s in known:
        if not s.get("removed") and domain in s.get("hosts", []) and sync.folder_of(s) != folder:
            raise Stop(f"{domain} is already used by {sync.folder_of(s)}.")
    if kind == "existing":
        if not os.path.isdir(path):
            raise Stop(f"The folder {folder} does not exist.")
    elif os.path.isdir(path) and os.listdir(path):
        raise Stop(f"The folder {folder} already has files. Choose \"Folder I already have\" to use it, or type another name.")
    elif any(sync.folder_of(s) == folder and not s.get("removed") for s in known):
        raise Stop(f"{folder} is already in your list.")
    if kind == "proxy":
        port = int(i.get("port") or 0)
        if not 1 <= port <= 65535:
            raise Stop("Type the port your app uses, for example 3000.")
    url = ("http://" if MODE == "local" else "https://") + domain

    made_dir, db, login, dbinfo = False, None, None, None
    try:
        entry = {"name": folder, "label": domain, "domain": domain, "path": path, "mapped": True,
                 "type": "proxy" if kind == "proxy" else "php", "auto_ssl": MODE == "server"}
        if kind != "proxy" and i.get("php") in sync.panel_env.php_installed(MODE):
            entry["php"] = i["php"]
        if MODE == "server" and i.get("www") and is_main_domain(domain):
            entry["www"] = True
        if kind not in ("existing", "proxy"):
            made_dir = not os.path.isdir(path)
            os.makedirs(path, exist_ok=True)
        if kind == "blank":
            job.step("Creating the starter page")
            with open(path + "/index.php", "w", encoding="utf-8") as f:
                f.write(f"""<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>{domain}</title>
<style>body{{font-family:system-ui,sans-serif;background:#0f172a;color:#e2e8f0;display:grid;place-items:center;min-height:100vh;margin:0;text-align:center}}</style>
</head><body><main><h1>{domain}</h1><p>This website is ready. Put your files in the folder <b>{folder}</b>.</p></main></body></html>
""")
        elif kind == "wordpress":
            job.step("Downloading WordPress from wordpress.org")
            download("https://wordpress.org/latest.tar.gz", path + "/.wp.tar.gz")
            job.step("Unpacking WordPress")
            unpack(path + "/.wp.tar.gz", path)
            os.remove(path + "/.wp.tar.gz")
        elif kind == "git":
            repo = (i.get("git_url") or "").strip()
            if not re.match(r"^(https://|ssh://|git@)[^\s]+$", repo):
                raise Stop("Paste a Git address that starts with https:// or git@.")
            branch = (i.get("git_branch") or "").strip()
            if branch and not re.fullmatch(r"[A-Za-z0-9][\w./-]*", branch):
                raise Stop("That branch name is not valid.")
            job.step("Copying the project from Git")
            r = subprocess.run(["git", "clone", *(["--branch", branch] if branch else []), "--", repo, path], text=True, capture_output=True,
                               timeout=900, env=dict(os.environ, GIT_TERMINAL_PROMPT="0", GIT_SSH_COMMAND="ssh -oBatchMode=yes -oConnectTimeout=20"))
            if r.returncode:
                why = r.stderr.strip().splitlines()[-1]
                if "could not read Username" in why or "Permission denied" in why or "not found" in why:
                    why = "the address is wrong, or the project is private. For a private project use the git@ address."
                raise Stop("Git could not copy it: " + why)
        elif kind == "upload":
            job.step("Unpacking your file")
            if not i.get("file") or not os.path.isfile(i["file"]):
                raise Stop("Choose a .zip or .tar.gz file first.")
            unpack(i["file"], path)

        if kind == "wordpress" or (i.get("make_db") and kind != "proxy"):
            job.step("Creating the database and its own user")
            db, pw = make_db(folder)
            dbinfo = {"database": db, "user": db, "password": pw, "host": "localhost"}
        if kind == "wordpress":
            job.step("Setting up WordPress and your login")
            login = wordpress(path, url, i, db, pw)

        notes = []
        if kind == "proxy":
            entry["port"] = port
            if not sync.listening(port):
                notes.append(f"Nothing answers on port {port} yet. Start your app and the address works.")
        else:
            root = docroot(path)
            if root:
                entry["root"] = root
                notes.append(f"The public folder of this project is {root}, so only that is shown to visitors.")
            elif not any(os.path.isfile(f"{path}/{f}") for f in ("index.php", "index.html")):
                notes.append("There is no index.php or index.html yet, so the site shows an error until you add one.")
            if os.path.isfile(path + "/composer.json") and not os.path.isdir(path + "/vendor"):
                notes.append("This project needs 'composer install' before it works.")
        if MODE == "server" and kind != "proxy":
            job.step("Setting safe file rights")
            set_rights(path)

        job.step("Giving it an address")
        with sync.lock():
            sites = sync.load()
            old = next((s for s in sites if sync.folder_of(s) == folder), None)
            before = json.dumps(sites, indent=4, ensure_ascii=False) + "\n"
            if MODE == "local" and kind != "proxy":
                used = {int(s["port"]) for s in sites if s.get("port") and s is not old} | {8080, 8090, 8091}
                port = int((old or {}).get("port") or 0)
                if not port:
                    port = 8084
                    while port in used or sync.listening(port):
                        port += 1
                entry["port"] = port
            if old:
                old.pop("removed", None)
                old.pop("autostart", None)
                old.update(entry)
            else:
                sites.append(entry)
            sync.save(sync.SITES, json.dumps(sites, indent=4, ensure_ascii=False) + "\n")
        done, err = sync.apply()
        mine = next((s for s in done if sync.folder_of(s) == folder), {})
        if not err and MODE == "local" and kind != "proxy":
            job.step("Starting the website")
            sync.install_unit()
            if not sync.start(mine):
                err = "The website did not start. Look at its log in the panel."
        if err:
            with sync.lock():
                sync.save(sync.SITES, before)
            sync.apply()
            raise Stop(err)
        if MODE == "server":
            job.step("Checking DNS and firewall")
            notes += server_checks(job, domain, entry.get("www"))
        job.step("Opening it to check that it works")
        ok, code = opens(domain)
        if not ok and kind != "proxy":
            notes.append(f"The address is set, but the page answers with code {code}.")
    except BaseException:
        if db:
            drop_db(db)
        if made_dir and os.path.dirname(path) == BASE and os.path.isdir(path):
            shutil.rmtree(path, ignore_errors=True)
        raise
    if login or dbinfo:
        # kept in config/ (not in Git, never served by the panel) so a lost password can be found again
        keep = f"{sync.DASH}/config/site-logins"
        os.makedirs(keep, mode=0o700, exist_ok=True)
        with open(os.open(f"{keep}/{folder}.json", os.O_CREAT | os.O_WRONLY | os.O_TRUNC, 0o600), "w") as f:
            json.dump({"url": url, "wordpress": login, "database": dbinfo}, f, indent=2)
    job.end("done", f"{domain} is ready.", url=url + "/", login=login, database=None if login else dbinfo, notes=notes,
            admin=url + "/wp-admin/" if login else None)


def main():
    job = Job(sys.argv[1])
    upload = job.data["input"].get("file")
    for f in glob.glob(os.path.dirname(sys.argv[1]) + "/*"):       # finished jobs are not kept
        if time.time() - os.stat(f, follow_symlinks=False).st_mtime > 86400 and stat.S_ISREG(os.lstat(f).st_mode):
            os.remove(f)
    try:
        run(job)
    except Stop as e:
        job.end("failed", str(e))
    except Exception as e:                                          # noqa: BLE001 - always tell the browser
        traceback.print_exc()
        job.end("failed", f"Unexpected problem: {type(e).__name__}: {e}")
    finally:
        if upload and os.path.isfile(upload):
            os.remove(upload)


if __name__ == "__main__":
    main()
