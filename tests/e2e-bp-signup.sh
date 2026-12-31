#!/usr/bin/env bash
# Registration on a subdomain Multisite with BuddyPress (its /register page), and without it (wp-signup.php).
# Usage: WP="wp --path=..." tests/e2e-bp-signup.sh <network-domain> <server-ip> <mock-dir>
#   The fake broker (mock-oidc.php) must be set in the settings and run with MOCK_DIR=<mock-dir>.
#   Turn check_mx and check_domain_age off when there is no network.
set -u
NET=$1; IP=$2; MOCK=$3; SITE=http://$NET; WP=${WP:-wp}
fails=0; B=$(mktemp); J=$(mktemp)
check() { if [ "$1" = "$2" ]; then echo "PASS $3"; else echo "FAIL $3 (got '$1', want '$2')"; fails=$((fails+1)); fi; }
c() { curl -s --noproxy '*' --resolve "$NET:80:$IP" --resolve "bpsite.$NET:80:$IP" -b "$J" -c "$J" "$@"; }
ev() { $WP eval "$1" 2>/dev/null; }
opt() { ev '$o=(array)get_site_option("avid_settings",array()); $o["'"$1"'"]='"$2"'; update_site_option("avid_settings",$o);' >/dev/null; }
has() { grep -q -- "$1" "$B"; echo $?; }
person() { echo "{\"sub\":\"$1\",\"birthdate\":\"$2\",\"given_name\":\"Anna\",\"family_name\":\"Ozola\"}" > "$MOCK/next.json"; }
# $1 way, $2 user, $3 email, $4… extra curl args. Prints the final address.
reg() {
  local way=$1 u=$2 e=$3 btn=signup_submit; shift 3; [ "$way" = smartid ] && btn=avid_smartid
  rm -f "$J"; c "$SITE/register/" > "$B"
  local n; n=$(grep -o 'name="_wpnonce" value="[^"]*"' "$B" | tail -1 | sed 's/.*value="//;s/"//')
  c -L -o "$B" -w '%{url_effective}' "$SITE/register/" -d "avid_way=$way" -d "$btn=1" --data-urlencode "signup_username=$u" --data-urlencode "signup_email=$e" \
    -d signup_password=Str0ng-pass-9 -d signup_password_confirm=Str0ng-pass-9 -d signup_profile_field_ids=1 --data-urlencode "field_1=${NAME-Annija O\'Test}" -d "_wpnonce=$n" "$@"
}
signups() { ev 'global $wpdb; echo $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->base_prefix}signups WHERE '"$1"'");'; }
user() { ev '$u=get_user_by("login","'"$1"'"); echo $u ? '"$2"' : "none";'; }
clean() { ev 'require_once ABSPATH."wp-admin/includes/user.php"; require_once ABSPATH."wp-admin/includes/ms.php"; global $wpdb; $wpdb->query("DELETE FROM {$wpdb->base_prefix}signups WHERE user_login LIKE \"bp%\""); foreach(get_sites() as $s) if(str_starts_with($s->domain,"bpsite.")) wpmu_delete_blog($s->blog_id,true); foreach(["bpadult","bpsite","bpkid","bpnobp"] as $l){$u=get_user_by("login",$l); if($u) wpmu_delete_user($u->ID);}' >/dev/null; }
clean; opt bp_signup_button 1; opt smartid_only 0; opt kids_mode '"block"'

echo "-- BuddyPress page"
check "$(c -o /dev/null -w '%{redirect_url}' "$SITE/wp-signup.php")" "$SITE/register/" "wp-signup.php: BuddyPress' own redirect kept"
c "$SITE/register/" > "$B"
check "$(has 'id="avid-way-smartid"')$(has 'id="avid-way-email"')" 00 "both ways offered"
check "$(has 'Continue with Smart-ID')$(has 'name="avid_adult"')$(has 'name="avid_site"')" 000 "Smart-ID button, 16+ tick, own site"
check "$(has 'id="avid-site-note"')$(has "https://dev.$NET/")$(has '2139')" 001 "website note always there, no info symbol"
check "$(has signup_with_blog)" 1 "BuddyPress site option hidden"

