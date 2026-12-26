#!/usr/bin/env bash
# Updates SmartPanel from its git repo (branch main). Started every hour by smartpanel-update.timer
# and by the "Update Panel" button. Runs as the panel's user, needs passwordless sudo.
#   1. never touches a folder with local edits, never interrupts a running backup or site install
#   2. tests the new version on a spare port BEFORE using it
#   3. if the panel does not answer afterwards, the old version comes back and that version is skipped
# The result is in config/update.json (shown on the Settings page).
set -uo pipefail
DIR="$(cd "$(dirname "$0")/.." && pwd)"
export GIT_TERMINAL_PROMPT=0 GIT_SSH_COMMAND="ssh -oBatchMode=yes -oConnectTimeout=20"
TMP=""; TPID=""

say() { # state, text
  python3 - "$DIR/config/update.json" "$1" "$2" <<'PY'
import json, os, sys, time
f, state, text = sys.argv[1:4]
with open(f + ".new", "w") as h:
    json.dump({"state": state, "text": text, "time": int(time.time())}, h)
os.replace(f + ".new", f)
PY
  echo "$1: $2"
}
finish() { if [ -n "$TPID" ]; then kill "$TPID" 2>/dev/null; fi; if [ -n "$TMP" ]; then rm -rf "${TMP:?}"; fi; }
code() { curl -s --noproxy '*' -H 'Host: 127.0.0.1:8090' -o /dev/null -m 15 -w '%{http_code}' "http://127.0.0.1:$1/$2"; }
answers() { # port: wait until the start page works (401 = login page on a server)
  local c
  for _ in $(seq 30); do
    c="$(code "$1" "")"
    case "$c" in 200|401) return 0 ;; esac
    sleep 0.5
  done
  return 1
}

test_new() { # commit: prints the problem, or nothing when it is good
  local f port
  TMP="$(mktemp -d)"
  git -C "$DIR" archive "$1" | tar -x -C "$TMP" || { echo "it could not be unpacked"; return; }
  while IFS= read -r f; do
    case "$f" in
      */adminer.php) ;;
      *.php) php -l "$f" >/dev/null 2>&1 || { echo "error in ${f#"$TMP"/}"; return; } ;;
      *.sh)  bash -n "$f" 2>/dev/null || { echo "error in ${f#"$TMP"/}"; return; } ;;
      *.py)  python3 -c 'import ast,sys; ast.parse(open(sys.argv[1]).read())' "$f" 2>/dev/null || { echo "error in ${f#"$TMP"/}"; return; } ;;
    esac
  done < <(find "$TMP" -name '*.php' -o -name '*.sh' -o -name '*.py')
  port=8092; while ss -tln | grep -q ":$port "; do port=$((port + 1)); done
  mkdir -m 700 "$TMP/config"
  php -S "127.0.0.1:$port" -t "$TMP" "$TMP/router.php" >/dev/null 2>&1 </dev/null &
  TPID=$!
  PORT=$port
}

main() {
  local old new why branch busy
  mkdir -p "$DIR/config"
  exec 9>"$DIR/config/update.lock"
  flock -n 9 || { echo "An update is already running."; return 0; }
  trap finish EXIT
  branch="$(git -C "$DIR" rev-parse --abbrev-ref HEAD)"
  if [ "$branch" != "main" ]; then say skipped "This panel is on the test branch $branch, so it does not update itself."; return 0; fi
  if [ -n "$(git -C "$DIR" status --porcelain --untracked-files=no)" ]; then
    say failed "Files of the panel were edited on this machine, so it was not updated. Undo or save those edits first."; return 1
  fi
  if ! why="$(git -C "$DIR" fetch -q origin main 2>&1)"; then
    say failed "The git repo cannot be reached: $(printf '%s' "$why" | head -1 | cut -c1-200)"; return 1
  fi
  old="$(git -C "$DIR" rev-parse HEAD)"; new="$(git -C "$DIR" rev-parse FETCH_HEAD)"
  if [ "$old" = "$new" ] || git -C "$DIR" merge-base --is-ancestor "$new" "$old"; then say ok "Up to date (${old:0:7})."; return 0; fi
  if ! git -C "$DIR" merge-base --is-ancestor "$old" "$new"; then
    say failed "The git repo has a different history than this panel. Run the install command again."; return 1
  fi
  if [ "$(cat "$DIR/config/update-skip" 2>/dev/null)" = "$new" ]; then
    echo "Version ${new:0:7} did not work here before. Waiting for the next one."; return 0
  fi
  if ! sudo -n true 2>/dev/null; then
    say failed "A new version is waiting, but the panel has no admin rights. Run: bash $DIR/install.sh --allow-admin"; return 1
  fi
  busy="$(pgrep -f "$DIR/config/jobs/" || true)"
  if [ -n "$busy" ]; then say waiting "Version ${new:0:7} is waiting until the running job is finished."; return 0; fi

  say working "Testing version ${new:0:7}..."
  PORT=""
  test_new "$new" > "$DIR/config/update.test"
  why="$(cat "$DIR/config/update.test")"; rm -f "$DIR/config/update.test"
  if [ -z "$why" ] && ! answers "$PORT"; then why="its start page does not work"; fi
  if [ -n "$why" ]; then
    echo "$new" > "$DIR/config/update-skip"
    say failed "Version ${new:0:7} was not installed: $why. Nothing was changed."; return 1
  fi
  kill "$TPID" 2>/dev/null; TPID=""

  local caddy note=""
  caddy="$(systemctl is-active caddy.service 2>/dev/null)"
  say working "Installing version ${new:0:7}..."
  git -C "$DIR" merge -q --ff-only "$new" || { say failed "Version ${new:0:7} could not be installed. Nothing was changed."; return 1; }
  # a small step that fails (it may have failed before too) is only reported; going back is for a dead panel or dead websites
  bash "$DIR/scripts/apply.sh" || note=" One step needs attention, run: bash $DIR/scripts/apply.sh"
  if answers 8090 && { [ "$caddy" != "active" ] || [ "$(systemctl is-active caddy.service)" = "active" ]; }; then
    rm -f "$DIR/config/update-skip"
    say ok "Updated from ${old:0:7} to ${new:0:7}.$note"; return 0
  fi
  # the folder had no local edits (checked above), so going back loses nothing
  git -C "$DIR" reset -q --hard "$old"
  echo "$new" > "$DIR/config/update-skip"
  bash "$DIR/scripts/apply.sh" >/dev/null 2>&1
  if answers 8090; then say failed "Version ${new:0:7} did not work here. The old version ${old:0:7} is back."
  else say failed "Version ${new:0:7} did not work and the panel does not answer. Run: bash $DIR/scripts/apply.sh"; fi
  return 1
}
main "$@"; exit $?      # on one line: bash has read all of this file before the update replaces it
