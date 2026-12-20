#!/bin/bash
# Manual check, run as root on the Plesk dev server: what the set-up form says BEFORE an order is sent
# (CAA record, a name that points nowhere, a file that cannot be seen from outside).
#   [PROOF=auto|http|dns] walk-preflight.sh LOGIN RECORD DOMAIN
# RECORD is a certificate that is not set up yet (add the token first: STOP=1 is not needed, see walk-add.sh).
# The form is sent WITHOUT "Place the order anyway": with a warning nothing is ordered. Without any warning the
# order IS placed, so only run it when a warning is expected, or when the order may go out.
set -uo pipefail
U="$1"; ID="$2"; DOMAIN="$3"
J="$(mktemp)"; O="$(mktemp)"; trap 'rm -f "$J" "$O"' EXIT
L=$(plesk login "$U" 2>/dev/null | grep -o 'https://[^ ]*' | head -1 | sed 's#https://[^/]*#https://127.0.0.1:8443#')
curl -skL -c "$J" -b "$J" -o /dev/null "$L"
P="https://127.0.0.1:8443/modules/autoinstallssl/index.php/index/index?page=configure&id=$ID"
curl -sk -b "$J" -c "$J" -o "$O" "$P"
PT=$(grep -o 'id="forgery_protection_token" content="[^"]*"' "$O" | sed 's/.*content="//;s/"//')
F=$(grep -o 'name="sp_form" value="[0-9a-f]\{64\}"' "$O" | grep -o '[0-9a-f]\{64\}' | head -1)
[ -z "$F" ] && { echo "no set-up form for this certificate (already ordered?)"; exit 1; }
curl -sk -b "$J" -c "$J" -o "$O" -m 280 -w 'send %{http_code} %{time_total}s\n' --data-urlencode "forgery_protection_token=$PT" --data-urlencode "sp_form=$F" --data-urlencode "domain=$DOMAIN" -d proof="${PROOF:-auto}" -d first_name=Test -d last_name=Sandbox --data-urlencode "email=test@ggssl.com" --data-urlencode "phone=+37100000000" -d key_type=rsa-2048 "$P"
echo "still the form: $(grep -c 'name="anyway"' "$O")  (1 = nothing was ordered)"
tr -d '\n' < "$O" | grep -o '<div class="sp-notice[^"]*".\{0,1800\}' | head -1 | sed -e 's/<li>/\n - /g' -e 's/<[^>]*>/ /g' | tr -s ' ' | cut -c1-520
