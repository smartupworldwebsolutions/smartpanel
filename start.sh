#!/usr/bin/env bash
# Manual start (normally systemd's smartpanel.service runs the panel).
DIR="$(cd "$(dirname "$0")" && pwd)"
if systemctl list-unit-files smartpanel.service --no-legend 2>/dev/null | grep -q smartpanel; then
  sudo -n systemctl start smartpanel.service 2>/dev/null && exit 0
fi
sudo -n service mariadb start >/dev/null 2>&1 || true
ss -tln | grep -q ":8090 " && exit 0
nohup php -S 127.0.0.1:8090 -t "$DIR" "$DIR/router.php" >/tmp/smartpanel-8090.log 2>&1 &
echo $! > /tmp/smartpanel-8090.pid
