#!/bin/bash
# publish.sh X.Y.Z  - puts a signed release (dist/X.Y.Z from tools/release.js) on the CDN, where servers look:
#   https://ggssl.com/cdn/releases/cpanel-unified/X.Y.Z/<package>.zip   the package
#   https://ggssl.com/cdn/releases/cpanel-unified/release.json(.sig)    the newest release, read by every server
# The package goes up first and is checked; the description that points to it last, so no server ever reads a
# description whose package is missing. Never publish an older version after a newer one.
set -euo pipefail
V="${1:?usage: publish.sh X.Y.Z}"
cd "$(dirname "$0")/.."
D="dist/$V"
[ -f "$D/release.json" ] && [ -f "$D/release.json.sig" ] || { echo "No signed release in $D (node tools/release.js $V)"; exit 1; }
ASSET=$(node -e "process.stdout.write(JSON.parse(require('fs').readFileSync('$D/release.json')).asset)")
[ -f "$D/$ASSET" ] || { echo "$D/$ASSET is missing"; exit 1; }
HK="SHA256:iUvPazRGeKSu3PNmWP9dWIxyh+BZaUV8kb9/UoUj3l8"; H=whmcs@whmcs.ggssl.com; R=/var/www/cdn/releases/cpanel-unified
URL=https://ggssl.com/cdn/releases/cpanel-unified
plink -batch -agent -hostkey "$HK" "$H" "mkdir -p $R/$V"
pscp -batch -agent -q -hostkey "$HK" "$D/$ASSET" "$D/release.json" "$D/release.json.sig" "$H:$R/$V/"
plink -batch -agent -hostkey "$HK" "$H" "chmod 644 $R/$V/*"
[ "$(curl -s "$URL/$V/$ASSET" | sha256sum | cut -d' ' -f1)" = "$(sha256sum "$D/$ASSET" | cut -d' ' -f1)" ] || { echo "The package on the CDN differs; release.json NOT switched."; exit 1; }
pscp -batch -agent -q -hostkey "$HK" "$D/release.json.sig" "$H:$R/release.json.sig.new"
pscp -batch -agent -q -hostkey "$HK" "$D/release.json" "$H:$R/release.json.new"
plink -batch -agent -hostkey "$HK" "$H" "chmod 644 $R/release.json.new $R/release.json.sig.new && mv $R/release.json.sig.new $R/release.json.sig && mv $R/release.json.new $R/release.json"
curl -s "$URL/release.json" | cmp -s - "$D/release.json" && echo "Published $V: $URL/release.json" || { echo "release.json on the CDN differs"; exit 1; }
