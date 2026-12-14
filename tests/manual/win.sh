#!/bin/bash
# win.sh WALK [ARGS...]  - runs one of the walk-*.sh checks from this machine against the Windows Plesk dev
# server: the pages are reached over the network and "plesk ..." commands go to the server over SSH.
#   win.sh overview            win.sh add t1 < token
# Needs QA_WIN_HOST / QA_WIN_KEY (tools/qa.env) and, if the panel is not at the default name, QA_WIN_PANEL.
set -uo pipefail
cd "$(dirname "$0")/../.."
[ -f tools/qa.env ] && . tools/qa.env
export QA_WIN_HOST QA_WIN_KEY
PANEL="${QA_WIN_PANEL:-plesk-win.ggssl.com:8443}"
W="${1:?which walk}"; shift
T="$(mktemp)"; trap 'rm -f "$T"' EXIT
{
  cat <<'FN'
# every argument goes to PowerShell as a quoted word inside an encoded command, so SQL and spaces survive
plesk() {
  local c="& 'C:\\Program Files (x86)\\Plesk\\bin\\plesk.exe'" a
  for a in "$@"; do c="$c '${a//\'/\'\'}'"; done
  ssh -n -i "$QA_WIN_KEY" -o BatchMode=yes -o LogLevel=ERROR "$QA_WIN_HOST" "powershell -NoProfile -EncodedCommand $(printf '%s' "$c" | iconv -t UTF-16LE | base64 -w0)" | tr -d '\r'
}
FN
  sed "s#127\.0\.0\.1:8443#$PANEL#g" "tests/manual/walk-$W.sh"
} > "$T"
bash "$T" "$@"
