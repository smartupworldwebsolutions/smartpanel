#!/usr/bin/env bash
# Keeps smartpanel.service equal to what the code needs. Safe to run again.
#   router.php = host check + hides .git/, config/ and other private files
#   4 workers  = a slow job (backup, WordPress download) never blocks the other pages
set -euo pipefail
DIR="$(cd "$(dirname "$0")/.." && pwd)"
UNIT=/etc/systemd/system/smartpanel.service
if [ ! -f "$UNIT" ]; then echo "No $UNIT - run: bash $DIR/install.sh"; exit 1; fi
EXEC="ExecStart=/usr/bin/php -d opcache.enable_cli=1 -d upload_max_filesize=1024M -d post_max_size=1030M -d max_execution_time=300 -d max_file_uploads=2000 -d max_input_vars=10000 -S 127.0.0.1:8090 -t $DIR $DIR/router.php"
WORK="Environment=PHP_CLI_SERVER_WORKERS=4"
if grep -qxF "$EXEC" "$UNIT" && grep -qxF "$WORK" "$UNIT"; then
  echo "Panel service is up to date."
else
  sudo cp "$UNIT" "$UNIT.bak-$(date +%Y%m%d-%H%M%S)"
  sudo sed -i -e '/^Environment=PHP_CLI_SERVER_WORKERS=/d' -e "s#^ExecStart=.*#$WORK\n$EXEC#" "$UNIT"
  echo "Panel service updated (backup saved next to it)."
fi
# The Backup Manager's engine; panels installed before it get it with the update
if command -v apt-get >/dev/null 2>&1 && { ! command -v restic >/dev/null 2>&1 || ! command -v rclone >/dev/null 2>&1; }; then
  sudo env DEBIAN_FRONTEND=noninteractive apt-get -o DPkg::Lock::Timeout=180 install -y -qq restic rclone >/dev/null 2>&1 || echo "NOTE: restic/rclone could not be installed; run install.sh again."
fi
# Automatic updates: hourly check, switched on or off on the Settings page (config/auto-update-off)
OWNER="$(sed -n 's/^User=//p' "$UNIT")"
VARS="$(grep -E '^Environment=PANEL_(MODE|BASE_DIR)=' "$UNIT" || true)"
sudo tee /etc/systemd/system/smartpanel-update.service >/dev/null <<UNITFILE
[Unit]
Description=SmartPanel update
Wants=network-online.target
After=network-online.target

[Service]
Type=oneshot
User=$OWNER
$VARS
ExecStart=/bin/bash $DIR/scripts/update.sh
UNITFILE
sudo tee /etc/systemd/system/smartpanel-update.timer >/dev/null <<'UNITFILE'
[Unit]
Description=SmartPanel update check, every hour

[Timer]
OnBootSec=5min
OnCalendar=hourly
RandomizedDelaySec=20min
Persistent=true

[Install]
WantedBy=timers.target
UNITFILE
# Autopilot: looks every 5 minutes if a task is due. KillMode=process: a long backup may outlive this check
sudo tee /etc/systemd/system/smartpanel-tasks.service >/dev/null <<UNITFILE
[Unit]
Description=SmartPanel autopilot

[Service]
Type=oneshot
KillMode=process
User=$OWNER
$VARS
Environment=PYTHONDONTWRITEBYTECODE=1
ExecStart=/usr/bin/python3 $DIR/scripts/automation.py tick
UNITFILE
sudo tee /etc/systemd/system/smartpanel-tasks.timer >/dev/null <<'UNITFILE'
[Unit]
Description=SmartPanel autopilot, every 5 minutes

[Timer]
OnBootSec=3min
OnCalendar=*:0/5
AccuracySec=5s

[Install]
WantedBy=timers.target
UNITFILE
mkdir -p "$DIR/config" && chmod 700 "$DIR/config"
sudo systemctl daemon-reload
sudo systemctl enable --now smartpanel-tasks.timer >/dev/null 2>&1 || true
if [ -f "$DIR/config/auto-update-off" ]; then
  sudo systemctl disable --now smartpanel-update.timer >/dev/null 2>&1 || true; echo "Automatic updates: off"
else
  sudo systemctl enable --now smartpanel-update.timer >/dev/null 2>&1; echo "Automatic updates: on"
fi
sudo systemctl restart smartpanel.service
sleep 1
curl -s -o /dev/null -w 'panel page      HTTP %{http_code} (want 200, or 401 on a real server)\n' http://127.0.0.1:8090/
curl -s -o /dev/null -w 'private .git    HTTP %{http_code} (want 404)\n' http://127.0.0.1:8090/.git/config
curl -s -o /dev/null -w 'POST no token   HTTP %{http_code} (want 403)\n' -X POST -d action=drop_cache http://127.0.0.1:8090/
