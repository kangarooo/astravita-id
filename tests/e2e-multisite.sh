#!/usr/bin/env bash
# End-to-end test for a subdomain Multisite (network domain avtest.test).
# Usage: tests/e2e-multisite.sh <wordpress-dir> <mock-dir> <server-ip>
#   The fake broker must run at http://<server-ip>:8898 with MOCK_DIR=<mock-dir>.
set -u
WP_DIR=$1; MOCK=$2; IP=$3; NET=avtest.test; SITE=http://$NET
export WP_CLI_PHP_ARGS='-d error_reporting=24575'
wpc() { (cd "$WP_DIR" && wp "$@" 2>/dev/null); }
fails=0
check() { if [ "$1" = "$2" ]; then echo "PASS $3"; else echo "FAIL $3 (got '$1', want '$2')"; fails=$((fails+1)); fi; }
R=(--resolve "$NET:80:$IP" --resolve "annaozola.$NET:80:$IP" --resolve "kidkid.$NET:80:$IP")

# Sign up on wp-signup.php: $1 jar, $2 user, $3 email, $4 tick 16+. Prints final URL.
signup() {
  local form; form=$(curl -s "${R[@]}" -b "$1" -c "$1" "$SITE/wp-signup.php")
  local hidden; hidden=$(python3 -c '
import re,sys,shlex
html=sys.stdin.read()
for m in re.finditer(r"<input[^>]*type=[\x27\"]hidden[\x27\"][^>]*>", html):
    t=m.group(0); n=re.search(r"name=[\x27\"]([^\x27\"]+)",t); v=re.search(r"value=[\x27\"]([^\x27\"]*)",t)
    if n: print("--data-urlencode", shlex.quote(n.group(1)+"="+(v.group(1) if v else "")))
' <<<"$form" | tr '\n' ' ')
  local adult=""; [ "$4" = 1 ] && adult="--data-urlencode avid_adult=1"
  eval curl -s -L -o /tmp/avid_ms_body.html -w '%{url_effective}' "${R[*]/#/}" -b "$1" -c "$1" \
    $hidden --data-urlencode "user_name=$2" --data-urlencode "user_email=$3" --data-urlencode signup_for=blog $adult \
    "$SITE/wp-signup.php"
}
count() { wpc eval "global \$wpdb; echo \$wpdb->get_var(\"SELECT COUNT(*) FROM {\$wpdb->base_prefix}avid_attempts WHERE $1\");"; }

wpc eval 'global $wpdb; $wpdb->query("DELETE FROM {$wpdb->base_prefix}avid_attempts");' >/dev/null

# 1) Temp email refused on wp-signup.php.
J=$(mktemp); rm -f "$J"
echo '{"sub":"PNOLV-010190-12345","birthdate":"1990-01-01","given_name":"Anna"}' > "$MOCK/next.json"
signup "$J" annaozola anna@mailinator.com 1 >/dev/null
grep -q "Temporary email" /tmp/avid_ms_body.html; check $? 0 "temp email refused on wp-signup"

# 2) Missing 16+ tick refused.
signup "$J" annaozola anna.ozola@gmail.com 0 >/dev/null
grep -q "must be 16 or older" /tmp/avid_ms_body.html; check $? 0 "missing 16+ tick refused"

# 3) Real email + adult → account + own site annaozola.avtest.test, lands in its dashboard.
url=$(signup "$J" annaozola anna.ozola@gmail.com 1)
check "$url" "http://annaozola.$NET/wp-admin/" "lands in own site dashboard"
check "$(wpc user get annaozola --field=user_email)" "anna.ozola@gmail.com" "user created"
check "$(wpc user meta get annaozola avid_age_verified)" "1" "user age verified"
SID=$(wpc site list --field=blog_id --domain=annaozola.$NET)
[ -n "$SID" ]; check $? 0 "site annaozola.$NET created"
check "$(wpc user list --url=annaozola.$NET --role=administrator --field=user_login)" "annaozola" "member is admin of own site"
check "$(count "email='anna@mailinator.com' AND verdict='disposable'")" "1" "temp try logged in network table"

# 4) Under age: no account, message on wp-signup.
J2=$(mktemp); rm -f "$J2"
echo '{"sub":"PNOLV-010511-22345","birthdate":"2011-05-01"}' > "$MOCK/next.json"
url=$(signup "$J2" kidkid kid.real@gmail.com 1)
case "$url" in *wp-signup.php?avid_msg=under_age*) r=0;; *) r=1;; esac; check $r 0 "under age sent back to wp-signup"
grep -q "Smart-ID shows you are under 16" /tmp/avid_ms_body.html; check $? 0 "under-age message shown"
wpc user get kidkid >/dev/null; check $? 1 "no account for under-age"

# 5) Members may only create a site named after themselves.
r=$(wpc eval '$u=get_user_by("login","annaozola"); wp_set_current_user($u->ID); $r=wpmu_validate_blog_signup("othername","Other",$u); echo $r["errors"]->get_error_message("blogname");')
case "$r" in *"must be your username"*) r=0;; *) r=1;; esac; check $r 0 "other site name refused for member"

# 6) AstraVita bar on member site, not on main site.
curl -s "${R[@]}" "http://annaozola.$NET/" | grep -q 'id="avid-bar"'; check $? 0 "bar shown on member site"
curl -s "${R[@]}" "$SITE/" | grep -q 'id="avid-bar"'; check $? 1 "no bar on main site"

# 7) Activity post copied to own site when the member turned it on.
r=$(wpc eval '$u=get_user_by("login","annaozola"); if(!$u){echo "no user";return;} update_user_meta($u->ID,"avid_share_to_site",1); AVID_Multisite::share_activity_to_site("Hello from AstraVita activity stream today", $u->ID, 77); switch_to_blog(AVID_Multisite::own_site_id($u->ID)); $p=get_posts(["meta_key"=>"_avid_activity_id","meta_value"=>77,"post_status"=>"publish"]); echo count($p);')
check "$r" "1" "activity post copied to member's own site"

echo; [ $fails = 0 ] && echo "ALL PASSED" || echo "$fails FAILED"
