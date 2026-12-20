#!/bin/bash
# Manual check, run as root on the Plesk dev server: one Plesk user (the stranger) tries every page and button
# of the extension on another user's certificates, through real sessions, and somebody who is not signed in
# tries the same addresses. Nothing may be shown or changed.
#   walk-stranger.sh VICTIM STRANGER
# The deeper check of the code below the pages is dev-stranger.php (run that one too).
# Prints one line per check and ends with "N checks, M failed".
set -uo pipefail
V="$1"; S="$2"
JV="$(mktemp)"; JS="$(mktemp)"; O="$(mktemp)"; B="$(mktemp)"; trap 'rm -f "$JV" "$JS" "$O" "$B"' EXIT
H="https://127.0.0.1:8443"
P="$H/modules/autoinstallssl/index.php/index/index"
A="$H/modules/autoinstallssl/index.php/admin/index"
R="$H/modules/autoinstallssl/index.php/reseller/index"
N=0; F=0
ok() { N=$((N+1)); if [ "$1" = 1 ]; then echo "ok   $2"; else F=$((F+1)); echo "FAIL $2"; fi; }
login() { local l; l=$(plesk login "$1" 2>/dev/null | grep -o 'https://[^ ]*' | head -1 | sed "s#https://[^/]*#$H#"); curl -skL -c "$2" -b "$2" -o /dev/null "$l"; }
text() { sed -e 's/<script[^>]*>.*<\/script>//g' -e 's/<[^>]*>/ /g' "$1" | tr -s ' \n' ' '; }
ids() { tr '\n' ' ' < "$1" | sed 's/page=view&amp;id=/\n@/g' | grep '^@' | cut -c2-17 | grep -E '^[0-9a-f]{16}$' | sort -u; }
names() { grep -o 'sp-list__name[^>]*>[^<]*' "$1" | cut -d'>' -f2 | grep -o '[a-z0-9*.-]*\.[a-z]\{2,\}' | sort -u; }
plesk_token() { grep -o 'id="forgery_protection_token" content="[^"]*"' "$1" | sed 's/.*content="//;s/"//'; }

login "$V" "$JV"; login "$S" "$JS"
curl -sk -b "$JV" -c "$JV" -o "$B" "$P"
VIDS="$(ids "$B")"; VNAMES="$(names "$B")"
rows() { tr '\n' ' ' < "$1" | sed 's/page=view&amp;id=/\n@/g' | grep '^@' | sed -e 's/<a class="sp-list__name".*//' -e 's/<[^>]*>/ /g' | tr -s ' ' | cut -c1-140 | sort -u; }
VLIST="$(rows "$B" | md5sum | cut -c1-32)"
# the newest entries of the activity page, the regular reads of a waiting order left out (the page shows a
# limited number of entries, so counting them does not work)
# Compared as a set: an entry that is there afterwards and was not there before is new. Old entries that
# leave the page because the victim's own reads filled it do not count.
acts() { tr '\n' ' ' < "$1" | sed 's/sp-log__time/\n@/g' | grep '^@' | grep -v 'Checked the order\|white-space' | sed -e 's/<[^>]*>/ /g' | tr -s ' ' | cut -c1-160 | sort -u; }
curl -sk -b "$JV" -c "$JV" -o "$O" "$P?page=activity"; VACT="$(acts "$O")"
curl -sk -b "$JS" -c "$JS" -o "$O" "$P"
SIDS="$(ids "$O")"; SNAMES="$(names "$O")"; PT="$(plesk_token "$O")"
SFORM="$(grep -o 'name="sp_form" value="[0-9a-f]\{64\}"' "$O" | grep -o '[0-9a-f]\{64\}' | head -1)"
# what only the victim has: IDs and names that the stranger's own list does not show
IDS="$(comm -23 <(echo "$VIDS") <(echo "$SIDS") | head -6)"
# (a name the stranger's own pages show, such as an order kept after its domain changed owner, is no secret)
SECRET="$(for n in $VNAMES; do grep -qiF "$n" "$O" || echo "$n"; done)"
echo "victim $V: $(echo "$VIDS" | grep -c .) certificates, $(echo "$SECRET" | grep -c .) names only the victim has; stranger $S: $(echo "$SIDS" | grep -c .) certificates"
[ -n "$IDS" ] || { echo "the victim has no certificate the stranger does not also have: nothing to test"; exit 2; }
[ -n "$PT" ] || { echo "the stranger cannot open the pages at all (no hosting plan with the extension?)"; }

# does the page in $O give anything of the victim away
leak() {
  local n; for n in $SECRET; do grep -qiF "$n" "$O" && { echo "shows $n"; return; }; done
  grep -q 'PRIVATE KEY\|BEGIN CERTIFICATE' "$O" && { echo "shows key or certificate text"; return; }
  echo ""
}

