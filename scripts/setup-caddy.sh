#!/usr/bin/env bash
# Makes http://panel.localhost, http://pma.localhost and every http://<site>.localhost work.
# Called by install.sh (new PC) and safe to run by hand at any time (repair).
#   1. installs Caddy if it is missing
#   2. makes sure <base>/Caddyfile holds the panel, phpMyAdmin and all website addresses (sites_sync.py)
#   3. makes sure Caddy's own config really loads <base>/Caddyfile
#   4. makes Caddy start at boot and retry until the sites disk is mounted
#   5. tests the config BEFORE using it, puts the old one back if the test fails, prints the results
set -uo pipefail
BASE="${1:-${PANEL_BASE_DIR:-$(cd "$(dirname "$0")/../.." && pwd)}}"
MODE="${2:-${PANEL_MODE:-$(cd "$(dirname "$0")" && python3 -B -c "import panel_env; print(panel_env.mode())")}}"
SITES="$BASE/Caddyfile"
RESTART=0     # a running Caddy is only reloaded: a restart takes every website offline for a moment
STAMP="$(date +%Y%m%d-%H%M%S)"
fail() { echo "ERROR: $*" >&2; exit 1; }

BEFORE="$(systemctl is-active caddy.service 2>/dev/null || true)"
echo "Before: caddy.service is ${BEFORE:-unknown}"
if [ "$BEFORE" != "active" ]; then
  echo "Last Caddy messages:"
  sudo journalctl -u caddy -n 6 --no-pager -o cat 2>/dev/null | cut -c1-300
fi

# 1. Caddy itself (older Ubuntu/Debian do not have it: use Caddy's official repository)
if ! command -v caddy >/dev/null 2>&1; then
  echo "==> Installing Caddy..."
  if command -v apt-get >/dev/null 2>&1; then
    if ! sudo apt-get install -y -qq caddy >/dev/null 2>&1; then
      sudo apt-get install -y -qq debian-keyring debian-archive-keyring apt-transport-https gnupg curl >/dev/null
      curl -1sLf https://dl.cloudsmith.io/public/caddy/stable/gpg.key \
        | sudo gpg --dearmor --yes -o /usr/share/keyrings/caddy-stable-archive-keyring.gpg
      curl -1sLf https://dl.cloudsmith.io/public/caddy/stable/debian.deb.txt \
        | sudo tee /etc/apt/sources.list.d/caddy-stable.list >/dev/null
      sudo chmod o+r /usr/share/keyrings/caddy-stable-archive-keyring.gpg /etc/apt/sources.list.d/caddy-stable.list
      sudo apt-get update -qq
      sudo apt-get install -y -qq caddy >/dev/null
    fi
  elif command -v dnf >/dev/null 2>&1; then
    sudo dnf install -y -q 'dnf-command(copr)' >/dev/null 2>&1 || true
    sudo dnf copr enable -y @caddy/caddy >/dev/null 2>&1 || true
    sudo dnf install -y -q caddy >/dev/null
  fi
fi
command -v caddy >/dev/null 2>&1 || fail "Caddy could not be installed. The panel and phpMyAdmin still work on ports 8090 and 8091."

# Which config file does the service use? (normally /etc/caddy/Caddyfile)
MAIN="$(systemctl show -p ExecStart --value caddy.service 2>/dev/null | grep -oE -- '--config[ =][^ ;]+' | head -1 | sed -E 's/--config[ =]//')"
MAIN="${MAIN:-/etc/caddy/Caddyfile}"

# 2. Panel + phpMyAdmin addresses in the sites file
[ -f "$SITES" ] && cp "$SITES" "$SITES.bak-$STAMP"
[ -f "$SITES" ] || touch "$SITES" || fail "cannot write $SITES"
export PANEL_BASE_DIR="$BASE" PANEL_MODE="$MODE"
python3 "$(dirname "$0")/sites_sync.py" files || fail "could not write $SITES (reason above)"
chmod a+r "$SITES"
cmp -s "$SITES" "$SITES.bak-$STAMP" && rm -f "$SITES.bak-$STAMP"

