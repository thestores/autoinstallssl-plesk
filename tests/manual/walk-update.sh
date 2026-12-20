#!/bin/bash
# Manual check, run as root on the Plesk dev server: the administrator's Updates page.
#   walk-update.sh            shows the page
#   walk-update.sh check      presses "Look for a new version now"
#   walk-update.sh install    presses "Install version ..." and shows the page again after the update ran
set -uo pipefail
DO="${1:-}"
J="$(mktemp)"; O="$(mktemp)"; trap 'rm -f "$J" "$O"' EXIT
show() {
  grep -o 'sp-lead">[^<]*' "$O" | cut -d'>' -f2
  echo "titles: $(grep -o 'sp-subtitle">[^<]*' "$O" | cut -d'>' -f2 | tr '\n' '|')"
  echo "notices: $(grep -o 'sp-notice__title">[^<]*' "$O" | cut -d'>' -f2 | tr '\n' '|')"
  echo "buttons: $(grep -o 'type="submit">[^<]*' "$O" | cut -d'>' -f2 | tr '\n' '|')"
  grep -o 'Last looked: [^<]*' "$O"
  grep -A4 'Last update' "$O" | sed 's/<[^>]*>/ /g' | tr -s ' \n' ' '; echo
}
L=$(plesk login admin 2>/dev/null | grep -o 'https://[^ ]*' | head -1 | sed 's#https://[^/]*#https://127.0.0.1:8443#')
curl -skL -c "$J" -b "$J" -o /dev/null "$L"
P="https://127.0.0.1:8443/modules/autoinstallssl/index.php/admin/index?page=update"
curl -sk -b "$J" -c "$J" -o "$O" -w 'page %{http_code}\n' "$P"; show
[ -z "$DO" ] && exit 0

PT=$(grep -o 'id="forgery_protection_token" content="[^"]*"' "$O" | sed 's/.*content="//;s/"//')
F=$(grep -o "<form[^>]*>[^>]*value=\"[0-9a-f]\{64\}\"><input type=\"hidden\" name=\"do\" value=\"$DO\"" "$O" | grep -o '[0-9a-f]\{64\}' | head -1)
[ -n "$F" ] || { echo "no button for $DO on the page"; exit 1; }
curl -sk -b "$J" -c "$J" -o "$O" -w "$DO %{http_code}\n" --data-urlencode "forgery_protection_token=$PT" --data-urlencode "sp_form=$F" -d "do=$DO" "$P"; show
if [ "$DO" = install ]; then
  sleep 45
  curl -sk -b "$J" -c "$J" -o "$O" -w 'after %{http_code}\n' "$P"; show
fi
