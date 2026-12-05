#!/bin/bash
# Manual check, run as root on the cPanel test server: adds a token and places the order through the real pages.
#   walk-enroll.sh USER THEME DOMAIN < token
set -uo pipefail
U="$1"; THEME="$2"; DOMAIN="$3"; TOK="$(cat)"
J="$(mktemp)"; O="$(mktemp)"; trap 'rm -f "$J" "$O"' EXIT
txt() { sed -e 's/<script[^>]*>.*<\/script>//g' -e 's/<[^>]*>/ /g' "$O" | tr -s ' \n' ' ' | grep -o '&larr; .\{0,'"${1:-500}"'\}' | head -1 | sed "s/$TOK/<token>/g"; }
field() { grep -o 'name="sp_form" value="[0-9a-f]*"' "$O" | grep -o '[0-9a-f]\{64\}' | head -1; }

URL=$(whmapi1 create_user_session user="$U" service=cpaneld | awk '/ url:/{print $2}' | sed 's#https://[^/]*#https://127.0.0.1:2083#')
SESS=$(echo "$URL" | grep -o 'cpsess[0-9]*')
curl -skL -c "$J" -b "$J" -o /dev/null "$URL"
P="https://127.0.0.1:2083/$SESS/frontend/$THEME/sslplugin/index.live.php"

curl -sk -b "$J" -o "$O" "$P?page=add"
curl -sk -b "$J" -o "$O" -w 'add %{http_code}\n' --data-urlencode "sp_form=$(field)" --data-urlencode "token=$TOK" "$P?page=add"
ID=$(grep -o 'page=configure&amp;id=[0-9a-f]\{16\}' "$O" | head -1 | grep -o '[0-9a-f]\{16\}$')
[ -n "${RECORD:-}" ] && ID="$RECORD"
echo "record $ID (Continue leads to configure: $([ -n "$ID" ] && echo yes || echo NO))"

echo "== configure (form)"; curl -sk -b "$J" -o "$O" -w '%{http_code} ' "$P?page=configure&id=$ID"; txt 330; echo
echo "   domains offered: $(grep -o 'name="domain" value="[^"]*"' "$O" | cut -d'"' -f4 | tr '\n' ' ')"
F=$(field)
echo "== configure (bad contact)"; curl -sk -b "$J" -o "$O" -w '%{http_code} ' --data-urlencode "sp_form=$F" --data-urlencode "domain=$DOMAIN" -d first_name=T -d last_name=Sandbox -d email=nope -d phone=1 "$P?page=configure&id=$ID"; grep -o 'class="sp-error"[^>]*>[^<]*' "$O" | cut -d'>' -f2 | tr '\n' '|'; echo
echo "== configure (send)"; curl -sk -b "$J" -o "$O" -m 280 -w '%{http_code} %{time_total}s ' --data-urlencode "sp_form=$F" --data-urlencode "domain=$DOMAIN" -d proof=auto -d first_name=Test -d last_name=Sandbox --data-urlencode "email=test@ggssl.com" --data-urlencode "phone=+37100000000" -d key_type="${KEYTYPE:-rsa-2048}" "$P?page=configure&id=$ID"; txt 700; echo
[ -n "${STOP_AFTER_SEND:-}" ] && { echo "RECORD=$ID"; exit 0; }   # leave the rest to the background job
echo "== view again"; curl -sk -b "$J" -o "$O" -w '%{http_code} ' "$P?page=view&id=$ID"; txt 420; echo
echo "== proof"; grep -o 'class="sp-badge[^>]*>[^<]*' "$O" | cut -d'>' -f2 | tr '\n' '|'; echo; grep -o 'http://[^<]*pki-validation/[^<]*' "$O" | head -2
echo "== check again"; curl -sk -b "$J" -o "$O" -w '%{http_code} ' --data-urlencode "sp_form=$(grep -B3 'value="check"' "$O" | grep -o '[0-9a-f]\{64\}' | head -1)" -d do=check "$P?page=view&id=$ID"; grep -o 'sp-notice__title">[^<]*' "$O" | cut -d'>' -f2 | tr '\n' '|'; echo
echo "== list"; curl -sk -b "$J" -o "$O" -w '%{http_code} ' "$P"; sed -e 's/<[^>]*>/ /g' "$O" | tr -s ' \n' ' ' | grep -o 'Domain Status.\{0,200\}'
echo "RECORD=$ID"
