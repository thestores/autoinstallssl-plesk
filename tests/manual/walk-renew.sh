#!/bin/bash
# Manual check, run as root on the Plesk dev server: renews an installed certificate with a new token through the pages.
#   walk-renew.sh LOGIN OLD_RECORD < new-token        (no token on stdin: only shows the old certificate's page)
# The token is never printed.
set -uo pipefail
U="$1"; OLD="$2"; TOK="$(cat)"
J="$(mktemp)"; O="$(mktemp)"; trap 'rm -f "$J" "$O"' EXIT
txt() { sed -e 's/<script[^>]*>.*<\/script>//g' -e 's/<[^>]*>/ /g' "$O" | tr -s ' \n' ' ' | grep -o '&larr; .\{0,'"${1:-500}"'\}' | head -1 | sed "s/${TOK:-no-token}/<token>/g"; }
notice() { grep -o 'sp-notice__title">[^<]*' "$O" | cut -d'>' -f2 | tr '\n' '|'; echo; }
field() { grep -o 'name="sp_form" value="[0-9a-f]*"' "$O" | grep -o '[0-9a-f]\{64\}' | head -1; }

L=$(plesk login "$U" 2>/dev/null | grep -o 'https://[^ ]*' | head -1 | sed 's#https://[^/]*#https://127.0.0.1:8443#')
curl -skL -c "$J" -b "$J" -o /dev/null "$L"
P="https://127.0.0.1:8443/modules/autoinstallssl/index.php/index/index"

echo "== old certificate"; curl -sk -b "$J" -c "$J" -o "$O" -w '%{http_code} ' "$P?page=view&id=$OLD"; txt 200; echo; echo -n "   notices: "; notice
PT=$(grep -o 'id="forgery_protection_token" content="[^"]*"' "$O" | sed 's/.*content="//;s/"//')
echo "   order ends: $(sed -e 's/<[^>]*>/ /g' "$O" | tr -s ' \n' ' ' | grep -o 'Order ends [0-9A-Za-z ]\{0,14\}' | head -1) | renew links: $(grep -c 'page=renew' "$O")"
echo "== list"; curl -sk -b "$J" -c "$J" -o "$O" -w '%{http_code} ' "$P"; echo "badges: $(grep -o 'sp-badge[^>]*>[^<]*' "$O" | cut -d'>' -f2 | tr '\n' '|')"
[ -z "$TOK" ] && exit 0

echo "== renew (form)"; curl -sk -b "$J" -c "$J" -o "$O" -w '%{http_code} ' "$P?page=renew&id=$OLD"; txt 260; echo
echo "   provider link: $(grep -o 'href="https://[^"]*" target="_blank"' "$O" | head -1)"
echo "== renew (new token)"; curl -sk -b "$J" -c "$J" -o "$O" -w '%{http_code} ' --data-urlencode "forgery_protection_token=$PT" --data-urlencode "sp_form=$(field)" --data-urlencode "token=$TOK" "$P?page=renew&id=$OLD"; txt 300; echo; echo -n "   notices: "; notice
NEW=$(grep -o 'page=configure&amp;id=[0-9a-f]\{16\}' "$O" | head -1 | grep -o '[0-9a-f]\{16\}$')
DOMAIN=$(grep -o 'name="domain" value="[^"]*" checked' "$O" | cut -d'"' -f4)
KEY=$(grep -o 'option value="[^"]*" selected' "$O" | cut -d'"' -f2 | head -1)
echo "   new record: $NEW | domain chosen: $DOMAIN | key: $KEY | first name: $(grep -o 'name="first_name"[^>]*' "$O" | grep -o 'value="[^"]*"')"
[ -z "$NEW" ] && exit 1
echo "== configure (send)"; curl -sk -b "$J" -c "$J" -o "$O" -m 280 -w '%{http_code} %{time_total}s ' --data-urlencode "forgery_protection_token=$PT" --data-urlencode "sp_form=$(field)" --data-urlencode "domain=$DOMAIN" -d proof=auto -d first_name=Test -d last_name=Sandbox --data-urlencode "email=test@ggssl.com" --data-urlencode "phone=+37100000000" -d key_type="${KEY:-rsa-2048}" "$P?page=configure&id=$NEW"; txt 300; echo; echo -n "   notices: "; notice
echo "== old certificate again"; curl -sk -b "$J" -c "$J" -o "$O" -w '%{http_code} ' "$P?page=view&id=$OLD"; txt 160; echo; echo -n "   notices: "; notice
echo "NEW=$NEW"
