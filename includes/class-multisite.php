<?php
defined( 'ABSPATH' ) || exit;

/**
 * WordPress Multisite (a network of sites, e.g. astravita.pro + anna.astravita.pro).
 *
 * - Sign-up page wp-signup.php gets the same steps as single-site registration:
 *   email check + "16+" tick → Smart-ID → account created only if old enough.
 * - Own site only when the member asks for it: "Gimme a site!" at sign-up, or
 *   "Create my site" in the AstraVita bar later. Verified 16+ members, one site
 *   each, address = username. Under-16s never get one.
 * - Free sites can use only the main themes; paid sites can also have their own.
 * - BuddyPress: members may also publish their activity posts on their own site.
 */
final class AVID_Multisite {

	public static function init(): void {
		if ( ! is_multisite() ) {
			return;
		}
		add_action( 'signup_extra_fields', array( __CLASS__, 'signup_fields' ) );
		add_action( 'before_signup_form', array( __CLASS__, 'signup_message' ) );
		add_filter( 'wpmu_validate_user_signup', array( __CLASS__, 'allow_hyphen_in_username' ), 5 );
		add_filter( 'wpmu_validate_blog_signup', array( __CLASS__, 'allow_hyphen_in_site_name' ), 5 );
		add_filter( 'wpmu_validate_user_signup', array( __CLASS__, 'validate_user_signup' ), 20 );
		add_action( 'before_signup_header', array( __CLASS__, 'maybe_start_smartid' ) );
		add_filter( 'wpmu_validate_blog_signup', array( __CLASS__, 'validate_blog_signup' ), 20 );
		add_filter( 'allowed_redirect_hosts', array( __CLASS__, 'network_hosts' ), 10, 2 );
		add_action( 'admin_post_avid_create_site', array( __CLASS__, 'handle_create_site' ) );
		add_action( 'avid_user_registered', array( __CLASS__, 'site_if_chosen' ), 10, 2 );
		add_filter( 'avid_after_register_url', array( __CLASS__, 'after_register_url' ), 10, 2 );
		add_filter( 'network_allowed_themes', array( __CLASS__, 'network_themes' ), 10, 2 );
		add_filter( 'site_allowed_themes', array( __CLASS__, 'site_themes' ), 10, 2 );
		add_action( 'network_site_info_form', array( __CLASS__, 'plan_field' ) );
		add_action( 'wpmu_update_blog_options', array( __CLASS__, 'save_plan' ) );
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

	/** Why a name was refused or corrected. A dot cannot be used: the username is also the site address. */
	public static function name_rule( string $name = '' ): string {
		return str_contains( $name, '.' )
			? sprintf( self::dot_text(), AVID_BuddyPress::tidy_username( $name ) . '.' . self::sites_domain() )
			: 'Usernames can only contain English letters (a-z, lowercase), numbers and single hyphens (-) between them.';
	}

	/** %s = the member's future site address. */
	public static function dot_text(): string {
		return 'With your username you can also get your own website: %s. A dot does not work in that address, so dots in the username are changed to a hyphen (-).';
	}

	public static function sites_domain(): string {
		return (string) preg_replace( '/^www\./', '', get_network()->domain );
	}

	/**
	 * WordPress networks refuse every character except a-z and 0-9. Also accept single
	 * hyphens inside the name (anna-ozola), which work in a site address too.
	 */
	public static function allow_hyphen_in_username( array $result ): array {
		$core = __( 'Usernames can only contain lowercase letters (a-z) and numbers.' ); // phpcs:ignore WordPress.WP.I18n -- WordPress' own text.
		self::allow_hyphen( $result['errors'], 'user_name', $core, (string) $result['user_name'], self::name_rule( (string) $result['user_name'] ) );
		return $result;
	}

	public static function allow_hyphen_in_site_name( array $result ): array {
		$core = __( 'Site names can only contain lowercase letters (a-z) and numbers.' ); // phpcs:ignore WordPress.WP.I18n -- WordPress' own text.
		self::allow_hyphen( $result['errors'], 'blogname', $core, (string) $result['blogname'], $core );
		return $result;
	}

	/** Removes only WordPress' "letters and numbers" error; taken, reserved, too short etc. stay. */
	private static function allow_hyphen( WP_Error $errors, string $code, string $core, string $name, string $otherwise ): void {
		$messages = $errors->get_error_messages( $code );
		if ( ! in_array( $core, $messages, true ) ) {
			return;
		}
		$ok = (bool) preg_match( '/^(?=.*[a-z])[a-z0-9]+(-[a-z0-9]+)+$/D', $name );
		$errors->remove( $code );
		foreach ( $messages as $message ) {
			if ( $message !== $core ) {
				$errors->add( $code, $message );
			} elseif ( ! $ok ) {
				$errors->add( $code, $otherwise );
			}
		}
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
		if ( ! $claimed && ! AVID_Kids::theatre_mode() ) {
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
				'claimed_adult' => ! empty( $_POST['avid_adult'] ),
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

	/** Members (not super admins): verified 16+, one own site, address = username. */
	public static function validate_blog_signup( array $result ): array {
		if ( is_super_admin() ) {
			return $result;
		}
		$user = $result['user'] ?? null;
		if ( ! $user instanceof WP_User ) {
			return $result;
		}
		if ( ! self::may_create_site( $user->ID ) ) {
			$result['errors']->add( 'blogname', 'Only Smart-ID verified members (16+) without a site yet can create one.' );
		} elseif ( AVID_Settings::get( 'ms_site_equals_username' ) && $result['blogname'] !== $user->user_login ) {
			$result['errors']->add( 'blogname', sprintf( 'Your site address must be your username: %s', $user->user_login ) );
		}
		return $result;
	}

	public static function may_create_site( int $user_id ): bool {
		return AVID_Settings::get( 'ms_allow_sites' ) && avid_is_verified_adult( $user_id ) && ! self::own_site_id( $user_id );
	}

	/** "Create my site" button (AstraVita bar) → name.astravita.pro, member is its admin. */
	public static function handle_create_site(): void {
		check_admin_referer( 'avid_create_site' );
		$user_id = get_current_user_id();
		$site_id = $user_id ? self::create_member_site( $user_id ) : 0;
		if ( ! $site_id ) {
			wp_safe_redirect( add_query_arg( 'avid_msg', 'site_failed', get_home_url( get_main_site_id() ) ) );
			exit;
		}
		wp_safe_redirect( get_admin_url( $site_id ) );
		exit;
	}

	/** "Gimme a site!" chosen at sign-up: create it right after Smart-ID shows 16+. */
	public static function site_if_chosen( int $user_id, array $ctx ): void {
		if ( ! empty( $ctx['wants_site'] ) ) {
			self::create_member_site( $user_id );
		}
	}

	public static function after_register_url( string $url, int $user_id ): string {
		$site_id = self::own_site_id( $user_id );
		return $site_id ? get_admin_url( $site_id ) : $url;
	}

	public static function create_site_form(): string {
		return sprintf(
			'<form method="post" action="%s" class="avid-create-site"><input type="hidden" name="action" value="avid_create_site">%s<button type="submit">%s</button></form>',
			esc_url( get_admin_url( get_main_site_id(), 'admin-post.php' ) ),
			wp_nonce_field( 'avid_create_site', '_wpnonce', true, false ),
			esc_html( 'Create my site' )
		);
	}

	public static function create_member_site( int $user_id ): int {
		$user = get_userdata( $user_id );
		if ( ! $user || ! self::may_create_site( $user_id ) ) {
			return 0;
		}
		$check = wpmu_validate_blog_signup( $user->user_login, $user->display_name ?: $user->user_login, $user );
		if ( $check['errors']->has_errors() ) {
			return 0;
		}
		$site_id = wpmu_create_blog( $check['domain'], $check['path'], $check['blog_title'], $user_id, array( 'public' => 1 ), get_current_network_id() );
		if ( is_wp_error( $site_id ) ) {
			return 0;
		}
		update_user_meta( $user_id, 'primary_blog', $site_id );
		$main = self::main_themes();
		if ( $main ) {
			switch_to_blog( $site_id );
			switch_theme( $main[0] );
			restore_current_blog();
		}
		do_action( 'avid_member_site_created', $site_id, $user_id );
		return (int) $site_id;
	}

	/* --------------------------------------------------- themes and plans */

	/** Theme folder names free sites may use (empty = every network-enabled theme). */
	public static function main_themes(): array {
		return array_values( array_filter( array_map( 'trim', explode( ',', (string) AVID_Settings::get( 'ms_free_themes' ) ) ) ) );
	}

	public static function is_paid( int $site_id ): bool {
		$paid = is_main_site( $site_id ) || 'paid' === get_site_meta( $site_id, 'avid_plan', true );
		return (bool) apply_filters( 'avid_site_is_paid', $paid, $site_id );
	}

	/** Free sites: only the main themes out of the network-enabled ones. */
	public static function network_themes( $allowed, $site_id = null ) {
		$site_id = (int) ( $site_id ?: get_current_blog_id() );
		$main    = self::main_themes();
		if ( ! $main || self::is_paid( $site_id ) ) {
			return $allowed;
		}
		return array_intersect_key( (array) $allowed, array_flip( $main ) );
	}

	/** Themes enabled for one site (its own theme) count only on paid sites. */
	public static function site_themes( $allowed, $site_id = null ) {
		return self::is_paid( (int) ( $site_id ?: get_current_blog_id() ) ) ? $allowed : array();
	}

	/** Network Admin → Sites → Edit: Free / Paid. */
	public static function plan_field( $site_id ): void {
		$plan = get_site_meta( (int) $site_id, 'avid_plan', true ) ?: 'free';
		printf(
			'<tr class="form-field"><th scope="row"><label for="avid_plan">AstraVita plan</label></th><td><select id="avid_plan" name="avid_plan"><option value="free" %s>Free (main themes only)</option><option value="paid" %s>Paid (own theme allowed)</option></select></td></tr>',
			selected( $plan, 'free', false ),
			selected( $plan, 'paid', false )
		);
	}

	public static function save_plan( $site_id ): void {
		// phpcs:ignore WordPress.Security.NonceVerification -- core checked 'edit-site' before this action.
		if ( isset( $_POST['avid_plan'] ) && current_user_can( 'manage_sites' ) ) {
			update_site_meta( (int) $site_id, 'avid_plan', 'paid' === $_POST['avid_plan'] ? 'paid' : 'free' ); // phpcs:ignore WordPress.Security.NonceVerification
		}
	}

	/** Safe redirects may go to any site of this network (e.g. a member's subdomain). */
	public static function network_hosts( array $hosts, string $host = '' ): array {
		if ( $host && ! in_array( $host, $hosts, true ) && get_site_by_path( $host, '/' ) ) {
			$hosts[] = $host;
		}
		return $hosts;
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
