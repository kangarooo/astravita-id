<?php
defined( 'ABSPATH' ) || exit;

/**
 * Under-16 accounts ("kids").
 *
 * With "Under 16 → theatre" on, Smart-ID showing someone is under 16 no longer
 * ends the sign-up. They get a kids account that can only open the theatre:
 * premade content that appears post by post (the Story Theatre plugin fills it).
 * Kids can read but not post, comment, upload, create a site or connect other
 * social networks. When they turn 16 and log in with Smart-ID again, the
 * account becomes a normal member account automatically.
 *
 * Stored: user meta avid_kid = 1 and the same Smart-ID link hash as adults.
 * Never stored: birth date or personal code.
 */
final class AVID_Kids {

	public static function init(): void {
		add_action( 'template_redirect', array( __CLASS__, 'keep_in_theatre' ), 1 );
		add_action( 'admin_init', array( __CLASS__, 'no_admin' ), 1 );
		add_filter( 'show_admin_bar', array( __CLASS__, 'admin_bar' ) );
	}

	public static function theatre_mode(): bool {
		return 'theatre' === AVID_Settings::get( 'kids_mode' );
	}

	public static function is_kid( int $user_id = 0 ): bool {
		$user_id = $user_id ?: get_current_user_id();
		return $user_id > 0 && (bool) get_user_meta( $user_id, 'avid_kid', true );
	}

	public static function mark_kid( int $user_id, string $sub ): void {
		update_user_meta( $user_id, 'avid_subject', $sub );
		update_user_meta( $user_id, 'avid_kid', 1 );
		delete_user_meta( $user_id, 'avid_age_verified' );
		update_user_meta( $user_id, 'avid_verified_at', current_time( 'mysql', true ) );
		update_user_meta( $user_id, 'avid_verified_method', 'smart-id' );
		do_action( 'avid_kid_account', $user_id );
	}

	/** Theatre page on the main site, e.g. https://astravita.pro/theatre/ */
	public static function theatre_url(): string {
		$path = '/' . trim( (string) AVID_Settings::get( 'kids_theatre_path' ), '/' ) . '/';
		$url  = is_multisite() ? get_home_url( get_main_site_id(), $path ) : home_url( $path );
		return (string) apply_filters( 'avid_theatre_url', $url );
	}

	/** Paths (relative to the main site) a kid may open. */
	private static function allowed_paths(): array {
		$paths = array( (string) AVID_Settings::get( 'kids_theatre_path' ) );
		foreach ( explode( ',', (string) AVID_Settings::get( 'kids_allowed_paths' ) ) as $p ) {
			$paths[] = $p;
		}
		$paths = array_filter( array_map( static fn( $p ) => '/' . trim( trim( $p ), '/' ), $paths ), static fn( $p ) => '/' !== $p );
		return (array) apply_filters( 'avid_kids_allowed_paths', array_values( $paths ) );
	}

	/** A kid who opens anything else is sent to the theatre. */
	public static function keep_in_theatre(): void {
		if ( ! self::is_kid() || current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( ! is_multisite() || is_main_site() ) {
			$base = untrailingslashit( (string) wp_parse_url( home_url(), PHP_URL_PATH ) );
			$path = (string) wp_parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '/' ), PHP_URL_PATH ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			$path = '/' . ltrim( substr( $path, strlen( $base ) ), '/' );
			foreach ( self::allowed_paths() as $allowed ) {
				if ( $path === $allowed || str_starts_with( $path, $allowed . '/' ) ) {
					return;
				}
			}
		}
		wp_safe_redirect( self::theatre_url() );
		exit;
	}

	public static function no_admin(): void {
		if ( self::is_kid() && ! current_user_can( 'manage_options' ) && ! wp_doing_ajax() && 'admin-post.php' !== basename( (string) ( $_SERVER['SCRIPT_NAME'] ?? '' ) ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			wp_safe_redirect( self::theatre_url() );
			exit;
		}
	}

	public static function admin_bar( $show ) {
		return self::is_kid() ? false : $show;
	}
}
