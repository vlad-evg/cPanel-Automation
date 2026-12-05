#!/bin/bash
# Manual check, run as root on the cPanel test server: "Replace now" on an installed certificate through the real pages.
#   walk-reissue.sh USER THEME RECORD
set -uo pipefail
U="$1"; THEME="$2"; ID="$3"
J="$(mktemp)"; O="$(mktemp)"; trap 'rm -f "$J" "$O"' EXIT
txt() { sed -e 's/<script[^>]*>.*<\/script>//g' -e 's/<[^>]*>/ /g' "$O" | tr -s ' \n' ' ' | grep -o '&larr; .\{0,'"${1:-500}"'\}' | head -1; }
field() { grep -o 'name="sp_form" value="[0-9a-f]*"' "$O" | grep -o '[0-9a-f]\{64\}' | head -1; }
notice() { grep -o 'sp-notice__title">[^<]*' "$O" | cut -d'>' -f2 | tr '\n' '|'; echo; }

URL=$(whmapi1 create_user_session user="$U" service=cpaneld | awk '/ url:/{print $2}' | sed 's#https://[^/]*#https://127.0.0.1:2083#')
SESS=$(echo "$URL" | grep -o 'cpsess[0-9]*')
curl -skL -c "$J" -b "$J" -o /dev/null "$URL"
P="https://127.0.0.1:2083/$SESS/frontend/$THEME/sslplugin/index.live.php"

echo "== view"; curl -sk -b "$J" -o "$O" -w '%{http_code} ' "$P?page=view&id=$ID"; echo "offers replace: $(grep -c 'page=reissue' "$O")  auto: $(sed -e 's/<[^>]*>/ /g' "$O" | tr -s ' \n' ' ' | grep -o 'Replaced automatically [A-Za-z0-9 ,]\{0,24\}')"
echo "== confirmation page"; curl -sk -b "$J" -o "$O" -w '%{http_code} ' "$P?page=reissue&id=$ID"; txt 900; echo
F=$(field)
echo "== send without the tick"; curl -sk -b "$J" -o "$O" -w '%{http_code} ' --data-urlencode "sp_form=$F" "$P?page=reissue&id=$ID"; notice
echo "== send with the tick"; curl -sk -b "$J" -o "$O" -m 280 -w '%{http_code} %{time_total}s ' --data-urlencode "sp_form=$F" -d confirm=1 "$P?page=reissue&id=$ID"; notice; txt 300; echo
echo "== send again"; curl -sk -b "$J" -o "$O" -w '%{http_code} ' --data-urlencode "sp_form=$F" -d confirm=1 "$P?page=reissue&id=$ID"; notice
