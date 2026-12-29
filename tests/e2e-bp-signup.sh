#!/usr/bin/env bash
# BuddyPress form as the second way to register, on a Multisite with BuddyPress active.
# Usage: WP="wp --path=..." tests/e2e-bp-signup.sh <network-domain> <server-ip>
set -u
NET=$1; IP=$2; SITE=http://$NET; WP=${WP:-wp}
fails=0; B=$(mktemp); J=$(mktemp)
check() { if [ "$1" = "$2" ]; then echo "PASS $3"; else echo "FAIL $3 (got '$1', want '$2')"; fails=$((fails+1)); fi; }
c() { curl -s --noproxy "$NET" --resolve "$NET:80:$IP" -b "$J" -c "$J" "$@"; }
opt() { $WP eval '$o=(array)get_site_option("avid_settings",array()); $o["'"$1"'"]='"$2"'; update_site_option("avid_settings",$o);' >/dev/null 2>&1; }
has() { grep -q "$1" "$B"; echo $?; }
# $1 user, $2 email, $3… extra curl args
reg() {
  local u=$1 e=$2; shift 2; c "$SITE/register/" > "$B"
  local n; n=$(grep -o 'name="_wpnonce" value="[^"]*"' "$B" | tail -1 | sed 's/.*value="//;s/"//')
  local f; f=$(grep -o 'id="signup_profile_field_ids" value="[^"]*"' "$B" | sed 's/.*value="//;s/"//')
  c "$SITE/register/" --data-urlencode "signup_username=$u" --data-urlencode "signup_email=$e" -d signup_password=Str0ng-pass-9 -d signup_password_confirm=Str0ng-pass-9 \
    -d "signup_profile_field_ids=${f:-1}" -d "field_1=Test" -d signup_submit=1 -d "_wpnonce=$n" "$@" > "$B"
}
signups() { $WP eval 'global $wpdb; echo $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->base_prefix}signups WHERE '"$1"'");' 2>/dev/null; }
$WP eval 'global $wpdb; $wpdb->query("DELETE FROM {$wpdb->base_prefix}signups WHERE user_login LIKE \"bptest%\"");' >/dev/null 2>&1

c "$SITE/wp-signup.php" > "$B"; check "$(has 'Register with email and password')" 0 "button on our page"
check "$(has "href=\"$SITE/register/\"")" 0 "button opens the BuddyPress form"
c "$SITE/register/" > "$B"; check "$(has signup_password)" 0 "BuddyPress form opens"
check "$(has signup_with_blog)" 1 "no site option in the BuddyPress form"
reg bptesta bptesta@gmail.com; check "$(has 'You must be 16 or older')" 0 "16+ tick required"
check "$(signups "user_login='bptesta'")" 0 "nothing saved without the tick"
reg bptestb bptestb@mailinator.com -d avid_adult=1; check "$(has 'Temporary email')" 0 "temp email refused"
reg bptestc bptestc@gmail.com -d avid_adult=1 -d signup_with_blog=1 -d signup_blog_url=bptestc -d signup_blog_title=X -d signup_blog_privacy=public
check "$(signups "user_login='bptestc'")" 1 "sign-up saved"
check "$(signups "user_login='bptestc' AND domain<>''")" 0 "forged site request ignored"
opt bp_signup_button 0; c "$SITE/wp-signup.php" > "$B"; check "$(has 'Register with email and password')" 1 "button off: hidden"
check "$(c -o /dev/null -w '%{redirect_url}' "$SITE/register/")" "$SITE/wp-signup.php" "button off: /register goes to our page"
opt bp_signup_button 1; opt smartid_only 1; c "$SITE/wp-signup.php" > "$B"; check "$(has 'Register with email and password')" 1 "Smart-ID only: hidden"
check "$(c -o /dev/null -w '%{redirect_url}' "$SITE/register/")" "$SITE/wp-signup.php" "Smart-ID only: /register closed"
opt smartid_only 0
echo "$fails failed"; [ "$fails" = 0 ]