for ID in $IDS; do
  BAD=""
  for PAGE in view configure reissue renew download activity; do
    C=$(curl -sk -b "$JS" -c "$JS" -o "$O" -w '%{http_code}' "$P?page=$PAGE&id=$ID"); L="$(leak)"; [ -z "$L" ] || BAD="$BAD GET $PAGE $L;"
    grep -q "page=view&amp;id=$ID\|name=\"do\" value=\"\(check\|install\|remove\|redirect\)\"" "$O" && BAD="$BAD GET $PAGE offers a button for it;"
  done
  for NAME in $(echo "$SECRET" | head -2); do
    curl -sk -b "$JS" -c "$JS" -o "$O" "$P?page=proof&id=$ID&name=$NAME"; L="$(leak)"
    grep -q 'name="method"' "$O" && BAD="$BAD GET proof for $NAME offers the ways;"
  done
  ONE="$(echo "$SECRET" | head -1)"
  for DO in check resend install elsewhere here redirect remove takeback https; do
    for TOKEN in "" "$SFORM"; do
      curl -sk -b "$JS" -c "$JS" -o "$O" -m 60 --data-urlencode "forgery_protection_token=$PT" --data-urlencode "sp_form=$TOKEN" -d "do=$DO" -d "to=on" -d "what=redirect" --data-urlencode "site=$ONE" "$P?page=view&id=$ID"
      L="$(leak)"; [ -z "$L" ] || BAD="$BAD POST $DO $L;"
    done
  done
  for PAGE in configure reissue renew download; do
    curl -sk -b "$JS" -c "$JS" -o "$O" -m 60 --data-urlencode "forgery_protection_token=$PT" --data-urlencode "sp_form=$SFORM" --data-urlencode "domain=$ONE" -d proof=auto -d confirm=1 -d format=pem -d first_name=S -d last_name=T --data-urlencode "email=s@example.com" --data-urlencode "phone=+37100000000" "$P?page=$PAGE&id=$ID"
    L="$(leak)"; [ -z "$L" ] || BAD="$BAD POST $PAGE $L;"
    head -c 200 "$O" | grep -q 'BEGIN\|^PK' && BAD="$BAD POST $PAGE sent a file;"
  done
  for WAY in http dns email; do
    curl -sk -b "$JS" -c "$JS" -o "$O" -m 60 --data-urlencode "forgery_protection_token=$PT" --data-urlencode "sp_form=$SFORM" -d "method=$WAY" --data-urlencode "email=admin@$ONE" "$P?page=proof&id=$ID&name=$ONE"
    # the address of the request carries $ONE and Plesk's frame repeats the address: taken out before looking
    [ -z "$ONE" ] || sed -i "s/$(printf '%s' "$ONE" | sed 's/[.*]/\\&/g')//g" "$O"
    L="$(leak)"; [ -z "$L" ] || BAD="$BAD POST proof $WAY $L;"
    grep -q 'Changed\|approval e-mail goes' "$O" && BAD="$BAD POST proof $WAY was accepted;"
  done
  ok "$([ -z "$BAD" ] && echo 1 || echo 0)" "certificate $ID of $V: every page and button gives the stranger nothing${BAD:+ ->$BAD}"
done

# the stranger's own order form with a name of the victim
ONE="$(echo "$SECRET" | head -1)"
if [ -n "$ONE" ]; then
  NEW="$(for I in $SIDS; do curl -sk -b "$JS" -c "$JS" -o "$O" "$P?page=configure&id=$I"; grep -q 'name="domain"' "$O" && { echo "$I"; break; }; done)"
  if [ -n "$NEW" ]; then
    FORM="$(grep -o 'name="sp_form" value="[0-9a-f]\{64\}"' "$O" | grep -o '[0-9a-f]\{64\}' | head -1)"; PT2="$(plesk_token "$O")"
    ok "$(grep -q "value=\"$ONE\"" "$O" && echo 0 || echo 1)" "order form of $S does not offer $ONE"
    curl -sk -b "$JS" -c "$JS" -o "$O" -m 60 --data-urlencode "forgery_protection_token=$PT2" --data-urlencode "sp_form=$FORM" --data-urlencode "domain=$ONE" -d proof=auto -d first_name=S -d last_name=T --data-urlencode "email=s@example.com" --data-urlencode "phone=+37100000000" "$P?page=configure&id=$NEW"
    ok "$(grep -q 'Order placed' "$O" && echo 0 || echo 1)" "order form of $S refuses $ONE as the name to protect"
  else
    echo "     ($S has no certificate waiting to be set up: the order form is covered by dev-stranger.php only)"
  fi
fi

# the administrator's and the reseller's pages
for Q in "" "?page=settings" "?page=logs" "?page=updates" "?page=migrate" "?show=attention" "?page=logs&download=1"; do
  C=$(curl -sk -b "$JS" -c "$JS" -o "$O" -w '%{http_code}' "$A$Q")
  ok "$(grep -q 'name="sp_form"\|sp-list__row\|sp-log__time\|Partner Code' "$O" && echo 0 || echo 1)" "administrator page '$Q' is closed to $S (HTTP $C)"
