#!/bin/bash
# Manual check, run as root on the Plesk dev server: downloads the files of an installed certificate through the real page.
#   walk-download.sh LOGIN RECORD
# Nothing of the private key is printed: only sizes, types and whether the files fit together.
set -uo pipefail
U="$1"; ID="$2"
J="$(mktemp)"; O="$(mktemp)"; D="$(mktemp -d)"; trap 'rm -rf "$J" "$O" "$D"' EXIT

L=$(plesk login "$U" 2>/dev/null | grep -o 'https://[^ ]*' | head -1 | sed 's#https://[^/]*#https://127.0.0.1:8443#')
curl -skL -c "$J" -b "$J" -o /dev/null "$L"
P="https://127.0.0.1:8443/modules/autoinstallssl/index.php/index/index"

curl -sk -b "$J" -c "$J" -o "$O" "$P?page=view&id=$ID"
PT=$(grep -o 'id="forgery_protection_token" content="[^"]*"' "$O" | sed 's/.*content="//;s/"//')
echo "download forms on the page: $(grep -c 'page=download' "$O")"
F=$(grep -A3 'page=download' "$O" | grep -o 'name="sp_form" value="[0-9a-f]*"' | grep -o '[0-9a-f]\{64\}' | head -1)
echo "form field found: $([ -n "$F" ] && echo yes || echo NO)"
[ -z "$F" ] && { sed -e 's/<[^>]*>/ /g' "$O" | tr -s ' \n' ' ' | grep -o '&larr; .\{0,300\}' | head -1; exit 1; }

for fmt in certificate chain fullchain key pfx; do
  curl -sk -b "$J" -c "$J" -D "$D/h" -o "$D/$fmt" --data-urlencode "forgery_protection_token=$PT" --data-urlencode "sp_form=$F" -d "format=$fmt" --data-urlencode "password=Test-pass-12345" "$P?page=download&id=$ID"
  echo "$fmt: $(grep -i '^content-type' "$D/h" | tr -d '\r' | cut -d' ' -f2-) | $(grep -io 'filename="[^"]*"' "$D/h") | $(stat -c %s "$D/$fmt") bytes | $(grep -i '^cache-control' "$D/h" | tr -d '\r' | tr '\n' ' ')"
done
echo "certificate: $(openssl x509 -in "$D/certificate" -noout -subject -serial 2>&1 | tr '\n' ' ')"
echo "chain certificates: $(grep -c 'BEGIN CERTIFICATE' "$D/chain")   fullchain: $(grep -c 'BEGIN CERTIFICATE' "$D/fullchain")"
A=$(openssl x509 -in "$D/certificate" -noout -pubkey 2>/dev/null | openssl sha256)
B=$(openssl pkey -in "$D/key" -pubout 2>/dev/null | openssl sha256)
echo "key fits the certificate: $([ -n "$A" ] && [ "$A" = "$B" ] && echo yes || echo NO)"
echo "pfx opens with the password: $(openssl pkcs12 -in "$D/pfx" -passin pass:Test-pass-12345 -nokeys 2>/dev/null | grep -c 'BEGIN CERTIFICATE') certificates"
echo "pfx with a wrong password: $(openssl pkcs12 -in "$D/pfx" -passin pass:wrong -nokeys >/dev/null 2>&1 && echo OPENS || echo refused)"

# a short PFX password, a link (GET) or a stale form must never give a file
curl -sk -b "$J" -c "$J" -D "$D/h" -o "$D/short" --data-urlencode "forgery_protection_token=$PT" --data-urlencode "sp_form=$F" -d format=pfx -d password=short "$P?page=download&id=$ID"
echo "short password: $(grep -ci 'content-disposition' "$D/h") file headers, page says: $(grep -o 'sp-notice__title">[^<]*' "$D/short" | cut -d'>' -f2 | head -1)"
curl -sk -b "$J" -c "$J" -D "$D/h" -o "$D/get" "$P?page=download&id=$ID"
echo "plain link: $(grep -ci 'content-disposition' "$D/h") file headers, private key in answer: $(grep -c 'PRIVATE KEY' "$D/get")"
curl -sk -b "$J" -c "$J" -D "$D/h" -o "$D/bad" --data-urlencode "forgery_protection_token=$PT" -d "sp_form=$(printf '0%.0s' $(seq 64))" -d format=key "$P?page=download&id=$ID"
echo "wrong form field: $(grep -ci 'content-disposition' "$D/h") file headers, private key in answer: $(grep -c 'PRIVATE KEY' "$D/bad"), page says: $(grep -o 'sp-notice__title">[^<]*' "$D/bad" | cut -d'>' -f2 | head -1)"
# another customer's form field for this record (STRANGER=login): no file either
if [ -n "${STRANGER:-}" ]; then
  J2="$(mktemp)"; L=$(plesk login "$STRANGER" 2>/dev/null | grep -o 'https://[^ ]*' | head -1 | sed 's#https://[^/]*#https://127.0.0.1:8443#')
  curl -skL -c "$J2" -b "$J2" -o "$O" "$L"; curl -sk -b "$J2" -c "$J2" -o "$O" "$P"
  PT2=$(grep -o 'id="forgery_protection_token" content="[^"]*"' "$O" | sed 's/.*content="//;s/"//')
  curl -sk -b "$J2" -c "$J2" -D "$D/h" -o "$D/other" --data-urlencode "forgery_protection_token=$PT2" --data-urlencode "sp_form=$F" -d format=key "$P?page=download&id=$ID"
  echo "another customer ($STRANGER): $(grep -ci 'content-disposition' "$D/h") file headers, private key in answer: $(grep -c 'PRIVATE KEY' "$D/other")"
  rm -f "$J2"
fi
