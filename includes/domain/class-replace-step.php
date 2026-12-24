<?php
/**
 * Changing the address in this site's own tables.
 *
 * @package SiteFerry
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

namespace SiteFerry\Domain;

use SiteFerry\Database\Raw_Query;
use SiteFerry\Database\Replacer;
use SiteFerry\Database\Sql;
use SiteFerry\Database\Table_Replacer;
use SiteFerry\Import\Rollback;
use SiteFerry\Import\Undo_Copy;
use SiteFerry\Jobs\Job;
use SiteFerry\Jobs\Slice_Budget;
use SiteFerry\Jobs\Step;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text: they are returned as JSON (the admin page shows them with textContent), printed by WP-CLI or sent in plain-text emails, never echoed into HTML.

/**
 * Works on the live tables, so nothing that visitors add meanwhile (a comment, an order) is lost.
 * The options come last, with the address itself at the very end.
 *
 * It records what it did as a restore's swap does (state "swap"): the copies under the old prefix
 * are what Rollback puts back after a failure, and Undo_Copy after "Undo".
 */
final class Replace_Step implements Step {

	const STEP = 'domain.replace';

	/**
	 * {@inheritDoc}
	 *
	 * @param Job          $job    The job.
	 * @param Slice_Budget $budget Work limit.
	 */
	public function run( Job $job, Slice_Budget $budget ): bool {
		global $wpdb;

		$live   = (string) $job->option( 'site' )['prefix'];
		$copied = (array) $job->state( 'domain' )['copied'];
		$swap   = $job->state( 'swap' );
		$state  = $job->state( 'replace' );
		if ( array() === $swap ) {
			$swap  = array(
				'started' => true,
				'done'    => false,
				'tables'  => array_fill_keys( $copied, true ),
				'aside'   => array(),
			);
			$state = array(
				'index' => 0,
				'plan'  => null,
				'rows'  => 0,
				'stats' => array(
					'serialized' => 0,
					'broken'     => 0,
					'opaque'     => 0,
				),
			);
			$job->set_state( 'swap', $swap );
			$job->save(); // Before the first change, so a failure puts the copies back.
		}

		$replacer = new Replacer( (array) $job->option( 'pairs' ) );
		$runner   = new Table_Replacer( $wpdb, $replacer );
		$count    = count( $copied );
		while ( $state['index'] < $count ) {
			$table = $live . $copied[ $state['index'] ];
			if ( null === $state['plan'] ) {
				$state['plan'] = $runner->plan( $table, Domain::skip( $wpdb, $table ) );
			}
			if ( null === $state['plan'] || $runner->run( $state['plan'] ) ) {
				$state['rows'] += null === $state['plan'] ? 0 : (int) $state['plan']['rows'];
				$state['plan']  = null;
				++$state['index'];
			}
			if ( $budget->exhausted() ) {
				break;
			}
		}
		foreach ( $replacer->stats() as $key => $number ) {
			$state['stats'][ $key ] += $number;
		}
		$job->set_state( 'replace', $state );
		$job->set_progress( sprintf( /* translators: 1: a number, 2: a number */ __( 'Updating addresses: table %1$d of %2$d', 'siteferry' ), min( $state['index'] + 1, $count ), $count ), $state['index'], $count );
		if ( $state['index'] < $count ) {
			return false;
		}

		$to      = (array) $job->option( 'to' );
		$options = Sql::identifier( $live . 'options' );
		foreach ( array( 'home', 'siteurl' ) as $name ) {
			Raw_Query::run( $wpdb, "UPDATE $options SET option_value = " . Raw_Query::quote( $wpdb, (string) $to[ $name ] ) . ' WHERE option_name = ' . Raw_Query::quote( $wpdb, $name ) );
		}
		Raw_Query::run( $wpdb, "DELETE FROM $options WHERE option_name = 'rewrite_rules'" );
		wp_cache_flush();
		if ( defined( 'SITEFERRY_TEST_FAIL_AFTER_SWAP' ) && SITEFERRY_TEST_FAIL_AFTER_SWAP ) {
			throw new \SiteFerry\Jobs\Job_Exception( __( 'Simulated failure after the swap (test).', 'siteferry' ), \SiteFerry\Jobs\Job_Exception::STEP );
		}
		if ( $state['stats']['opaque'] > 0 ) {
			/* translators: %d: a number */
			$job->warn( sprintf( __( '%d serialized values use a custom format SiteFerry cannot rewrite; they keep the old addresses.', 'siteferry' ), $state['stats']['opaque'] ) );
		}
		$swap['done'] = true;
		$job->set_state( 'swap', $swap );
		$from = (array) $job->option( 'from' );
		$job->set_result(
			array(
				'domain' => array(
					'from'  => (string) $from['home'],
					'to'    => (string) $to['home'],
					'admin' => (string) $to['siteurl'] . '/wp-admin/admin.php?page=siteferry',
					'rows'  => $state['rows'],
				),
			)
		);
		Undo_Copy::keep(
			$job,
			array(
				'kind'   => 'domain',
				'safety' => '',
				'backup' => '',
				'time'   => time(),
				'from'   => (string) $from['home'],
				'to'     => (string) $to['home'],
			)
		);
		\SiteFerry\Checklist::record_move( $from, $to );
		$job->log( 'info', sprintf( 'Address changed from %s to %s: %d rows in %d tables.', (string) $from['home'], (string) $to['home'], $state['rows'], $count ) );
		$job->set_progress( __( 'Address changed', 'siteferry' ), 1, 1 );
		return true;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param Job $job The job.
	 */
	public function cleanup( Job $job ): void {
		Rollback::run( $job );
	}
}
