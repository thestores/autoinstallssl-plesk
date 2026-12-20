#!/bin/bash
# Manual check, run as root on the Plesk dev server: the administrator's Logs page (calls to the certificate
# service per customer, with trace IDs).   walk-logs.sh [QUERY]   e.g. "account=c2&problems=1" or "download=1"
set -uo pipefail
Q="${1:-}"
J="$(mktemp)"; O="$(mktemp)"; H="$(mktemp)"; trap 'rm -f "$J" "$O" "$H"' EXIT
login() { L=$(plesk login "$1" 2>/dev/null | grep -o 'https://[^ ]*' | head -1 | sed 's#https://[^/]*#https://127.0.0.1:8443#'); rm -f "$J"; curl -skL -c "$J" -b "$J" -o /dev/null "$L"; }
login admin
curl -sk -b "$J" -c "$J" -D "$H" -o "$O" -w 'logs %{http_code}\n' "https://127.0.0.1:8443/modules/autoinstallssl/index.php/admin/index?page=logs${Q:+&$Q}"
if grep -qi '^content-disposition' "$H"; then
    grep -i '^content-\(type\|disposition\)' "$H" | tr -d '\r'; head -4 "$O" | cut -c1-200; echo "lines: $(wc -l < "$O")"
    exit 0
fi
echo "customers offered: $(tr -d '\n' < "$O" | grep -o '<option value="[^"]*"[^>]*>[^<]*' | sed 's/<option value="//;s/"[^>]*>/=/' | tr '\n' '|')"
echo "rows: $(grep -c 'sp-log__time' "$O")"
tr -d '\n' < "$O" | grep -o '<tr>.\{0,900\}</tr>' | sed -e 's/<[^>]*>/ /g' | tr -s ' ' | head -${ROWS:-4} | cut -c1-230
# a customer must not reach the page
login "${CUSTOMER:-t1}"
curl -sk -b "$J" -c "$J" -o "$O" -w 'as a customer: %{http_code} ' "https://127.0.0.1:8443/modules/autoinstallssl/index.php/admin/index?page=logs"; grep -c 'sp-log__time' "$O"
