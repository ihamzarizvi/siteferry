<?php
/**
 * Undoing an interrupted swap.
 *
 * @package SiteFerry
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

namespace SiteFerry\Import;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text: they are returned as JSON (the admin page shows them with textContent), printed by WP-CLI or sent in plain-text emails, never echoed into HTML.

use SiteFerry\Archive\Io;
use SiteFerry\Database\Raw_Query;
use SiteFerry\Database\Sql;
use SiteFerry\Jobs\Job;
use SiteFerry\Jobs\Job_Exception;

defined( 'ABSPATH' ) || exit;

/**
 * Puts the site back the way it was before Swap_Step started.
 *
 * File moves are reversed newest first from the journal, each tried again for a while (on
 * Windows a program that has a file open blocks moving its folder). Tables are swapped back with
 * one RENAME TABLE: the imported tables return to the temporary prefix (Database_Step's cleanup
 * then drops them) and the rollback copies get their names back. RENAME TABLE is atomic, so if
 * any temporary table still exists the forward swap never happened and the tables are left alone.
 * If something cannot be restored, the rollback folder is kept, the job says what is not back and
 * where this site's own copy is, and retry() can try again later.
 */
final class Rollback {

	/** Seconds to keep trying to move one item back. */
	const PATIENCE = 15.0;

	/** Seconds one rollback may spend in all waiting for programs that keep files open. */
	const PATIENCE_TOTAL = 90.0;

	/**
	 * Runs the rollback if the swap started but did not finish.
	 *
	 * @param Job $job The job.
	 */
	public static function run( Job $job ): void {
		global $wpdb;

		$state = $job->state( 'swap' );
		if ( empty( $state['started'] ) || ! empty( $state['done'] ) ) {
			return;
		}
		Swap_Step::more_time();
		$job->log( 'warning', 'Rolling back: restoring the previous files and tables.' );
		$errors = array();

		try {
			Maintenance::enable();
		} catch ( \Throwable $e ) {
			$errors[] = $e->getMessage();
		}

		$errors = array_merge( $errors, self::files( $job ) );

		$tables = true;
		if ( empty( $state['tables_restored'] ) ) {
			try {
				self::restore_tables( $wpdb, $job, $state );
				$state['tables_restored'] = true;
				$job->set_state( 'swap', $state );
			} catch ( \Throwable $e ) {
				$errors[] = $e->getMessage();
				$tables   = false;
			}
		}

		wp_cache_flush();
		Maintenance::disable();
		self::report( $job, $errors, $tables );
	}

	/**
	 * Moves back what the swap set aside before anything else changed, so it can wait for a
	 * program that has a folder open while the site stays as it was.
	 *
	 * @param Job $job The job.
	 * @throws Job_Exception If something cannot go back (the runner's rollback then tries again).
	 */
	public static function put_back( Job $job ): void {
		$errors = self::files( $job );
		if ( array() !== $errors ) {
			throw new Job_Exception( implode( ' ', $errors ), Job_Exception::STEP );
		}
		$job->delete_file( Swap_Step::JOURNAL );
		Io::remove_tree( $job->path( 'rollback' ) );
	}

	/**
	 * Tries again to put back what a failed restore's rollback could not, such as a folder a
	 * program kept open. Files only; the tables were put back by the rollback (if they were not,
	 * that is reported again).
	 *
	 * @param Job $job The job.
	 * @throws Job_Exception If there is nothing to put back, or another request is at it.
	 */
	public static function retry( Job $job ): void {
		global $wpdb;

		$result = $job->result();
		if ( ! in_array( $job->type(), array( 'import', 'reset', 'staging-push' ), true ) || Job::STATUS_FAILED !== $job->status() || empty( $result['rollback_errors'] ) || ! is_file( $job->path( Swap_Step::JOURNAL ) ) ) {
			throw new Job_Exception( __( 'This restore has nothing left to put back.', 'siteferry' ), Job_Exception::STEP );
		}
		if ( ! $job->lock() ) {
			throw new Job_Exception( __( 'This job is running right now; try again in a moment.', 'siteferry' ), Job_Exception::BUSY );
		}
		try {
			Swap_Step::more_time();
			$job->log( 'info', 'Trying again to put back the previous files.' );
			Maintenance::enable();
			$errors = self::files( $job );
			wp_cache_flush();
			Maintenance::disable();
			self::report( $job, $errors, self::tables_back( $wpdb, $job ) );
		} finally {
			$job->save();
			$job->unlock();
		}
	}