echo "-- Smart-ID way"
person PNOLV-010190-10001 1990-01-01
check "$(reg smartid bpadult bpadult@gmail.com)$(has 'You must be 16 or older')" "$SITE/register/0" "16+ tick required"
reg smartid bpadult bp@mailinator.com -d avid_adult=1 >/dev/null; check "$(has 'Temporary email')" 0 "temp email refused"
NAME= reg smartid bpadult bpadult@gmail.com -d avid_adult=1 >/dev/null; check "$(has 'This is a required field')" 0 "required profile field"
reg smartid 'x' bpadult@gmail.com -d avid_adult=1 >/dev/null; check "$(has 'class="error\|bp-messages bp-feedback error')" 0 "bad username refused"
reg smartid bpadult bpadult@gmail.com -d avid_adult=1 -d _wpnonce=bad >/dev/null; check "$(has 'open too long')" 0 "expired form says so"
check "$(user bpadult 1)" none "no account before Smart-ID"
check "$(reg smartid bpadult bpadult@gmail.com -d avid_adult=1 -d field_1_visibility=friends)" "$SITE/" "Smart-ID → logged in on main site"
check "$(user bpadult 'get_user_meta($u->ID,"avid_age_verified",true)')" 1 "verified"
check "$(user bpadult '$u->first_name."|".$u->last_name."|".$u->display_name."|".xprofile_get_field_data(1,$u->ID)')" "Anna|Ozola|Annija O'Test|Annija O'Test" "Smart-ID name saved, chosen name shown"
check "$(signups "user_login='bpadult'")" 0 "no BuddyPress activation left over"
person PNOLV-020290-10002 1990-02-02
check "$(reg smartid bpsite bpsite@gmail.com -d avid_adult=1 -d avid_site=1)" "http://bpsite.$NET/wp-admin/" "own site made after Smart-ID"
person PNOLV-010515-20001 2015-05-01
url=$(reg smartid bpkid bpkid@gmail.com -d avid_adult=1); check "$url" "$SITE/register/?avid_msg=under_age" "under 16 → back to /register"
check "$(has 'shows you are under 16')$(user bpkid 1)" "0none" "message shown, no account"
echo '{"error":"access_denied"}' > "$MOCK/next.json"
reg smartid bpkid bpkid@gmail.com -d avid_adult=1 >/dev/null; check "$(has 'Smart-ID was cancelled')" 0 "cancelled Smart-ID message"

echo "-- Email and password way"
reg email bpmaila bpmaila@gmail.com >/dev/null; check "$(has 'You must be 16 or older')$(signups "user_login='bpmaila'")" 00 "16+ tick required, nothing saved"
reg email bpmailb bpmailb@mailinator.com -d avid_adult=1 >/dev/null; check "$(has 'Temporary email')" 0 "temp email refused"
reg email bpmailc bpmailc@gmail.com -d avid_adult=1 -d signup_with_blog=1 -d signup_blog_url=bpmailc -d signup_blog_title=X >/dev/null
check "$(signups "user_login='bpmailc'")$(signups "user_login='bpmailc' AND domain<>''")" 10 "sign-up saved, forged site ignored"
check "$(c -o /dev/null -w '%{http_code}' "$SITE/wp-json/buddypress/v1/signup" -d user_login=bprest -d user_email=bprest@gmail.com -d password=Str0ng-pass-9 -d 'signup_field_data[0][field_id]=1' -d 'signup_field_data[0][value]=X')$(signups "user_login='bprest'")" 4010 "REST sign-up closed"
opt bp_signup_button 0; c "$SITE/register/" > "$B"; check "$(has 'id="avid-way-email"')$(has 'Continue with Smart-ID')" 10 "setting off: only Smart-ID"
echo '{"error":"access_denied"}' > "$MOCK/next.json"
reg email bpmaild bpmaild@gmail.com -d avid_adult=1 >/dev/null; check "$(signups "user_login='bpmaild'")" 0 "forged email way refused"
opt bp_signup_button 1; opt oidc_client_id '""'; c "$SITE/register/" > "$B"; check "$(has 'Continue with Smart-ID')$(has 'name="avid_adult"')" 10 "Smart-ID not set up: only email way"; opt oidc_client_id '"test"'

