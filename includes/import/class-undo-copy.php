<?php
/**
 * The site as it was before the last restore, kept on this server for "Undo this restore", and
 * the removal of what a restore leaves behind, after it is done.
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
use SiteFerry\Security\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * A restore moves this site's replaced files into its job's rollback folder and its replaced
 * tables to the job's old prefix. Instead of deleting them at the end, the last restore keeps
 * them for KEEP_DAYS days: "Undo this restore" moves them back (seconds, where restoring a
 * packed safety backup takes as long as a restore). They go when the restore is kept, when the
 * next restore finishes, or when the days are up.
 *
 * Removing them, and the staging folder, takes a while for a big site (deleting thousands of
 * files), so it is done after the restore reports done: queued and worked off by WP-Cron in
 * slices of a few seconds.
 */
final class Undo_Copy {

	/** Days the site as it was before the last restore is kept. */
	const KEEP_DAYS = 7;

	/** WP-Cron event that works off the queue. */
	const HOOK = 'siteferry_cleanup';

	/** Option: what is left to remove (path, prefix). */
	const QUEUE = 'siteferry_cleanup_queue';

	/** Seconds one cleanup slice may take. */
	const SLICE = 15.0;

	/**
	 * Hooks the cleanup event.
	 */
	public static function register(): void {
		add_action( self::HOOK, array( self::class, 'work' ) );
	}

	/**
	 * Whether a finished restore's kept copy can still undo it: its job, with its journal or
	 * old tables, is here and nothing undid it yet.
	 *
	 * @param string $id Job id.
	 */
	public static function usable( string $id ): bool {
		$job = self::job( $id );
		if ( null === $job || Job::STATUS_DONE !== $job->status() || ! empty( $job->result()['undone'] ) ) {
			return false;
		}
		$state = $job->state( 'swap' );
		return ! empty( $state['done'] ) && ( is_file( $job->path( Swap_Step::JOURNAL ) ) || ! empty( $state['tables'] ) || ! empty( $state['aside'] ) );
	}

	/**
	 * When a kept copy goes by itself (Unix time).
	 *
	 * @param array $undo The undo point.
	 */
	public static function expires( array $undo ): int {
		return (int) $undo['time'] + self::KEEP_DAYS * DAY_IN_SECONDS;
	}

	/**
	 * Called when a restore finishes: what it replaced is kept for undoing (when it replaced
	 * anything); the staging folder, and the copy an earlier restore kept, are removed after.
	 *
	 * @param Job        $job    The finished import.
	 * @param array      $undo   Undo point to record (backup, time, from, to, safety), or null when the
	 *                           restore replaced nothing (a new site of a network).
	 */
	public static function keep( Job $job, ?array $undo ): void {
		self::queue( Extract_Step::staging( $job ) );
		$job->delete_file( 'extracted.sha256' );
		if ( null === $undo ) {
			self::discard( $job );
			return;
		}
		$earlier = get_option( Import::UNDO_OPTION );
		if ( is_array( $earlier ) && ! empty( $earlier['job'] ) && $earlier['job'] !== $job->id() ) {
			$old = self::job( (string) $earlier['job'] );
			if ( null !== $old ) {
				self::discard( $old );
			}
		}
		update_option( Import::UNDO_OPTION, array( 'job' => $job->id() ) + $undo, false );
		self::schedule( self::expires( $undo ) + 60 );
	}

	/**
	 * Forgets the undo point; its kept copy is removed after.
	 */
	public static function dismiss(): void {
		$undo = get_option( Import::UNDO_OPTION );
		delete_option( Import::UNDO_OPTION );
		if ( is_array( $undo ) && ! empty( $undo['job'] ) ) {
			$job = self::job( (string) $undo['job'] );
			if ( null !== $job ) {
				self::discard( $job );
			}
		}
	}

	/**
	 * Drops the undo point once its days are up (its copy is removed after).
	 */
	public static function expire(): void {
		$undo = get_option( Import::UNDO_OPTION );
		if ( is_array( $undo ) && ! empty( $undo['job'] ) && time() >= self::expires( $undo ) ) {
			$safety = isset( $undo['safety'] ) ? (string) $undo['safety'] : '';
			$job    = self::job( (string) $undo['job'] );
			if ( null !== $job ) {
				self::discard( $job );
			}
			if ( '' === $safety ) {
				delete_option( Import::UNDO_OPTION );
			} else {
				// A safety backup was made too: it still undoes the restore, by restoring it.
				unset( $undo['job'] );
				update_option( Import::UNDO_OPTION, $undo, false );
			}
		}
	}

