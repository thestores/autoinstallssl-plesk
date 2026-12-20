#!/bin/bash
# Manual check, run as root on the Plesk dev server: the administrator's overview, its "Needs attention" filter
# and "Check this customer now".   walk-overview.sh [ACCOUNT]   e.g. c2 (the customer's key, as in the Logs filter)
set -uo pipefail
A="${1:-}"
J="$(mktemp)"; O="$(mktemp)"; trap 'rm -f "$J" "$O"' EXIT
L=$(plesk login admin 2>/dev/null | grep -o 'https://[^ ]*' | head -1 | sed 's#https://[^/]*#https://127.0.0.1:8443#')
curl -skL -c "$J" -b "$J" -o /dev/null "$L"
P="https://127.0.0.1:8443/modules/autoinstallssl/index.php/admin/index"
# plain text of the list rows and of the first notice (no pattern matching over the whole page: it is large)
text() { python3 - "$O" "$1" <<'PY'
import re, sys
page = open(sys.argv[1], encoding='utf-8', errors='replace').read()
mark = '<li class="sp-list__row">' if sys.argv[2] == 'rows' else '<div class="sp-notice'
for part in page.split(mark)[1:9]:
    part = part.split('</li>' if sys.argv[2] == 'rows' else '</div>')[0]
    part = re.sub(r'<button[^>]*>[^<]*</button>', ' ', part)
    print(' ' + ' '.join(re.sub(r'<[^>]*>', ' ', part).split())[:210])
PY
}
curl -sk -b "$J" -c "$J" -o "$O" -w 'overview %{http_code}\n' "$P"; echo "rows: $(grep -c 'sp-list__row' "$O")"; text rows
curl -sk -b "$J" -c "$J" -o "$O" -w 'needs attention %{http_code}\n' "$P?show=attention"; echo "rows: $(grep -c 'sp-list__row' "$O")"; text rows
[ -z "$A" ] && exit 0
curl -sk -b "$J" -c "$J" -o "$O" "$P"
PT=$(grep -o 'id="forgery_protection_token" content="[^"]*"' "$O" | sed 's/.*content="//;s/"//')
F=$(grep -B1 'name="do" value="check"' "$O" | grep -o '[0-9a-f]\{64\}' | head -1)
curl -sk -b "$J" -c "$J" -o "$O" -m 280 -w "check $A %{http_code} %{time_total}s\n" --data-urlencode "forgery_protection_token=$PT" --data-urlencode "sp_form=$F" -d do=check --data-urlencode "account=$A" "$P"
text notice | head -2
