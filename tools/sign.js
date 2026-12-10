#!/usr/bin/env node
// Release signing for the plugin's self-update (CP-21 / CP-38). Runs on the release manager's own machine;
// the private key never goes into this repository or onto a server.
//
//   node tools/sign.js keygen <private-key-file>   new Ed25519 key pair: writes the private key (PEM, mode 600),
//                                                  prints the public key to put into src/Update/TrustedKeys.php
//   node tools/sign.js public <private-key-file>   prints the public key of an existing private key
//   node tools/sign.js sign <file> <private-key-file>   prints the signature of the file (base64)
//   node tools/sign.js verify <file> <signature> <public-key>   checks a signature (OK / FAILED)
//
// A private key protected by a passphrase (the release keys are) asks for it on the terminal; it never goes to a
// file, a command line or an environment variable.
'use strict';
const crypto = require('crypto');
const fs = require('fs');

const SPKI_PREFIX = Buffer.from('302a300506032b6570032100', 'hex');
const rawPublic = (keyObject) => crypto.createPublicKey(keyObject).export({ type: 'spki', format: 'der' }).subarray(12).toString('base64');
const die = (text) => { console.error(text); process.exit(2); };
const askHidden = (question) => new Promise((resolve) => {
  const stdin = process.stdin;
  if (!stdin.isTTY) die('A passphrase can only be typed in an interactive terminal.');
  process.stderr.write(question);
  stdin.setRawMode(true);
  stdin.resume();
  stdin.setEncoding('utf8');
  let value = '';
  const onData = (chunk) => {
    for (const char of chunk) { // a pasted passphrase arrives as one chunk
      if (char === '\r' || char === '\n' || char === '\u0004') {
        stdin.setRawMode(false);
        stdin.pause();
        stdin.removeListener('data', onData);
        process.stderr.write('\n');
        resolve(value);
        return;
      }
      if (char === '\u0003') { process.stderr.write('\n'); process.exit(130); }
      if (char === '\u007f' || char === '\b') value = value.slice(0, -1);
      else value += char;
    }
  };
  stdin.on('data', onData);
});
const readPrivate = async (file) => {
  const pem = fs.readFileSync(file);
  if (!/ENCRYPTED/.test(pem.toString('latin1'))) return crypto.createPrivateKey(pem);
  const passphrase = await askHidden('Passphrase of the signing key: ');
  try {
    return crypto.createPrivateKey({ key: pem, format: 'pem', passphrase });
  } catch (e) {
    return die('The key could not be opened (wrong passphrase?).');
  }
};

module.exports = { readPrivate, rawPublic };
if (require.main !== module) return;

const [command, a, b, c] = process.argv.slice(2);
(async () => {
switch (command) {
  case 'keygen': {
    if (!a) die('Usage: keygen <private-key-file>');
    if (fs.existsSync(a)) die('That file exists already; a key is never overwritten.');
    const { privateKey } = crypto.generateKeyPairSync('ed25519');
    fs.writeFileSync(a, privateKey.export({ type: 'pkcs8', format: 'pem' }), { mode: 0o600, flag: 'wx' });
    console.log(rawPublic(privateKey));
    break;
  }
  case 'public':
    if (!a) die('Usage: public <private-key-file>');
    console.log(rawPublic(await readPrivate(a)));
    break;
  case 'sign':
    if (!a || !b) die('Usage: sign <file> <private-key-file>');
    console.log(crypto.sign(null, fs.readFileSync(a), await readPrivate(b)).toString('base64'));
    break;
  case 'verify': {
    if (!a || !b || !c) die('Usage: verify <file> <signature> <public-key>');
    const key = crypto.createPublicKey({ key: Buffer.concat([SPKI_PREFIX, Buffer.from(c, 'base64')]), format: 'der', type: 'spki' });
    const ok = crypto.verify(null, fs.readFileSync(a), key, Buffer.from(b, 'base64'));
    console.log(ok ? 'OK' : 'FAILED');
    process.exit(ok ? 0 : 1);
  }
  default:
    die('Commands: keygen, public, sign, verify');
}
})();
