<?php
/**
 * Before the address changes: copies of the tables that hold the old one.
 *
 * @package SiteFerry
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

namespace SiteFerry\Domain;

use SiteFerry\Database\Raw_Query;
use SiteFerry\Database\Replacer;
use SiteFerry\Database\Sql;
use SiteFerry\Database\Table_Replacer;
use SiteFerry\Import\Database_Step;
use SiteFerry\Import\Replacements;
use SiteFerry\Jobs\Job;
use SiteFerry\Jobs\Slice_Budget;
use SiteFerry\Jobs\Step;

defined( 'ABSPATH' ) || exit;

/**
 * Copies each such table under the job's old prefix, one after the other. The site is not changed.
 */
final class Copy_Step implements Step {

	const STEP = 'domain.copy';

	/** Longest table name MySQL allows. */
	const NAME_LIMIT = 64;

	/**
	 * {@inheritDoc}
	 *
	 * @param Job          $job    The job.
	 * @param Slice_Budget $budget Work limit.
	 */
	public function run( Job $job, Slice_Budget $budget ): bool {
		global $wpdb;

		$state = $job->state( 'domain' );
		if ( array() === $state ) {
			$state = array(
				'tables' => Domain::tables( $wpdb ),
				'index'  => 0,
				'copied' => array(),
			);
		}
		$live   = (string) $job->option( 'site' )['prefix'];
		$old    = (string) $job->option( 'old_prefix' );
		$runner = new Table_Replacer( $wpdb, new Replacer( Replacements::build( (array) $job->option( 'from' ), (array) $job->option( 'to' ) ) ) );
		$count  = count( $state['tables'] );
		while ( $state['index'] < $count ) {
			$table  = (string) $state['tables'][ $state['index'] ];
			$suffix = substr( $table, strlen( $live ) );
			$plan   = $runner->plan( $table, Domain::skip( $wpdb, $table ) );
			if ( 'options' === $suffix || ( null !== $plan && $runner->count( $plan ) > 0 ) ) {
				if ( strlen( $old . $suffix ) > self::NAME_LIMIT ) {
					$job->warn( sprintf( /* translators: %s: a table name */ __( 'The table %s keeps the old address: its name is too long to copy it first.', 'siteferry' ), $table ) );
				} else {
					$to = Sql::identifier( $old . $suffix );
					Raw_Query::run( $wpdb, "DROP TABLE IF EXISTS $to" ); // Of a slice that was cut off.
					Raw_Query::run( $wpdb, "CREATE TABLE $to LIKE " . Sql::identifier( $table ) );
					Raw_Query::run( $wpdb, "INSERT INTO $to SELECT * FROM " . Sql::identifier( $table ) );
					$state['copied'][] = $suffix;
				}
			}
			++$state['index'];
			if ( $budget->exhausted() ) {
				break;
			}
		}
		$job->set_state( 'domain', $state );
		$job->set_progress( sprintf( /* translators: 1: a number, 2: a number */ __( 'Copying tables: %1$d of %2$d', 'siteferry' ), $state['index'], $count ), $state['index'], $count );
		return $state['index'] >= $count;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param Job $job The job.
	 */
	public function cleanup( Job $job ): void {
		global $wpdb;
		// Runs after Replace_Step's: what is left under these prefixes is not needed any more.
		$swap = $job->state( 'swap' );
		if ( empty( $swap['started'] ) || ! empty( $swap['tables_restored'] ) ) {
			Database_Step::drop_prefixed( $wpdb, (string) $job->option( 'old_prefix' ) );
			Database_Step::drop_prefixed( $wpdb, (string) $job->option( 'temp_prefix' ) );
		}
	}
}
