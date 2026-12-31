<?php
/**
 * Plugin Name:       AstraVita ID
 * Network:           true
 * Description:       Smart-ID login with 16+ age verification, switchable login methods, temporary-email blocking and a log of suspicious sign-up attempts.
 * Version:           0.6.8
 * Requires at least: 6.4
 * Requires PHP:      8.1
 * Author:            AstraVita
 * License:           GPL-2.0-or-later
 * Text Domain:       astravita-id
 */

defined( 'ABSPATH' ) || exit;

const AVID_VERSION = '0.6.8';
const AVID_FILE    = __FILE__;
define( 'AVID_DIR', plugin_dir_path( __FILE__ ) );
define( 'AVID_URL', plugin_dir_url( __FILE__ ) );

require_once AVID_DIR . 'includes/class-settings.php';
require_once AVID_DIR . 'includes/class-age.php';
require_once AVID_DIR . 'includes/class-public-names.php';
require_once AVID_DIR . 'includes/class-email-check.php';
require_once AVID_DIR . 'includes/class-attempt-log.php';
require_once AVID_DIR . 'includes/class-oidc.php';
require_once AVID_DIR . 'includes/class-auth-flow.php';
require_once AVID_DIR . 'includes/class-social.php';
require_once AVID_DIR . 'includes/class-magic-link.php';
require_once AVID_DIR . 'includes/class-method-guard.php';
require_once AVID_DIR . 'includes/class-admin-report.php';
require_once AVID_DIR . 'includes/class-content-gate.php';
require_once AVID_DIR . 'includes/class-buddypress.php';
require_once AVID_DIR . 'includes/class-multisite.php';
require_once AVID_DIR . 'includes/class-kids.php';

register_activation_hook( __FILE__, array( 'AVID_Attempt_Log', 'install' ) );
register_activation_hook( __FILE__, array( 'AVID_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'AVID_Plugin', 'deactivate' ) );

final class AVID_Plugin {

	public static function boot(): void {
		AVID_Settings::init();
		AVID_Public_Names::init();
		AVID_Auth_Flow::init();
		AVID_Method_Guard::init();
		AVID_Social::init();
		AVID_Magic_Link::init();
		AVID_Admin_Report::init();
		AVID_BuddyPress::init();
		AVID_Multisite::init();
		AVID_Kids::init();
		add_action( 'init', array( 'AVID_Content_Gate', 'init' ) );
		add_action( 'avid_daily', array( 'AVID_Attempt_Log', 'purge_old' ) );
		add_action( 'avid_weekly', array( 'AVID_Email_Check', 'refresh_blocklist' ) );
		add_action( 'plugins_loaded', array( 'AVID_Attempt_Log', 'maybe_upgrade' ) );
	}

	public static function activate(): void {
		if ( ! wp_next_scheduled( 'avid_daily' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'avid_daily' );
		}
		if ( ! wp_next_scheduled( 'avid_weekly' ) ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, 'weekly', 'avid_weekly' );
		}
	}

	public static function deactivate(): void {
		wp_clear_scheduled_hook( 'avid_daily' );
		wp_clear_scheduled_hook( 'avid_weekly' );
	}
}

AVID_Plugin::boot();

/**
 * Public helper for other AstraVita plugins: is this user verified as old enough?
 */
function avid_is_verified_adult( int $user_id = 0 ): bool {
	$user_id = $user_id ?: get_current_user_id();
	return $user_id > 0 && (bool) get_user_meta( $user_id, 'avid_age_verified', true );
}
