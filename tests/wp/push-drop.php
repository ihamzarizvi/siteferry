<?php
/**
 * Removes the tables of the throwaway WordPress of tests/wp-push-check.ps1, and no others.
 *
 * @package SiteFerry
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

global $wpdb;
if ( 'sfbox_' !== $wpdb->prefix ) {
	exit( 1 );
}
$sf_record = get_option( 'siteferry_staging' );
$sf_drop   = array( 'sfbox_' );
if ( isset( $sf_record['prefix'] ) && preg_match( '/^stg[a-f0-9]{4}_$/', $sf_record['prefix'] ) ) {
	$sf_drop[] = $sf_record['prefix'];
}
foreach ( $sf_drop as $sf_prefix ) {
	foreach ( $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $sf_prefix ) . '%' ) ) as $sf_table ) {
		$wpdb->query( "DROP TABLE `$sf_table`" ); // phpcs:ignore
	}
}
