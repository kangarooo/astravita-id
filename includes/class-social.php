<?php
defined( 'ABSPATH' ) || exit;

/**
 * Social logins built in: Google, Microsoft, Facebook, LinkedIn, GitHub, X, Discord.
 *
 * Rules (from the AstraVita plan "verify once with Smart-ID, then any method"):
 * - A social account never creates a new AstraVita account. New members always
 *   register with Smart-ID first.
 * - A verified 16+ member links a social account once in their profile; after
 *   that the social button logs them in.
 * - Kids accounts cannot link social accounts.
 * - Only a hash of the provider's account id is stored, no email or name, and
 *   links are visible only to the member in their own profile.
 *
 * Each provider is switched on in Settings → AstraVita ID with its Client ID
 * and secret. Secrets can come from wp-config.php instead:
 *   define( 'AVID_GOOGLE_SECRET', '...' );
 */
final class AVID_Social {

	/** @return array<string,array<string,mixed>> */
	public static function providers(): array {
		$p = array(
			'google'    => array(
				'label'     => 'Google',
				'color'     => '#4285F4',
				'authorize' => 'https://accounts.google.com/o/oauth2/v2/auth',
				'token'     => 'https://oauth2.googleapis.com/token',
				'userinfo'  => 'https://openidconnect.googleapis.com/v1/userinfo',
				'scope'     => 'openid',
				'id_field'  => 'sub',
				'pkce'      => true,
				'docs'      => 'console.cloud.google.com → APIs & Services → Credentials → OAuth client (Web)',
			),
			'microsoft' => array(
				'label'     => 'Microsoft',
				'color'     => '#2F2F2F',
				'authorize' => 'https://login.microsoftonline.com/common/oauth2/v2.0/authorize',
				'token'     => 'https://login.microsoftonline.com/common/oauth2/v2.0/token',
				'userinfo'  => 'https://graph.microsoft.com/oidc/userinfo',
				'scope'     => 'openid',
				'id_field'  => 'sub',
				'pkce'      => true,
				'docs'      => 'entra.microsoft.com → App registrations → New (personal + work accounts)',
			),
			'facebook'  => array(
				'label'     => 'Facebook',
				'color'     => '#1877F2',
				'authorize' => 'https://www.facebook.com/v19.0/dialog/oauth',
				'token'     => 'https://graph.facebook.com/v19.0/oauth/access_token',
				'userinfo'  => 'https://graph.facebook.com/me?fields=id',
				'scope'     => 'public_profile',
				'id_field'  => 'id',
				'pkce'      => true,
				'docs'      => 'developers.facebook.com → My Apps → Facebook Login',
			),
			'linkedin'  => array(
				'label'     => 'LinkedIn',
				'color'     => '#0A66C2',
				'authorize' => 'https://www.linkedin.com/oauth/v2/authorization',
				'token'     => 'https://www.linkedin.com/oauth/v2/accessToken',
				'userinfo'  => 'https://api.linkedin.com/v2/userinfo',
				'scope'     => 'openid profile',
				'id_field'  => 'sub',
				'pkce'      => false,
				'docs'      => 'linkedin.com/developers → Create app → "Sign In with LinkedIn using OpenID Connect"',
			),
			'github'    => array(
				'label'     => 'GitHub',
				'color'     => '#24292F',
				'authorize' => 'https://github.com/login/oauth/authorize',
				'token'     => 'https://github.com/login/oauth/access_token',
				'userinfo'  => 'https://api.github.com/user',
				'scope'     => '',
				'id_field'  => 'id',
				'pkce'      => true,
				'docs'      => 'github.com/settings/developers → OAuth Apps → New',
			),
			'x'         => array(
				'label'      => 'X',
				'color'      => '#000000',
				'authorize'  => 'https://x.com/i/oauth2/authorize',
				'token'      => 'https://api.x.com/2/oauth2/token',
				'userinfo'   => 'https://api.x.com/2/users/me',
				'scope'      => 'users.read tweet.read',
				'id_field'   => 'data.id',
				'pkce'       => true,
				'basic_auth' => true,
				'docs'       => 'developer.x.com → Projects & Apps → User authentication settings (Web App, OAuth 2.0)',
			),
			'discord'   => array(
				'label'     => 'Discord',
				'color'     => '#5865F2',
				'authorize' => 'https://discord.com/oauth2/authorize',
				'token'     => 'https://discord.com/api/oauth2/token',
				'userinfo'  => 'https://discord.com/api/users/@me',
				'scope'     => 'identify',
				'id_field'  => 'id',
				'pkce'      => false,
				'docs'      => 'discord.com/developers/applications → OAuth2',
			),
		);
		return (array) apply_filters( 'avid_social_providers', $p );
	}

