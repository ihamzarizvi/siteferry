<?php
/**
 * The full backup made before the staging copy's changes come to the live site.
 *
 * @package SiteFerry
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

namespace SiteFerry\Staging;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text: they are returned as JSON (the admin page shows them with textContent), printed by WP-CLI or sent in plain-text emails, never echoed into HTML.

use SiteFerry\Import\Safety_Step;
use SiteFerry\Jobs\Job;
use SiteFerry\Jobs\Slice_Budget;
use SiteFerry\Jobs\Step;

defined( 'ABSPATH' ) || exit;

/**
 * Always made; removed again if the push fails and the site is as it was.
 */
final class Push_Backup_Step implements Step {

	const TAG = 'before-staging';

	/**
	 * {@inheritDoc}
	 *
	 * @param Job          $job    The job.
	 * @param Slice_Budget $budget Work limit.
	 */
	public function run( Job $job, Slice_Budget $budget ): bool {
		return Safety_Step::make(
			$job,
			$budget,
			array(
				'title' => __( 'Before the staging copy went live', 'siteferry' ),
				'tags'  => array( self::TAG ),
			),
			/* translators: %s: the reason, ending with a full stop */
			__( 'The backup could not be made: %s Nothing on this site has changed.', 'siteferry' )
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param Job $job The job.
	 */
	public function cleanup( Job $job ): void {
		( new Safety_Step() )->cleanup( $job );
	}
}
