<?php
/**
 * An email address never becomes a public name.
 *
 * WordPress builds the display name, the profile address and the BuddyPress @name from the
 * username. If the username is an email, all three give the email away. These filters run on
 * every save of an account, whichever form or plugin makes it, so other plugins can print the
 * name as it is. The username itself is not touched: people can still log in with it.
 */

defined( 'ABSPATH' ) || exit;

final class AVID_Public_Names {

	public static function init(): void {
		add_filter( 'wp_pre_insert_user_data', array( __CLASS__, 'clean_user' ), 99, 4 );
		add_filter( 'insert_user_meta', array( __CLASS__, 'clean_meta' ), 99, 2 );
		add_filter( 'xprofile_data_value_before_save', array( __CLASS__, 'clean_bp_name' ), 99, 4 );
	}

	public static function has_email( string $text ): bool {
		return (bool) preg_match( '/[^\s@]+@[^\s@]+\.[^\s@]+/u', $text );
	}

	/** Is this profile address made from an email? WordPress turns a.b@gmail.com into a-bgmail-com. */
	public static function is_email_slug( string $slug, string ...$emails ): bool {
		$base = preg_replace( '/-\d+$/', '', $slug ); // WordPress adds -2 when the address is taken.
		foreach ( $emails as $email ) {
			if ( ! self::has_email( $email ) ) {
				continue;
			}
			$made = sanitize_title( mb_substr( $email, 0, 50 ) );
			if ( in_array( $made, array( $slug, $base ), true ) || sanitize_title( $email ) === $slug ) {
				return true;
			}
		}
		return false;
	}

	/** @param mixed $data Row for the users table. */
	public static function clean_user( $data, $update = false, $user_id = null, $userdata = array() ) {
		if ( ! is_array( $data ) ) {
			return $data;
		}
		$login = (string) ( $data['user_login'] ?? $userdata['user_login'] ?? '' );
		if ( '' === $login && $user_id ) {
			$user  = get_userdata( (int) $user_id );
			$login = $user ? $user->user_login : '';
		}
		$slug = (string) ( $data['user_nicename'] ?? '' );
		if ( self::is_email_slug( $slug, $login, (string) ( $data['user_email'] ?? '' ) ) ) {
			$slug                  = self::new_slug();
			$data['user_nicename'] = $slug;
		}
		if ( '' !== $slug && self::has_email( (string) ( $data['display_name'] ?? '' ) ) ) {
			$data['display_name'] = $slug;
		}
		return $data;
	}

	/** @param mixed $meta */
	public static function clean_meta( $meta, $user ) {
		if ( ! is_array( $meta ) || ! $user instanceof WP_User ) {
			return $meta;
		}
		if ( self::has_email( (string) ( $meta['nickname'] ?? '' ) ) ) {
			$meta['nickname'] = $user->user_nicename;
		}
		foreach ( array( 'first_name', 'last_name' ) as $key ) {
			if ( self::has_email( (string) ( $meta[ $key ] ?? '' ) ) ) {
				$meta[ $key ] = '';
			}
		}
		return $meta;
	}

	/** The BuddyPress "Name" field: BuddyPress copies it to the nickname and display name. */
	public static function clean_bp_name( $value, $id = 0, $reserialize = true, $field = null ) {
		if ( ! is_string( $value ) || ! is_object( $field ) || ! function_exists( 'bp_xprofile_fullname_field_id' )
			|| (int) bp_xprofile_fullname_field_id() !== (int) $field->field_id || ! self::has_email( $value ) ) {
			return $value;
		}
		$user = get_userdata( (int) $field->user_id );
		return $user ? $user->user_nicename : '';
	}

	/** Random on purpose: the part before the @ would give away most of a Gmail address. */
	private static function new_slug(): string {
		do {
			$slug = 'member-' . strtolower( wp_generate_password( 6, false ) );
		} while ( get_user_by( 'slug', $slug ) );
		return $slug;
	}
}
