#!/bin/bash
# Manual check, run as root on the cPanel test server: one certificate page, optionally pressing one of its buttons.
#   walk-takeover.sh USER THEME RECORD [install|elsewhere|here|claim]
set -uo pipefail
U="$1"; THEME="$2"; ID="$3"; DO="${4:-}"
J="$(mktemp)"; O="$(mktemp)"; trap 'rm -f "$J" "$O"' EXIT
txt() { sed -e 's/<script[^>]*>.*<\/script>//g' -e 's/<[^>]*>/ /g' "$O" | tr -s ' \n' ' ' | grep -o '&larr; .\{0,'"${1:-500}"'\}' | head -1; }
notice() { grep -o 'sp-notice__title">[^<]*' "$O" | cut -d'>' -f2 | tr '\n' '|'; echo; }
# the form field that belongs to the button with this "do" value
field() { grep -B3 "value=\"$1\"" "$O" | grep -o '[0-9a-f]\{64\}' | head -1; }

URL=$(whmapi1 create_user_session user="$U" service=cpaneld | awk '/ url:/{print $2}' | sed 's#https://[^/]*#https://127.0.0.1:2083#')
SESS=$(echo "$URL" | grep -o 'cpsess[0-9]*')
curl -skL -c "$J" -b "$J" -o /dev/null "$URL"
P="https://127.0.0.1:2083/$SESS/frontend/$THEME/sslplugin/index.live.php"

if [ "$DO" = "claim" ]; then
    curl -sk -b "$J" -o "$O" -w 'list %{http_code} ' "$P"; notice
    F=$(field claim)
    curl -sk -b "$J" -o "$O" -w 'view while moved %{http_code} ' "$P?page=view&id=$ID"; notice
    curl -sk -b "$J" -o "$O" -w 'claim %{http_code} ' --data-urlencode "sp_form=$F" -d do=claim "$P"; notice
    exit 0
fi
curl -sk -b "$J" -o "$O" -w 'view %{http_code} ' "$P?page=view&id=$ID"; txt 260; echo
echo "buttons: $(grep -o 'name="do" value="[a-z]*"' "$O" | cut -d'"' -f4 | tr '\n' ' ') links: $(grep -o 'page=reissue' "$O" | sort -u | tr '\n' ' ') cards: $(grep -o 'sp-subtitle">[^<]*' "$O" | cut -d'>' -f2 | tr '\n' '|')"
if [ -n "$DO" ]; then
    curl -sk -b "$J" -o "$O" -m 120 -w "$DO %{http_code} " --data-urlencode "sp_form=$(field "$DO")" -d "do=$DO" "$P?page=view&id=$ID"; notice; txt 200; echo
fi