	public static function init(): void {
		add_action( 'login_form_avid_social', array( __CLASS__, 'start' ) );
		add_action( 'login_form_avid_social_cb', array( __CLASS__, 'callback' ) );
		add_action( 'show_user_profile', array( __CLASS__, 'profile_box' ), 20 );
		add_action( 'admin_post_avid_unlink', array( __CLASS__, 'unlink' ) );
	}

	public static function secret( string $key ): string {
		$const = 'AVID_' . strtoupper( $key ) . '_SECRET';
		return defined( $const ) ? (string) constant( $const ) : (string) AVID_Settings::get( 'sp_' . $key . '_secret' );
	}

	public static function enabled( string $key ): bool {
		return ! AVID_Settings::get( 'smartid_only' )
			&& isset( self::providers()[ $key ] )
			&& AVID_Settings::get( 'sp_' . $key . '_on' )
			&& AVID_Settings::get( 'sp_' . $key . '_id' )
			&& '' !== self::secret( $key );
	}

	/** @return string[] */
	public static function enabled_keys(): array {
		return array_values( array_filter( array_keys( self::providers() ), array( __CLASS__, 'enabled' ) ) );
	}

	/** One return address for all providers: register this exact URL with each of them. */
	public static function callback_url(): string {
		$login = is_multisite() ? network_site_url( 'wp-login.php', 'login' ) : wp_login_url();
		return add_query_arg( 'action', 'avid_social_cb', $login );
	}

	public static function start_url( string $key, string $mode = 'login', string $redirect_to = '' ): string {
		$args = array(
			'action'   => 'avid_social',
			'p'        => $key,
			'mode'     => $mode,
			'_wpnonce' => wp_create_nonce( 'avid_social_' . $mode ),
		);
		if ( $redirect_to ) {
			$args['redirect_to'] = rawurlencode( $redirect_to );
		}
		return add_query_arg( $args, wp_login_url() );
	}

	/* ------------------------------------------------------------------ flow */

