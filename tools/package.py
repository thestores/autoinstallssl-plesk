#!/usr/bin/env python3
"""package.py - the release ZIP: dist/autoinstallssl_<version>.zip

Runs tools/build.sh in release mode and zips dist/build with forward-slash paths, fixed times and Unix
permissions (helpers in sbin/ executable), so the same commit always gives the same file.
Refuses to run with uncommitted changes: a release is what is in git.
"""
import hashlib
import os
import re
import subprocess
import sys
import zipfile

root = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
os.chdir(root)
if subprocess.run(["git", "status", "--porcelain"], capture_output=True, text=True).stdout.strip():
    sys.exit("Uncommitted changes: commit first.")
subprocess.run(["bash", "tools/build.sh"], check=True, env=dict(os.environ, RELEASE="1"))
version = re.search(r"<version>([^<]+)", open("meta.xml", encoding="utf-8").read()).group(1)
out = "dist/autoinstallssl_%s.zip" % version
files = []
for folder, _, names in os.walk("dist/build"):
    for name in names:
        files.append(os.path.join(folder, name))
with zipfile.ZipFile(out, "w", zipfile.ZIP_DEFLATED) as z:
    for path in sorted(files, key=lambda p: p.replace(os.sep, "/")):
        arc = os.path.relpath(path, "dist/build").replace(os.sep, "/")
        info = zipfile.ZipInfo(arc, date_time=(2026, 1, 1, 0, 0, 0))
        info.create_system = 3
        info.external_attr = (0o100755 if arc.startswith("sbin/") else 0o100644) << 16
        info.compress_type = zipfile.ZIP_DEFLATED
        with open(path, "rb") as f:
            z.writestr(info, f.read())
print("%s  %d files  md5 %s" % (out, len(files), hashlib.md5(open(out, "rb").read()).hexdigest()))
