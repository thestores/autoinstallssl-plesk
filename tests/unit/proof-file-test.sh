#!/bin/bash
# Tests of the root helper sbin/proof-file on a copy that works in a temporary folder (no root needed):
#   bash tests/unit/proof-file-test.sh <built extension folder>
set -uo pipefail
BUILD="${1:-dist/build}"
T=$(mktemp -d); trap 'rm -rf "$T"' EXIT
ROOT="$T/htdocs"; mkdir -p "$ROOT"
sed "s#^ROOT=/var/www/vhosts/default/htdocs#ROOT=$ROOT#" "$BUILD/sbin/proof-file" > "$T/proof-file"
grep -q "^ROOT=$ROOT" "$T/proof-file" || { echo "FAIL could not point the copy at $ROOT"; exit 1; }
H() { bash "$T/proof-file" "$@" 2>/dev/null; }
b() { printf '%s' "$1" | base64 -w0; }
DIR="$ROOT/.well-known/pki-validation"
pass=0; fail=0
ok() { if eval "$2"; then pass=$((pass+1)); else fail=$((fail+1)); echo "FAIL $1"; fi; }

H put ABC.txt "$(b $'hash\nsectigo.com')"; ok "put writes the file" '[ "$(cat "$DIR/ABC.txt")" = $'"'"'hash\nsectigo.com'"'"' ]'
ok "put makes it world-readable" '[ "$(stat -c %a "$DIR/ABC.txt")" = 644 ]'
for bad in x.php x.phtml web.config .htaccess ../x.txt a/b.txt x..txt x.txt.php ""; do
  H put "$bad" "$(b x)"; ok "name refused: $bad" '[ $? -ne 0 ] && [ ! -e "$DIR/$bad" ] || [ -z "$bad" ]'
done
H put A.txt "$(b '<?php system($_GET[1]);')"; ok "php code is text but the name decides" '[ -f "$DIR/A.txt" ]'
H put B.txt "$(head -c 4097 /dev/zero | tr '\0' a | base64 -w0)"; ok "more than 4 KB refused" '[ ! -e "$DIR/B.txt" ]'
H put C.txt "$(printf 'a\001b' | base64 -w0)"; ok "control characters refused" '[ ! -e "$DIR/C.txt" ]'
H put D.txt "$(printf 'caf\303\251' | base64 -w0)"; ok "non-ASCII refused" '[ ! -e "$DIR/D.txt" ]'
H put E.txt '!!!notbase64'; ok "bad base64 refused" '[ ! -e "$DIR/E.txt" ]'
ok "no temporary files left" '[ -z "$(ls -A "$DIR" | grep "^\.tmp")" ]'
ln -s /etc/passwd "$DIR/L.txt"; H put L.txt "$(b x)"; ok "a link is never written through" '[ -L "$DIR/L.txt" ] && ! grep -q "^x$" /etc/passwd'
H remove ABC.txt "$(b other)"; ok "remove with other content leaves the file" '[ -f "$DIR/ABC.txt" ]'
H remove ABC.txt "$(b $'hash\nsectigo.com')"; ok "remove with its content takes it" '[ ! -e "$DIR/ABC.txt" ]'
H remove ABC.txt "$(b x)"; ok "remove of a missing file is fine" '[ $? -eq 0 ]'
H remove L.txt "$(b x)"; ok "remove never touches a link" '[ -L "$DIR/L.txt" ]'
echo "$([ $fail -eq 0 ] && echo OK || echo "$fail failed,"), $pass helper checks"
[ $fail -eq 0 ]
