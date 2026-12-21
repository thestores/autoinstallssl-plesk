#!/bin/bash
# qa.sh [lint|test|install|all]  - builds, copies the build to the Plesk dev server and checks it with the panel's
# own PHP (this Windows machine has no PHP). The ZIP is made on the server, so its paths use forward slashes.
#   The server and the SSH key come from QA_HOST / QA_KEY, set in the environment or in tools/qa.env (not in git).
set -euo pipefail
cd "$(dirname "$0")/.."
[ -f tools/qa.env ] && . tools/qa.env
HOST="${QA_HOST:?set QA_HOST or create tools/qa.env}"
KEY="${QA_KEY:?set QA_KEY or create tools/qa.env}"
DIR="${QA_DIR:-pldev/autoinstallssl}"
PHP=/usr/local/psa/admin/bin/php
WHAT="${1:-all}"
S() { ssh -i "$KEY" -o BatchMode=yes -o LogLevel=ERROR "$HOST" "$@"; }

bash tools/build.sh
# every text of this extension's own customer pages has its translation (the shared pages are checked by the core's tests)
python tools/i18n-check.py dist/build/plib/vendor/core/locales
tar -czf - -C dist/build . | S "rm -rf $DIR && mkdir -p $DIR && tar -xzf - -C $DIR"
# the tests travel beside the build, never inside the package
tar -czf - tests/unit | S "rm -rf $DIR-tests && mkdir -p $DIR-tests && tar -xzf - -C $DIR-tests"

if [ "$WHAT" = lint ] || [ "$WHAT" = all ]; then
  S "cd $DIR && fail=0; for f in \$(find . -name '*.php' -o -name '*.phtml'); do sudo $PHP -l \"\$f\" >/dev/null 2>/tmp/lint.err || { cat /tmp/lint.err; fail=1; }; done; [ \$fail = 0 ] && echo \"lint OK (\$(find . -name '*.php' -o -name '*.phtml' | wc -l) files)\"; exit \$fail"
fi
if [ "$WHAT" = test ] || [ "$WHAT" = all ]; then
  # the extension's own library with stand-ins for Plesk, and the root helper on a copy in a temporary folder
  S "$PHP $DIR-tests/tests/unit/run.php \$HOME/$DIR && bash $DIR-tests/tests/unit/proof-file-test.sh \$HOME/$DIR"
fi
if [ "$WHAT" = install ] || [ "$WHAT" = all ]; then
  S "cd $DIR && chmod 0755 sbin/* && rm -f ../autoinstallssl.zip && zip -qr ../autoinstallssl.zip . && sudo plesk bin extension --install ../autoinstallssl.zip | tail -1 && sudo plesk bin extension --exec autoinstallssl check.php"
fi
