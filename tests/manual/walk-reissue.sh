#!/bin/bash
# Manual check, run as root on the Plesk dev server: "Replace now" on an installed certificate through the real pages.
#   [MORE="alias.tld mail.example.tld"] [STOP=1] walk-reissue.sh LOGIN RECORD
# MORE = the extra names the new certificate should carry (as ticked on the page); STOP=1 only shows the page.
set -uo pipefail
U="$1"; ID="$2"
J="$(mktemp)"; O="$(mktemp)"; trap 'rm -f "$J" "$O"' EXIT
txt() { sed -e 's/<script[^>]*>.*<\/script>//g' -e 's/<[^>]*>/ /g' "$O" | tr -s ' \n' ' ' | grep -o '&larr; .\{0,'"${1:-500}"'\}' | head -1; }
field() { grep -o 'name="sp_form" value="[0-9a-f]*"' "$O" | grep -o '[0-9a-f]\{64\}' | head -1; }
notice() { grep -o 'sp-notice__title">[^<]*' "$O" | cut -d'>' -f2 | tr '\n' '|'; echo; }

L=$(plesk login "$U" 2>/dev/null | grep -o 'https://[^ ]*' | head -1 | sed 's#https://[^/]*#https://127.0.0.1:8443#')
curl -skL -c "$J" -b "$J" -o /dev/null "$L"
P="https://127.0.0.1:8443/modules/autoinstallssl/index.php/index/index"

echo "== view"; curl -sk -b "$J" -c "$J" -o "$O" -w '%{http_code} ' "$P?page=view&id=$ID"
PT=$(grep -o 'id="forgery_protection_token" content="[^"]*"' "$O" | sed 's/.*content="//;s/"//')
echo "status: $(grep -o 'sp-badge[^>]*>[^<]*' "$O" | cut -d'>' -f2 | head -1) | offers replace: $(grep -c 'page=reissue' "$O") | auto: $(sed -e 's/<[^>]*>/ /g' "$O" | tr -s ' \n' ' ' | grep -o 'Replaced automatically [A-Za-z0-9 ,:]\{0,40\}')"
echo "== confirmation page"; curl -sk -b "$J" -c "$J" -o "$O" -w '%{http_code} ' "$P?page=reissue&id=$ID"; txt 900; echo
echo "   extra names offered: $(grep -o 'name="more\[\]" value="[^"]*"[^>]*' "$O" | sed 's/name="more\[\]" value="//;s/"//' | tr '\n' ' ')"
[ -n "${STOP:-}" ] && exit 0
F=$(field)
MORE_ARGS=(); for m in ${MORE:-}; do MORE_ARGS+=(--data-urlencode "more[]=$m"); done
[ -n "${MORE+x}" ] && MORE_ARGS+=(-d names_shown=1)
echo "== send without the tick"; curl -sk -b "$J" -c "$J" -o "$O" -w '%{http_code} ' --data-urlencode "forgery_protection_token=$PT" --data-urlencode "sp_form=$F" "${MORE_ARGS[@]}" "$P?page=reissue&id=$ID"; notice
F2=$(field); [ -n "$F2" ] && F="$F2"
echo "== send with the tick"; curl -sk -b "$J" -c "$J" -o "$O" -m 280 -w '%{http_code} %{time_total}s ' --data-urlencode "forgery_protection_token=$PT" --data-urlencode "sp_form=$F" -d confirm=1 "${MORE_ARGS[@]}" "$P?page=reissue&id=$ID"; notice; txt 400; echo
grep -o 'class="sp-error"[^>]*>[^<]*' "$O" | cut -d'>' -f2 | tr '\n' '|'; echo
echo "== send again"; curl -sk -b "$J" -c "$J" -o "$O" -w '%{http_code} ' --data-urlencode "forgery_protection_token=$PT" --data-urlencode "sp_form=$F" -d confirm=1 "$P?page=reissue&id=$ID"; notice
