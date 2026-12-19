<?php
defined( 'ABSPATH' ) || exit;

/**
 * BuddyPress uses the normal WordPress login, so Smart-ID login and the method
 * switches work unchanged. Its own sign-up page (/register) skips the
 * WordPress registration check, so:
 * - by default the BuddyPress sign-up page is replaced by the AstraVita
 *   registration (temp-email check → "16+" → Smart-ID);
 * - if a site keeps the BuddyPress page, its email is still checked and logged,
 *   and "Other methods only for verified accounts" sends new members to
 *   Smart-ID right after activation.
 */
final class AVID_BuddyPress {

	public static function init(): void {
		add_action( 'bp_loaded', array( __CLASS__, 'setup' ) );
	}

	public static function setup(): void {
		if ( AVID_Settings::get( 'bp_use_avid_signup' ) ) {
			// BuddyPress normally sends wp-login.php?action=register to /register; keep ours.
			remove_action( 'bp_init', 'bp_core_wpsignup_redirect' );
			add_filter( 'bp_get_signup_page', array( __CLASS__, 'signup_url' ) );
			add_action( 'bp_screens', array( __CLASS__, 'redirect_register_page' ), 1 );
		}
		add_action( 'bp_signup_validate', array( __CLASS__, 'validate' ) );
	}

	/**
	 * Our sign-up page. Built directly, not with wp_registration_url(): BuddyPress
	 * filters register_url with bp_get_signup_page, so that would loop forever.
	 */
	public static function signup_url(): string {
		return is_multisite() ? network_site_url( 'wp-signup.php' ) : site_url( 'wp-login.php?action=register', 'login' );
	}

	public static function redirect_register_page(): void {
		if ( function_exists( 'bp_is_register_page' ) && bp_is_register_page() && ! is_user_logged_in() ) {
			wp_safe_redirect( self::signup_url() );
			exit;
		}
	}

	/** BuddyPress sign-up form kept: check and log the email there too. */
	public static function validate(): void {
		$bp    = buddypress();
		$email = isset( $bp->signup->email ) ? (string) $bp->signup->email : '';
		if ( '' === $email ) {
			return;
		}
		$check = AVID_Email_Check::check( $email );
		AVID_Attempt_Log::add_email_check( $check, null );
		if ( in_array( $check['verdict'], array( 'disposable', 'invalid', 'suspicious' ), true ) && AVID_Settings::get( 'block_disposable' ) ) {
			$bp->signup->errors['signup_email'] = 'disposable' === $check['verdict']
				? 'Temporary email addresses cannot be used. Please use your real email.'
				: 'This email address cannot be used. Please use your main personal email.';
		}
	}
}
