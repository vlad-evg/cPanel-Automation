#!/bin/bash
# Manual check, run as root on the cPanel test server: walks the plugin's cPanel pages as an account.
#   walk-pages.sh USER THEME < token
# Logs in with a one-time session, loads the list, posts the token through the real form, loads list and details.
set -uo pipefail
U="$1"; THEME="$2"; TOK="$(cat)"
J="$(mktemp)"; O="$(mktemp)"; trap 'rm -f "$J" "$O"' EXIT
txt() { sed -e 's/<script[^>]*>.*<\/script>//g' -e 's/<[^>]*>/ /g' "$O" | tr -s ' \n' ' ' | grep -o 'Certificates keep.\{0,'"${1:-400}"'\}\|Paste your token.\{0,'"${1:-400}"'\}\|&larr; Certificates.\{0,'"${1:-400}"'\}' | head -1 | sed "s/$TOK/<token>/g"; }

URL=$(whmapi1 create_user_session user="$U" service=cpaneld | awk '/ url:/{print $2}' | sed 's#https://[^/]*#https://127.0.0.1:2083#')
SESS=$(echo "$URL" | grep -o 'cpsess[0-9]*')
curl -skL -c "$J" -b "$J" -o /dev/null "$URL"
P="https://127.0.0.1:2083/$SESS/frontend/$THEME/sslplugin"

echo "== css: $(curl -sk -b "$J" -o /dev/null -w '%{http_code} %{content_type} %{size_download} bytes' "$P/assets/sslplugin.css")"
echo "== list (first use)";  curl -sk -b "$J" -o "$O" -w '%{http_code} ' "$P/index.live.php"; txt 260; echo
echo "   frame: $(grep -c 'sp-brand\|class="sp"' "$O") wrapper, stylesheet link $(grep -c 'assets/sslplugin.css' "$O")"
echo "== add (form)";        curl -sk -b "$J" -o "$O" -w '%{http_code} ' "$P/index.live.php?page=add"; txt 200; echo
F=$(grep -o 'name="sp_form" value="[0-9a-f]*"' "$O" | grep -o '[0-9a-f]\{64\}')
echo "   form field present: ${#F} chars"
echo "== add (POST without the form field)"; curl -sk -b "$J" -o "$O" -w '%{http_code} ' --data-urlencode "token=$TOK" "$P/index.live.php?page=add"; txt 200 | grep -o 'This page was open for too long[^.]*\.' ; echo
echo "== add (POST a wrong token)"; curl -sk -b "$J" -o "$O" -w '%{http_code} ' --data-urlencode "sp_form=$F" --data-urlencode "token=abc" "$P/index.live.php?page=add"; txt 600 | grep -o "We couldn.\{0,80\}"; echo
echo "== add (POST the token)"; curl -sk -b "$J" -o "$O" -w '%{http_code} ' --data-urlencode "sp_form=$F" --data-urlencode "token=$TOK" "$P/index.live.php?page=add"; txt 420; echo
ID=$(grep -o 'page=view&amp;id=[0-9a-f]\{16\}' "$O" | head -1 | grep -o '[0-9a-f]\{16\}$')
echo "   record $ID; token printed back: $(grep -c "$TOK" "$O")"
echo "== add (same token again)"; curl -sk -b "$J" -o "$O" -w '%{http_code} ' --data-urlencode "sp_form=$F" --data-urlencode "token=$TOK" "$P/index.live.php?page=add"; txt 600 | grep -o 'This token is already used.\{0,120\}'; echo
echo "== list";              curl -sk -b "$J" -o "$O" -w '%{http_code} ' "$P/index.live.php"; txt 330; echo
echo "== view";              curl -sk -b "$J" -o "$O" -w '%{http_code} ' "$P/index.live.php?page=view&id=$ID"; txt 520; echo
echo "RECORD=$ID"
