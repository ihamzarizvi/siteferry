<?php
/**
 * Finds what changed in the staging copy. Nothing on the live site is changed.
 *
 * @package SiteFerry
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

namespace SiteFerry\Staging;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text: they are returned as JSON (the admin page shows them with textContent), printed by WP-CLI or sent in plain-text emails, never echoed into HTML.

use SiteFerry\Archive\Io;
use SiteFerry\Export\Exclusions;
use SiteFerry\Export\Scanner;
use SiteFerry\Jobs\Job;
use SiteFerry\Jobs\Job_Exception;
use SiteFerry\Jobs\Slice_Budget;
use SiteFerry\Jobs\Step;
use SiteFerry\Paths;

defined( 'ABSPATH' ) || exit;

/**
 * The tables, then the files, a little per slice. The answer (state "push": the plan; result
 * "push": the report for people) is what the later steps of a push work from.
 */
final class Compare_Step implements Step {

	const STATE = 'push';

	/**
	 * {@inheritDoc}
	 *
	 * @param Job          $job    The job.
	 * @param Slice_Budget $budget Work limit.
	 * @throws Job_Exception If a push cannot go on (nothing has changed then).
	 */
	public function run( Job $job, Slice_Budget $budget ): bool {
		$record = (array) $job->option( 'staging' );
		Staging::check_target( $record );
		$state = $job->state( self::STATE );
		if ( array() === $state ) {
			$state = array(
				'phase'  => $job->option( 'database' ) ? 'tables' : 'scan',
				'tables' => null,
				'index'  => 0,
				'plan'   => array(),
				'report' => array(),
				'stop'   => array(),
				'notes'  => array(),
				'scan'   => array(),
				'items'  => array(),
				'found'  => array(),
			);
		}
		$push = 'staging-push' === $job->type();
		do {
			switch ( $state['phase'] ) {
				case 'tables':
					$this->tables( $job, $state );
					break;
				case 'scan':
					if ( ! $job->option( 'files' ) ) {
						$state['phase'] = 'done';
					} elseif ( $this->scan( $job, $state, $budget, $record ) ) {
						$state['phase'] = 'files';
						$state['index'] = 0;
					}
					break;
				case 'files':
					$this->files( $job, $state );
					break;
			}
			$job->set_state( self::STATE, $state );
		} while ( 'done' !== $state['phase'] && ! $budget->exhausted() );
		if ( 'done' !== $state['phase'] ) {
			return false;
		}
		if ( $push && array() !== $state['stop'] ) {
			throw new Job_Exception( implode( ' ', $state['stop'] ) . ' ' . __( 'Nothing on this site was changed.', 'siteferry' ), Job_Exception::STEP );
		}
		$rows = 0;
		foreach ( $state['report'] as $table ) {
			$rows += array_sum( $table['apply'] ) + array_sum( $table['conflict'] );
		}
		$result         = $job->result();
		$result['push'] = array(
			'tables' => $state['report'],
			'files'  => $state['found'],
			'stop'   => $state['stop'],
			'notes'  => $state['notes'],
			'empty'  => 0 === $rows && array() === $state['found'],
		);
		$job->set_result( $result );
		$job->log( 'info', sprintf( 'Compared: %d changed rows in %d tables, %d changed files or folders.', $rows, count( $state['report'] ), count( $state['found'] ) ) );
		if ( $push && $result['push']['empty'] ) {
			throw new Job_Exception( __( 'The staging copy has no changes to bring over. Nothing on this site was changed.', 'siteferry' ), Job_Exception::STEP );
		}
		if ( ! $push ) {
			Push::tables( $job )->end();
		}
		return true;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param Job $job The job.
	 */
	public function cleanup( Job $job ): void {
		$job->delete_file( 'push.list' );
		try {
			Push::tables( $job )->end();
		} catch ( \Throwable $e ) {
			return; // The copy is gone, and its helper tables with it.
		}
	}

	/**
	 * Compares the next table, or decides once all are compared.
	 *
	 * @param Job   $job   The job.
	 * @param array $state Progress.
	 */
	private function tables( Job $job, array &$state ): void {
		$tables = Push::tables( $job );
		if ( null === $state['tables'] ) {
			$here  = Push::version( Paths::wordpress() );
			$there = Push::version( (string) $job->option( 'staging' )['path'] );
			if ( $here !== $there ) {
				/* translators: 1: a version number, 2: a version number */
				$state['stop'][] = sprintf( __( 'The copy runs WordPress %1$s and this site %2$s. Update both to the same version first; until then only files can be brought over.', 'siteferry' ), $there, $here );
				$state['phase']  = 'scan';
				return;
			}
			$tables->begin();
			$state['tables'] = $tables->tables();
		}
		$count = count( $state['tables'] );
		if ( $state['index'] < $count ) {
			$suffix = (string) $state['tables'][ $state['index'] ];
			$job->set_progress( sprintf( /* translators: 1: a number, 2: a number */ __( 'Looking for changes: table %1$d of %2$d', 'siteferry' ), $state['index'] + 1, $count ), $state['index'], $count );
			$found = $tables->compare( $suffix, (int) $state['index'] );
			if ( 'stop' === $found['mode'] ) {
				$state['stop'][] = $found['note'];
			} elseif ( 'left' === $found['mode'] ) {
				$state['notes'][] = $found['note'];
			} elseif ( 'none' !== $found['mode'] ) {
				$state['plan'][ $suffix ] = $found;
			}
			++$state['index'];
			return;
		}
		$tables->decide( $state['plan'], false );
		if ( $tables->collisions() > 0 ) {
			$state['stop'][] = __( 'The live site has grown so much that new pages here and new entries there have the same numbers. The database cannot be brought over from this copy; make a new one.', 'siteferry' );
		}
		$state['report'] = $tables->report( $state['plan'] );
		$state['phase']  = 'scan';
	}

	/**
	 * Lists the copy's files.
	 *
	 * @param Job          $job    The job.
	 * @param array        $state  Progress.
	 * @param Slice_Budget $budget Work limit.
	 * @param array        $record Staging record.
	 */
	private function scan( Job $job, array &$state, Slice_Budget $budget, array $record ): bool {
		$exclusions = new Exclusions( array_merge( Exclusions::ALWAYS, Exclusions::BACKUP_PLUGIN_FOLDERS, Exclusions::CACHE_FOLDERS ) );
		$scanner    = new Scanner( $record['path'] . '/wp-content', $exclusions );
		$done       = $scanner->run(
			$state['scan'],
			$job->path( 'push.list' ),
			$budget,
			static function () {}
		);
		$job->set_progress( sprintf( /* translators: %s: a number */ __( 'Looking for changes: %s files', 'siteferry' ), number_format( (int) $state['scan']['files'] ) ) );
		if ( $done ) {
			$files          = Push::files( $job );
			$state['items'] = $files->changed( self::lines( Push::list_file( (string) $record['id'] ) ), self::lines( $job->path( 'push.list' ) ) );
			$wanted         = array_flip( $state['items'] );
			$were           = array();
			foreach ( self::lines( Push::list_file( (string) $record['id'] ) ) as $line ) {
				$entry = Scanner::parse_line( rtrim( $line, "\r\n" ) );
				$item  = null === $entry ? '' : $files->item( $entry['path'] );
				if ( '' !== $item && isset( $wanted[ $item ] ) ) {
					$were[ $item ][ $entry['path'] ] = $entry['size'] . ' ' . $entry['mtime'];
				}
			}
			$state['were'] = $were;
		}
		return $done;
	}

	/**
	 * Decides about the next changed item.
	 *
	 * @param Job   $job   The job.
	 * @param array $state Progress.
	 */
	private function files( Job $job, array &$state ): void {
		$count = count( $state['items'] );
		if ( $state['index'] >= $count ) {
			unset( $state['were'] );
			$state['phase'] = 'done';
			return;
		}
		$item  = (string) $state['items'][ $state['index'] ];
		$found = Push::files( $job )->decide( $item, isset( $state['were'][ $item ] ) ? $state['were'][ $item ] : array() );
		if ( null !== $found ) {
			$state['found'][] = $found;
		}
		++$state['index'];
		$job->set_progress( sprintf( /* translators: 1: a number, 2: a number */ __( 'Comparing files: %1$d of %2$d', 'siteferry' ), $state['index'], $count ), $state['index'], $count );
	}

	/**
	 * Lines of a file.
	 *
	 * @param string $file File.
	 */
	private static function lines( string $file ): \Generator {
		$in = Io::open_or_fail( $file, 'rb' );
		try {
			while ( false !== ( $line = fgets( $in ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fgets, Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
				yield $line;
			}
		} finally {
			fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
	}
}
