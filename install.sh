#!/usr/bin/env bash
# SmartPanel: install, update and move from the old name (wsl-dashboard). Always the same command:
#
#   git clone https://github.com/smartupworldwebsolutions/smartpanel.git && bash smartpanel/install.sh
#
# Options:
#   --mode=local | --mode=server     normally recognised by itself (WSL = local, other Linux = server)
#   --domain=panel.example.com       real server: address of the panel, with automatic HTTPS
#   --no-auto-update                 do not check for new versions every hour
#   --allow-admin                    do not ask, allow the panel to use sudo without a password
set -euo pipefail

REPO_URL="${SMARTPANEL_REPO:-https://github.com/smartupworldwebsolutions/smartpanel.git}"
PANEL_MODE="auto"; DOMAIN=""; ALLOW_ADMIN=0; AUTO_OFF=0
for arg in "$@"; do
  case "$arg" in
    --mode=local|--mode=server) PANEL_MODE="${arg#--mode=}" ;;
    --domain=*) DOMAIN="$(printf '%s' "${arg#--domain=}" | tr 'A-Z' 'a-z')" ;;
    --allow-admin) ALLOW_ADMIN=1 ;;
    --no-auto-update) AUTO_OFF=1 ;;
    *) echo "Unknown option: $arg"; exit 1 ;;
  esac
done
stop() { echo "ERROR: $*" >&2; exit 1; }
if [ -n "$DOMAIN" ] && ! [[ "$DOMAIN" =~ ^([a-z0-9]([a-z0-9-]*[a-z0-9])?\.)+[a-z][a-z0-9-]*$ ]]; then stop "$DOMAIN is not a valid domain."; fi

if [ "$PANEL_MODE" = "auto" ]; then
  if grep -qiE "microsoft|wsl" /proc/sys/kernel/osrelease 2>/dev/null; then PANEL_MODE="local"; else PANEL_MODE="server"; fi
fi
if [ "$PANEL_MODE" = "local" ]; then BASE_DIR="${PANEL_BASE_DIR:-/mnt/wsl-sites}"; else BASE_DIR="${PANEL_BASE_DIR:-/var/www}"; fi
DASH_DIR="$BASE_DIR/smartpanel"
OLD_DIR="$BASE_DIR/dashboard"
PMA_DIR="$BASE_DIR/phpmyadmin"
PMA_VER="${PMA_VER:-5.2.3}"
USER_NAME="${SUDO_USER:-$(id -un)}"
STAMP="$(date +%Y%m%d-%H%M%S)"
SRC=""
SELF="${BASH_SOURCE[0]:-}"
if [ -n "$SELF" ] && [ -f "$SELF" ]; then SRC="$(cd "$(dirname "$SELF")" && pwd)"; fi
cd /

echo "==> SmartPanel | mode: ${PANEL_MODE} | websites folder: ${BASE_DIR} | user: ${USER_NAME}"

# A sites folder on its own disk (listed in /etc/fstab) must be connected first. Without this check
# the installer would fill the empty folder underneath, and the services would then not start.
if awk -v d="$BASE_DIR" '$1 !~ /^#/ && $2 == d {found=1} END {exit !found}' /etc/fstab 2>/dev/null && ! mountpoint -q "$BASE_DIR"; then
  sudo mount "$BASE_DIR" 2>/dev/null || true
  if ! mountpoint -q "$BASE_DIR"; then
    if [ "$PANEL_MODE" = "local" ]; then
      stop "the disk for $BASE_DIR is not connected. In PowerShell (Run as administrator):  wsl --mount <path to your .vhdx file> --vhd --bare   and then run this command again."
    fi
    stop "the disk for $BASE_DIR is not mounted (see /etc/fstab). Mount it and run this command again."
  fi
fi

# 1. Packages: only what is missing. With a second PHP source on the machine, installing "php-cli"
#    again would move the default PHP to the newest version, so an existing PHP keeps its version.
if ! command -v sudo >/dev/null 2>&1; then
  [ "$(id -u)" = 0 ] || stop "sudo is missing. Run this command as root."
  if command -v apt-get >/dev/null 2>&1; then apt-get update -qq; apt-get install -y -qq sudo >/dev/null; else dnf install -y -q sudo >/dev/null; fi
