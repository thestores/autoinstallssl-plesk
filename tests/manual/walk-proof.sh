#!/bin/bash
# Manual check, run as root on the Plesk dev server: the "prove this name another way" page of a waiting order.
#   walk-proof.sh LOGIN RECORD NAME                 shows the certificate page and the choices
#   walk-proof.sh LOGIN RECORD NAME http|dns        changes the way
#   walk-proof.sh LOGIN RECORD NAME email ADDRESS   asks for an approval e-mail to one of the offered addresses
#   walk-proof.sh LOGIN RECORD NAME resend          presses "Send the approval e-mail again"
set -uo pipefail
U="$1"; ID="$2"; NAME="$3"; DO="${4:-}"; MAIL="${5:-}"
J="$(mktemp)"; O="$(mktemp)"; trap 'rm -f "$J" "$O"' EXIT
txt() { sed -e 's/<script[^>]*>.*<\/script>//g' -e 's/<[^>]*>/ /g' "$O" | tr -s ' \n' ' ' | grep -o '&larr; .\{0,'"${1:-500}"'\}' | head -1; }
notice() { tr -d '\n' < "$O" | grep -o 'sp-notice__title">[^<]*</[a-z0-9]*>[^<]*<[^>]*>[^<]*' | sed -e 's/<[^>]*>/ /g' -e 's/sp-notice__title">//' | tr -s ' ' | tr '\n' '|'; echo; }
plesk_token() { grep -o 'id="forgery_protection_token" content="[^"]*"' "$O" | sed 's/.*content="//;s/"//'; }
form() { tr -d '\n' < "$O" | grep -o "name=\"sp_form\" value=\"[0-9a-f]\{64\}\">[^<]*<input type=\"hidden\" name=\"do\" value=\"$1\"" | grep -o '[0-9a-f]\{64\}' | head -1; }
names() { echo "names: $(tr -d '\n' < "$O" | grep -o 'sp-badge[^>]*>[^<]*' | cut -d'>' -f2 | tr '\n' '|')"; echo "buttons: $(grep -o 'name="do" value="[a-z]*"' "$O" | cut -d'"' -f4 | tr '\n' ' ') another way: $(grep -c 'page=proof' "$O")"; }

L=$(plesk login "$U" 2>/dev/null | grep -o 'https://[^ ]*' | head -1 | sed 's#https://[^/]*#https://127.0.0.1:8443#')
curl -skL -c "$J" -b "$J" -o /dev/null "$L"
P="https://127.0.0.1:8443/modules/autoinstallssl/index.php/index/index"
V="$P?page=view&id=$ID"
Q="$P?page=proof&id=$ID&name=$NAME"

curl -sk -b "$J" -c "$J" -o "$O" -m 120 -w 'view %{http_code} ' "$V"; txt 600; echo; names

if [ "$DO" = "resend" ]; then
    PT=$(plesk_token); F=$(form resend)
    echo "resend button: $([ -n "$F" ] && echo yes || echo NO)"
    curl -sk -b "$J" -c "$J" -o "$O" -m 120 -w 'resend %{http_code} ' --data-urlencode "forgery_protection_token=$PT" --data-urlencode "sp_form=$F" -d do=resend "$V"; notice
    exit 0
fi

curl -sk -b "$J" -c "$J" -o "$O" -m 120 -w 'proof page %{http_code} ' "$Q"; txt 700; echo
echo "ways: $(grep -o 'name="method" value="[a-z]*"[^>]*' "$O" | sed 's/name="method" value=//' | tr '\n' ' ')"
echo "addresses: $(grep -o '<option value="[^"]*"' "$O" | cut -d'"' -f2 | tr '\n' ' ')"
[ -z "$DO" ] && exit 0

PT=$(plesk_token); F=$(grep -o 'name="sp_form" value="[0-9a-f]\{64\}"' "$O" | grep -o '[0-9a-f]\{64\}' | head -1)
[ "$DO" = "email" ] && [ -z "$MAIL" ] && MAIL=$(grep -o '<option value="[^"]*"' "$O" | cut -d'"' -f2 | head -1)
curl -sk -b "$J" -c "$J" -o "$O" -m 180 -w "$DO %{http_code} %{time_total}s " --data-urlencode "forgery_protection_token=$PT" --data-urlencode "sp_form=$F" -d "method=$DO" --data-urlencode "email=$MAIL" "$Q"; notice
txt 700; echo; names
