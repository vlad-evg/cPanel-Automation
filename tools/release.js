#!/usr/bin/env node
// Makes and signs a release of the plugin for the self-update (CP-21). Runs on the release manager's machine.
//
//   node tools/release.js X.Y.Z [--rev <commit or tag>] [--key primary | --key-file <pem>]
//
// The package is made by git from a commit (default: tag vX.Y.Z, else HEAD), never from the working folder, so
// it holds exactly what is in the repository: src, bin, templates, pages, packaging and VERSION.
// VERSION in that commit must say X.Y.Z, and CHANGELOG.md must have a "## X.Y.Z" entry (it becomes the notes).
//
// Output in dist/X.Y.Z/:
//   sslplugin-cpanel-X.Y.Z.zip
//   release.json      format, product, version, released, notes, min_php, asset, size, sha256,
//                     files (path -> SHA-256, read back from the ZIP itself)
//   release.json.sig  {"key": "<key name>", "sig": "<base64 Ed25519 signature of release.json's exact bytes>"}
//
// The release keys are the WHMCS module's (Q-05): ~/.tssggs-signing/<name>.pem, passphrase asked on the terminal.
// Publish with tools/publish.sh X.Y.Z.
'use strict';
const crypto = require('crypto');
const fs = require('fs');
const os = require('os');
const path = require('path');
const zlib = require('zlib');
const { execFileSync } = require('child_process');
const { readPrivate } = require('./sign.js');

const PRODUCT = 'sslplugin-cpanel';
const PARTS = ['src', 'bin', 'templates', 'pages', 'packaging', 'VERSION'];
const root = path.resolve(__dirname, '..');
const fail = (text) => { console.error('ERROR: ' + text); process.exit(1); };
const option = (name) => { const i = process.argv.indexOf(name); return i > 0 ? process.argv[i + 1] : null; };
const git = (args, opts = {}) => execFileSync('git', ['-C', root, '-c', 'core.autocrlf=false', ...args], { maxBuffer: 256 * 1024 * 1024, ...opts });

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
  if (!/^\d+\.\d+\.\d+(-[a-z0-9.]+)?$/.test(version)) fail('Usage: node tools/release.js X.Y.Z [--rev <commit>] [--key primary | --key-file <pem>]');
  let rev = option('--rev');
  if (!rev) {
    try { git(['rev-parse', '--verify', '--quiet', 'refs/tags/v' + version], { stdio: 'pipe' }); rev = 'v' + version; } catch (e) { rev = 'HEAD'; }
  }
  const commit = git(['rev-parse', rev + '^{commit}']).toString().trim();
  const inCommit = git(['show', commit + ':VERSION']).toString().trim();
  if (inCommit !== version) fail('VERSION in ' + rev + ' says ' + inCommit + ', not ' + version);

  const changelog = git(['show', commit + ':CHANGELOG.md']).toString().replace(/\r\n/g, '\n');
  const entry = changelog.split(/\n(?=## )/).find((part) => part.startsWith('## ' + version.replace(/-.*$/, '') + ' '));
  if (!entry) fail('CHANGELOG.md in ' + rev + ' has no "## ' + version.replace(/-.*$/, '') + '" entry');

  const out = path.join(root, 'dist', version);
  fs.rmSync(out, { recursive: true, force: true });
  fs.mkdirSync(out, { recursive: true });
  const asset = PRODUCT + '-' + version + '.zip';
  const zipFile = path.join(out, asset);
  git(['archive', '--format=zip', '-o', zipFile, commit, ...PARTS]);
  const zip = fs.readFileSync(zipFile);

  const files = {};
  for (const [name, body] of Object.entries(readZip(zip))) {
    if (!/^[A-Za-z0-9._@+-]+(\/[A-Za-z0-9._@+-]+)*$/.test(name) || /(^|\/)\.\.?(\/|$)/.test(name)) fail('unsafe path in the package: ' + name);
    files[name] = crypto.createHash('sha256').update(body).digest('hex');
  }
  for (const needed of ['VERSION', 'packaging/install.sh', 'src/Autoload.php', 'bin/update.php']) {
    if (!files[needed]) fail('the package has no ' + needed);
  }

  const manifest = {
    format: 1,
    product: PRODUCT,
    version,
    released: new Date().toISOString().replace(/\.\d+Z$/, 'Z'),
    notes: entry.trim(),
    min_php: '8.4',
    asset,
    size: zip.length,
    sha256: crypto.createHash('sha256').update(zip).digest('hex'),
    commit,
    files,
  };
  const body = Buffer.from(JSON.stringify(manifest));
  fs.writeFileSync(path.join(out, 'release.json'), body);

  const keyFile = option('--key-file') || path.join(os.homedir(), '.tssggs-signing', (option('--key') || 'primary') + '.pem');
  const keyName = option('--key-file') ? 'test' : (option('--key') || 'primary');
  if (!fs.existsSync(keyFile)) fail('signing key ' + keyFile + ' not found');
  const key = await readPrivate(keyFile);
  const signature = crypto.sign(null, body, key);
  if (!crypto.verify(null, body, crypto.createPublicKey(key), signature)) fail('the signature does not verify');
  fs.writeFileSync(path.join(out, 'release.json.sig'), JSON.stringify({ key: keyName, sig: signature.toString('base64') }));

  console.log(asset + ': ' + Object.keys(files).length + ' files, ' + zip.length + ' bytes, from ' + rev + ' (' + commit.slice(0, 7) + ')');
  console.log('Signed with "' + keyName + '": dist/' + version + '/release.json, release.json.sig');
})();
