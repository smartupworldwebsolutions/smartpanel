#!/usr/bin/env python3
"""Installs one more PHP version next to the others. Started by the panel (PHP Settings page).
input {"op": "install", "ver": "8.4"}

The default version (/usr/bin/php) runs the panel and every site without its own choice. A new
package would quietly take its place, so it is put back at the end, also when something fails.
"""
import os, re, subprocess, sys

sys.dont_write_bytecode = True
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import panel_env
import sites_sync as sync
from add_site import Job, Stop

EXTRAS = ["mysql", "mbstring", "xml", "zip", "curl", "gd", "intl", "bcmath", "soap", "opcache", "imagick"]


def root(*cmd, **kw):
    pre = [] if os.geteuid() == 0 else ["sudo", "-n"]
    return subprocess.run([*pre, "env", "DEBIAN_FRONTEND=noninteractive", "LC_ALL=C.UTF-8", *cmd], text=True, capture_output=True, **kw)


def apt(*args):
    r = root("apt-get", "-y", "-qq", "-o", "DPkg::Lock::Timeout=180", *args)
    if r.returncode:
        lines = [x for x in (r.stderr + r.stdout).splitlines() if x.startswith("E:")] or (r.stderr.strip().splitlines() or ["unknown reason"])
        raise Stop("Linux could not install it: " + " ".join(lines[-3:])[:400])


def available(pkg):
    r = subprocess.run(["apt-cache", "policy", pkg], text=True, capture_output=True, env=dict(os.environ, LC_ALL="C"))
    return bool(re.search(r"Candidate: (?!\(none\))\S", r.stdout))


def add_source(job):
    # packages.sury.org, not ppa:ondrej/php (same maker): the PPA is empty for Ubuntu 26.04
    with open("/etc/os-release") as f:
        osr = dict(x.strip().split("=", 1) for x in f if "=" in x)
    name, code = osr.get("ID", "").strip('"'), osr.get("VERSION_CODENAME", "").strip('"')
    if name not in ("ubuntu", "debian") or not re.fullmatch(r"[a-z]+", code):
        raise Stop("More PHP versions can be installed on Ubuntu and Debian only.")
    job.step("Adding the PHP package source (packages.sury.org)")
    apt("install", "ca-certificates", "curl")
    key, src = "/usr/share/keyrings/deb.sury.org-php.gpg", "/etc/apt/sources.list.d/wsl-panel-php.list"
    r = root("curl", "-fsSL", "-m", "60", "-o", key, "https://packages.sury.org/php/apt.gpg")
    if r.returncode:
        raise Stop("The package source could not be added: " + r.stderr.strip()[-300:])
    root("tee", src, input=f"deb [signed-by={key}] https://packages.sury.org/php/ {code} main\n")
    try:
        apt("update")
    except Stop:
        root("rm", "-f", src)            # a broken source would block all later updates
        raise


def run(job):
    ver = str(job.data["input"].get("ver", ""))
    if not re.fullmatch(r"[78]\.\d", ver):
        raise Stop("Choose a PHP version first.")
    before = os.path.realpath("/usr/bin/php")
    try:
        job.step("Looking for PHP " + ver)
        if not available(f"php{ver}-cli"):
            add_source(job)
        if not available(f"php{ver}-cli"):
            raise Stop(f"PHP {ver} is not offered for this version of Linux.")
        job.step(f"Installing PHP {ver} (a few minutes)")
        want = [f"php{ver}-cli"] + ([f"php{ver}-fpm"] if sync.MODE == "server" else [])
        want += [p for p in (f"php{ver}-{x}" for x in EXTRAS) if available(p)]
        apt("install", "--no-install-recommends", *want)
    finally:
        # always set, not only when it moved: then a later "apt upgrade" cannot move it either
        if re.fullmatch(r"/usr/bin/php\d\.\d", before):
            root("update-alternatives", "--set", "php", before)
    job.step("Checking it")
    r = subprocess.run([f"/usr/bin/php{ver}", "-m"], text=True, capture_output=True)
    if "mysqli" not in r.stdout or ver not in panel_env.php_installed(sync.MODE):
        raise Stop(f"PHP {ver} is installed but not complete: " + r.stderr.strip()[-200:])
    if os.path.realpath("/usr/bin/php") != before:
        raise Stop("The default PHP version changed. Put it back with: sudo update-alternatives --config php")
    return f"PHP {ver} is ready. Choose it on a website: Websites & Domains, open the website, PHP."


def main():
    job = Job(sys.argv[1])
    try:
        job.end("done", run(job))
    except Stop as e:
        job.end("failed", str(e))
    except Exception as e:                                  # noqa: BLE001 - always tell the browser
        import traceback
        traceback.print_exc()
        job.end("failed", f"Unexpected problem: {type(e).__name__}: {e}")


if __name__ == "__main__":
    main()
