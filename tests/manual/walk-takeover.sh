#!/bin/bash
# Manual check, run as root on the Plesk dev server: one certificate page, optionally pressing one of its buttons.
#   walk-takeover.sh LOGIN RECORD [install|elsewhere|here|claim]
# "claim" is the answer after a server move ("this server looks after the certificates now"), given on the list.
# To get a certificate that was replaced somewhere else:
#   plesk bin extension --exec autoinstallssl dev-outside-reissue.php LOGIN RECORD
set -uo pipefail
U="$1"; ID="$2"; DO="${3:-}"
J="$(mktemp)"; O="$(mktemp)"; trap 'rm -f "$J" "$O"' EXIT
txt() { sed -e 's/<script[^>]*>.*<\/script>//g' -e 's/<[^>]*>/ /g' "$O" | tr -s ' \n' ' ' | grep -o '&larr; .\{0,'"${1:-500}"'\}' | head -1; }
notice() { grep -o 'sp-notice__title">[^<]*' "$O" | cut -d'>' -f2 | tr '\n' '|'; echo; }
# the form field that belongs to the button with this "do" value
field() { tr -d '\n' < "$O" | grep -o "name=\"sp_form\" value=\"[0-9a-f]\{64\}\">[^<]*<input type=\"hidden\" name=\"do\" value=\"$1\"" | grep -o '[0-9a-f]\{64\}' | head -1; }
plesk_token() { grep -o 'id="forgery_protection_token" content="[^"]*"' "$O" | sed 's/.*content="//;s/"//'; }

L=$(plesk login "$U" 2>/dev/null | grep -o 'https://[^ ]*' | head -1 | sed 's#https://[^/]*#https://127.0.0.1:8443#')
curl -skL -c "$J" -b "$J" -o /dev/null "$L"
P="https://127.0.0.1:8443/modules/autoinstallssl/index.php/index/index"

if [ "$DO" = "claim" ]; then
    curl -sk -b "$J" -c "$J" -o "$O" -w 'list %{http_code} ' "$P"; notice
    echo "list says: $(sed -e 's/<[^>]*>/ /g' "$O" | tr -s ' \n' ' ' | grep -o 'sp-notice.\{0,0\}' | head -1)$(sed -e 's/<script[^>]*>.*<\/script>//g' -e 's/<[^>]*>/ /g' "$O" | tr -s ' \n' ' ' | grep -o '[^.]*another server[^.]*\.' | head -2 | tr '\n' ' ')"
    F=$(field claim); PT=$(plesk_token)
    echo "claim button: $([ -n "$F" ] && echo yes || echo NO)"
    curl -sk -b "$J" -c "$J" -o "$O" -w 'view while moved %{http_code} ' "$P?page=view&id=$ID"; notice
    curl -sk -b "$J" -c "$J" -o "$O" -w 'claim %{http_code} ' --data-urlencode "forgery_protection_token=$PT" --data-urlencode "sp_form=$F" -d do=claim "$P"; notice
    exit 0
fi
curl -sk -b "$J" -c "$J" -o "$O" -w 'view %{http_code} ' "$P?page=view&id=$ID"; txt 320; echo
echo "status: $(grep -o 'sp-badge[^>]*>[^<]*' "$O" | cut -d'>' -f2 | head -1)"
echo "notices: $(notice)"
echo "buttons: $(grep -o 'name="do" value="[a-z]*"' "$O" | cut -d'"' -f4 | tr '\n' ' ') links: $(grep -o 'page=reissue' "$O" | sort -u | tr '\n' ' ') cards: $(grep -o 'sp-subtitle">[^<]*' "$O" | cut -d'>' -f2 | tr '\n' '|')"
if [ -n "$DO" ]; then
    PT=$(plesk_token)
    curl -sk -b "$J" -c "$J" -o "$O" -m 120 -w "$DO %{http_code} " --data-urlencode "forgery_protection_token=$PT" --data-urlencode "sp_form=$(field "$DO")" -d "do=$DO" "$P?page=view&id=$ID"; notice; txt 260; echo
    echo "status: $(grep -o 'sp-badge[^>]*>[^<]*' "$O" | cut -d'>' -f2 | head -1)"
fi
