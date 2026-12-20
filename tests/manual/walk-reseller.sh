#!/bin/bash
# Manual check, run as root on the Plesk dev server: the reseller's read-only overview.
#   walk-reseller.sh RESELLER [OTHER_LOGIN ...]
# Shows what RESELLER sees (rows, buttons, forms), that a POST and the administrator's pages change nothing for
# them, and that every OTHER_LOGIN (a customer, the administrator) is refused the reseller page.
set -uo pipefail
R="$1"; shift
O="$(mktemp)"; trap 'rm -f "$O" /tmp/walk-reseller.jar' EXIT
B="https://127.0.0.1:8443/modules/autoinstallssl/index.php"
login() {
  rm -f /tmp/walk-reseller.jar
  L=$(plesk login "$1" 2>/dev/null | grep -o 'https://[^ ]*' | head -1 | sed 's#https://[^/]*#https://127.0.0.1:8443#')
  curl -skL -c /tmp/walk-reseller.jar -b /tmp/walk-reseller.jar -o /dev/null "$L"
}
get() { curl -sk -b /tmp/walk-reseller.jar -c /tmp/walk-reseller.jar -o "$O" -w "$1 %{http_code}\n" "${@:2}"; }
# plain text of the list rows (no pattern matching over the whole page: it is large)
rows() { python3 - "$O" <<'PY'
import re, sys
page = open(sys.argv[1], encoding='utf-8', errors='replace').read()
parts = page.split('<li class="sp-list__row">')[1:]
print('rows:', len(parts), '| forms:', page.count('<form method="post"'), '| buttons:', ', '.join(re.findall(r'class="sp-btn[^"]*"[^>]*>([^<]+)<', page)))
for part in parts[:12]:
    print(' ' + ' '.join(re.sub(r'<[^>]*>', ' ', part.split('</li>')[0]).split())[:170])
stats = re.findall(r'sp-stat__n">(\d+)</span><span class="sp-stat__l">([^<]+)<', page)
print(' numbers:', '; '.join(n + ' ' + l for n, l in stats))
PY
}
login "$R"
get "reseller $R: overview" "$B/reseller/index"; rows
get "reseller $R: needs attention" "$B/reseller/index?show=attention"; rows | head -1
get "reseller $R: asks for the logs page" "$B/reseller/index?page=logs"; rows | head -1
get "reseller $R: asks for the settings page" "$B/reseller/index?page=settings"; rows | head -1
PT=$(grep -o 'id="forgery_protection_token" content="[^"]*"' "$O" | sed 's/.*content="//;s/"//')
get "reseller $R: POST do=run" --data-urlencode "forgery_protection_token=$PT" -d do=run "$B/reseller/index"; rows | head -1
get "reseller $R: the administrator's overview" "$B/admin/index"; echo " rows there: $(grep -c 'sp-list__row' "$O")"
for U in "$@"; do
  login "$U"
  get "$U: the reseller page" "$B/reseller/index"; echo " rows there: $(grep -c 'sp-list__row' "$O")"
done
