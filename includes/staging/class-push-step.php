<?php
/**
 * Brings the readied changes of the staging copy to the live site.
 *
 * @package SiteFerry
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

namespace SiteFerry\Staging;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text: they are returned as JSON (the admin page shows them with textContent), printed by WP-CLI or sent in plain-text emails, never echoed into HTML.

use SiteFerry\Archive\Io;
use SiteFerry\Database\Raw_Query;
use SiteFerry\Database\Sql;
use SiteFerry\Import\Database_Step;
use SiteFerry\Import\Journal;
use SiteFerry\Import\Maintenance;
use SiteFerry\Import\Rollback;
use SiteFerry\Import\Swap_Step;
use SiteFerry\Import\Undo_Copy;
use SiteFerry\Jobs\Job;
use SiteFerry\Jobs\Job_Exception;
use SiteFerry\Jobs\Slice_Budget;
use SiteFerry\Jobs\Step;

defined( 'ABSPATH' ) || exit;

/**
 * Under maintenance mode, in one request, so nothing on the live site changes between looking and
 * writing:
 *
 * 1. looks at the live rows once more and decides (Push_Tables::decide());
 * 2. copies the tables that will change under the job's old prefix;
 * 3. moves the files in (journalled), then writes the rows.
 *
 * It records what it did as a restore's swap does (state "swap", the journal, the prefixes), so
 * Rollback undoes a failure and Undo_Copy a finished push.
 */
final class Push_Step implements Step {

