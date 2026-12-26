#!/usr/bin/env python3
import json
import os
import platform
import shutil
import subprocess
import sys

def run(cmd):
    try:
        r = subprocess.run(cmd, capture_output=True, text=True, timeout=3)
        return r.stdout.strip()
    except Exception:
        return ""

def detect_base_dir():
    env_dir = os.environ.get("PANEL_BASE_DIR")
    if env_dir and os.path.isdir(env_dir):
        return env_dir
    if os.path.isdir("/mnt/wsl-sites"):
        return "/mnt/wsl-sites"
    return "/var/www"

def detect_mode(base_dir):
    env_mode = os.environ.get("PANEL_MODE")
    if env_mode in ("local", "server"):
        return env_mode
    sys.path.insert(0, os.path.join(os.path.dirname(os.path.abspath(__file__)), "scripts"))
    sys.dont_write_bytecode = True
    import panel_env
    return panel_env.mode()

def read_os_release():
    name = platform.system()
    try:
        with open("/etc/os-release", encoding="utf-8") as f:
            for line in f:
                if line.startswith("PRETTY_NAME="):
                    return line.split("=", 1)[1].strip().strip('"')
    except Exception:
        pass
    return name

def read_mem():
    info = {}
    try:
        with open("/proc/meminfo", encoding="utf-8") as f:
            for line in f:
                parts = line.split()
                if len(parts) >= 2:
                    info[parts[0].rstrip(":")] = int(parts[1])
    except Exception:
        pass
    total = info.get("MemTotal", 0)
    avail = info.get("MemAvailable", 0)
    used = max(0, total - avail)
    swap_total = info.get("SwapTotal", 0)
    swap_free = info.get("SwapFree", 0)
    swap_used = max(0, swap_total - swap_free)
    return {
        "ram_used_gb": round(used / 1024 / 1024, 2),
        "ram_total_gb": round(total / 1024 / 1024, 2),
        "ram_pct": round((used / total * 100), 1) if total else 0,
        "swap_used_gb": round(swap_used / 1024 / 1024, 2),
        "swap_total_gb": round(swap_total / 1024 / 1024, 2),
        "swap_pct": round((swap_used / swap_total * 100), 1) if swap_total else 0,
    }

def read_disk(path):
    try:
        du = shutil.disk_usage(path)
        return {
            "used_gb": round(du.used / (1024 ** 3), 2),
            "total_gb": round(du.total / (1024 ** 3), 2),
            "free_gb": round(du.free / (1024 ** 3), 2),
            "pct": round(du.used / du.total * 100, 1) if du.total else 0,
        }
    except Exception:
        return {"used_gb": 0, "total_gb": 0, "free_gb": 0, "pct": 0}

def read_uptime():
    try:
        with open("/proc/uptime", encoding="utf-8") as f:
            sec = int(float(f.read().split()[0]))
        h, rem = divmod(sec, 3600)
        m, _ = divmod(rem, 60)
        return f"{h}h {m}m"
    except Exception:
        return "-"

def read_load():
    try:
        with open("/proc/loadavg", encoding="utf-8") as f:
            return " ".join(f.read().split()[:3])
    except Exception:
        return "-"

def read_services(panel_mode):
    units = ["mariadb.service", "caddy.service", "smartpanel.service", "pma.service"]
    if panel_mode == "local":
        units.extend(["smartbot.service", "cloudflared.service"])
    else:
        units.append("fail2ban.service")
    # one call for all units (it was two calls per unit, every 4 seconds)
    out = []
    for block in run(["systemctl", "show", "-p", "Id,LoadState,ActiveState,UnitFileState", *units]).split("\n\n"):
        v = dict(ln.split("=", 1) for ln in block.splitlines() if "=" in ln)
        if v.get("Id") and v.get("LoadState") != "not-found":
            out.append({"name": v["Id"], "state": v.get("ActiveState", "unknown"), "boot": v.get("UnitFileState") or "unknown"})
    return out


