<?php
defined( 'ABSPATH' ) || exit;

/**
 * The Smart-ID steps.
 *
 * Register: "I am 16+" + email on wp-login.php?action=register (or the
 * [astravita_register] shortcode) → email checked and logged → Smart-ID →
 * account created only if Smart-ID shows the minimum age.
 * Login:    "Log in with Smart-ID" button → Smart-ID → linked account.
 * Verify:   a logged-in account (e.g. old password account) links Smart-ID.
 */
final class AVID_Auth_Flow {

	/** True while this plugin itself is logging a user in (read by the method guard). */
	public static bool $logging_in = false;

	public static function init(): void {
		add_action( 'login_form', array( __CLASS__, 'login_button' ) );
		add_action( 'login_head', array( __CLASS__, 'login_style' ) );
		add_action( 'register_form', array( __CLASS__, 'register_fields' ) );
		add_filter( 'registration_errors', array( __CLASS__, 'registration_check' ), 20, 3 );
		add_action( 'login_form_avid_start', array( __CLASS__, 'start' ) );
		add_action( 'login_form_avid_callback', array( __CLASS__, 'callback' ) );
		add_filter( 'wp_login_errors', array( __CLASS__, 'login_messages' ) );
		add_action( 'show_user_profile', array( __CLASS__, 'profile_box' ) );
		add_shortcode( 'astravita_register', array( __CLASS__, 'shortcode_register' ) );
		add_shortcode( 'astravita_login', array( __CLASS__, 'shortcode_login' ) );
	}

	/** One return address for the whole network: register only this with the broker. */
	public static function callback_url(): string {
		$login = is_multisite() ? network_site_url( 'wp-login.php', 'login' ) : wp_login_url();
		return add_query_arg( 'action', 'avid_callback', $login );
	}

	/** Where people register: the BuddyPress page if it has one, else the WordPress one. */
	public static function register_url(): string {
		if ( AVID_BuddyPress::has_signup_page() ) {
			return bp_get_signup_page();
		}
		return is_multisite() ? network_site_url( 'wp-signup.php' ) : wp_registration_url();
	}

	public static function start_url( string $mode, string $redirect_to = '' ): string {
		$args = array(
			'action'   => 'avid_start',
			'mode'     => $mode,
			'_wpnonce' => wp_create_nonce( 'avid_start_' . $mode ),
		);
		if ( $redirect_to ) {
			$args['redirect_to'] = rawurlencode( $redirect_to );
		}
		return add_query_arg( $args, wp_login_url() );
	}

	/* ------------------------------------------------------------------ forms */