	public static function start(): void {
		// phpcs:disable WordPress.Security.NonceVerification -- checked right below.
		$key  = isset( $_GET['p'] ) ? sanitize_key( $_GET['p'] ) : '';
		$mode = isset( $_GET['mode'] ) && 'link' === $_GET['mode'] ? 'link' : 'login';
		$to   = isset( $_GET['redirect_to'] ) ? esc_url_raw( wp_unslash( $_GET['redirect_to'] ) ) : '';
		// phpcs:enable
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ?? '' ) ), 'avid_social_' . $mode ) || ! self::enabled( $key ) ) {
			self::fail( 'error' );
		}
		$user_id = 0;
		if ( 'link' === $mode ) {
			$user_id = get_current_user_id();
			if ( ! $user_id || ! self::may_link( $user_id ) ) {
				self::fail( 'link_not_allowed' );
			}
		}
		$p        = self::providers()[ $key ];
		$state    = bin2hex( random_bytes( 16 ) );
		$verifier = rtrim( strtr( base64_encode( random_bytes( 48 ) ), '+/', '-_' ), '=' );
		set_site_transient(
			'avid_soc_' . $state,
			array(
				'p'        => $key,
				'mode'     => $mode,
				'user_id'  => $user_id,
				'to'       => $to,
				'verifier' => $verifier,
			),
			15 * MINUTE_IN_SECONDS
		);
		$args = array(
			'response_type' => 'code',
			'client_id'     => AVID_Settings::get( 'sp_' . $key . '_id' ),
			'redirect_uri'  => self::callback_url(),
			'state'         => $state,
		);
		if ( '' !== $p['scope'] ) {
			$args['scope'] = $p['scope'];
		}
		if ( ! empty( $p['pkce'] ) ) {
			$args['code_challenge']        = rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' );
			$args['code_challenge_method'] = 'S256';
		}
		wp_redirect( add_query_arg( array_map( 'rawurlencode', $args ), $p['authorize'] ) ); // phpcs:ignore WordPress.Security.SafeRedirect -- provider URL from the fixed list.
		exit;
	}

	public static function callback(): void {
		// phpcs:disable WordPress.Security.NonceVerification -- the one-time state is the CSRF check.
		$state = isset( $_GET['state'] ) ? sanitize_key( $_GET['state'] ) : '';
		$code  = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '';
		$error = isset( $_GET['error'] );
		// phpcs:enable
		$ctx = preg_match( '/^[a-f0-9]{32}$/', $state ) ? get_site_transient( 'avid_soc_' . $state ) : false;
		delete_site_transient( 'avid_soc_' . $state );
		if ( ! is_array( $ctx ) ) {
			self::fail( 'expired' );
		}
		$back = 'link' === $ctx['mode'] ? self::profile_url() : '';
		if ( $error || '' === $code || ! self::enabled( $ctx['p'] ) ) {
			self::fail( $error ? 'social_cancelled' : 'error', $back );
		}
		$sub = self::subject( $ctx['p'], $code, $ctx['verifier'] );
		if ( is_wp_error( $sub ) ) {
			self::fail( 'social_error', $back );
		}
		$hash  = self::hash( $ctx['p'], $sub );
		$owner = self::user_by_link( $ctx['p'], $hash );

		if ( 'link' === $ctx['mode'] ) {
			$user_id = (int) $ctx['user_id'];
			if ( $user_id !== get_current_user_id() || ! self::may_link( $user_id ) ) {
				self::fail( 'link_not_allowed', $back );
			}
			if ( $owner && $owner->ID !== $user_id ) {
				self::fail( 'social_linked_elsewhere', $back );
			}
			update_user_meta( $user_id, 'avid_link_' . $ctx['p'], $hash );
			update_user_meta( $user_id, 'avid_link_' . $ctx['p'] . '_at', gmdate( 'Y-m-d' ) );
			wp_safe_redirect( add_query_arg( 'avid_linked', $ctx['p'], self::profile_url() ) );
			exit;
		}

		if ( ! $owner ) {
			self::fail( 'social_not_linked' );
		}
		if ( AVID_Kids::is_kid( $owner->ID ) ) {
			self::fail( 'link_not_allowed' );
		}
		AVID_Auth_Flow::$logging_in = true;
		wp_set_current_user( $owner->ID );
		wp_set_auth_cookie( $owner->ID, true );
		do_action( 'wp_login', $owner->user_login, $owner );
		AVID_Auth_Flow::$logging_in = false;
		wp_safe_redirect( wp_validate_redirect( $ctx['to'], home_url() ) );
		exit;
	}

	/** Exchange the code and read the provider's account id. @return string|WP_Error */
	public static function subject( string $key, string $code, string $verifier ) {
		$p    = self::providers()[ $key ];
		$body = array(
			'grant_type'   => 'authorization_code',
			'code'         => $code,
			'redirect_uri' => self::callback_url(),
			'client_id'    => AVID_Settings::get( 'sp_' . $key . '_id' ),
		);
		$headers = array( 'Accept' => 'application/json' );
		if ( ! empty( $p['basic_auth'] ) ) {
			$headers['Authorization'] = 'Basic ' . base64_encode( AVID_Settings::get( 'sp_' . $key . '_id' ) . ':' . self::secret( $key ) );
		} else {
			$body['client_secret'] = self::secret( $key );
		}
		if ( ! empty( $p['pkce'] ) ) {
			$body['code_verifier'] = $verifier;
		}
		$res = wp_remote_post( $p['token'], array( 'timeout' => 15, 'headers' => $headers, 'body' => $body ) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$tok = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( empty( $tok['access_token'] ) ) {
			return new WP_Error( 'avid_social_token', 'No access token.' );
		}
		$res = wp_remote_get(
			$p['userinfo'],
			array(
				'timeout' => 15,
				'headers' => array(
					'Authorization' => 'Bearer ' . $tok['access_token'],
					'Accept'        => 'application/json',
					'User-Agent'    => 'AstraVita-ID',
				),
			)
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$info = json_decode( wp_remote_retrieve_body( $res ), true );
		foreach ( explode( '.', $p['id_field'] ) as $part ) {
			$info = is_array( $info ) && isset( $info[ $part ] ) ? $info[ $part ] : null;
		}
		return ( is_scalar( $info ) && '' !== (string) $info ) ? (string) $info : new WP_Error( 'avid_social_id', 'No account id.' );
	}

	public static function hash( string $key, string $sub ): string {
		return hash_hmac( 'sha256', $key . '|' . $sub, wp_salt( 'auth' ) );
	}

	public static function user_by_link( string $key, string $hash ): ?WP_User {
		$users = get_users(
			array(
				'blog_id'    => 0,
				'meta_key'   => 'avid_link_' . $key, // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value' => $hash, // phpcs:ignore WordPress.DB.SlowDBQuery
				'number'     => 1,
			)
		);
		return $users ? $users[0] : null;
	}

	/** Verified 16+ members (and admins) may link; kids may not. */
	public static function may_link( int $user_id ): bool {
		if ( AVID_Kids::is_kid( $user_id ) ) {
			return false;
		}
		return avid_is_verified_adult( $user_id ) || user_can( $user_id, 'manage_options' );
	}

	private static function profile_url(): string {
		return admin_url( 'profile.php' );
	}

	private static function fail( string $code, string $url = '' ): never {
		wp_safe_redirect( add_query_arg( 'avid_msg', $code, $url ?: wp_login_url() ) );
		exit;
	}

	/* --------------------------------------------------------------- profile */

	public static function profile_box( WP_User $user ): void {
		if ( $user->ID !== get_current_user_id() ) {
			return; // Links are private: not even admins see another member's links here.
		}
		$keys = self::enabled_keys();
		$msgs = AVID_Auth_Flow::messages();
		// phpcs:disable WordPress.Security.NonceVerification -- display only.
		$msg    = isset( $_GET['avid_msg'] ) ? sanitize_key( $_GET['avid_msg'] ) : '';
		$linked = isset( $_GET['avid_linked'] ) ? sanitize_key( $_GET['avid_linked'] ) : '';
		// phpcs:enable
		$linked_keys = array_filter( array_keys( self::providers() ), static fn( $k ) => (bool) get_user_meta( $user->ID, 'avid_link_' . $k, true ) );
		if ( ! $keys && ! $linked_keys ) {
			return;
		}
		echo '<h2 id="avid-connections">My login connections</h2><p class="description">Only you can see these. They let you log in with these accounts; nothing is posted and we store no email or name from them.</p>';
		if ( $linked && isset( self::providers()[ $linked ] ) ) {
			echo '<div class="notice notice-success inline"><p>' . esc_html( self::providers()[ $linked ]['label'] . ' is now linked.' ) . '</p></div>';
		}
		if ( isset( $msgs[ $msg ] ) ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( $msgs[ $msg ] ) . '</p></div>';
		}
		echo '<table class="form-table" role="presentation">';
		foreach ( array_unique( array_merge( $keys, $linked_keys ) ) as $k ) {
			$p  = self::providers()[ $k ];
			$at = get_user_meta( $user->ID, 'avid_link_' . $k . '_at', true );
			echo '<tr><th>' . esc_html( $p['label'] ) . '</th><td>';
			if ( get_user_meta( $user->ID, 'avid_link_' . $k, true ) ) {
				echo esc_html( 'Linked' . ( $at ? ' since ' . $at : '' ) ) . ' ';
				printf(
					'<a class="button" href="%s">%s</a>',
					esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=avid_unlink&p=' . $k ), 'avid_unlink_' . $k ) ),
					esc_html( 'Disconnect' )
				);
			} elseif ( self::may_link( $user->ID ) ) {
				printf( '<a class="button" href="%s">%s</a>', esc_url( self::start_url( $k, 'link' ) ), esc_html( 'Connect ' . $p['label'] ) );
			} else {
				echo esc_html( AVID_Kids::is_kid( $user->ID ) ? 'Not available for kids accounts.' : 'Confirm your age with Smart-ID first.' );
			}
			echo '</td></tr>';
		}
		echo '</table>';
	}

	public static function unlink(): void {
		$k = isset( $_GET['p'] ) ? sanitize_key( $_GET['p'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- checked next.
		check_admin_referer( 'avid_unlink_' . $k );
		if ( is_user_logged_in() && isset( self::providers()[ $k ] ) ) {
			delete_user_meta( get_current_user_id(), 'avid_link_' . $k );
			delete_user_meta( get_current_user_id(), 'avid_link_' . $k . '_at' );
		}
		wp_safe_redirect( admin_url( 'profile.php#avid-connections' ) );
		exit;
	}
}
