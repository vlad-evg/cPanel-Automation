#!/bin/bash
# Removes the plugin's program files. Run as root:  bash packaging/uninstall.sh
# Certificates stay installed and the accounts' own data (their home folders) is left alone.
set -uo pipefail
[ "$(id -u)" = 0 ] || { echo "Run as root."; exit 1; }

SRC="$(cd "$(dirname "$0")/.." && pwd)"
ID=sslplugin
FRONTEND=/usr/local/cpanel/base/frontend

PKG="$(mktemp -d)"
trap 'rm -rf "$PKG"' EXIT
mkdir "$PKG/$ID" && cp "$SRC/packaging/cpanel/install.json" "$SRC/packaging/cpanel/$ID.svg" "$PKG/$ID/"
tar -czf "$PKG/$ID.tar.gz" -C "$PKG" "$ID"

for THEME in jupiter meridian; do
    [ -d "$FRONTEND/$THEME" ] || continue
    /usr/local/cpanel/scripts/uninstall_plugin "$PKG/$ID.tar.gz" --theme "$THEME" >/dev/null 2>&1
    rm -rf "$FRONTEND/$THEME/$ID"
done

[ -f "/var/cpanel/apps/$ID.conf" ] && /usr/local/cpanel/bin/unregister_appconfig "$ID" >/dev/null 2>&1
[ -f "/usr/local/cpanel/3rdparty/$ID/bin/hook.php" ] && /usr/local/cpanel/bin/manage_hooks delete script "/usr/local/cpanel/3rdparty/$ID/bin/hook.php" >/dev/null 2>&1
rm -f "/etc/cron.d/$ID"
rm -rf "/usr/local/cpanel/whostmgr/docroot/cgi/$ID" "/usr/local/cpanel/3rdparty/$ID" "/usr/local/cpanel/3rdparty/$ID-update" "/usr/local/cpanel/whostmgr/addonfeatures/$ID" "/var/cpanel/$ID"
echo "Removed."
