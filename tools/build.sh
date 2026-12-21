#!/bin/bash
# build.sh  - assembles the extension into dist/build/ : this project's files plus the shared core.
#
# The shared core is NOT kept in this repository. It is taken from the cPanel plugin's repository at the exact
# commit named in core.lock, so a core change reaches Plesk only when core.lock is moved on purpose (and the
# tests of both plugins have run). The cPanel-only folders stay behind.
set -euo pipefail
cd "$(dirname "$0")/.."
. ./core.lock
OUT=dist/build
rm -rf dist && mkdir -p "$OUT/plib/vendor/core"

cp meta.xml "$OUT/"
cp -r htdocs plib sbin _meta "$OUT/"

git -C "$CORE_REPO" archive "$CORE_REF" src VERSION locales templates/cpanel templates/parts pages/cpanel/assets | tar -x -C "$OUT/plib/vendor/core"
# src/Whm stays: the overview numbers and the settings checks are the same for Plesk's administrator pages
# src/Migration is the cPanel plugin's move from its own 3.x (only WhmApp uses it); Plesk has its own (plib/library/Migration.php)
rm -rf "$OUT/plib/vendor/core/src/Cpanel" "$OUT/plib/vendor/core/src/Migration" "$OUT/plib/vendor/core/src/Web/CpanelApp.php" "$OUT/plib/vendor/core/src/Web/WhmApp.php"
mkdir -p "$OUT/htdocs/assets" && mv "$OUT/plib/vendor/core/pages/cpanel/assets/"* "$OUT/htdocs/assets/" && rm -rf "$OUT/plib/vendor/core/pages"
# this project's own templates (administrator pages) sit beside the shared ones, so they can use the shared parts
mv "$OUT/plib/templates/plesk" "$OUT/plib/vendor/core/templates/plesk" && rmdir "$OUT/plib/templates"
echo "$CORE_REF" > "$OUT/plib/vendor/core/CORE_REF"
# a release package carries no development scripts
[ -z "${RELEASE:-}" ] || rm -f "$OUT"/plib/scripts/dev-*.php

echo "built $(grep -o '<version>[^<]*' meta.xml | cut -d'>' -f2) with core $(cat "$OUT/plib/vendor/core/VERSION") @ $CORE_REF"
