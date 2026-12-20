#!/bin/bash
# Manual check, run as root on the Plesk dev server: the administrator's "Move from 3.x" page.
#   walk-migrate.sh            shows the page
#   walk-migrate.sh move ROW   presses "Move this order" of one row
#   walk-migrate.sh all        presses "Move all that are ready"
# Rows for a server without a working 3.x: plesk bin extension --exec autoinstallssl dev-make-3x-row.php LOGIN RECORD
set -uo pipefail
DO="${1:-}"; ROW="${2:-}"
J="$(mktemp)"; O="$(mktemp)"; trap 'rm -f "$J" "$O"' EXIT
show() {
  echo "notices: $(grep -o 'sp-notice__title">[^<]*' "$O" | cut -d'>' -f2 | tr '\n' '|')"
  echo "notice text: $(grep -A2 'sp-notice__title' "$O" | sed 's/<[^>]*>/ /g' | tr -s ' \n' ' ' | cut -c1-400)"
  echo "summary: $(grep -o '[0-9]* orders: [^<]*' "$O")"
  tr -d '\n' < "$O" | grep -o '<li class="sp-list__row">.*</ul>' | sed 's/<li class="sp-list__row">/\n/g' | sed -e 's/<form.*<\/form>/ [button]/' -e 's/<[^>]*>/ /g' | tr -s ' ' | sed '/^ *$/d' | cut -c1-330
  echo "tokens on page: $(grep -c '#!' "$O")"
}
L=$(plesk login admin 2>/dev/null | grep -o 'https://[^ ]*' | head -1 | sed 's#https://[^/]*#https://127.0.0.1:8443#')
curl -skL -c "$J" -b "$J" -o /dev/null "$L"
B="https://127.0.0.1:8443/modules/autoinstallssl/index.php/admin/index"
curl -sk -b "$J" -c "$J" -o "$O" "$B"; echo "overview button: $(grep -c 'page=migrate' "$O")"
P="$B?page=migrate"
curl -sk -b "$J" -c "$J" -o "$O" -w 'page %{http_code}\n' "$P"
[ -z "$DO" ] && { show; exit 0; }
PT=$(grep -o 'id="forgery_protection_token" content="[^"]*"' "$O" | sed 's/.*content="//;s/"//')
if [ "$DO" = all ]; then
  F=$(tr -d '\n' < "$O" | grep -o 'value="[0-9a-f]\{64\}">[^<]*<input type="hidden" name="do" value="all"' | grep -o '[0-9a-f]\{64\}' | head -1)
  curl -sk -b "$J" -c "$J" -o "$O" -m 280 -w 'all %{http_code} %{time_total}s\n' --data-urlencode "forgery_protection_token=$PT" --data-urlencode "sp_form=$F" -d do=all "$P"
else
  F=$(tr -d '\n' < "$O" | grep -o 'value="[0-9a-f]\{64\}">[^<]*<input type="hidden" name="do" value="move">[^<]*<input type="hidden" name="row" value="'"$ROW"'"' | grep -o '[0-9a-f]\{64\}' | head -1)
  curl -sk -b "$J" -c "$J" -o "$O" -m 280 -w 'move %{http_code} %{time_total}s\n' --data-urlencode "forgery_protection_token=$PT" --data-urlencode "sp_form=${F:-none}" -d do=move -d "row=$ROW" "$P"
fi
show
