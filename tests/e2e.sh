#!/usr/bin/env bash
# End-to-end test against a local WordPress (http://127.0.0.1:8899) and the
# fake broker (http://127.0.0.1:8898). Usage: tests/e2e.sh <wordpress-dir> <mock-dir>
set -u
WP_DIR=$1; MOCK=$2; SITE=${SITE:-http://127.0.0.1:8897}
export WP_CLI_PHP_ARGS='-d error_reporting=24575'
wpc() { (cd "$WP_DIR" && wp "$@" 2>/dev/null); }
fails=0
check() { if [ "$1" = "$2" ]; then echo "PASS $3"; else echo "FAIL $3 (got '$1', want '$2')"; fails=$((fails+1)); fi; }

# Register: $1 jar, $2 login, $3 email, $4 tick 16+ (1/0). Prints final URL.
register() {
  local adult=(); [ "$4" = 1 ] && adult=(--data-urlencode avid_adult=1)
  curl -s -L -o /tmp/avid_body.html -w '%{url_effective}' -b "$1" -c "$1" \
    --data-urlencode "user_login=$2" --data-urlencode "user_email=$3" "${adult[@]}" \
    "$SITE/wp-login.php?action=register"
}
setopt() { wpc eval "\$o=(array)get_option('avid_settings'); \$o['$1']='$2'; update_option('avid_settings',\$o);" >/dev/null; }
count() { wpc eval "global \$wpdb; echo \$wpdb->get_var(\"SELECT COUNT(*) FROM {\$wpdb->prefix}avid_attempts WHERE $1\");"; }

wpc eval 'global $wpdb; $wpdb->query("DELETE FROM {$wpdb->prefix}avid_attempts");' >/dev/null
wpc user delete anna --yes >/dev/null

# 1) Temp email first, then a real email, Smart-ID says adult → account created.
J1=$(mktemp); rm -f "$J1"
echo '{"sub":"PNOLV-010190-12345","birthdate":"1990-01-01","given_name":"Anna","family_name":"Ozola"}' > "$MOCK/next.json"
register "$J1" anna anna@mailinator.com 1 >/dev/null
grep -q "Temporary email" /tmp/avid_body.html; check $? 0 "temp email shows error"
url=$(register "$J1" anna anna.ozola@gmail.com 1)
check "$url" "$SITE/" "real email + adult Smart-ID ends logged in on home"
check "$(wpc user get anna --field=user_email)" "anna.ozola@gmail.com" "account created with the real email"
check "$(wpc user meta get anna avid_age_verified)" "1" "account marked age verified"
check "$(count "email='anna@mailinator.com' AND verdict='disposable'")" "1" "temp try logged"

# 2) Ticks 16+ but Smart-ID shows 15 → kids account, sent to the theatre, flagged.
for u in kid honest nokid; do wpc user delete $u --yes >/dev/null; done
J2=$(mktemp); rm -f "$J2"
echo '{"sub":"PNOLV-010511-22345","birthdate":"2011-05-01"}' > "$MOCK/next.json"
url=$(register "$J2" kid kid.real@gmail.com 1)
check "$url" "$SITE/theatre/" "under-16 lands in the theatre"
check "$(wpc user meta get kid avid_kid)" "1" "kids account created"
check "$(wpc user meta get kid avid_age_verified 2>/dev/null)" "" "kids account not age verified"
check "$(count "smartid_result='under_age' AND claimed_adult=1")" "1" "said 16+ but under age logged"
url=$(curl -s -L -o /dev/null -w '%{url_effective}' -b "$J2" "$SITE/?p=1")
check "$url" "$SITE/theatre/" "kid opening another page is sent to the theatre"
r=$(wpc eval '$u=get_user_by("login","kid"); echo user_can($u,"edit_posts")?"yes":"no";'); check "$r" "no" "kid cannot post"

# 3) Does not tick 16+ (honest kid) → Smart-ID → kids account, not flagged as lying.
J3=$(mktemp); rm -f "$J3"
echo '{"sub":"PNOLV-020612-22345","birthdate":"2012-06-02"}' > "$MOCK/next.json"
url=$(register "$J3" honest honest.kid@gmail.com 0)
check "$url" "$SITE/theatre/" "honest under-16 also gets the theatre"
check "$(count "smartid_result='under_age' AND claimed_adult=0 AND user_id>0")" "1" "honest kid logged without the lie flag"

# 3b) "No account under 16" mode: tick required, Smart-ID under 16 refused.
setopt kids_mode block
J3b=$(mktemp); rm -f "$J3b"
register "$J3b" nokid nokid@gmail.com 0 >/dev/null
grep -q "must be 16 or older" /tmp/avid_body.html; check $? 0 "block mode: missing 16+ tick shows error"
echo '{"sub":"PNOLV-030713-22345","birthdate":"2013-07-03"}' > "$MOCK/next.json"
url=$(register "$J3b" nokid nokid@gmail.com 1)
case "$url" in *avid_msg=under_age*) r=0;; *) r=1;; esac; check $r 0 "block mode: under-age sent back"
wpc user get nokid >/dev/null; check $? 1 "block mode: no account"
setopt kids_mode theatre

