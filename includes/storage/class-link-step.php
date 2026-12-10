<?php
/**
 * Job step: download a backup from a link, or a file chosen in Google Drive.
 *
 * @package SiteFerry
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

namespace SiteFerry\Storage;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text: they are returned as JSON (the admin page shows them with textContent), printed by WP-CLI or sent in plain-text emails, never echoed into HTML.

use SiteFerry\Archive\Archive_Exception;
use SiteFerry\Archive\Io;
use SiteFerry\Backups;
use SiteFerry\Jobs\Job;
use SiteFerry\Jobs\Job_Exception;
use SiteFerry\Jobs\Slice_Budget;
use SiteFerry\Jobs\Step;

defined( 'ABSPATH' ) || exit;

/**
 * Downloads the file in ranges into the job folder (download.part), like a download from a
 * storage, then checks that it is a backup and moves it into the backups folder.
 *
 * Options: "via" (link or gdrive), "url" and "from" for a link, "file_id" for a Drive file,
 * "name" and "size" (from the first answer), "output_dir".
 */
final class Link_Step implements Step {

	const STATE = 'fetch';

	/**
	 * HTTP for links; tests put their own.
	 *
	 * @var Transport|null
	 */
	public static $transport = null;

	/**
	 * {@inheritDoc}
	 *
	 * @param Job          $job    The job.
	 * @param Slice_Budget $budget Work limit.
	 * @throws Job_Exception If the download is incomplete or not a backup.
	 */
	public function run( Job $job, Slice_Budget $budget ): bool {
		$name   = (string) $job->option( 'name' );
		$size   = (int) $job->option( 'size' );
		$from   = (string) $job->option( 'from' );
		$read   = self::reader( $job );
		$state  = $job->state( self::STATE ) + array( 'offset' => 0 );
		$offset = (int) $state['offset'];
		if ( 0 === $offset ) {
			$job->log( 'info', sprintf( 'Downloading %s (%s) from %s.', $name, size_format( $size, 1 ), $from ) );
		}
		$part   = $job->path( Fetch_Step::PART );
		$handle = Io::open_or_fail( $part, 'c+b' );
		try {
			if ( ! ftruncate( $handle, $offset ) || 0 !== fseek( $handle, $offset ) ) {
				throw new Archive_Exception( __( 'Cannot write the download.', 'siteferry' ), Archive_Exception::IO );
			}
			while ( $offset < $size ) {
				$want  = (int) min( Fetch_Step::CHUNK, $size - $offset );
				$bytes = Retry::run(
					static function () use ( $read, $offset, $want ) {
						return $read( $offset, $want );
					}
				);
				if ( strlen( $bytes ) !== $want ) {
					throw new Job_Exception( sprintf( /* translators: 1: a number, 2: a number */ __( 'The link sent %1$d bytes instead of %2$d; the file may have changed there.', 'siteferry' ), strlen( $bytes ), $want ), Job_Exception::STEP );
				}
				Io::write_all( $handle, $bytes );
				fflush( $handle );
				$offset         += $want;
				$state['offset'] = $offset;
				$job->set_state( self::STATE, $state );
				$job->set_progress( sprintf( /* translators: 1: where it comes from, such as Google Drive, 2: a size, such as 12 MB, 3: a size, such as 12 MB */ __( 'Downloading from %1$s: %2$s of %3$s', 'siteferry' ), $from, size_format( $offset, 1 ), size_format( $size, 1 ) ), $offset, $size );
				$job->save();
				if ( $offset < $size && $budget->exhausted() ) {
					return false;
				}
			}
		} finally {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}

		try {
			$final = Backups::adopt( $part, $name, (string) $job->option( 'output_dir' ) );
		} catch ( Archive_Exception $e ) {
			throw new Job_Exception( sprintf( /* translators: %s: the reason */ __( 'The downloaded file is not a backup SiteFerry can import: %s', 'siteferry' ), $e->getMessage() ), Job_Exception::STEP );
		}
		$job->log( 'info', sprintf( 'Downloaded %s from %s; stored as %s.', $name, $from, $final ) );
		$job->set_result(
			array(
				'fetched' => array(
					'name' => $final,
					'size' => $size,
					'from' => $from,
					'base' => '',
				),
			)
		);
		$job->set_progress( sprintf( /* translators: %s: final */ __( 'Downloaded %s', 'siteferry' ), $final ), 1, 1 );
		return true;
	}

	/**
	 * function( int $offset, int $length ): string for the job's source.
	 *
	 * @param Job $job The job.
	 * @throws Job_Exception If Google Drive is no longer connected.
	 */
	private static function reader( Job $job ): callable {
		if ( 'gdrive' === $job->option( 'via' ) ) {
			$driver = Destinations::driver( 'gdrive' );
			if ( ! $driver instanceof Gdrive_Driver ) {
				throw new Job_Exception( __( 'Google Drive is not set up any more.', 'siteferry' ), Job_Exception::STEP );
			}
			$id = (string) $job->option( 'file_id' );
			return static function ( int $offset, int $length ) use ( $driver, $id ): string {
				return $driver->download_file( $id, $offset, $length );
			};
		}
		$transport = self::$transport ? self::$transport : Wp_Transport::for_links();
		$url       = (string) $job->option( 'url' );
		$from      = (string) $job->option( 'from' );
		return static function ( int $offset, int $length ) use ( $transport, $url, $from ): string {
			return Link::range( $transport, $url, $from, $offset, $length );
		};
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param Job $job The job.
	 */
	public function cleanup( Job $job ): void {
		$job->delete_file( Fetch_Step::PART );
	}
}