echo "-- Email that already has an account"
taken=$(ev 'echo get_user_by("login","bpadult")->user_email;')
for way in smartid email; do
  reg $way bptaken "$taken" -d avid_adult=1 >/dev/null
  check "$(has '<p>This email address is already registered')$(has '&lt;')$(has 'account with this email address. <a href="[^"]*wp-login.php')" 010 "$way: plain message and login link"
done

echo "-- New email member logs in, 'only verified accounts' on"
ev '$u=wp_create_user("bpnew","Str0ng-pass-9","bpnew@example.com"); add_user_to_blog(1,$u,"subscriber");' >/dev/null
login() { rm -f "$J"; c "$SITE/wp-login.php" > "$B"; c -L -o /dev/null -w '%{url_effective}' "$SITE/wp-login.php" -d log=bpnew -d pwd=Str0ng-pass-9 -d "redirect_to=$SITE/" -d testcookie=1; }
opt require_verified 1; opt oidc_client_id '""'
check "$(login)" "$SITE/" "Smart-ID not set up: logs in normally"
c "$SITE/members/" > "$B"; check "$(has 'Smart-ID is not open')$(has 'logged-in')" 10 "other pages open too"
check "$(ev 'echo user_can(get_user_by("login","bpnew"),"edit_posts") ? 1 : 0;')" 0 "still cannot post"
rm -f "$J"; c "$SITE/wp-login.php" > "$B"; check "$(has 'avid-btn avid-primary')$(has 'id="user_pass"')" 10 "no Smart-ID button on the login page"
opt oidc_client_id '"test"'
login >/dev/null; check "$(c -o /dev/null -w '%{redirect_url}' "$SITE/members/" | grep -c 'action=avid_start&mode=verify')" 1 "set up: sent to Smart-ID"
c "$SITE/wp-login.php?loggedout=true" > "$B"; check "$(has 'avid-btn avid-primary')" 0 "set up: Smart-ID button back"
opt require_verified 0
ev 'require_once ABSPATH."wp-admin/includes/user.php"; require_once ABSPATH."wp-admin/includes/ms.php"; wpmu_delete_user(get_user_by("login","bpnew")->ID);' >/dev/null

echo "-- Without BuddyPress"
$WP plugin deactivate buddypress >/dev/null 2>&1; rm -f "$J"
check "$(c -o "$B" -w '%{http_code}' "$SITE/wp-signup.php")$(has 'name="avid_adult"')$(has 'Gimme a site')" 20000 "wp-signup.php works with our fields"
person PNOLV-030390-10003 1990-03-03
args=(); while IFS= read -r t; do n=$(sed -E "s/.*name=[\"']([^\"']+).*/\1/" <<<"$t"); v=$(sed -E "s/.*value=[\"']([^\"']*).*/\1/" <<<"$t"); args+=(--data-urlencode "$n=$v"); done < <(grep -oE "<input[^>]*type=[\"']hidden[^>]*>" "$B")
check "$(c -L -o "$B" -w '%{url_effective}' "$SITE/wp-signup.php" "${args[@]}" -d user_name=bpnobp -d user_email=bpnobp@gmail.com -d signup_for=user -d avid_adult=1)" "$SITE/" "Smart-ID → logged in"
check "$(user bpnobp 'get_user_meta($u->ID,"avid_age_verified",true)')" 1 "verified"
$WP plugin activate buddypress >/dev/null 2>&1
clean; opt kids_mode '"theatre"'
echo "$fails failed"; [ "$fails" = 0 ]
