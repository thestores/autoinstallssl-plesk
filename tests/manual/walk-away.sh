#!/bin/bash
# Manual check, run as root on the Plesk dev server: a certificate whose website uses another certificate now.
#   walk-away.sh LOGIN RECORD [back]
# Shows what the certificate page says; with "back" it presses "Put this certificate back" and shows the result.
set -uo pipefail
U="$1"; ID="$2"; DO="${3:-}"
J="$(mktemp)"; O="$(mktemp)"; trap 'rm -f "$J" "$O"' EXIT

L=$(plesk login "$U" 2>/dev/null | grep -o 'https://[^ ]*' | head -1 | sed 's#https://[^/]*#https://127.0.0.1:8443#')
curl -skL -c "$J" -b "$J" -o /dev/null "$L"
P="https://127.0.0.1:8443/modules/autoinstallssl/index.php/index/index"
text() { sed -e 's/<[^>]*>/ /g' "$1" | tr -s ' \n' ' '; }
say() {
  echo "status: $(grep -o 'sp-badge[^>]*>[^<]*' "$O" | cut -d'>' -f2 | head -1)"
  echo "notices: $(grep -o 'sp-notice__title">[^<]*' "$O" | cut -d'>' -f2 | tr '\n' '|')"
  echo "card: $(text "$O" | grep -o 'Another certificate is in use.\{0,420\}' | head -1)"
  echo "installed on: $(text "$O" | grep -o 'Installed on [^ ]*' | head -1)"
}

curl -sk -b "$J" -c "$J" -o "$O" "$P?page=view&id=$ID"
PT=$(grep -o 'id="forgery_protection_token" content="[^"]*"' "$O" | sed 's/.*content="//;s/"//')
say
[ "$DO" = back ] || exit 0

F=$(grep -o '<form[^>]*>.\{0,400\}value="takeback"' "$O" | grep -o 'name="sp_form" value="[0-9a-f]*"' | grep -o '[0-9a-f]\{64\}' | head -1)
echo "button found: $([ -n "$F" ] && echo yes || echo NO)"
[ -z "$F" ] && exit 1
# a link (GET) must change nothing
curl -sk -b "$J" -c "$J" -o "$O" "$P?page=view&id=$ID&do=takeback"
echo "plain link: $(grep -c 'Another certificate is in use' "$O") card still there"
curl -sk -b "$J" -c "$J" -o "$O" --data-urlencode "forgery_protection_token=$PT" --data-urlencode "sp_form=$F" -d do=takeback "$P?page=view&id=$ID"
say
