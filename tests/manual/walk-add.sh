#!/bin/bash
# Manual check, run as root on the Plesk dev server: adds a token of an order that already has its certificate
# (the new owner of a moved domain, or the same person under another account) and shows what the pages say.
#   walk-add.sh LOGIN < token
# The token is never printed. Nothing is sent to the certificate authority.
set -uo pipefail
U="$1"; TOK="$(cat)"
J="$(mktemp)"; O="$(mktemp)"; trap 'rm -f "$J" "$O"' EXIT
text() { sed -e 's/<script[^>]*>.*<\/script>//g' -e 's/<[^>]*>/ /g' "$O" | tr -s ' \n' ' ' | sed "s/$TOK/<token>/g"; }
plesk_token() { grep -o 'id="forgery_protection_token" content="[^"]*"' "$O" | sed 's/.*content="//;s/"//'; }

L=$(plesk login "$U" 2>/dev/null | grep -o 'https://[^ ]*' | head -1 | sed 's#https://[^/]*#https://127.0.0.1:8443#')
curl -skL -c "$J" -b "$J" -o /dev/null "$L"
P="https://127.0.0.1:8443/modules/autoinstallssl/index.php/index/index"

curl -sk -b "$J" -c "$J" -o "$O" "$P?page=add"; PT=$(plesk_token)
F=$(grep -o 'name="sp_form" value="[0-9a-f]*"' "$O" | grep -o '[0-9a-f]\{64\}' | head -1)
curl -skL -b "$J" -c "$J" -o "$O" -w 'add %{http_code}\n' --data-urlencode "forgery_protection_token=$PT" --data-urlencode "sp_form=$F" --data-urlencode "token=$TOK" "$P?page=add"
ID=$(grep -o 'id=[0-9a-f]\{16\}' "$O" | head -1 | cut -d= -f2)
echo "record: ${ID:-none}"
echo "after add: $(text | grep -o '&larr; .\{0,500\}' | head -1)"
[ -z "$ID" ] && exit 1
curl -sk -b "$J" -c "$J" -o "$O" "$P?page=view&id=$ID"
echo "status: $(grep -o 'sp-badge[^>]*>[^<]*' "$O" | cut -d'>' -f2 | head -1)"
echo "notices: $(grep -o 'sp-notice__title">[^<]*' "$O" | cut -d'>' -f2 | tr '\n' '|')"
echo "view: $(text | grep -o '&larr; .\{0,600\}' | head -1)"
echo "RECORD=$ID"
