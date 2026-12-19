<?php
defined( 'ABSPATH' ) || exit;

/**
 * WordPress Multisite (a network of sites, e.g. astravita.pro + anna.astravita.pro).
 *
 * - Sign-up page wp-signup.php gets the same steps as single-site registration:
 *   email check + "16+" tick → Smart-ID → account created only if old enough.
 * - Optionally every new member gets their own site named after the username.
 * - Members can only create a site whose address is their own username.
 * - The AstraVita bar on top of every member site (network-activated, so site
 *   owners cannot turn it off).
 * - BuddyPress: members may also publish their activity posts on their own site.
 */
final class AVID_Multisite {

	public static function init(): void {
		if ( ! is_multisite() ) {
			return;
		}
		add_action( 'signup_extra_fields', array( __CLASS__, 'signup_fields' ) );
		add_action( 'before_signup_form', array( __CLASS__, 'signup_message' ) );
		add_filter( 'wpmu_validate_user_signup', array( __CLASS__, 'validate_user_signup' ), 20 );
		add_action( 'before_signup_header', array( __CLASS__, 'maybe_start_smartid' ) );
		add_filter( 'wpmu_validate_blog_signup', array( __CLASS__, 'validate_blog_signup' ), 20 );
		add_action( 'avid_user_registered', array( __CLASS__, 'create_member_site' ), 10, 2 );
		add_filter( 'avid_after_register_url', array( __CLASS__, 'after_register_url' ), 10, 2 );
		add_filter( 'allowed_redirect_hosts', array( __CLASS__, 'network_hosts' ), 10, 2 );
		add_action( 'wp_head', array( __CLASS__, 'bar_style' ) );
		add_action( 'wp_footer', array( __CLASS__, 'bar' ) );
		add_action( 'bp_activity_posted_update', array( __CLASS__, 'share_activity_to_site' ), 10, 3 );
		add_action( 'show_user_profile', array( __CLASS__, 'profile_field' ), 20 );
		add_action( 'personal_options_update', array( __CLASS__, 'save_profile_field' ) );
	}

	/* ------------------------------------------------------------- sign-up */

	public static function signup_fields( $errors ): void {
		if ( $errors instanceof WP_Error && $errors->get_error_message( 'avid_adult' ) ) {
			echo '<p class="error">' . esc_html( $errors->get_error_message( 'avid_adult' ) ) . '</p>';
		}
		AVID_Auth_Flow::register_fields();
	}

