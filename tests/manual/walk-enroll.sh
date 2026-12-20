#!/bin/bash
# Manual check, run as root on the Plesk dev server: adds a token and places the order through the real pages.
#   [AS=<Plesk ID of a customer, LOGIN admin: the order is placed in that customer's list>]
#   [PROOF=dns] [WILDCARD=1] [ORG=1] [MORE="alias.tld mail.example.tld"] [STOP=1] walk-enroll.sh LOGIN DOMAIN < token
# The token is never printed.
set -uo pipefail
U="$1"; DOMAIN="$2"; TOK="$(cat)"
J="$(mktemp)"; O="$(mktemp)"; trap 'rm -f "$J" "$O"' EXIT
txt() { sed -e 's/<script[^>]*>.*<\/script>//g' -e 's/<[^>]*>/ /g' "$O" | tr -s ' \n' ' ' | grep -o '&larr; .\{0,'"${1:-500}"'\}' | head -1 | sed "s/$TOK/<token>/g"; }
field() { grep -o 'name="sp_form" value="[0-9a-f]*"' "$O" | grep -o '[0-9a-f]\{64\}' | head -1; }
plesk_token() { grep -o 'id="forgery_protection_token" content="[^"]*"' "$O" | sed 's/.*content="//;s/"//'; }

L=$(plesk login "$U" 2>/dev/null | grep -o 'https://[^ ]*' | head -1 | sed 's#https://[^/]*#https://127.0.0.1:8443#')
curl -skL -c "$J" -b "$J" -o /dev/null "$L"
P="https://127.0.0.1:8443/modules/autoinstallssl/index.php/index/index${AS:+/as/$AS}"

curl -sk -b "$J" -c "$J" -o "$O" "$P?page=add"; PT=$(plesk_token)
curl -sk -b "$J" -c "$J" -o "$O" -w 'add %{http_code}\n' --data-urlencode "forgery_protection_token=$PT" --data-urlencode "sp_form=$(field)" --data-urlencode "token=$TOK" "$P?page=add"
ID=$(grep -o 'page=configure&amp;id=[0-9a-f]\{16\}' "$O" | head -1 | grep -o '[0-9a-f]\{16\}$')
[ -n "${RECORD:-}" ] && ID="$RECORD"
echo "record $ID (Continue leads to configure: $([ -n "$ID" ] && echo yes || echo NO))"
[ -z "$ID" ] && { sed -e 's/<[^>]*>/ /g' "$O" | tr -s ' \n' ' ' | grep -o 'Paste your token.\{0,300\}' | sed "s/$TOK/<token>/g"; exit 1; }

echo "== configure (form)"; curl -sk -b "$J" -c "$J" -o "$O" -w '%{http_code} ' "$P?page=configure&id=$ID"; txt 330; echo
echo "   domains offered: $(grep -o 'name="domain" value="[^"]*"' "$O" | cut -d'"' -f4 | tr '\n' ' ')"
echo "   extra names offered: $(grep -o 'name="more\[\]" value="[^"]*"' "$O" | cut -d'"' -f4 | tr '
' ' ')"
MORE_ARGS=(); for m in ${MORE:-}; do MORE_ARGS+=(--data-urlencode "more[]=$m"); done
# ORG=1: the organisation of an OV / EV order (a made-up test company)
if [ -n "${ORG:-}" ]; then MORE_ARGS+=(--data-urlencode "org_name=Test Organisation SIA" --data-urlencode "org_address=Brivibas iela 1" --data-urlencode "org_city=Riga" --data-urlencode "org_region=Riga" --data-urlencode "org_postal=LV-1010" -d org_country=LV); fi
F=$(field); PT=$(plesk_token)
echo "== configure (bad contact)"; curl -sk -b "$J" -c "$J" -o "$O" -w '%{http_code} ' --data-urlencode "forgery_protection_token=$PT" --data-urlencode "sp_form=$F" --data-urlencode "domain=$DOMAIN" -d first_name=T -d last_name=Sandbox -d email=nope -d phone=1 "$P?page=configure&id=$ID"; grep -o 'class="sp-error"[^>]*>[^<]*' "$O" | cut -d'>' -f2 | tr '\n' '|'; echo
echo "== configure (send)"; curl -sk -b "$J" -c "$J" -o "$O" -m 280 -w '%{http_code} %{time_total}s ' --data-urlencode "forgery_protection_token=$PT" --data-urlencode "sp_form=$F" --data-urlencode "domain=$DOMAIN" -d proof="${PROOF:-auto}" -d first_name=Test -d last_name=Sandbox --data-urlencode "email=test@ggssl.com" --data-urlencode "phone=+37100000000" -d key_type="${KEYTYPE:-rsa-2048}" -d wildcard="${WILDCARD:-}" "${MORE_ARGS[@]}" "$P?page=configure&id=$ID"; txt 700; echo; grep -o 'class="sp-error"[^>]*>[^<]*' "$O" | cut -d'>' -f2 | tr '
' '|'
[ -n "${STOP:-}" ] && { echo "RECORD=$ID"; exit 0; }
echo "== view again"; curl -sk -b "$J" -c "$J" -o "$O" -w '%{http_code} ' "$P?page=view&id=$ID"; txt 420; echo
echo "== proof"; grep -o 'class="sp-badge[^>]*>[^<]*' "$O" | cut -d'>' -f2 | tr '\n' '|'; echo; grep -o 'http://[^<]*pki-validation/[^<]*' "$O" | head -2
echo "== check again"; PT=$(plesk_token); curl -sk -b "$J" -c "$J" -o "$O" -w '%{http_code} ' --data-urlencode "forgery_protection_token=$PT" --data-urlencode "sp_form=$(grep -B3 'value="check"' "$O" | grep -o '[0-9a-f]\{64\}' | head -1)" -d do=check "$P?page=view&id=$ID"; grep -o 'sp-notice__title">[^<]*' "$O" | cut -d'>' -f2 | tr '\n' '|'; echo
echo "== list"; curl -sk -b "$J" -c "$J" -o "$O" -w '%{http_code} ' "$P"; sed -e 's/<[^>]*>/ /g' "$O" | tr -s ' \n' ' ' | grep -o 'Domain Status.\{0,200\}'
echo "RECORD=$ID"