	/**
	 * {@inheritDoc}
	 *
	 * @param Job          $job    The job.
	 * @param Slice_Budget $budget Work limit (unused: done in one go).
	 * @throws Job_Exception On any failure (the site is then put back as it was).
	 */
	public function run( Job $job, Slice_Budget $budget ): bool {
		global $wpdb;
		$swap = $job->state( 'swap' );
		if ( ! empty( $swap['done'] ) ) {
			return true;
		}
		$record = (array) $job->option( 'staging' );
		$site   = (array) $job->option( 'site' );
		$wins   = (bool) $job->option( 'copy_wins' );
		$old    = (string) $job->option( 'old_prefix' );
		$plan   = (array) $job->state( Compare_Step::STATE )['plan'];
		$items  = Push_Files_Step::chosen( $job );
		Staging::check_target( $record );
		Swap_Step::more_time();
		$tables = Push::tables( $job );
		$job->set_progress( __( 'Bringing the changes to the live site...', 'siteferry' ) );
		$job->save();
		Maintenance::enable();
		$touched = array();
		if ( $job->option( 'database' ) ) {
			$tables->decide( $plan, $wins );
			if ( $tables->collisions() > 0 ) {
				throw new Job_Exception( __( 'The live site has grown so much that new pages here and new entries there have the same numbers. The database cannot be brought over from this copy; make a new one.', 'siteferry' ) . ' ' . __( 'Nothing on this site was changed.', 'siteferry' ), Job_Exception::STEP );
			}
			$touched = $tables->touched( $plan );
			if ( isset( $touched['term_relationships'] ) ) {
				$touched['term_taxonomy'] = true; // Its counts are brought up to date in settle().
			}
			$tables->keep( $touched, $old );
		}
		$swap = array(
			'started' => true,
			'done'    => false,
			'tables'  => $touched,
			'aside'   => array(),
		);
		$job->set_state( 'swap', $swap );
		$job->save();
		$tables->place( $touched, $plan );

		if ( array() !== $items ) {
			$rollback = $job->path( 'rollback' );
			if ( ! is_dir( $rollback ) && ! wp_mkdir_p( $rollback ) ) {
				throw new Job_Exception( __( 'Cannot create the rollback folder.', 'siteferry' ), Job_Exception::STEP );
			}
			Push::files( $job )->apply( $items, $job->path( Push_Files_Step::FOLDER ), $rollback, new Journal( $job->path( Swap_Step::JOURNAL ) ) );
		}
		$rows = $tables->apply( array_intersect_key( $plan, $touched ), $wins );
		$this->settle( $wpdb, $job, (string) $site['prefix'], $old, $touched );
		if ( defined( 'SITEFERRY_TEST_FAIL_AFTER_SWAP' ) && SITEFERRY_TEST_FAIL_AFTER_SWAP ) {
			throw new Job_Exception( __( 'Simulated failure after the swap (test).', 'siteferry' ), Job_Exception::STEP );
		}
		if ( array() !== $touched ) {
			$tables->remember();
		}
		$tables->end();
		Maintenance::disable();
		$swap['done'] = true;
		$job->set_state( 'swap', $swap );
		Io::remove_tree( $job->path( Push_Files_Step::FOLDER ) );
		$job->delete_file( 'push.list' );

		$result           = $job->result();
		$result['pushed'] = array(
			'rows'  => $rows,
			'files' => count( $items ),
		);
		$job->set_result( $result );
		$home = untrailingslashit( (string) $site['home'] );
		Undo_Copy::keep(
			$job,
			array(
				'kind'   => 'push',
				'safety' => isset( $result['safety']['name'] ) ? (string) $result['safety']['name'] : '',
				'backup' => '',
				'time'   => time(),
				'from'   => $home,
				'to'     => $home,
			)
		);
		$job->log( 'info', sprintf( 'Staging copy brought to the live site: %d rows in %d tables, %d files or folders.', $rows, count( $touched ), count( $items ) ) );
		$job->set_progress( __( 'The changes are live', 'siteferry' ), 1, 1 );
		return true;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param Job $job The job.
	 */
	public function cleanup( Job $job ): void {
		global $wpdb;
		$swap = $job->state( 'swap' );
		if ( empty( $swap['done'] ) ) {
			Rollback::run( $job );
			$swap = $job->state( 'swap' );
			if ( empty( $swap['started'] ) || ! empty( $swap['tables_restored'] ) ) {
				Database_Step::drop_prefixed( $wpdb, (string) $job->option( 'old_prefix' ) );
			}
			Database_Step::drop_prefixed( $wpdb, (string) $job->option( 'temp_prefix' ) );
			Maintenance::disable();
		}
	}

	/**
	 * After writing: SiteFerry stays active, numbers of posts per category are counted again, and
	 * caches are emptied.
	 *
	 * @param \wpdb              $db      Connection.
	 * @param Job                $job     The job.
	 * @param string             $live    Live prefix.
	 * @param string             $old     Prefix of the tables as they were.
	 * @param array<string,bool> $touched Changed tables.
	 */
	private function settle( $db, Job $job, string $live, string $old, array $touched ): void {
		$options = Sql::identifier( $live . 'options' );
		if ( isset( $touched['options'] ) ) {
			Swap_Step::keep_own_settings( $db, $live, $live, (string) $job->option( 'own_plugin' ) );
			$home = Raw_Query::column( $db, "SELECT option_value FROM $options WHERE option_name = 'home'" );
			if ( untrailingslashit( (string) ( $home[0] ?? '' ) ) !== untrailingslashit( (string) $job->option( 'site' )['home'] ) ) {
				throw new Job_Exception( __( 'The site address is not the expected one any more; putting the site back.', 'siteferry' ), Job_Exception::STEP );
			}
		}
		Raw_Query::run( $db, "DELETE FROM $options WHERE option_name = 'rewrite_rules'" );
		wp_cache_flush();
		if ( isset( $touched['term_relationships'] ) ) {
			$now  = Sql::identifier( $live . 'term_relationships' );
			$was  = Sql::identifier( $old . 'term_relationships' );
			$rows = Raw_Query::rows( $db, 'SELECT DISTINCT t.taxonomy, t.term_taxonomy_id FROM ' . Sql::identifier( $live . 'term_taxonomy' ) . " t JOIN (SELECT term_taxonomy_id, object_id, 1 AS n FROM $now UNION ALL SELECT term_taxonomy_id, object_id, -1 FROM $was) r ON r.term_taxonomy_id = t.term_taxonomy_id GROUP BY t.taxonomy, t.term_taxonomy_id, r.object_id HAVING SUM(r.n) <> 0" );
			$by   = array();
			foreach ( $rows as $row ) {
				$by[ (string) $row[0] ][] = (int) $row[1];
			}
			foreach ( $by as $taxonomy => $terms ) {
				if ( taxonomy_exists( $taxonomy ) ) {
					wp_update_term_count_now( $terms, $taxonomy );
				}
			}
		}
		if ( function_exists( 'opcache_reset' ) ) {
			Io::quiet( 'opcache_reset' );
		}
		wp_cache_flush();
	}
}