fi
HAVE_DB=0
if command -v mariadb >/dev/null 2>&1 || command -v mysql >/dev/null 2>&1; then HAVE_DB=1; fi
if command -v apt-get >/dev/null 2>&1; then
  P="php"
  if command -v php >/dev/null 2>&1; then P="php$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')"; fi
  WANT="curl git unzip tar openssl python3 ca-certificates iproute2 procps restic rclone"
  for x in cli mysql mbstring xml zip curl gd intl; do WANT="$WANT $P-$x"; done
  if [ "$PANEL_MODE" = "server" ]; then WANT="$WANT $P-fpm fail2ban ufw"; fi
  if [ "$HAVE_DB" = 0 ]; then WANT="$WANT mariadb-server"; fi
  MISSING=""
  for x in $WANT; do dpkg-query -W -f='${Status}' "$x" 2>/dev/null | grep -q "ok installed" || MISSING="$MISSING $x"; done
  if [ -n "$MISSING" ]; then
    echo "==> Installing:$MISSING"
    sudo apt-get -o DPkg::Lock::Timeout=180 update -qq
    # shellcheck disable=SC2086
    sudo env DEBIAN_FRONTEND=noninteractive apt-get -o DPkg::Lock::Timeout=180 install -y -qq $MISSING >/dev/null
  fi
elif command -v dnf >/dev/null 2>&1; then
  echo "==> Installing packages (dnf)..."
  sudo dnf install -y -q curl git unzip tar openssl python3 iproute procps-ng \
    php-cli php-mysqlnd php-mbstring php-xml php-zip php-curl php-gd php-intl >/dev/null
  sudo dnf install -y -q restic rclone >/dev/null 2>&1 || echo "NOTE: restic and rclone were not found (they are in EPEL). The Backup Manager needs them."
  if [ "$PANEL_MODE" = "server" ]; then sudo dnf install -y -q php-fpm fail2ban firewalld >/dev/null; fi
  if [ "$HAVE_DB" = 0 ]; then sudo dnf install -y -q mariadb-server >/dev/null; fi
else
  stop "This Linux is not supported (needs apt-get or dnf)."
fi

# 2. The panel is a set of systemd services
if [ ! -d /run/systemd/system ]; then
  if [ "$PANEL_MODE" = "local" ]; then
    if ! grep -qsE '^[[:space:]]*systemd[[:space:]]*=[[:space:]]*true' /etc/wsl.conf; then
      if grep -qsE '^\[boot\]' /etc/wsl.conf; then sudo sed -i 's/^\[boot\].*/[boot]\nsystemd=true/' /etc/wsl.conf
      else printf '\n[boot]\nsystemd=true\n' | sudo tee -a /etc/wsl.conf >/dev/null; fi
    fi
    stop "WSL has to restart once (background services are now switched on). In PowerShell run:  wsl --shutdown   and then this command again."
  fi
  stop "systemd is not running on this machine."
fi

as_user() { if [ "$(id -un)" = "$USER_NAME" ]; then "$@"; else sudo -H -u "$USER_NAME" "$@"; fi; }
sudo mkdir -p "$BASE_DIR"
sudo chown "$USER_NAME" "$BASE_DIR"        # websites inside keep their owner

# 3. Put the code in its place
MOVED=0
undo_move() {
  trap - EXIT
  set +e
  echo "Putting everything back..."
  sudo systemctl disable --now smartpanel.service >/dev/null 2>&1 || true
  sudo rm -f /etc/systemd/system/smartpanel.service
  if [ -d "$DASH_DIR" ]; then mv "$DASH_DIR" "$BASE_DIR/backups/smartpanel-failed-$STAMP"; fi
  mv "$BASE_DIR/backups/old-dashboard-$STAMP" "$OLD_DIR"
  sudo systemctl daemon-reload
  sudo systemctl enable --now wsl-dashboard.service >/dev/null 2>&1 || true
}
if [ "$SRC" != "$DASH_DIR" ]; then
  TMP=""
  if [ -z "$SRC" ] || [ ! -f "$SRC/router.php" ] || ! as_user git -C "$SRC" rev-parse -q --verify HEAD >/dev/null 2>&1; then
    TMP="$(as_user mktemp -d)"; SRC="$TMP/smartpanel"
    echo "==> Downloading SmartPanel..."
    as_user git clone -q "$REPO_URL" "$SRC"
  fi
  FROM="$(as_user git -C "$SRC" remote get-url origin 2>/dev/null || echo "$REPO_URL")"
  if [ -d "$DASH_DIR/.git" ]; then
    [ -z "$(as_user git -C "$DASH_DIR" status --porcelain --untracked-files=no)" ] || stop "$DASH_DIR has unsaved edits. Nothing was changed. Save or undo them first."
    echo "==> Updating $DASH_DIR"
    as_user git -C "$DASH_DIR" pull -q --ff-only "$SRC" HEAD
  else
    if [ -e "$DASH_DIR" ] && [ -n "$(ls -A "$DASH_DIR")" ]; then stop "$DASH_DIR exists but is not SmartPanel. Nothing was changed."; fi
    echo "==> Installing to $DASH_DIR"
    NEW="$BASE_DIR/.smartpanel-new-$STAMP"
    as_user git clone -q "$SRC" "$NEW"
    as_user git -C "$NEW" checkout -q -B main
    if [ -f "$OLD_DIR/index.php" ] && [ -d "$OLD_DIR/modules" ]; then
      echo "==> Moving the old dashboard: settings are kept, the old folder goes to $BASE_DIR/backups/old-dashboard-$STAMP"
      if [ -d "$OLD_DIR/config" ]; then cp -a "$OLD_DIR/config" "$NEW/config"; fi
      as_user mkdir -p "$BASE_DIR/backups"
      sudo systemctl disable --now wsl-dashboard.service >/dev/null 2>&1 || true
      mv "$OLD_DIR" "$BASE_DIR/backups/old-dashboard-$STAMP"
      MOVED=1
      trap undo_move EXIT                  # whatever fails from here on: the old dashboard comes back
    fi
    if [ -d "$DASH_DIR" ]; then rmdir "$DASH_DIR"; fi
    mv "$NEW" "$DASH_DIR"
  fi
  as_user git -C "$DASH_DIR" remote set-url origin "$FROM"
  as_user git -C "$DASH_DIR" fetch -q origin main 2>/dev/null && as_user git -C "$DASH_DIR" branch -q --set-upstream-to=origin/main main || true
  if [ -n "$TMP" ]; then rm -rf "${TMP:?}"; fi