	/**
	 * Reverses the journalled moves, newest first: the backup's items leave (back to staging, or
	 * into the rollback folder once staging is gone) and this site's own items come back. Moves
	 * that were reversed already are skipped, so this can run again.
	 *
	 * @param Job $job The job.
	 * @return string[] Problems.
	 */
	private static function files( Job $job ): array {
		$moves = Journal::read( $job->path( Swap_Step::JOURNAL ) );
		$own   = array(); // Live path => where this site's own item was moved aside.
		foreach ( $moves as $move ) {
			if ( 'backup' === $move[0] ) {
				$own[ $move[1] ] = $move[2];
			}
		}
		$until  = microtime( true ) + self::PATIENCE_TOTAL;
		$errors = array();
		foreach ( array_reverse( $moves ) as $move ) {
			list( $type, $from, $to ) = $move;
			$patience                 = max( 0.0, min( self::PATIENCE, $until - microtime( true ) ) );
			try {
				if ( 'install' === $type ) {
					// The backup's item leaves, unless this site's own one is back in its place already.
					$back = isset( $own[ $to ] ) && ! self::exists( $own[ $to ] );
					if ( self::exists( $to ) && ! $back ) {
						Swap_Step::rename( $to, self::away( $job, $from ), $patience );
					}
				} elseif ( self::exists( $to ) ) {
					if ( self::exists( $from ) && 'reset' === $job->type() ) {
						// WordPress made it again meanwhile, such as this month's uploads folder.
						Swap_Step::rename( $from, $job->path( 'rollback' ) . '/again-' . md5( $from ), $patience );
					}
					if ( self::exists( $from ) ) {
						/* translators: 1: a folder path, 2: a folder path */
						throw new Job_Exception( sprintf( __( 'Cannot put %1$s back: something else is in its place. This site\'s own copy is in %2$s.', 'siteferry' ), $from, $to ), Job_Exception::STEP );
					}
					Swap_Step::rename( $to, $from, $patience );
				}
			} catch ( \Throwable $e ) {
				$errors[] = $e->getMessage();
			}
		}
		return $errors;
	}

	/**
	 * Where an item from the backup goes when it leaves: back into the staging folder, or, once
	 * that is gone, into the rollback folder (removed with it).
	 *
	 * @param Job    $job  The job.
	 * @param string $from Its path in the staging folder.
	 */
	private static function away( Job $job, string $from ): string {
		if ( is_dir( dirname( $from ) ) && ! self::exists( $from ) ) {
			return $from;
		}
		$folder = $job->path( 'rollback' );
		if ( ! is_dir( $folder ) ) {
			wp_mkdir_p( $folder );
		}
		return $folder . '/removed-' . substr( md5( $from ), 0, 8 ) . '-' . basename( $from );
	}

	/**
	 * What is not back as it was: live items whose own copy is still aside, and items from the
	 * backup still in place where this site had nothing.
	 *
	 * @param Job $job The job.
	 * @return array<int,array{path:string,kept:string}> The item as people know it, and where this
	 *         site's own copy is ('' when it had none).
	 */
	private static function left( Job $job ): array {
		$moves = Journal::read( $job->path( Swap_Step::JOURNAL ) );
		$site  = (array) $job->option( 'site' );
		$own   = array();
		foreach ( $moves as $move ) {
			if ( 'backup' === $move[0] ) {
				$own[ $move[1] ] = $move[2];
			}
		}
		$left = array();
		foreach ( $own as $live => $aside ) {
			if ( self::exists( $aside ) ) {
				$left[] = array(
					'path' => Swap_Step::shown( $live, $site ),
					'kept' => $aside,
				);
			}
		}
		foreach ( $moves as $move ) {
			if ( 'install' === $move[0] && ! isset( $own[ $move[2] ] ) && self::exists( $move[2] ) ) {
				$left[] = array(
					'path' => Swap_Step::shown( $move[2], $site ),
					'kept' => '',
				);
			}
		}
		return $left;
	}

