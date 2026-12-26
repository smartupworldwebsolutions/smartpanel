#!/usr/bin/env bash
# The one command after every update (the Update Panel button and install.sh run it too):
# panel service, WordPress tool, Caddy, website addresses and services. Safe to run again.
set -uo pipefail
DIR="$(cd "$(dirname "$0")" && pwd)"
RC=0
echo "== Panel"
bash "$DIR/upgrade-service.sh" || RC=1
echo "== WordPress tool"
if command -v wp >/dev/null 2>&1; then
  echo "wp-cli is installed."
else
  T="$(mktemp -d)"
  URL=https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar
  if curl -fsSL "$URL" -o "$T/wp" && curl -fsSL "$URL.sha512" -o "$T/sum" \
     && [ "$(sha512sum "$T/wp" | cut -d' ' -f1)" = "$(cut -d' ' -f1 "$T/sum")" ] \
     && sudo install -m 755 "$T/wp" /usr/local/bin/wp; then echo "wp-cli installed."
  else echo "PROBLEM: wp-cli could not be installed (needed for the Plugins and Themes windows)."; RC=1; fi
fi
echo "== Addresses and websites"
bash "$DIR/setup-caddy.sh" || RC=1
[ "$RC" = 0 ] && echo "ALL OK" || echo "SOME STEPS FAILED (see above)"
exit $RC