done
JA="$(mktemp)"; login admin "$JA"
settings() { curl -sk -b "$JA" -c "$JA" -o "$B" "$A?page=settings"; grep -o '<input[^>]*name="[a-z_]*"[^>]*>' "$B" | grep -v 'sp_form\|forgery' | md5sum | cut -c1-32; }
CFG="$(settings)"
for DO in run check install all move credentials settings; do
  for Q in "" "?page=settings" "?page=updates" "?page=migrate"; do
    curl -sk -b "$JS" -c "$JS" -o "$O" -m 60 --data-urlencode "forgery_protection_token=$PT" --data-urlencode "sp_form=$SFORM" -d "do=$DO" -d id=1 -d environment=production -d code=X -d key=Y -d brand=Stranger "$A$Q"
    grep -q 'Saved\|started\|taken over\|sp-list__row' "$O" && { ok 0 "administrator action $DO on '$Q' did something for $S"; }
  done
done
NOW="$(settings)"; rm -f "$JA"
ok "$([ -n "$CFG" ] && [ "$CFG" = "$NOW" ] && grep -q 'name="sp_form"' "$B" && echo 1 || echo 0)" "administrator actions (run, check, install, move, credentials, settings) change nothing for $S"
if ! plesk db -Ne "SELECT type FROM clients WHERE login = '$S'" 2>/dev/null | grep -q reseller; then
  C=$(curl -sk -b "$JS" -c "$JS" -o "$O" -w '%{http_code}' "$R"); L="$(leak)"
  ok "$([ -z "$L" ] && ! grep -q 'sp-list__row' "$O" && echo 1 || echo 0)" "reseller overview is closed to $S (HTTP $C)"
else
  curl -sk -b "$JS" -c "$JS" -o "$O" "$R"; L="$(leak)"
  MINE="$(plesk db -Ne "SELECT COUNT(*) FROM clients c JOIN clients r ON r.id = c.vendor_id WHERE c.login = '$V' AND r.login = '$S'" 2>/dev/null | tr -dc 0-9)"
  if [ "${MINE:-0}" = 0 ]; then ok "$([ -z "$L" ] && echo 1 || echo 0)" "reseller overview of $S shows nothing of $V, who is not their customer${L:+ -> $L}"; else echo "     ($V is a customer of reseller $S: the overview may list them, read only)"; fi
  grep -q 'name="sp_form"' "$O"; ok "$([ $? = 0 ] && echo 0 || echo 1)" "reseller overview has no button at all"
fi

# not signed in
for U in "$P" "$P?page=view&id=$(echo "$IDS" | head -1)" "$P?page=download&id=$(echo "$IDS" | head -1)" "$A" "$A?page=settings" "$R"; do
  C=$(curl -sk -o "$O" -w '%{http_code}' "$U"); L="$(leak)"
  ok "$([ -z "$L" ] && ! grep -q 'sp-list__row\|name="sp_form"' "$O" && echo 1 || echo 0)" "not signed in: ${U#$H/modules/autoinstallssl/index.php} gives nothing (HTTP $C)"
done
C=$(curl -sk -o "$O" -w '%{http_code}' -d "do=run" "$A"); ok "$(grep -q 'started' "$O" && echo 0 || echo 1)" "not signed in: an administrator action is not run (HTTP $C)"

# nothing changed for the victim
curl -sk -b "$JV" -c "$JV" -o "$B" "$P"
ok "$([ "$VLIST" = "$(rows "$B" | md5sum | cut -c1-32)" ] && echo 1 || echo 0)" "the victim's list of certificates reads the same as before"
curl -sk -b "$JV" -c "$JV" -o "$O" "$P?page=activity"
NEWACT="$(comm -13 <(echo "$VACT") <(acts "$O") | grep -c .)"
ok "$([ "$NEWACT" = 0 ] && echo 1 || echo 0)" "the victim's activity shows no new entry (regular reads of a waiting order aside)"
# the administrator's way into a customer's list (/as/<Plesk ID>) is the administrator's alone
VID=$(plesk db -Ne "select id from clients where login='$V'" 2>/dev/null | head -1)
BAD=""
for U in "$P/as/$VID" "$P?as=$VID" "$P/as/$VID?page=view&id=$(echo "$IDS" | head -1)"; do
  curl -sk -b "$JS" -c "$JS" -o "$O" "$U"; L="$(leak)"; [ -z "$L" ] || BAD="$BAD $L;"
  grep -q 'sp-ownerbar"' "$O" && BAD="$BAD shows the list chooser;"
  # Plesk's own frame repeats the asked address; a link of ours is written with &amp;
  for ID in $IDS; do grep -q "page=view&amp;id=$ID" "$O" && BAD="$BAD links to $ID;"; done
done
ok "$([ -n "$VID" ] && [ -z "$BAD" ] && echo 1 || echo 0)" "the address of the victim's list for the administrator gives the stranger nothing$BAD"
echo "$N checks, $F failed"
[ "$F" = 0 ]
