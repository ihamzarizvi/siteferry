<?php
/**
 * Reset step: a whole backup of the site before anything goes.
 *
 * @package SiteFerry
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

namespace SiteFerry\Reset;

use SiteFerry\Import\Safety_Step;
use SiteFerry\Jobs\Job;
use SiteFerry\Jobs\Job_Exception;
use SiteFerry\Jobs\Slice_Budget;
use SiteFerry\Jobs\Step;

defined( 'ABSPATH' ) || exit;

/**
 * Always made; the same nested export a restore's safety backup is. If the reset then fails and
 * the site is as it was, the backup is removed again.
 */
final class Backup_Step implements Step {

	const STEP = 'reset.backup';
	const TAG  = 'before-reset';

	/**
	 * {@inheritDoc}
	 *
	 * @param Job          $job    Reset job.
	 * @param Slice_Budget $budget Work limit.
	 * @throws Job_Exception If the backup fails (nothing on the site has changed then).
	 */
	public function run( Job $job, Slice_Budget $budget ): bool {
		return Safety_Step::make(
			$job,
			$budget,
			array(
				'title' => Reset::FRESH === $job->option( 'mode' ) ? __( 'Before resetting the site', 'siteferry' ) : __( 'Before cleaning up the site', 'siteferry' ),
				'tags'  => array( self::TAG ),
			),
			/* translators: %s: the reason, ending with a full stop */
			__( 'The backup could not be made: %s Nothing on this site has changed.', 'siteferry' )
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param Job $job Reset job.
	 */
	public function cleanup( Job $job ): void {
		( new Safety_Step() )->cleanup( $job );
	}
}
