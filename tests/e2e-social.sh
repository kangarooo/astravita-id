#!/usr/bin/env bash
# Social logins + email login link, against a local WordPress (SITE) and the
# fake provider in tests/mock-oidc.php on 127.0.0.1:8898.
# Usage: tests/e2e-social.sh <wordpress-dir> <mock-dir>   (tests/mu-social-mock.php must be in mu-plugins)
set -u
WP_DIR=$1; MOCK=$2; SITE=${SITE:-http://127.0.0.1:8897}
export WP_CLI_PHP_ARGS='-d error_reporting=24575'
wpc() { (cd "$WP_DIR" && wp "$@" 2>/dev/null); }
fails=0
check() { if [ "$1" = "$2" ]; then echo "PASS $3"; else echo "FAIL $3 (got '$1', want '$2')"; fails=$((fails+1)); fi; }
unent() { sed 's/&#038;/\&/g;s/&amp;/\&/g'; }
href() { grep -o "href=\"[^\"]*$1[^\"]*\"" | head -1 | sed 's/^href="//;s/"$//' | unent; }
btn() { grep -o "avid-p-$1\" href=\"[^\"]*\"" | head -1 | sed 's/.*href="//;s/"$//' | unent; }
opt() { wpc eval "\$o=(array)get_option('avid_settings'); \$o['$1']='$2'; update_option('avid_settings',\$o);" >/dev/null; }
login_pw() { rm -f "$1"; curl -s -o /dev/null -c "$1" -b "$1" --data-urlencode "log=$2" --data-urlencode pwd=pass12345 "$SITE/wp-login.php"; }
go() { curl -s -L -o /tmp/avid_soc.html -w '%{url_effective}' -b "$1" -c "$1" "$2"; }

for u in sara tom plain kidd; do wpc user delete $u --yes >/dev/null; done
for u in sara tom plain kidd; do wpc user create $u $u@example.com --user_pass=pass12345 >/dev/null; done
wpc user meta update sara avid_age_verified 1 >/dev/null
wpc user meta update tom avid_age_verified 1 >/dev/null
wpc user meta update kidd avid_kid 1 >/dev/null
for k in google x; do opt sp_${k}_on 1; opt sp_${k}_id ${k}-client; opt sp_${k}_secret test-secret; done
opt magic_link 1; opt method_password 1; opt smartid_only 0; opt require_verified 0
rm -f "$WP_DIR/wp-content/avid-mail.txt"

# 1) The login page lists every switched-on option.
curl -s "$SITE/wp-login.php" > /tmp/avid_login.html
for t in 'Log in with Smart-ID' 'avid-p-google' 'avid-p-x' 'Email me a login link' 'or with password'; do
  grep -q "$t" /tmp/avid_login.html; check $? 0 "login page shows: $t"
done
grep -q 'avid-p-facebook' /tmp/avid_login.html; check $? 1 "providers that are off are not shown"

# 2) A social account that nobody linked does not log in and creates no account.
echo '{"sub":"g-111"}' > "$MOCK/social.json"
J=/tmp/avid_j0; rm -f $J
url=$(go $J "$(btn google < /tmp/avid_login.html)")
case "$url" in *avid_msg=social_not_linked*) r=ok;; *) r=$url;; esac; check "$r" ok "unlinked Google: told to link it first"
grep -q wordpress_logged_in $J; check $? 1 "unlinked Google: not logged in"

# 3) Verified member links Google in the profile, then logs in with it.
JS=/tmp/avid_js; login_pw $JS sara
curl -s -b $JS "$SITE/wp-admin/profile.php" > /tmp/avid_prof.html
grep -q 'My login connections' /tmp/avid_prof.html; check $? 0 "profile shows My login connections"
url=$(go $JS "$(href 'p=google&#038;mode=link' < /tmp/avid_prof.html)")
case "$url" in *avid_linked=google*) r=ok;; *) r=$url;; esac; check "$r" ok "Google linked"
check "$(wpc user meta get sara avid_link_google | wc -c)" "65" "only a hash is stored"
J=/tmp/avid_j1; rm -f $J
curl -s -c $J -b $J "$SITE/wp-login.php" > /tmp/avid_login.html
go $J "$(btn google < /tmp/avid_login.html)" >/dev/null
curl -s -b $J "$SITE/wp-admin/profile.php" | grep -q 'value="sara"'; check $? 0 "Google button logs in as sara"

# 4) The same Google account cannot be linked to a second member.
JT=/tmp/avid_jt; login_pw $JT tom
curl -s -b $JT "$SITE/wp-admin/profile.php" > /tmp/avid_prof.html
url=$(go $JT "$(href 'p=google&#038;mode=link' < /tmp/avid_prof.html)")
case "$url" in *social_linked_elsewhere*) r=ok;; *) r=$url;; esac; check "$r" ok "second member cannot link the same Google"

