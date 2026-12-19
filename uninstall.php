<?php
// Runs when the plugin is deleted from the Plugins screen.
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}avid_attempts" ); // phpcs:ignore WordPress.DB
delete_option( 'avid_settings' );
delete_option( 'avid_db_version' );
delete_metadata( 'user', 0, 'avid_subject', '', true );
delete_metadata( 'user', 0, 'avid_age_verified', '', true );
delete_metadata( 'user', 0, 'avid_verified_at', '', true );
delete_metadata( 'user', 0, 'avid_verified_method', '', true );