fi
sudo mkdir -p "$DASH_DIR/config" "$PMA_DIR"
sudo chown -R "$USER_NAME:" "$DASH_DIR" "$PMA_DIR"
chmod 700 "$DASH_DIR/config"
if [ "$AUTO_OFF" = 1 ]; then echo 1 > "$DASH_DIR/config/auto-update-off"; fi
if [ -n "$DOMAIN" ]; then echo "$DOMAIN" > "$DASH_DIR/config/panel-domain.txt"; fi

# 4. The buttons need admin rights (services, Caddy, databases, PHP versions)
if [ "$USER_NAME" != "root" ] && ! as_user sudo -kn true 2>/dev/null; then
  if [ "$ALLOW_ADMIN" = 0 ] && { : </dev/tty; } 2>/dev/null; then
    echo
    echo "SmartPanel manages services, databases and websites, so it needs admin rights."
    printf 'Allow user "%s" to use sudo without a password? Without it many buttons do not work. [Y/n] ' "$USER_NAME" >/dev/tty
    read -r ANSWER </dev/tty || ANSWER="n"
    case "$ANSWER" in ""|y|Y|yes|Yes) ALLOW_ADMIN=1 ;; esac
  fi
  if [ "$ALLOW_ADMIN" = 1 ]; then
    RULE="$(mktemp)"
    printf '# Written by SmartPanel. Delete this file to take the rights back.\n%s ALL=(ALL) NOPASSWD: ALL\n' "$USER_NAME" > "$RULE"
    sudo visudo -cqf "$RULE" || stop "the sudo rule was refused."
    sudo install -m 440 -o root -g root "$RULE" /etc/sudoers.d/smartpanel
    rm -f "$RULE"
  else
    echo "NOTE: no admin rights given. To add them later: bash $DASH_DIR/install.sh --allow-admin"
  fi
fi

# 5. phpMyAdmin
if [ ! -f "$PMA_DIR/index.php" ]; then
  echo "==> Downloading phpMyAdmin ${PMA_VER}..."
  T="$(mktemp -d)"
  URL="https://files.phpmyadmin.net/phpMyAdmin/${PMA_VER}/phpMyAdmin-${PMA_VER}-all-languages.tar.gz"
  curl -fsSL "$URL" -o "$T/pma.tar.gz"
  curl -fsSL "$URL.sha256" -o "$T/sum"
  [ "$(sha256sum "$T/pma.tar.gz" | cut -d' ' -f1)" = "$(cut -d' ' -f1 "$T/sum")" ] || stop "the phpMyAdmin download is damaged. Run the command again."
  tar -xzf "$T/pma.tar.gz" -C "$T"
  cp -a "$T/phpMyAdmin-${PMA_VER}-all-languages/." "$PMA_DIR/"
  rm -rf "${T:?}"
  if [ ! -f "$PMA_DIR/config.inc.php" ]; then
    sed "s/\$cfg\['blowfish_secret'\] = '';/\$cfg['blowfish_secret'] = '$(openssl rand -hex 16)';/" "$PMA_DIR/config.sample.inc.php" > "$PMA_DIR/config.inc.php"
  fi
  sudo chown -R "$USER_NAME:" "$PMA_DIR"
fi

