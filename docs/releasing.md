# Releasing (maintainers)

A release is a signed package on the CDN; every installed plugin finds it with its daily check. The release keys
are the WHMCS module's (one key pair for all products); the product name inside the signed data keeps one product's
release from being installed as another.

1. Bump `VERSION`, add the `## X.Y.Z` entry at the top of `CHANGELOG.md`, commit, tag `vX.Y.Z`, push.
2. Sign, on the release manager's own machine (asks for the key's passphrase):

       node tools/release.js X.Y.Z

   It builds `dist/X.Y.Z/sslplugin-cpanel-X.Y.Z.zip` from the tag (never from the working folder), lists every file
   with its SHA-256 in `release.json` and signs it into `release.json.sig`.
3. Publish:

       bash tools/publish.sh X.Y.Z

   The package goes up first and is checked on the CDN; only then is `release.json` switched to the new version.

Rules:

- Never publish an older version after a newer one. Installed plugins refuse it anyway, but new installs would
  read it as the newest.
- A release only works for plugins that already have the self-update (0.28.0 and later); older ones are updated
  with `packaging/install.sh`.
- The reserve key (`--key reserve`) is only for the case the primary key is lost or exposed; take the primary
  out of `src/Update/TrustedKeys.php` in that same release.