	/**
	 * Queues a restore's rollback copies (folder, journal, old tables) for removal.
	 *
	 * @param Job $job The import.
	 */
	public static function discard( Job $job ): void {
		self::queue( $job->path( 'rollback' ), (string) $job->option( 'old_prefix', '' ) );
		$job->delete_file( Swap_Step::JOURNAL );
		$job->log( 'info', 'The site as it was before this restore is no longer kept; it is being removed.' );
		$job->save();
	}

	/**
	 * Puts the site back as it was before the last restore, from the kept copy: the restore's
	 * files leave and this site's own come back, then the tables are swapped back. If a file of
	 * the restore cannot leave (a program keeps it open), nothing is changed.
	 *
	 * @return array{left:string[]} Items that could not come back (normally none).
	 * @throws Job_Exception If there is nothing to undo with, or a file is in use.
	 */
	public static function undo(): array {
		global $wpdb;

		$undo = get_option( Import::UNDO_OPTION );
		$id   = is_array( $undo ) && ! empty( $undo['job'] ) ? (string) $undo['job'] : '';
		if ( '' === $id || ! self::usable( $id ) ) {
			throw new Job_Exception( __( 'The site as it was before the last restore is no longer kept on this server.', 'siteferry' ), Job_Exception::STEP );
		}
		$job = self::job( $id );
		if ( null === $job || null !== Job::active( Storage::jobs_dir() ) ) {
			throw new Job_Exception( __( 'Another job is running; try again when it is done.', 'siteferry' ), Job_Exception::BUSY );
		}
		if ( ! $job->lock() ) {
			throw new Job_Exception( __( 'This job is running right now; try again in a moment.', 'siteferry' ), Job_Exception::BUSY );
		}
		try {
			$state = $job->state( 'swap' );
			$site  = (array) $job->option( 'site' );
			$temp  = (string) $job->option( 'temp_prefix' );
			$old   = (string) $job->option( 'old_prefix' );
			$live  = (string) $site['prefix'];
			$names = array_keys( (array) ( isset( $state['tables'] ) ? $state['tables'] : array() ) );

			// The tables this site had must all still be there under the old prefix.
			$kept = array_flip( Raw_Query::column( $wpdb, 'SHOW TABLES LIKE ' . Raw_Query::quote( $wpdb, addcslashes( $old, '_%\\' ) . '%' ) ) );
			foreach ( (array) ( isset( $state['tables'] ) ? $state['tables'] : array() ) as $suffix => $had ) {
				if ( $had && ! isset( $kept[ $old . $suffix ] ) ) {
					throw new Job_Exception( __( 'The tables of the site as it was before the last restore are no longer complete, so it cannot be put back.', 'siteferry' ), Job_Exception::STEP );
				}
			}

			Swap_Step::more_time();
			$job->log( 'info', 'Undoing this restore: putting back the site as it was before.' );
			Maintenance::enable();

			// 1. The restore's files leave; if one cannot, those that left come back and nothing changes.
			$moves    = Journal::read( $job->path( Swap_Step::JOURNAL ) );
			$rollback = $job->path( 'rollback' );
			if ( array() !== $moves && ! is_dir( $rollback ) ) {
				wp_mkdir_p( $rollback );
			}
			// So does what took the place of an item set aside, such as this month's uploads folder
			// that WordPress made again (what changed since is lost, as the page says).
			$leave = array();
			$put   = array();
			foreach ( $moves as $move ) {
				if ( 'install' === $move[0] ) {
					$leave[]         = $move;
					$put[ $move[2] ] = true;
				}
			}
			foreach ( $moves as $move ) {
				if ( 'backup' === $move[0] && ! isset( $put[ $move[1] ] ) && self::exists( $move[2] ) ) {
					$leave[] = array( 'install', '', $move[1] );
				}
			}
			$gone = array();
			foreach ( array_reverse( $leave ) as $move ) {
				if ( ! self::exists( $move[2] ) ) {
					continue;
				}
				$away = $rollback . '/removed-' . substr( md5( $move[2] ), 0, 8 ) . '-' . basename( $move[2] );
				try {
					Swap_Step::rename( $move[2], $away, Rollback::PATIENCE );
				} catch ( Job_Exception $e ) {
					foreach ( array_reverse( $gone ) as $back ) {
						Io::quiet(
							static function () use ( $back ) {
								return rename( $back[1], $back[0] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
							}
						);
					}
					Maintenance::disable();
					$job->log( 'warning', 'Undo stopped, nothing changed: ' . $e->getMessage() );
					throw new Job_Exception( sprintf( /* translators: %s: a file or folder, such as wp-content/themes/mytheme */ __( '%s is in use by another program (an editor, File Explorer or a backup tool), so nothing was changed. Close it and try again.', 'siteferry' ), Swap_Step::shown( $move[2], $site ) ), Job_Exception::STEP );
				}
				$gone[] = array( $move[2], $away );
			}

			// 2. This site's own files come back.
			$left = array();
			foreach ( array_reverse( $moves ) as $move ) {
				if ( 'backup' !== $move[0] || ! self::exists( $move[2] ) ) {
					continue;
				}
				try {
					if ( self::exists( $move[1] ) ) {
						throw new Job_Exception( 'Something else is in its place.', Job_Exception::STEP );
					}
					if ( ! is_dir( dirname( $move[1] ) ) ) {
						wp_mkdir_p( dirname( $move[1] ) );
					}
					Swap_Step::rename( $move[2], $move[1], Rollback::PATIENCE );
				} catch ( Job_Exception $e ) {
					$left[] = sprintf( /* translators: 1: a file or folder, 2: where its copy is */ __( '%1$s (its copy is in %2$s)', 'siteferry' ), Swap_Step::shown( $move[1], $site ), $move[2] );
				}
			}

			// 3. Tables: SiteFerry's settings stay as they are now; the restore's tables go.
			$renames = array();
			if ( isset( $kept[ $old . 'options' ] ) && in_array( 'options', $names, true ) ) {
				Swap_Step::keep_own_settings( $wpdb, $old, $live, (string) $job->option( 'own_plugin' ) );
			}
			if ( isset( $kept[ $old . 'sitemeta' ] ) ) {
				Swap_Step::keep_network_activation( $wpdb, $old, array( $old . 'sitemeta' ), (bool) $job->option( 'own_network', false ) );
			}
			Database_Step::drop_prefixed( $wpdb, $temp );
			foreach ( (array) ( isset( $state['tables'] ) ? $state['tables'] : array() ) as $suffix => $had ) {
				$renames[] = Sql::identifier( $live . $suffix ) . ' TO ' . Sql::identifier( $temp . $suffix );
				if ( $had ) {
					$renames[] = Sql::identifier( $old . $suffix ) . ' TO ' . Sql::identifier( $live . $suffix );
				}
			}
			foreach ( isset( $state['aside'] ) ? (array) $state['aside'] : array() as $suffix ) {
				$renames[] = Sql::identifier( $old . $suffix ) . ' TO ' . Sql::identifier( $live . $suffix );
			}
			if ( array() !== $renames ) {
				Raw_Query::run( $wpdb, 'RENAME TABLE ' . implode( ', ', $renames ) );
			}
			Raw_Query::run( $wpdb, 'DELETE FROM ' . Sql::identifier( $live . 'options' ) . ' WHERE option_name IN (' . Raw_Query::quote( $wpdb, 'rewrite_rules' ) . ', ' . Raw_Query::quote( $wpdb, Import::UNDO_OPTION ) . ')' );
			wp_cache_flush();
			if ( function_exists( 'opcache_reset' ) ) {
				Io::quiet( 'opcache_reset' );
			}
			Maintenance::disable();
			wp_cache_delete( 'alloptions', 'options' );
			delete_option( Import::UNDO_OPTION );

			if ( 'domain' === $job->type() ) {
				\SiteFerry\Checklist::forget_move();
			}
			$result           = $job->result();
			$result['undone'] = time();
			$job->set_result( $result );
			if ( array() === $left ) {
				self::queue( $rollback, '' );
				self::queue( '', $temp );
				$job->delete_file( Swap_Step::JOURNAL );
				$job->log( 'info', sprintf( 'Restore undone: %d tables and the files are as they were before it.', count( $names ) ) );
			} else {
				self::queue( '', $temp );
				$job->log( 'error', 'Restore undone, but these did not come back: ' . implode( '; ', $left ) );
			}
			return array( 'left' => $left );
		} finally {
			Maintenance::disable();
			$job->save();
			$job->unlock();
		}
	}

	/**
	 * Adds a folder (inside SiteFerry's job folder) and/or an import table prefix to the queue
	 * of things to remove, and asks WP-Cron to start.
	 *
	 * @param string $path   Folder or file, or ''.
	 * @param string $prefix Import table prefix ("sft"/"sfo" + 6 hex + "_"), or ''.
	 */
	public static function queue( string $path, string $prefix = '' ): void {
		$path  = str_replace( '\\', '/', $path );
		$queue = self::queued();
		if ( '' !== $path && self::inside_jobs( $path ) && ( file_exists( $path ) || is_link( $path ) ) ) {
			$queue[] = array(
				'path'   => $path,
				'prefix' => '',
			);
		}
		if ( preg_match( '/^sf[to][a-f0-9]{6}_$/', $prefix ) ) {
			$queue[] = array(
				'path'   => '',
				'prefix' => $prefix,
			);
		}
		update_option( self::QUEUE, array_values( array_unique( $queue, SORT_REGULAR ) ), false );
		if ( array() !== $queue ) {
			self::schedule( time() );
		}
	}

	/**
	 * Removes queued items for up to $seconds, then asks WP-Cron for another slice if any is
	 * left; also drops an undo point whose days are up.
	 *
	 * @param float $seconds Time budget.
	 * @return bool Whether the queue is empty.
	 */
	public static function work( float $seconds = self::SLICE ): bool {
		global $wpdb;

		self::expire();
		$until = microtime( true ) + max( 0.0, $seconds );
		$queue = self::queued();
		while ( array() !== $queue ) { // At least one step per slice, however short.
			$item = $queue[0];
			try {
				if ( '' !== $item['prefix'] ) {
					Database_Step::drop_prefixed( $wpdb, $item['prefix'] );
				}
				$done = '' === $item['path'] || ! self::inside_jobs( $item['path'] ) || self::remove( $item['path'], $until );
			} catch ( \Throwable $e ) {
				$done = true; // Never block the queue on one item.
			}
			if ( ! $done ) {
				break;
			}
			array_shift( $queue );
			update_option( self::QUEUE, $queue, false );
			if ( microtime( true ) >= $until ) {
				break;
			}
		}
		if ( array() === $queue ) {
			delete_option( self::QUEUE );
			return true;
		}
		self::schedule( time() );
		return false;
	}

	/**
	 * The queue.
	 *
	 * @return array<int,array{path:string,prefix:string}>
	 */
	public static function queued(): array {
		$queue = get_option( self::QUEUE, array() );
		$clean = array();
		foreach ( is_array( $queue ) ? $queue : array() as $item ) {
			if ( is_array( $item ) && isset( $item['path'], $item['prefix'] ) ) {
				$clean[] = array(
					'path'   => (string) $item['path'],
					'prefix' => (string) $item['prefix'],
				);
			}
		}
		return $clean;
	}

	/**
	 * Removes a tree until the time is up.
	 *
	 * @param string $path  File or folder.
	 * @param float  $until microtime() to stop at.
	 * @return bool Whether it is gone.
	 */
	private static function remove( string $path, float $until ): bool {
		if ( ! file_exists( $path ) && ! is_link( $path ) ) {
			return true;
		}
		if ( is_link( $path ) || ! is_dir( $path ) || Io::is_link_or_junction( $path ) ) {
			return Io::remove_tree( $path );
		}
		$names = Io::quiet(
			static function () use ( $path ) {
				return scandir( $path );
			}
		);
		foreach ( false === $names ? array() : $names as $name ) {
			if ( '.' === $name || '..' === $name ) {
				continue;
			}
			// Something goes in every slice, however short.
			if ( ! self::remove( $path . '/' . $name, $until ) || microtime( true ) >= $until ) {
				return false;
			}
		}
		return Io::remove_tree( $path );
	}

	/**
	 * Plans a cleanup slice if something is queued, or a kept copy is due to go, and none is
	 * planned. A safety net, run when SiteFerry's page loads: WP-Cron keeps its plan in the
	 * options table, which a restore or an undo swaps, so a planned slice can get lost.
	 */
	public static function ensure(): void {
		$undo = get_option( Import::UNDO_OPTION );
		if ( array() !== self::queued() ) {
			self::schedule( time() );
		} elseif ( is_array( $undo ) && ! empty( $undo['job'] ) && isset( $undo['time'] ) ) {
			self::schedule( self::expires( $undo ) + 60 );
		}
	}

	/**
	 * Plans a cleanup slice (once).
	 *
	 * @param int $when Unix time.
	 */
	private static function schedule( int $when ): void {
		$next = wp_next_scheduled( self::HOOK );
		if ( false === $next || $next > $when ) {
			if ( false !== $next ) {
				wp_unschedule_event( $next, self::HOOK );
			}
			wp_schedule_single_event( $when, self::HOOK );
		}
	}

	/**
	 * Whether a path is inside SiteFerry's job folder (only that is ever removed here).
	 *
	 * @param string $path Path.
	 */
	private static function inside_jobs( string $path ): bool {
		$jobs = Storage::existing_jobs_dir();
		if ( null === $jobs ) {
			return false;
		}
		$jobs = rtrim( str_replace( '\\', '/', $jobs ), '/' ) . '/';
		$path = str_replace( '\\', '/', $path );
		return 0 === strpos( $path, $jobs ) && strlen( $path ) > strlen( $jobs ) && false === strpos( $path, '/../' );
	}

	/**
	 * A job, or null.
	 *
	 * @param string $id Job id.
	 */
	private static function job( string $id ): ?Job {
		try {
			return Job::load( Storage::jobs_dir(), $id );
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/**
	 * Whether a path exists (a link counts, even a broken one).
	 *
	 * @param string $path Path.
	 */
	private static function exists( string $path ): bool {
		return file_exists( $path ) || is_link( $path );
	}
}
