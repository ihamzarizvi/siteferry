<?php
/**
 * Import step: remove the rollback copies after a successful import.
 *
 * @package SiteFerry
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

namespace SiteFerry\Import;

use SiteFerry\Jobs\Job;
use SiteFerry\Jobs\Slice_Budget;
use SiteFerry\Jobs\Step;

defined( 'ABSPATH' ) || exit;

/**
 * Records the result. What the restore replaced (its job's rollback folder and old tables) is kept
 * for "Undo this restore" (see Undo_Copy); the staging folder is removed after the restore reports
 * done, by WP-Cron, so a big site does not wait for thousands of files to be deleted.
 */
final class Finish_Step implements Step {

	/**
	 * {@inheritDoc}
	 *
	 * @param Job          $job    The job.
	 * @param Slice_Budget $budget Work limit (unused).
	 */
	public function run( Job $job, Slice_Budget $budget ): bool {
		$inspect = $job->state( 'inspect' );
		$replace = $job->state( 'replace' );
		$loaded  = (array) $job->state( 'database' )['tables'];
		$partial = Import::partial( $job );
		$job->set_result(
			array_merge(
				$job->result(),
				array(
					'imported' => array(
						'from'         => $inspect['source']['home'],
						'to'           => $inspect['target']['home'],
						'tables'       => count( $loaded ),
						'rows'         => $inspect['rows'],
						'files'        => $inspect['files'],
						'partial'      => $partial ? (string) $job->result()['inspection']['restores'] : '',
						'rows_changed' => isset( $replace['rows'] ) ? $replace['rows'] : 0,
						'warnings'     => $job->warning_count(),
						'seconds'      => time() - $job->created(),
					),
				)
			)
		);
		// "Undo this restore" moves back what this restore replaced (kept for a few days), or, once
		// that is gone, restores the safety backup made before it, when one was made.
		$result = $job->result();
		$undo   = null;
		if ( '' === (string) $job->option( 'new_site', '' ) ) {
			// (A new site of the network replaced nothing: an earlier restore's undo point stays.)
			$undo = array(
				'safety' => isset( $result['safety']['name'] ) ? (string) $result['safety']['name'] : '',
				'backup' => basename( (string) $job->option( 'archive' ) ),
				'time'   => time(),
				'from'   => $inspect['source']['home'],
				'to'     => $inspect['target']['home'],
			);
		}
		Undo_Copy::keep( $job, $undo );

		// A move that changed the address: the checklist looks for what still points to the old site.
		if ( '' === (string) $job->option( 'new_site', '' ) && ! $partial ) {
			\SiteFerry\Checklist::record_move( (array) $inspect['source'], (array) $inspect['target'] );
		}

		\SiteFerry\Review::count( 'restores' );
		$job->set_progress( __( 'Import complete', 'siteferry' ), 1, 1 );
		$job->log( 'info', 'Import complete; what it replaced is kept for undoing it.' );
		\SiteFerry\Hooks::action( 'siteferry_import_done', $job, $job->result()['imported'] );
		return true;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param Job $job The job.
	 */
	public function cleanup( Job $job ): void {
	}
}
