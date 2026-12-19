#!/bin/bash
# Manual check, run as root on the Plesk dev server: places an order through the pages of the earlier extension
# (AutoInstall SSL 3.x), so a real 3.x order exists for "Move from 3.x". Token (54 characters) on stdin, never printed.
#   STEP=validate|install|status|reinstall [WWW=1] [MODE=TEST|LIVE] walk-3x.sh LOGIN DOMAIN < token
# install waits for the certificate like the page does; when it is cut off, run reinstall once the order is issued.
# MODE sets the mode of 3.x first (put it back afterwards).
set -uo pipefail
U="$1"; DOMAIN="$2"; G="$(cat)"
while [ $(( ${#G} % 4 )) -ne 0 ]; do G="$G="; done
TOK="$(printf %s "$G" | base64 -d 2>/dev/null)"
echo "token length ${#TOK}"
[ -n "${MODE:-}" ] && plesk db "update ModuleSettings ms join Modules m on m.id=ms.module_id set ms.value='$MODE' where m.name='autoinstallssl' and ms.name='autoInstallSSLApiMode'" >/dev/null && echo "3.x mode: $MODE"
J="$(mktemp)"; O="$(mktemp)"; trap 'rm -f "$J" "$O"' EXIT
clean() { sed "s/$(printf %s "$TOK" | sed 's/[#!\/&.*[]/\\&/g')/<token>/g"; }
L=$(plesk login "$U" 2>/dev/null | grep -o 'https://[^ ]*' | head -1 | sed 's#https://[^/]*#https://127.0.0.1:8443#')
curl -skL -c "$J" -b "$J" -o /dev/null "$L"
B="https://127.0.0.1:8443/modules/autoinstallssl/index.php/index"
curl -sk -b "$J" -c "$J" -o "$O" "$B/index"
PT=$(grep -o 'id="forgery_protection_token" content="[^"]*"' "$O" | sed 's/.*content="//;s/"//')
curl -sk -b "$J" -c "$J" -o "$O" -w 'validate %{http_code}\n' --data-urlencode "forgery_protection_token=$PT" --data-urlencode "token=$TOK" "$B/validatetoken"
if [ "${STEP:-validate}" = validate ]; then
  grep -o -i -E '<(input|select|textarea)[^>]*>' "$O" | clean | cut -c1-200
  sed -e 's/<script[^>]*>.*<\/script>//g' -e 's/<[^>]*>/ /g' "$O" | tr -s ' \n\t\r' ' ' | clean | grep -o -i -E '.{0,200}(error|not supported|invalid).{0,200}' | head -5
  exit 0
fi
if [ "${STEP}" = reinstall ] || [ "${STEP}" = status ]; then
  sed -e 's/<script[^>]*>.*<\/script>//g' -e 's/<[^>]*>/ /g' "$O" | tr -s ' \n\t\r' ' ' | clean | grep -o -i -E '(Order Status|Status)[^.]{0,160}' | head -4
  [ "${STEP}" = status ] && exit 0
  h() { grep -o -i -E "<input[^>]*name=\"$1\"[^>]*>" "$O" | head -1 | grep -o 'value="[^"]*"' | head -1 | cut -d'"' -f2; }
  curl -sk -b "$J" -c "$J" -o "$O" -m 280 -w 'reinstall %{http_code} %{time_total}s\n' --data-urlencode "forgery_protection_token=$PT" --data-urlencode "token=$TOK" --data-urlencode "producttype=$(h producttype)" --data-urlencode "productcode=$(h productcode)" --data-urlencode "vendorname=$(h vendorname)" --data-urlencode "productname=$(h productname)" -d btnreinstall=1 "$B/reinstall"
  sed -e 's/<script[^>]*>.*<\/script>//g' -e 's/<style[^>]*>.*<\/style>//g' -e 's/<[^>]*>/ /g' "$O" | tr -s ' \n\t\r' ' ' | clean | grep -o -i -E '.{0,60}(install|certificate|error|success)[^{}]{0,200}' | grep -v -i 'pumpackages\|%%' | tail -12
  exit 0
fi
PT2=$(grep -o 'id="forgery_protection_token" content="[^"]*"' "$O" | sed 's/.*content="//;s/"//'); [ -n "$PT2" ] && PT=$PT2
hid() { grep -o -i -E "<input[^>]*name=\"$1\"[^>]*>" "$O" | head -1 | grep -o 'value="[^"]*"' | head -1 | cut -d'"' -f2; }
ARGS=(--data-urlencode "forgery_protection_token=$PT" --data-urlencode "token=$TOK" --data-urlencode "domain=$DOMAIN")
for f in productcode producttype vendorname productname; do ARGS+=(--data-urlencode "$f=$(hid $f)"); done
[ -n "${WWW:-}" ] && ARGS+=(--data-urlencode "www=www.")
ARGS+=(-d adminfname=Test -d adminlname=Sandbox --data-urlencode "adminemail=test@ggssl.com" --data-urlencode "adminphone=+37100000000" -d admintitle=Mr -d techfname=Test -d techlname=Sandbox --data-urlencode "techemail=test@ggssl.com" --data-urlencode "techphone=+37100000000" -d techtitle=Mr -d country=LV -d state=Riga -d city=Riga --data-urlencode "csremail=test@ggssl.com")
for e in ${EXTRA:-}; do ARGS+=(--data-urlencode "$e"); done
curl -sk -b "$J" -c "$J" -o "$O" -m 280 -w 'install %{http_code} %{time_total}s\n' "${ARGS[@]}" "$B/installcert"
sed -e 's/<script[^>]*>.*<\/script>//g' -e 's/<style[^>]*>.*<\/style>//g' -e 's/<[^>]*>/ /g' "$O" | tr -s ' \n\t\r' ' ' | clean | tail -c 2500
