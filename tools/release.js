#!/usr/bin/env node
// Signs a release of the Plesk extension for the self-update (PL-18). Runs on the release manager's machine.
//
//   node tools/release.js X.Y.Z [--key primary | --key-file <pem>]
//
// Signs the package the release made (dist/autoinstallssl_X.Y.Z.zip, built by tools/package.py from a clean
// checkout); meta.xml inside it must say version X.Y.Z and release_notes.txt must have the X.Y.Z entry (it
// becomes the notes). Output in dist/X.Y.Z/:
//   release.json      format, product, version, released, notes, min_php, asset, size, sha256,
//                     files (path -> SHA-256, read back from the ZIP itself)
//   release.json.sig  {"key": "<key name>", "sig": "<base64 Ed25519 signature of release.json's exact bytes>"}
// Both go to the CDN folder beside the ZIP (plesk-unified/); installed extensions read them from there.
//
// The release keys are the WHMCS module's (Q-05): ~/.tssggs-signing/<name>.pem, passphrase asked on the terminal.
// The product name is signed too, so a Plesk release is never installed by the cPanel or DirectAdmin plugin.
'use strict';
const crypto = require('crypto');
const fs = require('fs');
const os = require('os');
const path = require('path');
const zlib = require('zlib');
const { readPrivate } = require('./sign.js');

const PRODUCT = 'autoinstallssl-plesk';
const ID = 'autoinstallssl';
const NEEDED = ['meta.xml', 'plib/library/Core.php', 'plib/library/Updater.php', 'plib/scripts/update.php', 'plib/scripts/post-install.php', 'plib/vendor/core/src/Autoload.php'];
const root = path.resolve(__dirname, '..');
const fail = (text) => { console.error('ERROR: ' + text); process.exit(1); };
const option = (name) => { const i = process.argv.indexOf(name); return i > 0 ? process.argv[i + 1] : null; };

// the files of a ZIP and their contents (stored or deflated entries, as git archive writes them)
function readZip(buffer) {
  let end = buffer.length - 22;
  while (end >= 0 && buffer.readUInt32LE(end) !== 0x06054b50) end--;
  if (end < 0) fail('the package is not a ZIP file');
  const count = buffer.readUInt16LE(end + 10);
  let at = buffer.readUInt32LE(end + 16);
  const files = {};
  for (let i = 0; i < count; i++) {
    if (buffer.readUInt32LE(at) !== 0x02014b50) fail('broken ZIP directory');
    const method = buffer.readUInt16LE(at + 10);
    const packed = buffer.readUInt32LE(at + 20);
    const nameLength = buffer.readUInt16LE(at + 28);
    const extra = buffer.readUInt16LE(at + 30);
    const comment = buffer.readUInt16LE(at + 32);
    const local = buffer.readUInt32LE(at + 42);
    const name = buffer.toString('utf8', at + 46, at + 46 + nameLength);
    at += 46 + nameLength + extra + comment;
    if (name.endsWith('/')) continue;
    const start = local + 30 + buffer.readUInt16LE(local + 26) + buffer.readUInt16LE(local + 28);
    const data = buffer.subarray(start, start + packed);
    if (method === 0) files[name] = data;
    else if (method === 8) files[name] = zlib.inflateRawSync(data);
    else fail('unknown ZIP method ' + method + ' for ' + name);
  }
  return files;
}

(async () => {
  const version = process.argv[2] || '';
  if (!/^\d+\.\d+\.\d+(-[a-z0-9.]+)?$/.test(version)) fail('Usage: node tools/release.js X.Y.Z [--key primary | --key-file <pem>]');
  const asset = ID + '_' + version + '.zip';
  const zipFile = path.join(root, 'dist', asset);
  if (!fs.existsSync(zipFile)) fail(zipFile + ' not found: make the release package first (tools/package.py)');
  const zip = fs.readFileSync(zipFile);
  const contents = readZip(zip);

  const files = {};
  for (const [name, body] of Object.entries(contents)) {
    if (!/^[A-Za-z0-9._@+-]+(\/[A-Za-z0-9._@+-]+)*$/.test(name) || /(^|\/)\.\.?(\/|$)/.test(name)) fail('unsafe path in the package: ' + name);
    files[name] = crypto.createHash('sha256').update(body).digest('hex');
  }
  for (const needed of NEEDED) {
    if (!files[needed]) fail('the package has no ' + needed);
  }
  const meta = contents['meta.xml'].toString('utf8');
  if (!new RegExp('<id>\\s*' + ID + '\\s*</id>').test(meta)) fail('meta.xml in the package is not ' + ID);
  const inPackage = (meta.match(/<version>\s*([^<\s]+)\s*<\/version>/) || [])[1];
  if (inPackage !== version) fail('meta.xml in the package says ' + inPackage + ', not ' + version);
  if (Object.keys(files).some((name) => /^plib\/scripts\/dev-/.test(name))) fail('the package holds development scripts: build it with tools/package.py');

  const notesFile = fs.readFileSync(path.join(root, 'release_notes.txt'), 'utf8').replace(/\r\n/g, '\n');
  const entry = notesFile.split(/\n(?=\d+\.\d+\.\d+ )/).find((part) => part.startsWith(version + ' '));
  if (!entry) fail('release_notes.txt has no "' + version + ' (...)" entry');

  const manifest = {
    format: 1,
    product: PRODUCT,
    version,
    released: new Date().toISOString().replace(/\.\d+Z$/, 'Z'),
    notes: entry.trim(),
    min_php: '8.1',
    asset,
    size: zip.length,
    sha256: crypto.createHash('sha256').update(zip).digest('hex'),
    files,
  };
  const out = path.join(root, 'dist', version);
  fs.mkdirSync(out, { recursive: true });
  const body = Buffer.from(JSON.stringify(manifest));
  fs.writeFileSync(path.join(out, 'release.json'), body);

  const keyFile = option('--key-file') || path.join(os.homedir(), '.tssggs-signing', (option('--key') || 'primary') + '.pem');
  const keyName = option('--key-file') ? 'test' : (option('--key') || 'primary');
  if (!fs.existsSync(keyFile)) fail('signing key ' + keyFile + ' not found');
  const key = await readPrivate(keyFile);
  const signature = crypto.sign(null, body, key);
  if (!crypto.verify(null, body, crypto.createPublicKey(key), signature)) fail('the signature does not verify');
  fs.writeFileSync(path.join(out, 'release.json.sig'), JSON.stringify({ key: keyName, sig: signature.toString('base64') }));

  console.log(asset + ': ' + Object.keys(files).length + ' files, ' + zip.length + ' bytes');
  console.log('Signed with "' + keyName + '": dist/' + version + '/release.json, release.json.sig');
})();
