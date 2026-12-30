<?php
/**
 * No email in public names. Makes and deletes its own users. Run inside WordPress:
 *   wp eval-file wp-content/plugins/astravita-id/tests/test-public-names.php
 */

require_once ABSPATH . 'wp-admin/includes/user.php';
$fails = 0;
$made  = array();
$ok    = static function ( $cond, string $name ) use ( &$fails ) {
	echo ( $cond ? 'PASS ' : 'FAIL ' ) . $name . "\n";
	$fails += $cond ? 0 : 1;
};
$make = static function ( array $a ) use ( &$made ): WP_User {
	$id = wp_insert_user( $a + array( 'user_pass' => wp_generate_password() ) );
	if ( is_wp_error( $id ) ) {
		throw new RuntimeException( $id->get_error_message() );
	}
	$made[] = $id;
	return get_userdata( $id );
};
$clean = static fn( WP_User $u ) => (bool) preg_match( '/^member-[a-z0-9]{6}$/', $u->user_nicename ) && $u->display_name === $u->user_nicename && $u->nickname === $u->user_nicename;

$u = $make( array( 'user_login' => 'avn.one@example.com', 'user_email' => 'avn.one@example.com' ) );
$ok( $clean( $u ), "email as username: public name is {$u->user_nicename}" );
$ok( 'avn.one@example.com' === $u->user_login, 'the login is not touched' );

$u = $make( array( 'user_login' => 'avn-two', 'user_email' => 'avn.two@example.com' ) );
$ok( 'avn-two' === $u->user_nicename && 'avn-two' === $u->display_name, 'a normal username stays' );
wp_update_user( array( 'ID' => $u->ID, 'display_name' => 'avn.two@example.com', 'nickname' => 'avn.two@example.com' ) );
$u = get_userdata( $u->ID );
$ok( 'avn-two' === $u->display_name && 'avn-two' === $u->nickname, 'email typed as name later: the @name is used' );
wp_update_user( array( 'ID' => $u->ID, 'display_name' => 'Anna @ Riga', 'user_nicename' => 'anna-2' ) );
$u = get_userdata( $u->ID );
$ok( 'Anna @ Riga' === $u->display_name && 'anna-2' === $u->user_nicename, 'a name with a plain @ and a slug with a number stay' );

$u = $make( array( 'user_login' => 'avn-three', 'user_email' => 'avn.three@example.com', 'user_nicename' => 'avn-threeexample-com' ) );
$ok( str_starts_with( $u->user_nicename, 'member-' ), 'slug made from the email address is replaced' );

// An account from before this check.
$u = $make( array( 'user_login' => 'avn-four@example.com', 'user_email' => 'avn.four@example.com' ) );
$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->users, array( 'user_nicename' => 'avn-fourexample-com', 'display_name' => 'avn-four@example.com' ), array( 'ID' => $u->ID ) );
clean_user_cache( $u->ID );
wp_update_user( array( 'ID' => $u->ID, 'description' => 'x' ) );
$u = get_userdata( $u->ID );
$ok( str_starts_with( $u->user_nicename, 'member-' ) && $u->display_name === $u->user_nicename, 'old account is cleaned on its next save' );

if ( function_exists( 'xprofile_set_field_data' ) ) {
	$u = $make( array( 'user_login' => 'avn-five', 'user_email' => 'avn.five@example.com' ) );
	xprofile_set_field_data( bp_xprofile_fullname_field_id(), $u->ID, 'avn.five@example.com' );
	clean_user_cache( $u->ID );
	$u = get_userdata( $u->ID );
	$ok( 'avn-five' === xprofile_get_field_data( bp_xprofile_fullname_field_id(), $u->ID ), 'email in the BuddyPress Name field is replaced' );
	$ok( 'avn-five' === $u->display_name && 'avn-five' === $u->nickname && 'avn-five' === bp_core_get_user_displayname( $u->ID ), 'BuddyPress shows the @name' );
	xprofile_set_field_data( bp_xprofile_fullname_field_id(), $u->ID, 'Anna Ozola' );
	$ok( 'Anna Ozola' === bp_core_get_user_displayname( $u->ID ), 'a real BuddyPress name stays' );
} else {
	echo "SKIP BuddyPress is off\n";
}

foreach ( $made as $id ) {
	is_multisite() ? wpmu_delete_user( $id ) : wp_delete_user( $id );
}
echo $fails ? "$fails FAILED\n" : "ALL PASSED\n";
