<?php
defined( 'ABSPATH' ) || exit;

/**
 * "Email me a login link": no password, a one-time link valid for 15 minutes.
 *
 * Only for existing accounts that are Smart-ID verified 16+ (or admins), so it
 * never replaces the age check. The page always answers the same way, so it
 * does not tell anyone whether an email has an account.
 */
final class AVID_Magic_Link {

	const TTL = 15 * MINUTE_IN_SECONDS;

	public static function init(): void {
		add_action( 'login_form_avid_magic', array( __CLASS__, 'page' ) );
		add_action( 'login_form_avid_magic_go', array( __CLASS__, 'go' ) );
	}

	public static function enabled(): bool {
		return ! AVID_Settings::get( 'smartid_only' ) && (bool) AVID_Settings::get( 'magic_link' );
	}

	public static function url(): string {
		return add_query_arg( 'action', 'avid_magic', wp_login_url() );
	}

	/** wp-login.php?action=avid_magic: the email form, and sending the link. */
	public static function page(): void {
		if ( ! self::enabled() ) {
			wp_safe_redirect( add_query_arg( 'avid_msg', 'method_off', wp_login_url() ) );
			exit;
		}
		$sent = false;
		if ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
			check_admin_referer( 'avid_magic' );
			$email = sanitize_email( wp_unslash( $_POST['avid_email'] ?? '' ) );
			$user  = $email ? get_user_by( 'email', $email ) : false;
			if ( $user && self::allowed( $user ) && ! get_transient( 'avid_magic_wait_' . $user->ID ) ) {
				self::send( $user );
			}
			$sent = true;
		}
		login_header( 'Email login link', '', null );
		if ( $sent ) {
			echo '<p class="message">' . esc_html( 'If that email belongs to a verified AstraVita account, a login link is on its way. It works once, for 15 minutes.' ) . '</p>';
		}
		?>
		<form method="post" action="<?php echo esc_url( self::url() ); ?>">
			<p>
				<label for="avid_email"><?php echo esc_html( 'Your email' ); ?></label>
				<input type="email" name="avid_email" id="avid_email" class="input" required autocomplete="email">
			</p>
			<?php wp_nonce_field( 'avid_magic' ); ?>
			<p class="submit"><input type="submit" class="button button-primary button-large" value="<?php echo esc_attr( 'Email me a login link' ); ?>"></p>
		</form>
		<p id="nav"><a href="<?php echo esc_url( wp_login_url() ); ?>"><?php echo esc_html( '← Other ways to log in' ); ?></a></p>
		<?php
		login_footer();
		exit;
	}

	public static function allowed( WP_User $user ): bool {
		return ! AVID_Kids::is_kid( $user->ID ) && ( avid_is_verified_adult( $user->ID ) || user_can( $user, 'manage_options' ) );
	}

	public static function send( WP_User $user ): void {
		$token = bin2hex( random_bytes( 24 ) );
		update_user_meta(
			$user->ID,
			'avid_magic',
			array(
				'hash'    => hash_hmac( 'sha256', $token, wp_salt( 'auth' ) ),
				'expires' => time() + self::TTL,
			)
		);
		set_transient( 'avid_magic_wait_' . $user->ID, 1, MINUTE_IN_SECONDS );
		$link = add_query_arg(
			array(
				'action' => 'avid_magic_go',
				'u'      => $user->ID,
				't'      => $token,
			),
			wp_login_url()
		);
		$site = is_multisite() ? get_network()->site_name : get_bloginfo( 'name' );
		wp_mail(
			$user->user_email,
			sprintf( 'Your %s login link', $site ),
			"Hi {$user->display_name},\n\nOpen this link to log in. It works once, for 15 minutes:\n\n{$link}\n\nDid not ask for it? Ignore this email; nobody can log in without the link.\n"
		);
	}

	/**
	 * wp-login.php?action=avid_magic_go&u=…&t=…
	 *
	 * Opening the link only shows a "Log in" button; pressing it (POST) uses the
	 * link up. Mail scanners that open links therefore cannot spend it. A wrong
	 * token never cancels the real one.
	 */
	public static function go(): void {
		// phpcs:disable WordPress.Security.NonceVerification -- the one-time token is the check.
		$user_id = absint( $_REQUEST['u'] ?? 0 );
		$token   = sanitize_key( $_REQUEST['t'] ?? '' );
		// phpcs:enable
		$user = self::check( $user_id, $token );
		if ( ! $user ) {
			self::invalid();
		}
		nocache_headers();
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
			login_header( 'Log in', '', null );
			?>
			<form method="post" action="<?php echo esc_url( add_query_arg( 'action', 'avid_magic_go', wp_login_url() ) ); ?>">
				<p style="margin-bottom:16px"><?php echo esc_html( sprintf( 'Log in as %s?', $user->user_login ) ); ?></p>
				<input type="hidden" name="u" value="<?php echo esc_attr( (string) $user_id ); ?>">
				<input type="hidden" name="t" value="<?php echo esc_attr( $token ); ?>">
				<p class="submit"><input type="submit" class="button button-primary button-large" value="<?php echo esc_attr( 'Log in' ); ?>"></p>
			</form>
			<?php
			login_footer();
			exit;
		}
		// Only the request that really deletes the token may log in (no double use).
		if ( ! delete_user_meta( $user_id, 'avid_magic' ) ) {
			self::invalid();
		}
		AVID_Auth_Flow::$logging_in = true;
		wp_set_current_user( $user->ID );
		wp_set_auth_cookie( $user->ID, true );
		do_action( 'wp_login', $user->user_login, $user );
		AVID_Auth_Flow::$logging_in = false;
		wp_safe_redirect( home_url() );
		exit;
	}

	/** The user, when the token is right, unexpired and the account may use links. */
	private static function check( int $user_id, string $token ): ?WP_User {
		$saved = $user_id ? get_user_meta( $user_id, 'avid_magic', true ) : null;
		$user  = $user_id ? get_userdata( $user_id ) : false;
		$ok    = self::enabled() && $user && is_array( $saved ) && $saved['expires'] >= time()
			&& hash_equals( (string) $saved['hash'], hash_hmac( 'sha256', $token, wp_salt( 'auth' ) ) )
			&& self::allowed( $user );
		return $ok ? $user : null;
	}

	private static function invalid(): never {
		wp_safe_redirect( add_query_arg( 'avid_msg', 'magic_invalid', wp_login_url() ) );
		exit;
	}
}
