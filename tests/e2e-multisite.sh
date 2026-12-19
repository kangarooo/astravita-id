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
R=(--resolve "$NET:80:$IP" --resolve "annaozola.$NET:80:$IP" --resolve "kidkid.$NET:80:$IP" --resolve "siteowner.$NET:80:$IP")

# Sign up on wp-signup.php: $1 jar, $2 user, $3 email, $4 tick 16+, $5 signup_for (user|blog). Prints final URL.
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
    $hidden --data-urlencode "user_name=$2" --data-urlencode "user_email=$3" --data-urlencode signup_for=${5:-user} $adult \
    "$SITE/wp-signup.php"
}
count() { wpc eval "global \$wpdb; echo \$wpdb->get_var(\"SELECT COUNT(*) FROM {\$wpdb->base_prefix}avid_attempts WHERE $1\");"; }

wpc eval 'global $wpdb; $wpdb->query("DELETE FROM {$wpdb->base_prefix}avid_attempts");' >/dev/null
for d in annaozola kidkid siteowner; do sid=$(wpc site list --field=blog_id --domain=$d.$NET); [ -n "$sid" ] && wpc site delete $sid --yes >/dev/null; wpc user delete $d --network --yes >/dev/null; done

# 1) Temp email refused on wp-signup.php.
J=$(mktemp); rm -f "$J"
echo '{"sub":"PNOLV-010190-12345","birthdate":"1990-01-01","given_name":"Anna"}' > "$MOCK/next.json"
signup "$J" annaozola anna@mailinator.com 1 >/dev/null
grep -q "Temporary email" /tmp/avid_ms_body.html; check $? 0 "temp email refused on wp-signup"

# 3) Real email + adult → account only, no site yet; lands on the main site.
url=$(signup "$J" annaozola anna.ozola@gmail.com 1)
check "$url" "$SITE/" "adult lands on main site"
check "$(wpc user get annaozola --field=user_email)" "anna.ozola@gmail.com" "user created"
check "$(wpc user meta get annaozola avid_age_verified)" "1" "user age verified"
check "$(wpc site list --field=blog_id --domain=annaozola.$NET | wc -l)" "0" "no site made at sign-up"
check "$(count "email='anna@mailinator.com' AND verdict='disposable'")" "1" "temp try logged in network table"

# 4) AstraVita bar on the main site with a "Create my site" button.
curl -s "${R[@]}" -b "$J" "$SITE/" > /tmp/avid_ms_home.html
grep -q 'id="avid-bar"' /tmp/avid_ms_home.html; check $? 0 "bar on main site"
grep -q 'Create my site' /tmp/avid_ms_home.html; check $? 0 "Create my site button"

# 5) Press "Create my site" → annaozola.avtest.test, member is admin, lands in its dashboard.
nonce=$(grep -o 'name="_wpnonce" value="[^"]*"' /tmp/avid_ms_home.html | head -1 | sed 's/.*value="//;s/"//')
url=$(curl -s -L -o /dev/null -w '%{url_effective}' "${R[@]}" -b "$J" -c "$J" --data-urlencode action=avid_create_site --data-urlencode "_wpnonce=$nonce" "$SITE/wp-admin/admin-post.php")
check "$url" "http://annaozola.$NET/wp-admin/" "lands in own site dashboard"
check "$(wpc user list --url=annaozola.$NET --role=administrator --field=user_login)" "annaozola" "member is admin of own site"
r=$(wpc eval '$u=get_user_by("login","annaozola"); echo AVID_Multisite::create_member_site($u->ID);'); check "$r" "0" "no second site"
r=$(wpc eval '$u=get_user_by("login","annaozola"); wp_set_current_user($u->ID); $r=wpmu_validate_blog_signup("othername","Other",$u); echo $r["errors"]->get_error_message("blogname");')
case "$r" in *"without a site"*|*"must be your username"*) r=0;; *) r=1;; esac; check $r 0 "other site name refused for member"

# 6) Themes: free site gets only main themes, paid site also its own.
SID=$(wpc site list --field=blog_id --domain=annaozola.$NET)
wpc theme enable twentytwentythree --network >/dev/null; wpc theme enable twentytwentyfour --network >/dev/null
wpc theme enable ipsum --url=annaozola.$NET >/dev/null
wpc eval '$o=get_site_option("avid_settings"); $o["ms_free_themes"]="twentytwentyfour"; update_site_option("avid_settings",$o);'
themes() { wpc eval "echo implode(',', array_keys(WP_Theme::get_allowed($SID)));"; }
check "$(themes)" "twentytwentyfour" "free site: main themes only"
wpc eval "update_site_meta($SID,'avid_plan','paid');"
case "$(themes)" in *twentytwentythree*ipsum*|*ipsum*twentytwentythree*) r=0;; *) r=1;; esac; check $r 0 "paid site: all themes + own theme"
wpc eval "update_site_meta($SID,'avid_plan','free'); \$o=get_site_option('avid_settings'); \$o['ms_free_themes']=''; update_site_option('avid_settings',\$o);"

# 7) Bar on member site too.
curl -s "${R[@]}" "http://annaozola.$NET/" | grep -q 'id="avid-bar"'; check $? 0 "bar on member site"

# 8) Under 16 → kids account in the theatre, cannot create a site, kept out of member sites.
J2=$(mktemp); rm -f "$J2"
echo '{"sub":"PNOLV-010511-22345","birthdate":"2011-05-01"}' > "$MOCK/next.json"
url=$(signup "$J2" kidkid kid.real@gmail.com 1)
check "$url" "$SITE/theatre/" "under-16 lands in the theatre"
check "$(wpc user meta get kidkid avid_kid)" "1" "kids account created"
r=$(wpc eval '$u=get_user_by("login","kidkid"); echo AVID_Multisite::may_create_site($u->ID)?"yes":"no";'); check "$r" "no" "kid cannot create a site"
url=$(curl -s -L -o /dev/null -w '%{url_effective}' "${R[@]}" -b "$J2" "$SITE/?p=1")
check "$url" "$SITE/theatre/" "kid sent back to the theatre"

# 8b) "Gimme a site!" at sign-up → site made right after Smart-ID, lands in its dashboard.
J3=$(mktemp); rm -f "$J3"
echo '{"sub":"PNOLV-050585-12345","birthdate":"1985-05-05"}' > "$MOCK/next.json"
url=$(signup "$J3" siteowner site.owner@gmail.com 1 blog)
check "$url" "http://siteowner.$NET/wp-admin/" "chose a site: made after Smart-ID"
curl -s "${R[@]}" "$SITE/wp-signup.php" | grep -q 'Gimme a site'; check $? 0 "site / username choice shown"

# 9) Activity post copied to own site when the member turned it on.
r=$(wpc eval '$u=get_user_by("login","annaozola"); if(!$u){echo "no user";return;} update_user_meta($u->ID,"avid_share_to_site",1); AVID_Multisite::share_activity_to_site("Hello from AstraVita activity stream today", $u->ID, 77); switch_to_blog(AVID_Multisite::own_site_id($u->ID)); $p=get_posts(["meta_key"=>"_avid_activity_id","meta_value"=>77,"post_status"=>"publish"]); echo count($p);')
check "$r" "1" "activity post copied to member's own site"

echo; [ $fails = 0 ] && echo "ALL PASSED" || echo "$fails FAILED"