# 3. Caddy's own config must load the sites file
restore() {
  [ -f "$MAIN.bak-$STAMP" ] && sudo cp "$MAIN.bak-$STAMP" "$MAIN"
  [ -f "$SITES.bak-$STAMP" ] && mv "$SITES.bak-$STAMP" "$SITES"
  return 0
}
valid() { VALID_OUT="$(sudo caddy validate --adapter caddyfile --config "$MAIN" 2>&1)"; }
norm() { sed -E 's/#.*//; s/[[:space:]]+/ /g; s/^ //; s/ $//' "$@" | grep -vE '^[{}]?$'; }
if [ "$(readlink -f "$MAIN")" = "$(readlink -f "$SITES")" ]; then
  echo "Caddy already uses $SITES directly."
elif sudo grep -qsE "^[[:space:]]*import[[:space:]]+\"?$SITES\"?[[:space:]]*\$" "$MAIN"; then
  echo "Caddy already loads $SITES."
else
  sudo mkdir -p "$(dirname "$MAIN")"
  if [ -f "$MAIN" ]; then sudo cp "$MAIN" "$MAIN.bak-$STAMP"; else sudo touch "$MAIN"; fi
  printf '\n# Added by smartpanel: sites managed by the panel\nimport %s\n' "$SITES" | sudo tee -a "$MAIN" >/dev/null
  if ! valid; then
    # Usual reason: this file is an old COPY of the sites file, so every site is there twice.
    # Only replace it when each of its lines is also in the sites file, so nothing can get lost.
    MISSING="$(norm <(sudo cat "$MAIN.bak-$STAMP" 2>/dev/null) | grep -vxFf <(norm "$SITES") || true)"
    if [ -z "$MISSING" ]; then
      printf '# Managed by smartpanel: all sites are in the file below\nimport %s\n' "$SITES" | sudo tee "$MAIN" >/dev/null
    else
      restore
      echo "$VALID_OUT" | tail -3
      echo "Only in $MAIN:"; echo "$MISSING"
      fail "could not join the two Caddy files automatically. Nothing changed in $MAIN."
    fi
  fi
  echo "Caddy now loads $SITES."
fi
if ! valid; then
  echo "$VALID_OUT" | tail -5
  restore
  fail "Caddy refuses its config (reason above)."
fi

# Real server: Caddy must be allowed to talk to PHP-FPM
if [ "$MODE" = "server" ]; then
  SOCK="$(ls /run/php/php*-fpm.sock /run/php-fpm/www.sock 2>/dev/null | grep -v '/php-fpm.sock$' | tail -1)"
  GRP="$(stat -c %G "$SOCK" 2>/dev/null || true)"
  if [ -n "$GRP" ] && [ "$GRP" != "root" ] && ! id -nG caddy 2>/dev/null | tr " " "\n" | grep -qx "$GRP"; then sudo usermod -aG "$GRP" caddy; RESTART=1; fi
fi

# 4. Start at boot; keep retrying when the sites disk is mounted later than Caddy starts
sudo mkdir -p /etc/systemd/system/caddy.service.d
sudo rm -f /etc/systemd/system/caddy.service.d/wsl-dashboard.conf   # name before 2026-12-27
sudo tee /etc/systemd/system/caddy.service.d/smartpanel.conf >/dev/null <<UNIT
[Unit]
RequiresMountsFor=$BASE
StartLimitIntervalSec=0

[Service]
Restart=on-failure
RestartSec=5
UNIT
sudo systemctl daemon-reload
sudo systemctl enable caddy.service >/dev/null 2>&1 || true
if [ "$RESTART" = 0 ] && [ "$(systemctl is-active caddy.service 2>/dev/null)" = "active" ]; then ACT=reload; else ACT=restart; fi
sudo systemctl "$ACT" caddy.service || { journalctl -u caddy -n 8 --no-pager 2>/dev/null; fail "Caddy did not start (log above)."; }
sleep 2

# 5. Results
RC=0
check() { # label host
  local code
  code="$(curl -s -o /dev/null -m 10 -w '%{http_code}' -H "Host: $2" http://127.0.0.1/)"
  case "$code" in 200|302|401) echo "$1 HTTP $code OK" ;; *) echo "$1 HTTP $code PROBLEM"; RC=1 ;; esac
}
echo "After:  caddy.service is $(systemctl is-active caddy.service 2>/dev/null || true)"
if [ "$MODE" != "server" ]; then
  check "panel.localhost" panel.localhost
  check "pma.localhost  " pma.localhost
fi
# 6. Every website gets its own service (starts at boot, restarts itself)
echo "Websites:"
python3 "$(dirname "$0")/sites_sync.py" || RC=1
exit $RC
