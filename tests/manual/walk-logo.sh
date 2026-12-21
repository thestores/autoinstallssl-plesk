#!/bin/bash
# Manual check, run as root on the Plesk dev server: the logo on the administrator's settings page.
#   walk-logo.sh FILE        uploads the picture (everything else on the page is sent back as it is)
#   walk-logo.sh remove      takes the logo away
#   walk-logo.sh             only shows whether a logo is set, and what a customer's page shows
# A test picture: python3 -c "import zlib,struct,sys;w,h=300,60;r=b''.join(b'\0'+bytes([30,100,220])*w for _ in range(h));c=lambda t,d:struct.pack('>I',len(d))+t+d+struct.pack('>I',zlib.crc32(t+d));sys.stdout.buffer.write(b'\x89PNG\r\n\x1a\n'+c(b'IHDR',struct.pack('>IIBBBBB',w,h,8,2,0,0,0))+c(b'IDAT',zlib.compress(r))+c(b'IEND',b''))" > /tmp/logo.png
set -uo pipefail
WHAT="${1:-}"
J="$(mktemp)"; O="$(mktemp)"; trap 'rm -f "$J" "$O"' EXIT
val() { grep -o "name=\"$1\"[^>]*value=\"[^\"]*\"" "$O" | head -1 | sed 's/.*value="//;s/"$//'; }
on() { grep -o "name=\"$1\" value=\"[^\"]*\"[^>]*" "$O" | grep -q checked && grep -o "name=\"$1\" value=\"[^\"]*\"" "$O" | head -1 | cut -d'"' -f4; }
show() { echo "logo on the settings page: $(grep -c 'sp-logo-now' "$O")  $(grep -o 'sp-logo-now"><img src="data:[a-z/]*' "$O" | sed 's/.*data://')"; grep -o 'sp-notice__title">[^<]*' "$O" | cut -d'>' -f2 | tr '\n' '|'; grep -o 'class="sp-error">[^<]*' "$O" | cut -d'>' -f2 | tr '\n' '|'; echo; }
login() { L=$(plesk login "$1" 2>/dev/null | grep -o 'https://[^ ]*' | head -1 | sed 's#https://[^/]*#https://127.0.0.1:8443#'); rm -f "$J"; curl -skL -c "$J" -b "$J" -o /dev/null "$L"; }

login admin
P="https://127.0.0.1:8443/modules/autoinstallssl/index.php/admin/index?page=settings"
curl -sk -b "$J" -c "$J" -o "$O" -w 'settings %{http_code} ' "$P"; show
if [ -n "$WHAT" ]; then
    PT=$(grep -o 'id="forgery_protection_token" content="[^"]*"' "$O" | sed 's/.*content="//;s/"//')
    F=$(grep -o 'name="sp_form" value="[0-9a-f]\{64\}"' "$O" | grep -o '[0-9a-f]\{64\}' | tail -1)   # the settings form is the second one on the page
    ARGS=(--form-string "forgery_protection_token=$PT" --form-string "sp_form=$F" --form-string alerts_shown=1 --form-string updates_shown=1)
    for f in brand_name accent_colour support_url renewal_url alert_copy dns_email_hours wildcard_dns_email_minutes; do ARGS+=(--form-string "$f=$(val $f)"); done
    [ -n "$(on alerts)" ] && ARGS+=(--form-string alerts=on)
    [ -n "$(on environment)" ] && ARGS+=(--form-string environment=sandbox)
    if [ "$WHAT" = "remove" ]; then ARGS+=(--form-string logo_remove=1); else ARGS+=(-F "logo=@$WHAT"); fi
    curl -sk -b "$J" -c "$J" -o "$O" -w 'save %{http_code} ' "${ARGS[@]}" "$P"; show
fi
ls -la /usr/local/psa/var/modules/autoinstallssl/ | grep -c 'logo-' | sed 's/^/logo files kept: /'
login "${CUSTOMER:-t1}"
curl -sk -b "$J" -c "$J" -o "$O" "https://127.0.0.1:8443/modules/autoinstallssl/index.php/index/index"
echo "customer page: $(grep -o 'class="sp-brand"><[a-z]* [a-z]*="data:[a-z/]*\|class="sp-brand"><span>[^<]*' "$O" | head -1)"
