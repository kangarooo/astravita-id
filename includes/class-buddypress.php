<?php
defined( 'ABSPATH' ) || exit;

/**
 * BuddyPress uses the normal WordPress login, so Smart-ID login and the method
 * switches work unchanged. Its own sign-up page (/register) skips the
 * WordPress registration check, so:
 * - by default the BuddyPress sign-up page is replaced by the AstraVita
 *   registration (temp-email check → "16+" → Smart-ID);
 * - a second button there opens the BuddyPress form (setting bp_signup_button);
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
			// Second button on our page → the BuddyPress form.
			add_action( 'after_signup_form', array( __CLASS__, 'signup_button' ) );
			if ( ! is_multisite() ) {
				add_action( 'register_form', array( __CLASS__, 'signup_button' ), 30 );
			}
		}
		add_action( 'bp_screens', array( __CLASS__, 'no_site_at_signup' ), 2 );
		add_action( 'bp_before_registration_submit_buttons', array( __CLASS__, 'adult_field' ) );
		add_action( 'bp_signup_validate', array( __CLASS__, 'validate' ) );
	}

	/* ------------------------------------------ BuddyPress form as second way */

	/**
	 * May people register with the BuddyPress form next to ours? Its accounts log
	 * in with a password, so it needs password login to be on.
	 */
	public static function form_offered(): bool {
		return AVID_Settings::get( 'bp_signup_button' )
			&& AVID_Method_Guard::password_allowed()
			&& function_exists( 'bp_has_custom_signup_page' ) && bp_has_custom_signup_page()
			&& bp_get_signup_allowed();
	}

	/** Address of the BuddyPress form itself (bp_get_signup_page() returns ours, see signup_url()). */
	public static function form_url(): string {
		remove_filter( 'bp_get_signup_page', array( __CLASS__, 'signup_url' ) );
		$url = bp_get_signup_page();
		add_filter( 'bp_get_signup_page', array( __CLASS__, 'signup_url' ) );
		return $url;
	}

	public static function signup_button(): void {
		if ( is_user_logged_in() || ! self::form_offered() ) {
			return;
		}
		?>
		<div class="avid-bp-signup">
			<style>
			.avid-bp-signup{clear:both;margin:16px 0}
			.avid-bp-signup .avid-or{display:flex;align-items:center;gap:8px;margin:0 0 12px;font-size:12px;opacity:.75}
			.avid-bp-signup .avid-or:before,.avid-bp-signup .avid-or:after{content:"";flex:1;border-top:1px solid currentColor;opacity:.35}
			.avid-bp-signup .avid-btn{display:flex;align-items:center;justify-content:center;min-height:44px;padding:0 16px;box-sizing:border-box;border:1px solid currentColor;border-radius:999px;color:inherit;font-weight:600;text-align:center;text-decoration:none}
			.avid-bp-signup .avid-btn:hover,.avid-bp-signup .avid-btn:focus{text-decoration:underline}
			.avid-bp-signup .avid-note{margin:8px 0 0;font-size:12px;opacity:.75}
			</style>
			<p class="avid-or"><span>or</span></p>
			<a class="avid-btn" href="<?php echo esc_url( self::form_url() ); ?>">Register with email and password</a>
			<?php if ( AVID_Settings::get( 'verified_only_content' ) ) : ?>
				<p class="avid-note">You can read everything. To post, confirm your age with Smart-ID later.</p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * BuddyPress would also create a site for the new, unverified member when the
	 * network allows sites. Sites are only for Smart-ID verified members.
	 */
	public static function no_site_at_signup(): void {
		if ( ! is_multisite() || ! function_exists( 'bp_is_register_page' ) || ! bp_is_register_page() ) {
			return;
		}
		unset( $_POST['signup_with_blog'] ); // phpcs:ignore WordPress.Security.NonceVerification -- only removes a value.
		if ( 'all' === bp_core_get_root_option( 'registration' ) ) {
			// This request only; hides "Site Details". Set as a whole: BuddyPress hands out a copy.
			buddypress()->site_options = array_merge( (array) buddypress()->site_options, array( 'registration' => 'user' ) );
		}
	}

	/** The same 16+ tick as on our own form. */
	public static function adult_field(): void {
		$min = (int) AVID_Settings::get( 'min_age' );
		echo '<div class="avid-adult">';
		do_action( 'bp_avid_adult_errors' ); // BuddyPress prints our error here.
		printf(
			'<p><label><input type="checkbox" name="avid_adult" value="1" %s> %s</label></p></div>',
			checked( ! empty( $_POST['avid_adult'] ), true, false ), // phpcs:ignore WordPress.Security.NonceVerification
			esc_html( sprintf( 'I am %d or older', $min ) )
		);
	}

	/**
	 * Our sign-up page. Built directly, not with wp_registration_url(): BuddyPress
	 * filters register_url with bp_get_signup_page, so that would loop forever.
	 */
	public static function signup_url(): string {
		return is_multisite() ? network_site_url( 'wp-signup.php' ) : site_url( 'wp-login.php?action=register', 'login' );
	}

	public static function redirect_register_page(): void {
		if ( function_exists( 'bp_is_register_page' ) && bp_is_register_page() && ! is_user_logged_in() && ! self::form_offered() ) {
			wp_safe_redirect( self::signup_url() );
			exit;
		}
	}

	/** BuddyPress sign-up form: check the 16+ tick, check and log the email there too. */
	public static function validate(): void {
		$bp      = buddypress();
		$claimed = ! empty( $_POST['avid_adult'] ); // phpcs:ignore WordPress.Security.NonceVerification -- BuddyPress checked its nonce.
		if ( ! $claimed ) {
			$min = (int) AVID_Settings::get( 'min_age' );
			$bp->signup->errors['avid_adult'] = sprintf( 'You must be %d or older to register here.', $min );
		}
		$email = isset( $bp->signup->email ) ? (string) $bp->signup->email : '';
		if ( '' === $email ) {
			return;
		}
		$check = AVID_Email_Check::check( $email );
		AVID_Attempt_Log::add_email_check( $check, $claimed );
		if ( in_array( $check['verdict'], array( 'disposable', 'invalid', 'suspicious' ), true ) && AVID_Settings::get( 'block_disposable' ) ) {
			$bp->signup->errors['signup_email'] = 'disposable' === $check['verdict']
				? 'Temporary email addresses cannot be used. Please use your real email.'
				: 'This email address cannot be used. Please use your main personal email.';
		}
	}
}
