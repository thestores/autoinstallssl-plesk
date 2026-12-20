#!/bin/bash
# qa-win.sh  - builds, installs the build on the Windows Plesk dev server and runs the extension's self-check.
#   The server and the SSH key come from QA_WIN_HOST / QA_WIN_KEY, set in the environment or in tools/qa.env
#   (not in git). The server's OpenSSH shell is PowerShell. Lint stays with qa.sh: both panels run the same PHP.
set -euo pipefail
cd "$(dirname "$0")/.."
[ -f tools/qa.env ] && . tools/qa.env
HOST="${QA_WIN_HOST:?set QA_WIN_HOST or add it to tools/qa.env}"
KEY="${QA_WIN_KEY:?set QA_WIN_KEY or add it to tools/qa.env}"
PLESK='C:\Program Files (x86)\Plesk\bin\plesk.exe'
S() { ssh -i "$KEY" -o BatchMode=yes -o LogLevel=ERROR "$HOST" "$@"; }

bash tools/build.sh
python - <<'PY'
import os, zipfile
z = zipfile.ZipFile('dist/autoinstallssl_win.zip', 'w', zipfile.ZIP_DEFLATED)
for root, _, files in os.walk('dist/build'):
    for name in files:
        path = os.path.join(root, name)
        z.write(path, os.path.relpath(path, 'dist/build').replace(os.sep, '/'))
z.close()
PY
scp -q -i "$KEY" -o BatchMode=yes -o LogLevel=ERROR dist/autoinstallssl_win.zip "$HOST:C:/plesk-setup/autoinstallssl_win.zip"
S "cmd /c '\"$PLESK\" bin extension --install C:\\plesk-setup\\autoinstallssl_win.zip' | Select-Object -Last 1; cmd /c '\"$PLESK\" bin extension --exec autoinstallssl check.php'"
