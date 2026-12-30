<?php
defined( 'ABSPATH' ) || exit;

/**
 * "Only Smart-ID verified 16+ members create content; everyone else reads."
 *
 * WordPress: unverified users lose the capabilities to write posts, upload
 * files and comment. BuddyPress: activity updates, activity comments,
 * favourites and group creation need a verified member.
 * Administrators are never limited.
 */
final class AVID_Content_Gate {

	const WRITE_CAPS = array(
		'edit_posts', 'publish_posts', 'edit_published_posts', 'delete_posts', 'delete_published_posts',
		'upload_files', 'edit_pages', 'publish_pages', 'edit_published_pages',
	);

	public static function init(): void {
		if ( ! AVID_Settings::get( 'verified_only_content' ) ) {
			return;
		}
		add_filter( 'user_has_cap', array( __CLASS__, 'caps' ), 20, 4 );
		add_filter( 'comments_open', array( __CLASS__, 'comments_open' ), 20 );
		add_filter( 'preprocess_comment', array( __CLASS__, 'block_comment' ) );

		// BuddyPress (only runs when it is active).
		add_filter( 'bp_user_can_create_groups', array( __CLASS__, 'bp_bool' ) );
		add_filter( 'bp_activity_can_comment', array( __CLASS__, 'bp_bool' ) );
		add_filter( 'bp_activity_can_comment_reply', array( __CLASS__, 'bp_bool' ) );
		add_filter( 'bp_activity_can_favorite', array( __CLASS__, 'bp_bool' ) );
		add_action( 'bp_activity_before_save', array( __CLASS__, 'bp_block_activity' ) );
		add_action( 'bp_before_activity_post_form', array( __CLASS__, 'bp_notice' ) );
	}

	/** Logged-in, not an admin, not verified. */
	public static function limited( int $user_id = 0 ): bool {
		$user_id = $user_id ?: get_current_user_id();
		return $user_id > 0 && ! user_can( $user_id, 'manage_options' ) && ! avid_is_verified_adult( $user_id );
	}

	public static function caps( array $allcaps, array $caps, array $args, $user ): array {
		if ( empty( $allcaps['manage_options'] ) && $user instanceof WP_User && $user->ID && ! avid_is_verified_adult( $user->ID ) ) {
			foreach ( self::WRITE_CAPS as $cap ) {
				$allcaps[ $cap ] = false;
			}
		}
		return $allcaps;
	}

	public static function comments_open( $open ) {
		return self::limited() ? false : $open;
	}

	public static function block_comment( array $data ): array {
		if ( self::limited( (int) ( $data['user_id'] ?? get_current_user_id() ) ) ) {
			wp_die( esc_html( self::notice_text() ), '', array( 'response' => 403, 'back_link' => true ) );
		}
		return $data;
	}

	public static function bp_bool( $can ) {
		return self::limited() ? false : $can;
	}

	/** Stops new activity updates and comments from unverified members. */
	public static function bp_block_activity( $activity ): void {
		if ( ! in_array( $activity->type ?? '', array( 'activity_update', 'activity_comment' ), true ) || ! self::limited( (int) $activity->user_id ) ) {
			return;
		}
		$activity->component = false; // BP_Activity_Activity::save() refuses to save without a component.
		if ( isset( $activity->errors ) && $activity->errors instanceof WP_Error ) {
			$activity->errors->add( 'avid_not_verified', self::notice_text() );
		}
	}

	public static function bp_notice(): void {
		if ( self::limited() && ! AVID_OIDC::is_configured() ) {
			printf( '<div class="bp-feedback info"><p>%s</p></div>', esc_html( self::notice_text() ) );
		} elseif ( self::limited() ) {
			printf(
				'<div class="bp-feedback info"><p>%s <a href="%s">%s</a></p></div>',
				esc_html( self::notice_text() ),
				esc_url( AVID_Auth_Flow::start_url( 'verify', home_url( add_query_arg( array() ) ) ) ),
				esc_html( 'Confirm with Smart-ID' )
			);
		}
	}

	public static function notice_text(): string {
		if ( ! AVID_OIDC::is_configured() ) {
			return sprintf( 'Posting needs an age check (%d+) with Smart-ID, which is not open here yet. You can read everything.', (int) AVID_Settings::get( 'min_age' ) );
		}
		return sprintf( 'Only members who confirmed they are %d+ with Smart-ID can post. You can still read everything.', (int) AVID_Settings::get( 'min_age' ) );
	}
}