# 4) Cancels Smart-ID.
J4=$(mktemp); rm -f "$J4"
echo '{"error":"access_denied"}' > "$MOCK/next.json"
url=$(register "$J4" cancel cancel.me@gmail.com 1)
case "$url" in *avid_msg=cancelled*) r=0;; *) r=1;; esac; check $r 0 "cancelled Smart-ID handled"

# 5) Login with Smart-ID for the existing account.
J5=$(mktemp); rm -f "$J5"
echo '{"sub":"PNOLV-010190-12345","birthdate":"1990-01-01"}' > "$MOCK/next.json"
start=$(curl -s -b "$J5" -c "$J5" "$SITE/wp-login.php" | grep -o 'href="[^"]*action=avid_start[^"]*"' | head -1 | sed 's/href="//;s/"$//;s/&#038;/\&/g;s/&amp;/\&/g')
curl -s -L -o /dev/null -b "$J5" -c "$J5" "$start"
grep -q wordpress_logged_in "$J5"; check $? 0 "Smart-ID login sets the login cookie"

# 6) Smart-ID only: password login refused, admin bypass not defined.
wpc option patch update avid_settings smartid_only 1 >/dev/null
code=$(curl -s -o /tmp/avid_body.html -w '%{http_code}' -c /tmp/avid_pw -b /tmp/avid_pw \
  --data-urlencode log=admin --data-urlencode pwd=admin "$SITE/wp-login.php")
grep -q "login method is turned off" /tmp/avid_body.html; check $? 0 "password login refused in Smart-ID only mode"
wpc option patch update avid_settings smartid_only 0 >/dev/null

# 6b) AstraVita bar on the site.
curl -s "$SITE/" | grep -q 'id="avid-bar"'; check $? 0 "AstraVita bar shown"
curl -s -b "$J2" "$SITE/theatre/" | grep -q 'href="[^"]*theatre/"'; check $? 0 "kid bar links the theatre"

# 7) Report page renders with the flags.
curl -s -c /tmp/avid_adm -b /tmp/avid_adm --data-urlencode log=admin --data-urlencode pwd=admin "$SITE/wp-login.php" -o /dev/null
curl -s -b /tmp/avid_adm "$SITE/wp-admin/users.php?page=avid-attempts" -o /tmp/avid_report.html
grep -q "Temp email first, then another email" /tmp/avid_report.html; check $? 0 "report shows temp-then-real flag"
grep -q "Said 16+, Smart-ID shows under age" /tmp/avid_report.html; check $? 0 "report shows lied-about-age flag"

echo; [ $fails = 0 ] && echo "ALL PASSED" || echo "$fails FAILED"
