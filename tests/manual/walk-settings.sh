#!/bin/bash
# Manual check, run as root on the Plesk dev server: the administrator's settings page.
#   walk-settings.sh                      shows the two waiting times as saved
#   walk-settings.sh HOURS MINUTES        saves them (everything else on the page is sent back as it is)
#   TESTMODE=on|off walk-settings.sh HOURS MINUTES   also switches Test mode
set -uo pipefail
H="${1:-}"; M="${2:-}"
J="$(mktemp)"; O="$(mktemp)"; trap 'rm -f "$J" "$O"' EXIT
val() { grep -o "name=\"$1\"[^>]*value=\"[^\"]*\"" "$O" | head -1 | sed 's/.*value="//;s/"$//'; }
on() { grep -o "name=\"$1\" value=\"[^\"]*\"[^>]*" "$O" | grep -q checked && grep -o "name=\"$1\" value=\"[^\"]*\"" "$O" | head -1 | cut -d'"' -f4; }
show() { echo "hours: $(val dns_email_hours)  minutes: $(val wildcard_dns_email_minutes)  test mode: $(on environment || echo off)"; grep -o 'sp-notice__title">[^<]*' "$O" | cut -d'>' -f2 | tr '\n' '|'; grep -o 'class="sp-error">[^<]*' "$O" | cut -d'>' -f2 | tr '\n' '|'; echo; }

L=$(plesk login admin 2>/dev/null | grep -o 'https://[^ ]*' | head -1 | sed 's#https://[^/]*#https://127.0.0.1:8443#')
curl -skL -c "$J" -b "$J" -o /dev/null "$L"
P="https://127.0.0.1:8443/modules/autoinstallssl/index.php/admin/index?page=settings"
curl -sk -b "$J" -c "$J" -o "$O" -w 'settings %{http_code} ' "$P"; show
[ -z "$H" ] && exit 0

PT=$(grep -o 'id="forgery_protection_token" content="[^"]*"' "$O" | sed 's/.*content="//;s/"//')
# the settings form is the one that uploads the logo; the credentials form comes before it
F=$(grep -A2 'enctype="multipart/form-data"' "$O" | grep -o 'name="sp_form" value="[0-9a-f]\{64\}"' | grep -o '[0-9a-f]\{64\}' | head -1)
ARGS=(--data-urlencode "forgery_protection_token=$PT" --data-urlencode "sp_form=$F" -d alerts_shown=1 -d updates_shown=1)
[ -n "$(on updates)" ] && ARGS+=(-d updates=on)
for f in brand_name accent_colour support_url renewal_url alert_copy; do ARGS+=(--data-urlencode "$f=$(val $f)"); done
[ -n "$(on alerts)" ] && ARGS+=(-d alerts=on)
case "${TESTMODE:-}" in on) ARGS+=(-d environment=sandbox);; off) ;; *) [ -n "$(on environment)" ] && ARGS+=(-d environment=sandbox);; esac
curl -sk -b "$J" -c "$J" -o "$O" -w 'save %{http_code} ' "${ARGS[@]}" --data-urlencode "dns_email_hours=$H" --data-urlencode "wildcard_dns_email_minutes=$M" "$P"; show
