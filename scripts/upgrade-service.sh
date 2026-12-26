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
mkdir -p "$DIR/config" && chmod 700 "$DIR/config"
sudo systemctl daemon-reload
sudo systemctl restart smartpanel.service
sleep 1
curl -s -o /dev/null -w 'panel page      HTTP %{http_code} (want 200, or 401 on a real server)\n' http://127.0.0.1:8090/
curl -s -o /dev/null -w 'private .git    HTTP %{http_code} (want 404)\n' http://127.0.0.1:8090/.git/config
curl -s -o /dev/null -w 'POST no token   HTTP %{http_code} (want 403)\n' -X POST -d action=drop_cache http://127.0.0.1:8090/
