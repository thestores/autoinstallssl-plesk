#!/bin/bash
# Manual check, run as root on the Plesk dev server: the "HTTPS for visitors" card on a certificate's page.
#   walk-https.sh LOGIN RECORD [DOMAIN redirect|hsts on|off]
set -uo pipefail
U="$1"; ID="$2"; D="${3:-}"; WHAT="${4:-redirect}"; TO="${5:-off}"
J="$(mktemp)"; O="$(mktemp)"; trap 'rm -f "$J" "$O"' EXIT
L=$(plesk login "$U" 2>/dev/null | grep -o 'https://[^ ]*' | head -1 | sed 's#https://[^/]*#https://127.0.0.1:8443#')
curl -skL -c "$J" -b "$J" -o /dev/null "$L"
P="https://127.0.0.1:8443/modules/autoinstallssl/index.php/index/index?page=view&id=$ID"
card() { python3 - "$O" <<'PY'
import re, sys
page = open(sys.argv[1], encoding='utf-8', errors='replace').read()
for mark, end, n in (('<div class="sp-notice', '</div>', 2), ('<div class="sp-row sp-https__site">', '<div class="sp-row sp-https__buttons">', 9)):
    for part in page.split(mark)[1:1 + n]:
        print(' ' + ' '.join(re.sub(r'<[^>]*>', ' ', part.split(end)[0]).split())[:230])
print(' buttons: ' + ' | '.join(re.findall(r'<button class="sp-btn[^"]*" type="submit">([^<]*)</button>', page.split('id="sp-https"')[1] if 'id="sp-https"' in page else '')))
PY
}
curl -sk -b "$J" -c "$J" -o "$O" -w 'view %{http_code}\n' "$P"; echo "card: $(grep -c 'id="sp-https"' "$O")"; card
[ -z "$D" ] && exit 0
SITE=$(plesk db -Ne "select id from domains where name='$D'")
PT=$(grep -o 'id="forgery_protection_token" content="[^"]*"' "$O" | sed 's/.*content="//;s/"//')
F=$(grep -o 'name="sp_form" value="[0-9a-f]\{64\}"><input type="hidden" name="do" value="https"' "$O" | grep -o '[0-9a-f]\{64\}' | head -1)
curl -sk -b "$J" -c "$J" -o "$O" -m 120 -w "set $WHAT $TO on $D: %{http_code} %{time_total}s\n" --data-urlencode "forgery_protection_token=$PT" --data-urlencode "sp_form=$F" -d do=https -d "site=$SITE" -d "what=$WHAT" -d "to=$TO" "$P"
card
plesk bin site --info "$D" | grep -i 'redirect'
plesk db -Ne "select param,val from dom_param where dom_id=$SITE and param like 'ext-sslit-hsts%'"
