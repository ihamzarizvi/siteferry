<?php
/**
 * Copies the changed files of the staging copy into the job's folder, ready to be moved in.
 *
 * @package SiteFerry
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

namespace SiteFerry\Staging;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text: they are returned as JSON (the admin page shows them with textContent), printed by WP-CLI or sent in plain-text emails, never echoed into HTML.

use SiteFerry\Archive\Io;
use SiteFerry\Jobs\Job;
use SiteFerry\Jobs\Slice_Budget;
use SiteFerry\Jobs\Step;

defined( 'ABSPATH' ) || exit;

/**
 * File by file, so the live site changes only in the next step, by quick renames.
 */
final class Push_Files_Step implements Step {

	const FOLDER = 'push';

	/**
	 * {@inheritDoc}
	 *
	 * @param Job          $job    The job.
	 * @param Slice_Budget $budget Work limit.
	 */
	public function run( Job $job, Slice_Budget $budget ): bool {
		$record = (array) $job->option( 'staging' );
		Staging::check_target( $record );
		$state = $job->state( 'push_files' ) + array(
			'item'  => 0,
			'files' => 0,
			'last'  => '',
		);
		$items = self::chosen( $job );
		$files = Push::files( $job );
		$into  = $job->path( self::FOLDER );
		$count = count( $items );
		while ( $state['item'] < $count && ! $budget->exhausted() ) {
			$entry = $items[ $state['item'] ];
			if ( 'deleted' !== $entry['kind'] ) {
				foreach ( array_keys( Push_Files::files( $record['path'] . '/wp-content', $entry['item'] ) ) as $path ) {
					$path = (string) $path;
					if ( '' !== $state['last'] && strcmp( $path, $state['last'] ) <= 0 ) {
						continue;
					}
					$files->ready( $path, $into );
					$state['last'] = $path;
					++$state['files'];
					$budget->consume( (int) filesize( $into . '/' . $path ) );
					if ( $budget->exhausted() ) {
						$job->set_state( 'push_files', $state );
						return false; // The item goes on after this file.
					}
				}
			}
			$state['last'] = '';
			++$state['item'];
			$job->set_progress( sprintf( /* translators: 1: a number, 2: a number */ __( 'Copying changed files: %1$d of %2$d', 'siteferry' ), $state['item'], $count ), $state['item'], $count );
		}
		$job->set_state( 'push_files', $state );
		return $state['item'] >= $count;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param Job $job The job.
	 */
	public function cleanup( Job $job ): void {
		Io::remove_tree( $job->path( self::FOLDER ) );
	}

	/**
	 * The found items this push brings over.
	 *
	 * @param Job $job The job.
	 */
	public static function chosen( Job $job ): array {
		$wins = (bool) $job->option( 'copy_wins' );
		return array_values(
			array_filter(
				(array) ( $job->state( Compare_Step::STATE )['found'] ?? array() ),
				static function ( array $entry ) use ( $wins ): bool {
					return $wins || ! $entry['conflict'];
				}
			)
		);
	}
}