# 5) X (secret in Basic auth, id nested in data.id) links and logs in.
echo '{"sub":"x-777"}' > "$MOCK/social.json"
curl -s -b $JT "$SITE/wp-admin/profile.php" > /tmp/avid_prof.html
url=$(go $JT "$(href 'p=x&#038;mode=link' < /tmp/avid_prof.html)")
case "$url" in *avid_linked=x*) r=ok;; *) r=$url;; esac; check "$r" ok "X linked"
J=/tmp/avid_j2; rm -f $J
curl -s -c $J -b $J "$SITE/wp-login.php" > /tmp/avid_login.html
go $J "$(btn x < /tmp/avid_login.html)" >/dev/null
curl -s -b $J "$SITE/wp-admin/profile.php" | grep -q 'value="tom"'; check $? 0 "X button logs in as tom"

# 6) Cancelled at the provider.
echo '{"error":"access_denied"}' > "$MOCK/social.json"
url=$(go /tmp/avid_j3 "$(btn google < /tmp/avid_login.html)")
case "$url" in *social_cancelled*) r=ok;; *) r=$url;; esac; check "$r" ok "cancel shows a message"

# 7) Not verified / kids accounts cannot link.
for u in plain kidd; do
  JP=/tmp/avid_jp; login_pw $JP $u
  curl -s -b $JP "$SITE/wp-admin/profile.php" > /tmp/avid_prof.html
  grep -q 'mode=link' /tmp/avid_prof.html; check $? 1 "$u gets no Connect button"
  url=$(go $JP "$(curl -s -b $JP "$SITE/wp-login.php?action=avid_social&p=google&mode=link" -o /dev/null -w '%{redirect_url}')")
  case "$url" in *link_not_allowed*|*error*) r=ok;; *) r=$url;; esac; check "$r" ok "$u cannot start linking"
done

# 8) Disconnect.
curl -s -b $JS "$SITE/wp-admin/profile.php" > /tmp/avid_prof.html
go $JS "$(href 'action=avid_unlink' < /tmp/avid_prof.html)" >/dev/null
check "$(wpc user meta get sara avid_link_google)" "" "Disconnect removes the link"

# 9) Email login link.
curl -s -c /tmp/avid_jm -b /tmp/avid_jm "$SITE/wp-login.php?action=avid_magic" > /tmp/avid_m.html
nonce=$(grep -o 'name="_wpnonce" value="[^"]*"' /tmp/avid_m.html | sed 's/.*value="//;s/"//')
curl -s -b /tmp/avid_jm -c /tmp/avid_jm --data-urlencode avid_email=sara@example.com --data-urlencode _wpnonce=$nonce "$SITE/wp-login.php?action=avid_magic" > /tmp/avid_m.html
grep -q 'login link is on its way' /tmp/avid_m.html; check $? 0 "magic link: same answer shown"
link=$(grep -o 'http[^ ]*avid_magic_go[^ ]*' "$WP_DIR/wp-content/avid-mail.txt")
check "$(head -1 "$WP_DIR/wp-content/avid-mail.txt")" "sara@example.com" "magic link emailed to sara"
J=/tmp/avid_j4; rm -f $J
mu=$(echo "$link" | sed 's/.*[?&]u=\([0-9]*\).*/\1/'); mt=$(echo "$link" | sed 's/.*[?&]t=\([a-f0-9]*\).*/\1/')
url=$(go /tmp/avid_j6 "$SITE/wp-login.php?action=avid_magic_go&u=$mu&t=wrong")
case "$url" in *magic_invalid*) r=ok;; *) r=$url;; esac; check "$r" ok "wrong token refused"
go $J "$link" >/dev/null; go $J "$link" >/dev/null
grep -q 'Log in as sara' /tmp/avid_soc.html; check $? 0 "opening the link (twice, after a wrong try) only asks to confirm"
grep -q wordpress_logged_in $J; check $? 1 "opening the link alone does not log in"
curl -s -L -o /dev/null -b $J -c $J -d "u=$mu" -d "t=$mt" "$SITE/wp-login.php?action=avid_magic_go"
grep -q wordpress_logged_in $J; check $? 0 "magic link logs in"
url=$(go /tmp/avid_j5 "$link")
case "$url" in *magic_invalid*) r=ok;; *) r=$url;; esac; check "$r" ok "magic link works only once"
rm -f "$WP_DIR/wp-content/avid-mail.txt"
for e in plain@example.com kidd@example.com nobody@example.com; do
  curl -s -b /tmp/avid_jm --data-urlencode avid_email=$e --data-urlencode _wpnonce=$nonce "$SITE/wp-login.php?action=avid_magic" > /tmp/avid_m.html
  grep -q 'login link is on its way' /tmp/avid_m.html && [ ! -f "$WP_DIR/wp-content/avid-mail.txt" ]; check $? 0 "no link sent to $e, same answer"
done

# 10) Smart-ID only hides and blocks everything else.
opt smartid_only 1
curl -s "$SITE/wp-login.php" > /tmp/avid_login.html
grep -qE 'avid-p-google|Email me a login link|or with password' /tmp/avid_login.html; check $? 1 "Smart-ID only: other options hidden"
grep -q 'Log in with Smart-ID' /tmp/avid_login.html; check $? 0 "Smart-ID only: Smart-ID button stays"
opt smartid_only 0

echo; [ $fails = 0 ] && echo "ALL PASSED" || echo "$fails FAILED"