# 6. Services
unit() { # name, description, folder, start command, extra lines
  sudo tee "/etc/systemd/system/$1.service" >/dev/null <<EOF
[Unit]
Description=$2
After=network.target mariadb.service
RequiresMountsFor=$BASE_DIR

[Service]
Type=simple
User=${USER_NAME}
WorkingDirectory=$3
$5ExecStart=$4
Restart=always
RestartSec=3

[Install]
WantedBy=multi-user.target
EOF
}
echo "==> Services"
unit smartpanel "SmartPanel" "$DASH_DIR" "/usr/bin/php -S 127.0.0.1:8090 -t $DASH_DIR $DASH_DIR/router.php" \
  "Environment=PANEL_MODE=${PANEL_MODE}
Environment=PANEL_BASE_DIR=${BASE_DIR}
"
unit pma "phpMyAdmin" "$PMA_DIR" "/usr/bin/php -d upload_max_filesize=256M -d post_max_size=256M -S 127.0.0.1:8091 -t $PMA_DIR" ""
sudo systemctl daemon-reload
sudo systemctl enable --now mariadb.service >/dev/null 2>&1 || true
sudo systemctl enable smartpanel.service pma.service >/dev/null 2>&1
sudo systemctl restart smartpanel.service pma.service
if [ "$PANEL_MODE" = "server" ]; then sudo systemctl enable --now fail2ban.service >/dev/null 2>&1 || true; fi

CODE=000
for _ in $(seq 20); do
  CODE="$(curl -s --noproxy '*' -o /dev/null -m 10 -w '%{http_code}' http://127.0.0.1:8090/ || true)"
  case "$CODE" in 200|401) break ;; esac
  sleep 0.5
done
case "$CODE" in
  200|401) trap - EXIT ;;
  *) sudo journalctl -u smartpanel -n 8 --no-pager 2>/dev/null || true
     stop "SmartPanel does not answer (HTTP $CODE)." ;;
esac
if [ -f /etc/systemd/system/wsl-dashboard.service ]; then       # the name before 2026-12-27
  sudo rm -f /etc/systemd/system/wsl-dashboard.service
  sudo systemctl daemon-reload
fi

# 7. First phpMyAdmin login (an existing 'pma' user is never touched)
if [ "$PANEL_MODE" = "local" ]; then
  if N="$(sudo mariadb -N -B -e "SELECT COUNT(*) FROM mysql.user WHERE User='pma'" 2>/dev/null)" && [ "$N" = "0" ]; then
    PW="$(openssl rand -hex 12)"
    printf "CREATE USER 'pma'@'localhost' IDENTIFIED BY '%s'; CREATE USER 'pma'@'127.0.0.1' IDENTIFIED BY '%s'; GRANT ALL PRIVILEGES ON *.* TO 'pma'@'localhost' WITH GRANT OPTION; GRANT ALL PRIVILEGES ON *.* TO 'pma'@'127.0.0.1' WITH GRANT OPTION;" "$PW" "$PW" | sudo mariadb
    ( umask 077; printf 'user: pma\npassword: %s\n' "$PW" > "$DASH_DIR/config/pma-login.txt" )
    echo "phpMyAdmin login: $DASH_DIR/config/pma-login.txt"
  fi
fi

# 8. Panel settings, WordPress tool, Caddy addresses and all websites
RC=0
PANEL_BASE_DIR="$BASE_DIR" PANEL_MODE="$PANEL_MODE" bash "$DASH_DIR/scripts/apply.sh" || RC=1

echo
if [ "$RC" = 0 ]; then echo "SMARTPANEL IS READY"; else echo "SMARTPANEL RUNS, but a step above failed. Repair: bash $DASH_DIR/scripts/apply.sh"; fi
if [ "$PANEL_MODE" = "local" ]; then
  echo "Open:        http://127.0.0.1:8090/   (or http://panel.localhost/)"
  echo "Databases:   http://127.0.0.1:8091/"
else
  DOMAIN="$(cat "$DASH_DIR/config/panel-domain.txt" 2>/dev/null || true)"
  if [ -n "$DOMAIN" ]; then
    if sudo ufw status 2>/dev/null | grep -q "Status: active"; then sudo ufw allow 80,443/tcp >/dev/null; fi
    echo "Open:        https://$DOMAIN/   (point its DNS A record to this server first)"
  else
    echo "The panel is not open to the internet. Two ways in:"
    echo "  1. Own address:  bash $DASH_DIR/install.sh --domain=panel.YOURDOMAIN"
    echo "  2. From your PC: ssh -L 8090:127.0.0.1:8090 $USER_NAME@$(hostname -I 2>/dev/null | cut -d' ' -f1)   then open http://127.0.0.1:8090/"
  fi
  if [ ! -f "$DASH_DIR/config/auth.json" ]; then echo "First login:  the page asks for the setup code, see: cat $DASH_DIR/config/setup-code.txt"; fi
fi
exit "$RC"