	/**
	 * Records how the rollback went: complete (the rollback folder goes), or what is not back.
	 *
	 * @param Job      $job    The job.
	 * @param string[] $errors Problems.
	 * @param bool     $tables Whether the tables are as they were.
	 */
	private static function report( Job $job, array $errors, bool $tables ): void {
		$left   = self::left( $job );
		$result = $job->result();
		if ( array() === $errors && array() === $left && $tables ) {
			Io::remove_tree( $job->path( 'rollback' ) );
			unset( $result['rollback_errors'], $result['rollback_left'] );
			$job->set_result( $result );
			$job->log( 'info', 'Rollback complete: the site is as it was before the import.' );
			return;
		}
		$job->log( 'error', 'Rollback incomplete. Replaced items are kept in ' . $job->path( 'rollback' ) . '. Problems: ' . implode( ' | ', $errors ) );
		$result['rollback_errors'] = array() !== $errors ? $errors : array( __( 'Some items are not back as they were.', 'siteferry' ) );
		$result['rollback_left']   = $left;
		$job->set_result( $result );
	}

	/**
	 * Whether the tables are as they were: put back by the rollback, or none of this site's tables
	 * is still set aside under the job's old prefix.
	 *
	 * @param \wpdb $db  Connection.
	 * @param Job   $job The job.
	 */
	private static function tables_back( $db, Job $job ): bool {
		$state = $job->state( 'swap' );
		if ( ! empty( $state['tables_restored'] ) || ( empty( $state['tables'] ) && empty( $state['aside'] ) ) ) {
			return true;
		}
		$old = (string) $job->option( 'old_prefix' );
		return '' !== $old && array() === Raw_Query::column( $db, 'SHOW TABLES LIKE ' . Raw_Query::quote( $db, addcslashes( $old, '_%\\' ) . '%' ) );
	}

	/**
	 * Whether a path exists (a link counts, even a broken one).
	 *
	 * @param string $path Path.
	 */
	private static function exists( string $path ): bool {
		return file_exists( $path ) || is_link( $path );
	}

	/**
	 * Swaps the tables back.
	 *
	 * @param \wpdb $db    Connection.
	 * @param Job   $job   The job.
	 * @param array $state Swap state: tables = suffix => whether a live table was moved aside.
	 */
	private static function restore_tables( $db, Job $job, array $state ): void {
		if ( empty( $state['tables'] ) && empty( $state['aside'] ) ) {
			return;
		}
		$temp = (string) $job->option( 'temp_prefix' );
		$old  = (string) $job->option( 'old_prefix' );
		$live = (string) $job->option( 'site' )['prefix'];

		$remaining = Raw_Query::column( $db, 'SHOW TABLES LIKE ' . Raw_Query::quote( $db, addcslashes( $temp, '_%\\' ) . '%' ) );
		if ( array() !== $remaining ) {
			return; // The forward RENAME never ran.
		}
		$renames = array();
		foreach ( $state['tables'] as $suffix => $had_live ) {
			$renames[] = Sql::identifier( $live . $suffix ) . ' TO ' . Sql::identifier( $temp . $suffix );
			if ( $had_live ) {
				$renames[] = Sql::identifier( $old . $suffix ) . ' TO ' . Sql::identifier( $live . $suffix );
			}
		}
		foreach ( isset( $state['aside'] ) ? (array) $state['aside'] : array() as $suffix ) {
			$renames[] = Sql::identifier( $old . $suffix ) . ' TO ' . Sql::identifier( $live . $suffix );
		}
		Raw_Query::run( $db, 'RENAME TABLE ' . implode( ', ', $renames ) );
		$job->log( 'info', sprintf( 'Tables restored (%d).', count( $state['tables'] ) ) );
	}
}
