#!/bin/bash
# Manual check, run as root on the Plesk dev server: the administrator's overview (search, pages) and the
# administrator's way into a customer's certificate list.
#   walk-as.sh LOGIN [WORD]     LOGIN = the customer whose list is opened, WORD = what the overview is searched for
set -uo pipefail
U="$1"; WORD="${2:-$1}"
B="https://127.0.0.1:8443/modules/autoinstallssl/index.php"
O="$(mktemp)"; JA="$(mktemp)"; JU="$(mktemp)"; trap 'rm -f "$O" "$JA" "$JU"' EXIT
ses() { local l; l=$(plesk login "$1" 2>/dev/null | grep -o 'https://[^ ]*' | head -1 | sed 's#https://[^/]*#https://127.0.0.1:8443#'); curl -skL -c "$2" -b "$2" -o /dev/null "$l"; }
txt() { sed -n '/id="autoinstallssl-root"/,$p' "$O" | sed -e 's/<script.*//' -e 's/<[^>]*>/ /g' | tr -s ' \n' ' ' | cut -c1-"${1:-300}"; }
ids() { grep -o 'page=view&amp;id=[0-9a-f]\{16\}' "$1" | grep -o '[0-9a-f]\{16\}$' | sort -u; }
ID=$(plesk db -Ne "select id from clients where login='$U'" 2>/dev/null | head -1)
ses admin "$JA"; ses "$U" "$JU"
echo "== overview"
for q in "" "?q=$WORD" "?show=attention&q=$WORD" "?q=zz-nothing" "?p=99"; do
  curl -sk -b "$JA" -o "$O" -w "$q -> %{http_code} " "$B/admin/index$q"
  echo "rows $(grep -c 'class="sp-list__row"' "$O"), search box $(grep -c 'name="q"' "$O"), $(sed -e 's/<[^>]*>/ /g' "$O" | tr -s ' \n' ' ' | grep -o '[0-9]* certificates\?\( &middot; page [0-9]* of [0-9]*\)\?\|Nothing found' | tail -1)"
done
curl -sk -b "$JA" -o "$O" "$B/admin/index"
echo "links to customers' lists: $(grep -o 'index/index/as/[0-9]*' "$O" | sort | uniq -c | tr -s ' \n' ' ')"
echo "== the administrator's own list"
curl -sk -b "$JA" -o "$O" "$B/index/index"; OWN="$(ids "$O")"
echo "chooser $(grep -c 'sp-ownerbar"' "$O"), customers in it $(( $(grep -c '<option' "$O") - 1 )), certificates $(echo "$OWN" | grep -c .)"
echo "== the administrator in the list of $U (Plesk ID $ID)"
curl -sk -b "$JA" -o "$O" "$B/index/index/as/$ID"; AS="$(ids "$O")"
grep -o 'You are working in the list of [^<]*' "$O" | head -1
curl -sk -b "$JU" -o "$O" "$B/index/index"; MINE="$(ids "$O")"
echo "certificates: administrator sees $(echo "$AS" | grep -c .), the customer sees $(echo "$MINE" | grep -c .), same list: $([ "$AS" = "$MINE" ] && echo yes || echo NO)"
curl -sk -b "$JA" -o "$O" "$B/index/index/as/$ID"
echo "links that stay in this list: $(grep -o 'href="[^"]*index/index[^"]*"' "$O" | grep -c "/as/$ID") of $(grep -o 'href="[^"]*index/index[^"]*"' "$O" | grep -c .)"
ONE="$(echo "$AS" | head -1)"
if [ -n "$ONE" ]; then
  curl -sk -b "$JA" -o "$O" -w "certificate page %{http_code}: " "$B/index/index/as/$ID?page=view&id=$ONE"; txt 160; echo
  echo "mail line: $(sed -e 's/<[^>]*>/ /g' "$O" | tr -s ' \n' ' ' | grep -o 'Mail (IMAP, POP3, SMTP) uses: [a-z '"'"']* &middot; Webmail uses: [a-z '"'"']*' | head -2 | tr '\n' '|')"
fi
echo "== the customer asks for the administrator's way"
curl -sk -b "$JU" -o "$O" "$B/index/index/as/1"
echo "chooser shown: $(grep -c 'sp-ownerbar"' "$O"), own list shown: $([ "$(ids "$O")" = "$MINE" ] && echo yes || echo NO)"