def read_anomalies(panel_mode, base_dir):
    items = []
    # 1. Failed systemd units
    failed = run(["systemctl", "--failed", "--no-legend", "--plain"])
    if failed:
        units = [ln.split()[0] for ln in failed.splitlines() if ln.strip()]
        if units:
            items.append({
                "severity": "crit",
                "check": "systemd_failed",
                "summary": f"{len(units)} failed unit(s): " + ", ".join(units[:5]),
            })
    # 2. Memory pressure
    mem = read_mem()
    if mem.get("ram_total_gb", 0) > 0:
        pct = mem.get("ram_pct", 0)
        if pct >= 90:
            items.append({"severity": "crit", "check": "memory", "summary": f"RAM critical: {pct}% used"})
        elif pct >= 80:
            items.append({"severity": "warn", "check": "memory", "summary": f"RAM high: {pct}% used"})
    # 3. Disk usage
    for label, path in [("root", "/"), ("sites", base_dir)]:
        d = read_disk(path)
        if d.get("total_gb", 0) > 0:
            pct = d.get("pct", 0)
            if pct >= 90:
                items.append({"severity": "crit", "check": f"disk_{label}", "summary": f"Disk ({path}) critical: {pct}% used"})
            elif pct >= 80:
                items.append({"severity": "warn", "check": f"disk_{label}", "summary": f"Disk ({path}) high: {pct}% used"})
    # 4. Load average vs CPU cores
    cores = os.cpu_count() or 1
    load = read_load()
    try:
        l1 = float(load[0]) if isinstance(load, (list, tuple)) else float(str(load).split()[0])
        if l1 >= cores * 2.0:
            items.append({"severity": "crit", "check": "load", "summary": f"Load spike: {l1:.2f} on {cores} cores"})
        elif l1 >= cores * 1.25:
            items.append({"severity": "warn", "check": "load", "summary": f"Load elevated: {l1:.2f} on {cores} cores"})
    except Exception:
        pass
    # 5. Recent journal errors (last 2h)
    errs = run(["journalctl", "-p", "err..emerg", "--since", "-2h", "-n", "12", "--no-pager", "-q"])
    if errs:
        lines = [ln for ln in errs.splitlines() if ln.strip()]
        if lines:
            items.append({
                "severity": "warn",
                "check": "journal_errors",
                "summary": f"{len(lines)} error log line(s) in last 2h (latest: {lines[-1][:120]})",
            })
    status = "ok"
    if any(i["severity"] == "crit" for i in items):
        status = "crit"
    elif any(i["severity"] == "warn" for i in items):
        status = "warn"
    return {"status": status, "count": len(items), "items": items}

def main():
    base_dir = detect_base_dir()
    panel_mode = detect_mode(base_dir)
    mode = sys.argv[1] if len(sys.argv) > 1 else "stats"

    if mode == "stats":
        payload = {
            "ok": True,
            "panel_mode": panel_mode,
            "base_dir": base_dir,
            "mem": read_mem(),
            "disk_root": read_disk("/"),
            "disk_sites": read_disk(base_dir),
            "uptime": read_uptime(),
            "load": read_load(),
            "cores": os.cpu_count() or 1,
            "services": read_services(panel_mode),
            "vhdx_mounted": os.path.ismount("/mnt/wsl-sites"),
        }
    elif mode == "sysinfo":
        payload = {
            "ok": True,
            "panel_mode": panel_mode,
            "base_dir": base_dir,
            "os": read_os_release(),
            "kernel": platform.release(),
            "hostname": platform.node(),
            "arch": platform.machine(),
            "python": platform.python_version(),
            "php": run(["php", "-r", "echo PHP_VERSION;"]) or "unknown",
            "caddy": run(["caddy", "version"]) or "unknown",
        }
    elif mode == "anomalies":
        payload = {"ok": True, "panel_mode": panel_mode, "anomalies": read_anomalies(panel_mode, base_dir)}
    elif mode == "ports":
        payload = {"ok": True, "ports": run(["ss", "-tlnp"])}
    elif mode == "procs":
        payload = {"ok": True, "procs": run(["ps", "-eo", "pid,user,%cpu,%mem,comm", "--sort=-%mem"])}
    else:
        payload = {"ok": False, "error": f"Unknown mode: {mode}"}
    print(json.dumps(payload))

if __name__ == "__main__":
    main()