	/**
	 * All login options on wp-login.php, above the password fields:
	 * Smart-ID, then the switched-on social accounts, then the email link,
	 * then "or with password" (only when password login is on).
	 */
	public static function login_button(): void {
		$redirect = isset( $_REQUEST['redirect_to'] ) ? esc_url_raw( wp_unslash( $_REQUEST['redirect_to'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$social   = AVID_Social::enabled_keys();
		// Not set up yet: no button that leads nowhere, unless it is the only way in.
		$smartid = AVID_OIDC::is_configured() || ! AVID_Method_Guard::password_allowed();
		echo '<div class="avid-methods">';
		if ( $smartid ) {
			printf(
				'<p class="avid-smartid"><a class="avid-btn avid-primary" href="%s">%s</a></p>',
				esc_url( self::start_url( 'login', $redirect ) ),
				esc_html( AVID_Settings::get( 'button_label' ) )
			);
		}
		if ( $social ) {
			echo '<p class="avid-social">';
			foreach ( $social as $k ) {
				$p = AVID_Social::providers()[ $k ];
				printf(
					'<a class="avid-btn avid-p-%1$s" href="%2$s"><span class="avid-dot" style="background:%3$s"></span>%4$s</a>',
					esc_attr( $k ),
					esc_url( AVID_Social::start_url( $k, 'login', $redirect ) ),
					esc_attr( $p['color'] ),
					esc_html( $p['label'] )
				);
			}
			echo '</p><p class="avid-hint">' . esc_html( 'Social accounts work after you link them in your profile (Smart-ID first).' ) . '</p>';
		}
		if ( AVID_Magic_Link::enabled() ) {
			printf( '<p class="avid-magic"><a class="avid-btn" href="%s">%s</a></p>', esc_url( AVID_Magic_Link::url() ), esc_html( 'Email me a login link' ) );
		}
		if ( AVID_Method_Guard::password_allowed() && ( $smartid || $social || AVID_Magic_Link::enabled() ) ) {
			echo '<p class="avid-or"><span>' . esc_html( 'or with password' ) . '</span></p>';
		}
		echo '</div>';
	}

	/** Puts the options block first in the login form and styles the buttons. */
	public static function login_style(): void {
		?>
		<style>
		#loginform{display:flex;flex-direction:column}
		#loginform .avid-methods{order:-1;margin-bottom:4px}
		#loginform .avid-methods p{margin:0 0 8px;position:static}
		#loginform .avid-btn{display:flex;align-items:center;justify-content:center;gap:8px;width:100%;min-height:40px;padding:0 12px;box-sizing:border-box;border:1px solid #8c8f94;border-radius:4px;background:#fff;color:#1d2327;font-size:14px;line-height:1.2;text-decoration:none;float:none;position:static}
		#loginform .avid-btn:hover,#loginform .avid-btn:focus{border-color:#2271b1;color:#2271b1}
		<?php echo self::smartid_button_css( '#loginform .avid-primary' ); // phpcs:ignore WordPress.Security.EscapeOutput -- fixed CSS. ?>
		#loginform .avid-social{display:grid;grid-template-columns:1fr 1fr;gap:8px}
		#loginform .avid-dot{width:10px;height:10px;border-radius:50%;flex:none}
		#loginform .avid-hint{font-size:12px;color:#646970}
		#loginform .avid-or{display:flex;align-items:center;gap:8px;color:#646970;font-size:12px;margin:12px 0 16px}
		#loginform .avid-or:before,#loginform .avid-or:after{content:"";flex:1;border-top:1px solid #dcdcde}
		</style>
		<?php
	}

	/**
	 * Smart-ID look: official green and icon (SK ID Solutions, "free to use" login
	 * buttons). Dark text, because white on this green is too hard to read.
	 */
	public static function smartid_button_css( string $selector ): string {
		$icon = esc_url( AVID_URL . 'assets/smart-id-icon.png' );
		return "$selector{display:inline-flex;align-items:center;justify-content:center;min-height:48px;padding:0 24px 0 56px;box-sizing:border-box;border:1px solid #05b7ae;border-radius:10px;background:#05b7ae url($icon) no-repeat 12px center/32px 32px;color:#06201f;font-weight:600;text-decoration:none;cursor:pointer}"
			. "$selector:hover,$selector:focus{background-color:#2cc9c1;border-color:#06201f;color:#06201f}"
			. "$selector:focus-visible{outline:2px solid #06201f;outline-offset:2px}";
	}

	public static function register_fields(): void {
		$min = (int) AVID_Settings::get( 'min_age' );
		?>
		<p>
			<label><input type="checkbox" name="avid_adult" value="1"> <?php echo esc_html( sprintf( 'I am %d or older', $min ) ); ?></label>
		</p>
		<p class="description avid-note">
			<?php
			echo esc_html(
				AVID_Kids::theatre_mode()
					? sprintf( 'Next: confirm with Smart-ID. Under %d? Leave it empty for a kids theatre account. We never store your personal code or birth date.', $min )
					: sprintf( 'Next: confirm with Smart-ID (%d+ only). We never store your personal code or birth date.', $min )
			);
			?>
		</p>
		<?php
	}

	public static function shortcode_register(): string {
		if ( is_user_logged_in() ) {
			return '';
		}
		if ( AVID_BuddyPress::has_signup_page() ) {
			// The BuddyPress form has its own fields, so send people there.
			return sprintf( '<p><a class="button avid-register" href="%s">%s</a></p>', esc_url( self::register_url() ), esc_html( 'Register' ) );
		}
		ob_start();
		?>
		<form class="avid-register" method="post" action="<?php echo esc_url( wp_registration_url() ); ?>">
			<p><label>Username<br><input type="text" name="user_login" required autocomplete="username"></label></p>
			<p><label>Email<br><input type="email" name="user_email" required autocomplete="email"></label></p>
			<?php self::register_fields(); ?>
			<p><button type="submit"><?php echo esc_html( 'Continue with Smart-ID' ); ?></button></p>
		</form>
		<?php
		return (string) ob_get_clean();
	}

	public static function shortcode_login(): string {
		if ( is_user_logged_in() ) {
			return '';
		}
		if ( ! AVID_OIDC::is_configured() ) {
			return sprintf( '<p><a class="button" href="%s">%s</a></p>', esc_url( wp_login_url( get_permalink() ?: '' ) ), esc_html__( 'Log in' ) ); // phpcs:ignore WordPress.WP.I18n -- WordPress' own text.
		}
		return sprintf( '<style>' . self::smartid_button_css( 'a.avid-smartid' ) . '</style><p><a class="avid-smartid" href="%s">%s</a></p>', esc_url( self::start_url( 'login', get_permalink() ?: '' ) ), esc_html( AVID_Settings::get( 'button_label' ) ) );
	}

	/* ------------------------------------------------------- registration step */

	/**
	 * Runs inside WordPress' own registration. Bad email or missing 16+ tick →
	 * the form shows errors. All good → send to Smart-ID; the account is NOT
	 * created yet (it is created in callback() after the age check).
	 */
	public static function registration_check( WP_Error $errors, string $login, string $email ): WP_Error {
		$claimed = ! empty( $_POST['avid_adult'] ); // phpcs:ignore WordPress.Security.NonceVerification
		$check   = AVID_Email_Check::check( $email );
		AVID_Attempt_Log::add_email_check( $check, $claimed );

		if ( in_array( $check['verdict'], array( 'disposable', 'invalid' ), true ) && AVID_Settings::get( 'block_disposable' ) ) {
			$errors->add( 'avid_email', 'disposable' === $check['verdict'] ? 'Temporary email addresses cannot be used. Please use your real email.' : 'This email address cannot receive mail. Please check it.' );
		} elseif ( 'suspicious' === $check['verdict'] ) {
			$errors->add( 'avid_email', 'This email address looks unusual. Please use your main personal email.' );
		}
		if ( ! $claimed && ! AVID_Kids::theatre_mode() ) {
			$errors->add( 'avid_adult', sprintf( 'You must be %d or older to register. Under %d? Ask a parent to create a kids account for you.', (int) AVID_Settings::get( 'min_age' ), (int) AVID_Settings::get( 'min_age' ) ) );
		}
		if ( $errors->has_errors() ) {
			return $errors;
		}
		if ( ! AVID_OIDC::is_configured() ) {
			$errors->add( 'avid_config', 'Registration is not open yet: Smart-ID is not set up.' );
			return $errors;
		}

		$url = AVID_OIDC::authorize_url(
			array(
				'mode'          => 'register',
				'user_login'    => $login,
				'user_email'    => $email,
				'claimed_adult' => $claimed,
				'journey'       => AVID_Attempt_Log::journey(),
			)
		);
		if ( is_wp_error( $url ) ) {
			$errors->add( 'avid_config', $url->get_error_message() );
			return $errors;
		}
		wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect -- broker URL from settings.
		exit;
	}

	/* ------------------------------------------------------------ Smart-ID */

	public static function start(): void {
		$mode = isset( $_GET['mode'] ) ? sanitize_key( $_GET['mode'] ) : 'login';
		if ( ! in_array( $mode, array( 'login', 'verify' ), true ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ?? '' ) ), 'avid_start_' . $mode ) ) {
			wp_die( 'Link expired. Please try again.', '', array( 'response' => 403 ) );
		}
		if ( 'verify' === $mode && ! is_user_logged_in() ) {
			auth_redirect();
		}
		if ( ! AVID_OIDC::is_configured() ) {
			if ( 'login' === $mode ) {
				wp_safe_redirect( add_query_arg( 'avid_msg', 'not_set_up', wp_login_url() ) );
				exit;
			}
			wp_die( esc_html( self::messages()['not_set_up'] ), '', array( 'response' => 503, 'back_link' => true ) );
		}
		$redirect = isset( $_GET['redirect_to'] ) ? wp_validate_redirect( esc_url_raw( wp_unslash( $_GET['redirect_to'] ) ), home_url() ) : home_url();
		$url      = AVID_OIDC::authorize_url(
			array(
				'mode'        => $mode,
				'user_id'     => get_current_user_id(),
				'redirect_to' => $redirect,
				'journey'     => AVID_Attempt_Log::journey(),
			)
		);
		if ( is_wp_error( $url ) ) {
			wp_die( esc_html( $url->get_error_message() ) );
		}
		wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect
		exit;
	}

	public static function callback(): void {
		// phpcs:disable WordPress.Security.NonceVerification -- protected by OIDC state.
		$ctx = AVID_OIDC::take_state( sanitize_key( wp_unslash( $_GET['state'] ?? '' ) ) );
		if ( ! $ctx ) {
			self::fail( 'expired' );
		}
		$mode = $ctx['mode'];

		if ( ! empty( $_GET['error'] ) ) {
			AVID_Attempt_Log::add( array( 'step' => 'smartid', 'smartid_result' => 'cancelled', 'claimed_adult' => $ctx['claimed_adult'] ?? null ) );
			self::fail( 'cancelled', $mode );
		}
		$claims = AVID_OIDC::claims( sanitize_text_field( wp_unslash( $_GET['code'] ?? '' ) ), $ctx );
		// phpcs:enable
		if ( is_wp_error( $claims ) ) {
			AVID_Attempt_Log::add( array( 'step' => 'smartid', 'smartid_result' => 'error', 'claimed_adult' => $ctx['claimed_adult'] ?? null ) );
			self::fail( 'error', $mode );
		}

		$age_ok = self::age_result( $claims );
		$sub    = self::subject_hash( $claims );
		$log    = array(
			'step'          => 'smartid',
			'claimed_adult' => $ctx['claimed_adult'] ?? null,
		);

		if ( null === $age_ok ) {
			AVID_Attempt_Log::add( $log + array( 'smartid_result' => 'no_age' ) );
			self::fail( 'no_age', $mode );
		}
		$existing = self::user_by_subject( $sub );

		if ( false === $age_ok ) {
			do_action( 'avid_under_age_attempt', $ctx );
			if ( AVID_Kids::theatre_mode() && 'verify' !== $mode ) {
				self::kid_account( $existing, $sub, $mode, $ctx, $claims, $log );
			}
			AVID_Attempt_Log::add( $log + array( 'smartid_result' => 'under_age' ) );
			self::fail( 'under_age', $mode );
		}

		if ( 'verify' === $mode ) {
			$user_id = (int) $ctx['user_id'];
			if ( $existing && $existing->ID !== $user_id ) {
				self::fail( 'linked_elsewhere', $mode );
			}
			self::mark_verified( $user_id, $sub );
			AVID_Attempt_Log::add( $log + array( 'smartid_result' => 'adult', 'user_id' => $user_id ) );
			self::finish( $user_id, $ctx['redirect_to'] ?? admin_url( 'profile.php' ) );
		}

		if ( $existing ) {
			// Login, or a registration by someone who already has an account.
			AVID_Attempt_Log::add( $log + array( 'smartid_result' => 'adult', 'user_id' => $existing->ID ) );
			self::mark_verified( $existing->ID, $sub );
			self::finish( $existing->ID, $ctx['redirect_to'] ?? home_url() );
		}

		if ( 'login' === $mode ) {
			AVID_Attempt_Log::add( $log + array( 'smartid_result' => 'adult' ) );
			self::fail( 'no_account', 'register' );
		}

		// Register: create the account now.
		$user_id = self::create_user( (string) $ctx['user_login'], (string) $ctx['user_email'], $claims );
		if ( is_wp_error( $user_id ) ) {
			self::fail( 'create_failed', 'register' );
		}
		self::mark_verified( $user_id, $sub );
		AVID_Attempt_Log::add( $log + array( 'smartid_result' => 'adult', 'user_id' => $user_id ) );
		/** Multisite: creates the member's own site. Filter the landing page via 'avid_after_register_url'. */
		do_action( 'avid_user_registered', $user_id, $ctx );
		self::finish( $user_id, (string) apply_filters( 'avid_after_register_url', home_url(), $user_id, $ctx ) );
	}

	/** Under 16 in theatre mode: log in or create a kids account, then go to the theatre. */
	private static function kid_account( ?WP_User $existing, string $sub, string $mode, array $ctx, array $claims, array $log ): void {
		if ( $existing ) {
			$user_id = $existing->ID;
		} elseif ( 'register' === $mode ) {
			$user_id = self::create_user( (string) $ctx['user_login'], (string) $ctx['user_email'], $claims );
			if ( is_wp_error( $user_id ) ) {
				self::fail( 'create_failed', 'register' );
			}
		} else {
			AVID_Attempt_Log::add( $log + array( 'smartid_result' => 'under_age' ) );
			self::fail( 'no_account', 'register' );
		}
		AVID_Kids::mark_kid( $user_id, $sub );
		AVID_Attempt_Log::add( $log + array( 'smartid_result' => 'under_age', 'user_id' => $user_id ) );
		self::finish( $user_id, AVID_Kids::theatre_url() );
	}

	/** true = old enough, false = too young, null = age unknown. */
	public static function age_result( array $claims ): ?bool {
		$min       = (int) AVID_Settings::get( 'min_age' );
		$birthdate = AVID_Age::parse_birthdate( $claims[ AVID_Settings::get( 'birthdate_claim' ) ?: 'birthdate' ] ?? null );
		if ( ! $birthdate && ( $code_claim = AVID_Settings::get( 'personal_code_claim' ) ) && ! empty( $claims[ $code_claim ] ) ) {
			$birthdate = AVID_Age::birthdate_from_personal_code( (string) $claims[ $code_claim ] );
		}
		if ( ! $birthdate ) {
			// Some brokers (e.g. Authentigate) send a ready answer instead.
			foreach ( array( 'age_over_' . $min, 'over_' . $min ) as $flag ) {
				if ( isset( $claims[ $flag ] ) ) {
					return filter_var( $claims[ $flag ], FILTER_VALIDATE_BOOLEAN );
				}
			}
			return null;
		}
		return AVID_Age::years_between( $birthdate ) >= $min;
	}

	/* ---------------------------------------------------------------- users */

	private static function subject_hash( array $claims ): string {
		return hash_hmac( 'sha256', AVID_Settings::get( 'oidc_issuer' ) . '|' . $claims['sub'], wp_salt( 'secure_auth' ) );
	}

	private static function user_by_subject( string $hash ): ?WP_User {
		$users = get_users(
			array(
				'meta_key'   => 'avid_subject',
				'meta_value' => $hash,
				'number'     => 1,
			)
		);
		return $users[0] ?? null;
	}

	private static function mark_verified( int $user_id, string $sub ): void {
		update_user_meta( $user_id, 'avid_subject', $sub );
		update_user_meta( $user_id, 'avid_age_verified', 1 );
		delete_user_meta( $user_id, 'avid_kid' );
		update_user_meta( $user_id, 'avid_verified_at', current_time( 'mysql', true ) );
		update_user_meta( $user_id, 'avid_verified_method', 'smart-id' );
		do_action( 'avid_user_verified', $user_id );
	}

	/** @return int|WP_Error */
	private static function create_user( string $login, string $email, array $claims ) {
		$login = sanitize_user( $login, true );
		if ( ! $login || username_exists( $login ) ) {
			$login = sanitize_user( strtolower( ( $claims['given_name'] ?? 'user' ) . wp_rand( 1000, 9999 ) ), true );
		}
		if ( email_exists( $email ) ) {
			return new WP_Error( 'avid_email_exists', 'Email already registered.' );
		}
		$user_id = wp_insert_user(
			array(
				'user_login'   => $login,
				'user_email'   => $email,
				'user_pass'    => wp_generate_password( 32, true, true ),
				'first_name'   => sanitize_text_field( $claims['given_name'] ?? '' ),
				'last_name'    => sanitize_text_field( $claims['family_name'] ?? '' ),
				'display_name' => sanitize_text_field( trim( ( $claims['given_name'] ?? '' ) . ' ' . ( $claims['family_name'] ?? '' ) ) ) ?: $login,
				'role'         => get_option( 'default_role', 'subscriber' ),
			)
		);
		if ( ! is_wp_error( $user_id ) ) {
			wp_new_user_notification( $user_id, null, 'admin' );
		}
		return $user_id;
	}

	private static function finish( int $user_id, string $redirect_to ): never {
		self::$logging_in = true;
		wp_set_current_user( $user_id );
		wp_set_auth_cookie( $user_id, true );
		do_action( 'wp_login', get_userdata( $user_id )->user_login, get_userdata( $user_id ) );
		self::$logging_in = false;
		wp_safe_redirect( wp_validate_redirect( $redirect_to, home_url() ) );
		exit;
	}

	private static function fail( string $code, string $mode = 'login' ): never {
		$url = 'register' === $mode ? self::register_url() : wp_login_url();
		wp_safe_redirect( add_query_arg( 'avid_msg', $code, $url ) );
		exit;
	}

	public static function messages(): array {
		$min = (int) AVID_Settings::get( 'min_age' );
		return array(
			'expired'          => 'The Smart-ID step took too long. Please try again.',
			'not_set_up'       => 'Smart-ID is not open here yet. You can use the site without it for now.',
			'expired_form'     => 'This page was open too long. Please send the form again.',
			'cancelled'        => 'Smart-ID was cancelled.',
			'error'            => 'Smart-ID login failed. Please try again.',
			'no_age'           => 'Smart-ID did not tell us your age, so we cannot let you in.',
			'under_age'        => sprintf( 'Smart-ID shows you are under %d. Ask a parent to create a kids account for you.', $min ),
			'no_account'       => 'You do not have an account yet. Register first – it takes one minute.',
			'create_failed'    => 'We could not create the account (maybe the email is already registered). Try logging in.',
			'linked_elsewhere' => 'This Smart-ID is already linked to another account.',
			'verify_needed'    => 'Please confirm your age with Smart-ID once to continue.',
			'method_off'       => 'This login method is turned off. Please use Smart-ID.',
			'social_cancelled' => 'The social login was cancelled.',
			'social_error'     => 'The social login failed. Please try again.',
			'social_not_linked' => 'This account is not linked yet. Log in with Smart-ID first, then connect it in your profile under "My login connections".',
			'social_linked_elsewhere' => 'This social account is already linked to another AstraVita account.',
			'link_not_allowed' => 'Only Smart-ID verified members (16+) can connect social accounts.',
			'magic_invalid'    => 'This login link has expired or was already used. Ask for a new one.',
			'site_failed'      => 'Your site could not be created. Only Smart-ID verified members (16+) without a site can create one.',
		);
	}

	public static function login_messages( WP_Error $errors ): WP_Error {
		$code = isset( $_GET['avid_msg'] ) ? sanitize_key( $_GET['avid_msg'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$msgs = self::messages();
		if ( isset( $msgs[ $code ] ) ) {
			$errors->add( 'avid_' . $code, esc_html( $msgs[ $code ] ) );
		}
		return $errors;
	}

	public static function profile_box( WP_User $user ): void {
		echo '<h2>Smart-ID</h2><table class="form-table" role="presentation"><tr><th>Age verified</th><td>';
		if ( avid_is_verified_adult( $user->ID ) ) {
			echo esc_html( 'Yes, ' . get_user_meta( $user->ID, 'avid_verified_at', true ) . ' UTC' );
		} elseif ( ! AVID_OIDC::is_configured() ) {
			echo esc_html( 'Not yet. The Smart-ID age check is not open here yet.' );
		} else {
			printf( '<a class="button" href="%s">%s</a>', esc_url( self::start_url( 'verify', admin_url( 'profile.php' ) ) ), esc_html( 'Confirm my age with Smart-ID' ) );
		}
		echo '</td></tr>';
		if ( is_multisite() && $user->ID === get_current_user_id() ) {
			$own = AVID_Multisite::own_site_id( $user->ID );
			if ( $own ) {
				printf( '<tr><th>My site</th><td><a href="%s">%s</a></td></tr>', esc_url( get_home_url( $own, '/' ) ), esc_html( get_home_url( $own, '/' ) ) );
			} elseif ( AVID_Multisite::may_create_site( $user->ID ) ) {
				echo '</table>' . AVID_Multisite::create_site_form() . '<table class="form-table" role="presentation">'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in create_site_form().
			}
		}
		echo '</table>';
	}
}
