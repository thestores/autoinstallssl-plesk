#!/usr/bin/env node
// package.js - the release ZIP: dist/sslautomation_<version>.zip
//
// Runs tools/build.sh in release mode and zips dist/build with forward-slash paths, fixed times and Unix
// permissions (helpers in sbin/ executable), so the same commit always gives the same file.
// Refuses to run with uncommitted changes: a release is what is in git. Node only, no packages.
'use strict';
const fs = require('fs');
const path = require('path');
const zlib = require('zlib');
const crypto = require('crypto');
const { execFileSync } = require('child_process');

const root = path.dirname(__dirname);
process.chdir(root);
if (execFileSync('git', ['status', '--porcelain'], { encoding: 'utf8' }).trim()) {
  console.error('Uncommitted changes: commit first.');
  process.exit(1);
}
execFileSync('bash', ['tools/build.sh'], { stdio: 'inherit', env: { ...process.env, RELEASE: '1' } });
const version = /<version>([^<]+)/.exec(fs.readFileSync('meta.xml', 'utf8'))[1];
const out = `dist/sslautomation_${version}.zip`;

const files = [];
(function walk(dir, rel) {
  for (const d of fs.readdirSync(dir, { withFileTypes: true })) {
    const r = rel ? `${rel}/${d.name}` : d.name;
    if (d.isDirectory()) walk(path.join(dir, d.name), r);
    else files.push(r);
  }
})('dist/build', '');
files.sort((a, b) => (a < b ? -1 : a > b ? 1 : 0));

const DOS_TIME = 0;                                // 00:00:00
const DOS_DATE = ((2026 - 1980) << 9) | (1 << 5) | 1; // 2026-01-01
const locals = [];
const central = [];
let offset = 0;
for (const name of files) {
  const data = fs.readFileSync(path.join('dist/build', name));
  const packed = zlib.deflateRawSync(data, { level: 6 });
  const crc = zlib.crc32(data);
  const nameBuf = Buffer.from(name, 'utf8');
  const utf8 = /[^\x00-\x7f]/.test(name) ? 0x800 : 0;
  const mode = name.startsWith('sbin/') ? 0o100755 : 0o100644;

  const lh = Buffer.alloc(30);
  lh.writeUInt32LE(0x04034b50, 0);
  lh.writeUInt16LE(20, 4);
  lh.writeUInt16LE(utf8, 6);
  lh.writeUInt16LE(8, 8);
  lh.writeUInt16LE(DOS_TIME, 10);
  lh.writeUInt16LE(DOS_DATE, 12);
  lh.writeUInt32LE(crc, 14);
  lh.writeUInt32LE(packed.length, 18);
  lh.writeUInt32LE(data.length, 22);
  lh.writeUInt16LE(nameBuf.length, 26);
  lh.writeUInt16LE(0, 28);
  locals.push(lh, nameBuf, packed);

  const ch = Buffer.alloc(46);
  ch.writeUInt32LE(0x02014b50, 0);
  ch.writeUInt16LE((3 << 8) | 20, 4); // made on Unix, so the modes below count
  ch.writeUInt16LE(20, 6);
  ch.writeUInt16LE(utf8, 8);
  ch.writeUInt16LE(8, 10);
  ch.writeUInt16LE(DOS_TIME, 12);
  ch.writeUInt16LE(DOS_DATE, 14);
  ch.writeUInt32LE(crc, 16);
  ch.writeUInt32LE(packed.length, 20);
  ch.writeUInt32LE(data.length, 24);
  ch.writeUInt16LE(nameBuf.length, 28);
  ch.writeUInt32LE((mode << 16) >>> 0, 38);
  ch.writeUInt32LE(offset, 42);
  central.push(ch, nameBuf);

  offset += lh.length + nameBuf.length + packed.length;
}
const cd = Buffer.concat(central);
const end = Buffer.alloc(22);
end.writeUInt32LE(0x06054b50, 0);
end.writeUInt16LE(files.length, 8);
end.writeUInt16LE(files.length, 10);
end.writeUInt32LE(cd.length, 12);
end.writeUInt32LE(offset, 16);
const zip = Buffer.concat([...locals, cd, end]);
fs.writeFileSync(out, zip);
console.log(`${out}  ${files.length} files  md5 ${crypto.createHash('md5').update(zip).digest('hex')}`);
