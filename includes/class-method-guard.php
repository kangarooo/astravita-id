<?php
defined( 'ABSPATH' ) || exit;

/**
 * Enforces the login-method switches:
 * - password login off / "Smart-ID only",
 * - social logins from other plugins (Nextend etc.) off,
 * - "other methods only for verified accounts": unverified users are sent to Smart-ID.
 *
 * Emergency: define( 'AVID_ADMIN_BYPASS', true ) in wp-config.php lets
 * administrators use their password even in "Smart-ID only" mode.
 */
final class AVID_Method_Guard {

	private static bool $password_login = false;

	public static function init(): void {
		add_filter( 'authenticate', array( __CLASS__, 'password_gate' ), 30, 3 );
		add_action( 'wp_login', array( __CLASS__, 'other_login_gate' ), 1, 2 );
		add_action( 'login_head', array( __CLASS__, 'hide_password_form' ) );
		add_filter( 'allow_password_reset', array( __CLASS__, 'allow_reset' ), 10, 2 );
		add_action( 'template_redirect', array( __CLASS__, 'require_verified' ) );
		add_action( 'admin_init', array( __CLASS__, 'require_verified' ) );
		add_filter( 'xmlrpc_enabled', array( __CLASS__, 'xmlrpc' ) );
	}

	public static function password_allowed(): bool {
		return ! AVID_Settings::get( 'smartid_only' ) && AVID_Settings::get( 'method_password' );
	}

	public static function social_allowed(): bool {
		return ! AVID_Settings::get( 'smartid_only' ) && AVID_Settings::get( 'method_social' );
	}

	private static function bypass( $user ): bool {
		return defined( 'AVID_ADMIN_BYPASS' ) && AVID_ADMIN_BYPASS && $user instanceof WP_User && user_can( $user, 'manage_options' );
	}

	/** Password (and cookie-less) logins through wp_authenticate(). */
	public static function password_gate( $user, $username, $password ) {
		if ( ! ( $user instanceof WP_User ) || '' === (string) $password ) {
			return $user;
		}
		if ( ! self::password_allowed() && ! self::bypass( $user ) ) {
			return new WP_Error( 'avid_method_off', esc_html( AVID_Auth_Flow::messages()['method_off'] ) );
		}
		self::$password_login = true;
		return $user;
	}

	/** Any other login (social plugins, magic links…) ends in wp_login without passing password_gate. */
	public static function other_login_gate( string $login, $user ): void {
		if ( AVID_Auth_Flow::$logging_in || self::$password_login || self::bypass( $user ) ) {
			return;
		}
		if ( ! self::social_allowed() ) {
			wp_clear_auth_cookie();
			wp_set_current_user( 0 );
			wp_safe_redirect( add_query_arg( 'avid_msg', 'method_off', wp_login_url() ) );
			exit;
		}
	}

	public static function hide_password_form(): void {
		if ( self::password_allowed() ) {
			return;
		}
		$bypass_hint = defined( 'AVID_ADMIN_BYPASS' ) && AVID_ADMIN_BYPASS;
		if ( $bypass_hint && isset( $_GET['admin'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return; // wp-login.php?admin shows the password form for the emergency admin login.
		}
		echo '<style>#loginform > p, #loginform .user-pass-wrap, #loginform .forgetmenot, #nav a[href*="lostpassword"]{display:none!important}</style>';
	}

	public static function allow_reset( $allow, $user_id ) {
		if ( self::password_allowed() ) {
			return $allow;
		}
		return self::bypass( get_userdata( (int) $user_id ) ) ? $allow : false;
	}

	public static function xmlrpc( $enabled ) {
		return self::password_allowed() ? $enabled : false;
	}

	/**
	 * "Verify once with Smart-ID": unverified accounts are sent to Smart-ID first.
	 * Waits until Smart-ID is set up: before that nobody could pass, on any page.
	 */
	public static function require_verified(): void {
		if ( ! AVID_OIDC::is_configured() ) {
			return;
		}
		if ( ! AVID_Settings::get( 'require_verified' ) || ! is_user_logged_in() || wp_doing_ajax() || wp_doing_cron() ) {
			return;
		}
		$user = wp_get_current_user();
		if ( avid_is_verified_adult( $user->ID ) || AVID_Kids::is_kid( $user->ID ) || user_can( $user, 'manage_options' ) ) {
			return;
		}
		wp_safe_redirect( AVID_Auth_Flow::start_url( 'verify', home_url() ) );
		exit;
	}
}
