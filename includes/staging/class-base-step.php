<?php
/**
 * Fingerprints of a new staging copy, so its changes can come to the live site later.
 *
 * @package SiteFerry
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

namespace SiteFerry\Staging;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text: they are returned as JSON (the admin page shows them with textContent), printed by WP-CLI or sent in plain-text emails, never echoed into HTML.

use SiteFerry\Jobs\Job;
use SiteFerry\Jobs\Slice_Budget;
use SiteFerry\Jobs\Step;

defined( 'ABSPATH' ) || exit;

/**
 * Runs twice: before the copy gets its own addresses (the rows are the live site's then) and after.
 */
final class Base_Step implements Step {

	/**
	 * {@inheritDoc}
	 *
	 * @param Job          $job    The job.
	 * @param Slice_Budget $budget Work limit.
	 */
	public function run( Job $job, Slice_Budget $budget ): bool {
		global $wpdb;
		$record = (array) $job->option( 'staging' );
		$live   = (string) $job->option( 'live_prefix' );
		$prefix = (string) $record['prefix'];
		$state  = $job->state( 'staging_base' ) + array(
			'phase' => 'snapshot',
			'index' => 0,
			'base'  => array(),
		);
		$tables = array_keys( (array) $job->state( 'staging_tables' )['made'] );
		$push   = new Push_Tables( $wpdb, $live, $prefix, $state['base'] );
		$count  = count( $tables );
		while ( $state['index'] < $count ) {
			$suffix = substr( (string) $tables[ $state['index'] ], strlen( $prefix ) );
			if ( 'snapshot' === $state['phase'] ) {
				$push->snapshot( $suffix );
				$state['base'] = $push->base();
			} else {
				$push->seal( $suffix );
			}
			++$state['index'];
			if ( $budget->exhausted() ) {
				break;
			}
		}
		$job->set_progress( sprintf( /* translators: 1: a number, 2: a number */ __( 'Noting the state of the tables: %1$d of %2$d', 'siteferry' ), $state['index'], $count ), $state['index'], $count );
		$done = $state['index'] >= $count;
		if ( $done && 'snapshot' === $state['phase'] ) {
			$state['phase'] = 'seal';
			$state['index'] = 0;
		} elseif ( $done ) {
			Push::remember( $record, $state['base'], $job->path( 'staging.list' ) );
		}
		$job->set_state( 'staging_base', $state );
		return $done;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param Job $job The job.
	 */
	public function cleanup( Job $job ): void {
	}
}
