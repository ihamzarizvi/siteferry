<?php
/**
 * Removes SiteFerry settings and stored storage credentials when the plugin is deleted.
 *
 * Backup files are left in place; deleting them is a separate, explicit choice.
 *
 * @package SiteFerry
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

// Every option the plugin owns starts with "siteferry_", including encrypted storage credentials.
$siteferry_options = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- finds the plugin's own options to delete them on uninstall.
	$wpdb->prepare(
		"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
		$wpdb->esc_like( 'siteferry_' ) . '%'
	)
);
foreach ( $siteferry_options as $siteferry_option ) {
	delete_option( $siteferry_option );
}

// Tables a restore set aside or loaded (kept for "Undo this restore", or left by a stopped restore):
// "sft"/"sfo" + 6 hex characters + "_", names only SiteFerry gives.
foreach ( array( 'sft', 'sfo' ) as $siteferry_kind ) {
	$siteferry_tables = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- finds the plugin's own leftover tables to drop them on uninstall.
		$wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $siteferry_kind ) . '%' )
	);
	foreach ( $siteferry_tables as $siteferry_table ) {
		if ( preg_match( '/^sf[to][a-f0-9]{6}_[A-Za-z0-9_]+$/', (string) $siteferry_table ) ) {
			$wpdb->query( 'DROP TABLE IF EXISTS `' . esc_sql( $siteferry_table ) . '`' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- a table name cannot be a placeholder before WordPress 6.2; it matched the pattern above.
		}
	}
}

// Each administrator's remembered choices for "Back up now".
delete_metadata( 'user', 0, 'siteferry_backup_choices', '', true );

// SiteFerry's capabilities on every role.
foreach ( wp_roles()->role_objects as $siteferry_role ) {
	foreach ( array( 'siteferry_view', 'siteferry_backup', 'siteferry_restore', 'siteferry_settings' ) as $siteferry_cap ) {
		$siteferry_role->remove_cap( $siteferry_cap );
	}
}

// Scheduled backups (deactivation removes these too).
wp_unschedule_hook( 'siteferry_scheduled_backup' );
wp_unschedule_hook( 'siteferry_schedule_watchdog' );
wp_unschedule_hook( 'siteferry_background_watchdog' );
wp_unschedule_hook( 'siteferry_recheck' );
wp_unschedule_hook( 'siteferry_recheck_slice' );
wp_unschedule_hook( 'siteferry_cleanup' );
