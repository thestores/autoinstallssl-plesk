#!/bin/bash
# Manual check, run as root on the Plesk dev server: a customer's certificate list with each record's ID.
#   walk-list.sh LOGIN
set -uo pipefail
U="$1"
J="$(mktemp)"; O="$(mktemp)"; trap 'rm -f "$J" "$O"' EXIT
L=$(plesk login "$U" 2>/dev/null | grep -o 'https://[^ ]*' | head -1 | sed 's#https://[^/]*#https://127.0.0.1:8443#')
curl -skL -c "$J" -b "$J" -o /dev/null "$L"
curl -sk -b "$J" -c "$J" -o "$O" -w 'list %{http_code}\n' "https://127.0.0.1:8443/modules/autoinstallssl/index.php/index/index"
tr '\n' ' ' < "$O" | sed 's/page=view&amp;id=/\n@/g' | grep '^@' | while read -r row; do
  echo "${row:1:16} $(echo "${row:17}" | sed -e 's/<a class="sp-list__name".*//' -e 's/<[^>]*>/ /g' -e 's/^[^>]*>//' | tr -s ' ' | cut -c1-120)"
done | awk '!seen[$1]++'
