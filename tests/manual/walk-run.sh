#!/bin/bash
# Manual check, run as root on the Plesk dev server: the administrator presses "Run now" on the overview.
# The page answers at once; the run itself goes on in the background and leaves its line in the job log
# (shown by the Runs page).
set -uo pipefail
J="$(mktemp)"; O="$(mktemp)"; trap 'rm -f "$J" "$O"' EXIT
plesk_token() { grep -o 'id="forgery_protection_token" content="[^"]*"' "$O" | sed 's/.*content="//;s/"//'; }
form() { tr -d '\n' < "$O" | grep -o "name=\"sp_form\" value=\"[0-9a-f]\{64\}\">[^<]*<input type=\"hidden\" name=\"do\" value=\"$1\"" | grep -o '[0-9a-f]\{64\}' | head -1; }
runs() { curl -sk -b "$J" -c "$J" -o "$O" "$P?page=log"; sed -e 's/<[^>]*>/ /g' "$O" | tr -s ' \n' ' ' | grep -o '20[0-9][0-9]-[0-9-]\{5\} [0-9:]\{8\}.\{0,90\}' | head -1; }

L=$(plesk login admin 2>/dev/null | grep -o 'https://[^ ]*' | head -1 | sed 's#https://[^/]*#https://127.0.0.1:8443#')
curl -skL -c "$J" -b "$J" -o /dev/null "$L"
P="https://127.0.0.1:8443/modules/autoinstallssl/index.php/admin/index"

echo "latest run before: $(runs)"
curl -sk -b "$J" -c "$J" -o "$O" "$P"; PT=$(plesk_token); F=$(form run)
echo "run form found: $([ -n "$F" ] && echo yes || echo NO)"
curl -skL -b "$J" -c "$J" -o "$O" -w 'run now %{http_code} %{time_total}s\n' --data-urlencode "forgery_protection_token=$PT" --data-urlencode "sp_form=$F" -d do=run "$P"
echo "notice: $(grep -o 'sp-notice__title">[^<]*' "$O" | cut -d'>' -f2 | tr '\n' '|')"
sleep 20
echo "latest run after:  $(runs)"
