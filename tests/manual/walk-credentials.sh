#!/bin/bash
# Manual check, run as root on the Plesk dev server: the reseller API credentials on the Settings page.
#   walk-credentials.sh          shows what is saved (Partner Code and the key's last characters only)
#   walk-credentials.sh fake     saves a made-up Test pair (must come back "NOT accepted"), then removes it
# Real credentials are never typed here: the administrator enters them on the page.
set -uo pipefail
DO="${1:-}"
J="$(mktemp)"; O="$(mktemp)"; trap 'rm -f "$J" "$O"' EXIT
show() { echo "saved: $(grep -o '(saved: [^)]*)\|(none saved)' "$O" | tr '\n' ' ')"; echo "notice: $(grep -A3 'sp-notice__title' "$O" | sed 's/<[^>]*>/ /g' | tr -s ' \n' ' ')"; echo "errors: $(grep -o 'class="sp-error">[^<]*' "$O" | cut -d'>' -f2 | tr '\n' '|')"; }
post() { PT=$(grep -o 'id="forgery_protection_token" content="[^"]*"' "$O" | sed 's/.*content="//;s/"//'); F=$(grep -B1 'name="do" value="credentials"' "$O" | grep -o '[0-9a-f]\{64\}' | head -1)
  curl -sk -b "$J" -c "$J" -o "$O" -w "$1 %{http_code}\n" --data-urlencode "forgery_protection_token=$PT" --data-urlencode "sp_form=$F" -d do=credentials "${@:2}" "$P"; show; }
L=$(plesk login admin 2>/dev/null | grep -o 'https://[^ ]*' | head -1 | sed 's#https://[^/]*#https://127.0.0.1:8443#')
curl -skL -c "$J" -b "$J" -o /dev/null "$L"
P="https://127.0.0.1:8443/modules/autoinstallssl/index.php/admin/index?page=settings"
curl -sk -b "$J" -c "$J" -o "$O" -w 'settings %{http_code}\n' "$P"; show
[ "$DO" = fake ] || exit 0
post "bad characters" --data-urlencode "tss_code_sandbox=bad code!" --data-urlencode "tss_key_sandbox=madeupkey12345"
post "code without key" --data-urlencode "tss_code_sandbox=MADEUP1"
post "made-up pair" --data-urlencode "tss_code_sandbox=MADEUP1" --data-urlencode "tss_key_sandbox=madeupkey12345"
ls -la "$(dirname "$(plesk bin extension --exec autoinstallssl check.php >/dev/null 2>&1; echo /usr/local/psa/var/modules/autoinstallssl/x)")/credentials.json" 2>&1 | cut -c1-60
post "remove" -d tss_remove_sandbox=1 --data-urlencode "tss_code_sandbox=MADEUP1"