	/** Messages after Smart-ID (e.g. under age) on wp-signup.php. */
	public static function signup_message(): void {
		$code = isset( $_GET['avid_msg'] ) ? sanitize_key( $_GET['avid_msg'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$msgs = AVID_Auth_Flow::messages();
		if ( isset( $msgs[ $code ] ) ) {
			printf( '<div class="mu_alert avid-message"><p>%s</p></div>', esc_html( $msgs[ $code ] ) );
		}
	}

	/** Is this the public wp-signup.php form (not Network Admin → Add User, not BuddyPress)? */
	private static function is_public_signup(): bool {
		return ! is_admin()
			&& 'wp-signup.php' === basename( (string) ( $_SERVER['SCRIPT_NAME'] ?? '' ) ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			&& 'validate-user-signup' === ( $_POST['stage'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification -- core checks its own nonce.
	}

	/** Result of the checks for this request, so the email is checked and logged once. */
	private static ?array $checked = null;

	/**
	 * Adds the email check and the 16+ tick to wp-signup.php validation.
	 *
	 * @param array{user_name:string,user_email:string,errors:WP_Error} $result
	 */
	public static function validate_user_signup( array $result ): array {
		if ( ! self::is_public_signup() ) {
			return $result;
		}
		if ( null !== self::$checked ) {
			foreach ( self::$checked['errors']->get_error_codes() as $code ) {
				if ( ! in_array( $code, $result['errors']->get_error_codes(), true ) ) {
					$result['errors']->add( $code, self::$checked['errors']->get_error_message( $code ) );
				}
			}
			return $result;
		}
		/** @var WP_Error $errors */
		$errors  = $result['errors'];
		$claimed = ! empty( $_POST['avid_adult'] ); // phpcs:ignore WordPress.Security.NonceVerification
		$check   = AVID_Email_Check::check( (string) $result['user_email'] );
		AVID_Attempt_Log::add_email_check( $check, $claimed );

		if ( in_array( $check['verdict'], array( 'disposable', 'invalid' ), true ) && AVID_Settings::get( 'block_disposable' ) ) {
			$errors->add( 'user_email', 'disposable' === $check['verdict'] ? 'Temporary email addresses cannot be used. Please use your real email.' : 'This email address cannot receive mail. Please check it.' );
		} elseif ( 'suspicious' === $check['verdict'] ) {
			$errors->add( 'user_email', 'This email address looks unusual. Please use your main personal email.' );
		}
		if ( ! $claimed ) {
			$min = (int) AVID_Settings::get( 'min_age' );
			$errors->add( 'avid_adult', sprintf( 'You must be %d or older to register. Under %d? Ask a parent to create a kids account for you.', $min, $min ) );
		}
		if ( ! $errors->has_errors() && ! AVID_OIDC::is_configured() ) {
			$errors->add( 'generic', 'Registration is not open yet: Smart-ID is not set up.' );
		}
		$result['errors'] = $errors;
		self::$checked    = $result;
		return $result;
	}

	/**
	 * Runs before wp-signup.php prints anything. Valid form → straight to Smart-ID;
	 * the account is created only in the Smart-ID callback after the age check.
	 * With errors, the normal page shows them.
	 */
	public static function maybe_start_smartid(): void {
		if ( ! self::is_public_signup() ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification -- core's signup_nonce_check runs inside wpmu_validate_user_signup.
		$result = wpmu_validate_user_signup(
			sanitize_text_field( wp_unslash( $_POST['user_name'] ?? '' ) ),
			sanitize_email( wp_unslash( $_POST['user_email'] ?? '' ) )
		);
		if ( $result['errors']->has_errors() ) {
			return;
		}
		$url = AVID_OIDC::authorize_url(
			array(
				'mode'          => 'register',
				'user_login'    => $result['user_name'],
				'user_email'    => $result['user_email'],
				'claimed_adult' => true,
				'wants_site'    => 'blog' === ( $_POST['signup_for'] ?? '' ),
				'journey'       => AVID_Attempt_Log::journey(),
			)
		);
		// phpcs:enable
		if ( is_wp_error( $url ) ) {
			self::$checked['errors']->add( 'generic', $url->get_error_message() );
			return;
		}
		wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect -- broker URL from settings.
		exit;
	}

	/** Members (not super admins) may only use their own username as the site address. */
	public static function validate_blog_signup( array $result ): array {
		if ( ! AVID_Settings::get( 'ms_site_equals_username' ) || is_super_admin() ) {
			return $result;
		}
		$user = $result['user'] ?? null;
		if ( $user instanceof WP_User && $result['blogname'] !== $user->user_login ) {
			$result['errors']->add( 'blogname', sprintf( 'Your site address must be your username: %s', $user->user_login ) );
		}
		return $result;
	}

	/** Right after Smart-ID registration: create name.astravita.pro for the new member. */
	public static function create_member_site( int $user_id, array $ctx ): void {
		if ( ! AVID_Settings::get( 'ms_auto_site' ) && empty( $ctx['wants_site'] ) ) {
			return;
		}
		$user  = get_userdata( $user_id );
		$check = wpmu_validate_blog_signup( $user->user_login, $user->display_name ?: $user->user_login, $user );
		if ( $check['errors']->has_errors() ) {
			return; // e.g. the address is reserved; the member can still pick one later.
		}
		$site_id = wpmu_create_blog( $check['domain'], $check['path'], $check['blog_title'], $user_id, array( 'public' => 1 ), get_current_network_id() );
		if ( ! is_wp_error( $site_id ) ) {
			update_user_meta( $user_id, 'primary_blog', $site_id );
			do_action( 'avid_member_site_created', $site_id, $user_id );
		}
	}

	/** Safe redirects may go to any site of this network (e.g. a member's subdomain). */
	public static function network_hosts( array $hosts, string $host = '' ): array {
		if ( $host && ! in_array( $host, $hosts, true ) && get_site_by_path( $host, '/' ) ) {
			$hosts[] = $host;
		}
		return $hosts;
	}

	public static function after_register_url( string $url, int $user_id ): string {
		$site_id = self::own_site_id( $user_id );
		return $site_id ? get_admin_url( $site_id ) : $url;
	}

	/** The member's own site (not the main site), where they are an administrator. */
	public static function own_site_id( int $user_id ): int {
		$site_id = (int) get_user_meta( $user_id, 'primary_blog', true );
		if ( ! $site_id || is_main_site( $site_id ) || ! is_user_member_of_blog( $user_id, $site_id ) ) {
			return 0;
		}
		switch_to_blog( $site_id );
		$is_admin = user_can( $user_id, 'manage_options' );
		restore_current_blog();
		return $is_admin ? $site_id : 0;
	}

	/* ------------------------------------------------------- network bar */

	private static function show_bar(): bool {
		return AVID_Settings::get( 'ms_network_bar' ) && ! is_main_site() && ! is_admin() && (bool) apply_filters( 'avid_show_network_bar', true );
	}

	public static function bar_style(): void {
		if ( ! self::show_bar() ) {
			return;
		}
		$top = is_admin_bar_showing() ? 32 : 0;
		echo '<style id="avid-bar-css">html{margin-top:' . ( $top + 40 ) . 'px!important}'
			. '#avid-bar{position:fixed;top:' . (int) $top . 'px;left:0;right:0;height:40px;z-index:99998;display:flex;align-items:center;gap:16px;padding:0 16px;'
			. 'background:#0b1530;color:#f3d27a;font:14px/1 system-ui,sans-serif;box-shadow:0 1px 4px rgba(0,0,0,.3)}'
			. '#avid-bar a{color:#f3d27a;text-decoration:none}#avid-bar .avid-brand{font-weight:700;letter-spacing:.08em}'
			. '#avid-bar .avid-right{margin-left:auto;display:flex;gap:16px}'
			. '@media screen and (max-width:782px){html{margin-top:' . ( ( $top ? 46 : 0 ) + 40 ) . 'px!important}#avid-bar{top:' . ( $top ? 46 : 0 ) . 'px}}</style>';
	}

	public static function bar(): void {
		if ( ! self::show_bar() ) {
			return;
		}
		$main  = get_site_url( get_main_site_id() );
		$links = array();
		if ( is_user_logged_in() ) {
			$own = self::own_site_id( get_current_user_id() );
			if ( $own ) {
				$links[] = sprintf( '<a href="%s">My site</a>', esc_url( get_site_url( $own ) ) );
			}
			$links[] = sprintf( '<a href="%s">My profile</a>', esc_url( function_exists( 'bp_members_get_user_url' ) ? bp_members_get_user_url( get_current_user_id() ) : $main ) );
		} else {
			$links[] = sprintf( '<a href="%s">Join AstraVita</a>', esc_url( network_site_url( 'wp-signup.php' ) ) );
		}
		printf(
			'<div id="avid-bar" role="navigation" aria-label="AstraVita"><a class="avid-brand" href="%s">&#10022; ASTRA VITA</a><a href="%s">&larr; Back to AstraVita</a><span class="avid-right">%s</span></div>',
			esc_url( $main ),
			esc_url( $main ),
			implode( '', $links ) // Built from escaped parts above.
		);
	}

	/* ------------------------------------- BuddyPress → member's own site */

	public static function profile_field( WP_User $user ): void {
		if ( ! AVID_Settings::get( 'bp_share_to_site' ) || ! self::own_site_id( $user->ID ) ) {
			return;
		}
		printf(
			'<h2>My site</h2><table class="form-table" role="presentation"><tr><th>Activity posts</th><td><label><input type="checkbox" name="avid_share_to_site" value="1" %s> %s</label></td></tr></table>',
			checked( (bool) get_user_meta( $user->ID, 'avid_share_to_site', true ), true, false ),
			esc_html( 'Also publish my AstraVita activity posts on my own site' )
		);
	}

	public static function save_profile_field( int $user_id ): void {
		if ( current_user_can( 'edit_user', $user_id ) && check_admin_referer( 'update-user_' . $user_id ) ) {
			update_user_meta( $user_id, 'avid_share_to_site', empty( $_POST['avid_share_to_site'] ) ? 0 : 1 );
		}
	}

	/** Fires when a member posts an activity update; copies it to their own site only. */
	public static function share_activity_to_site( $content, $user_id, $activity_id ): void {
		$user_id = (int) $user_id;
		if ( ! AVID_Settings::get( 'bp_share_to_site' ) || ! get_user_meta( $user_id, 'avid_share_to_site', true ) || ! avid_is_verified_adult( $user_id ) ) {
			return;
		}
		$site_id = self::own_site_id( $user_id );
		if ( ! $site_id ) {
			return;
		}
		$text = trim( wp_strip_all_tags( (string) $content ) );
		switch_to_blog( $site_id );
		$post_id = wp_insert_post(
			array(
				'post_title'   => wp_trim_words( $text, 8, '…' ),
				'post_content' => wp_kses_post( (string) $content ),
				'post_status'  => 'publish',
				'post_author'  => $user_id,
				'meta_input'   => array( '_avid_activity_id' => (int) $activity_id ),
			),
			true
		);
		restore_current_blog();
		do_action( 'avid_activity_shared_to_site', $post_id, $site_id, $user_id, $activity_id );
	}
}
