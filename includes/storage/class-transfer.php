<?php
/**
 * Starting transfers between this site and remote storage.
 *
 * @package SiteFerry
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

namespace SiteFerry\Storage;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text: they are returned as JSON (the admin page shows them with textContent), printed by WP-CLI or sent in plain-text emails, never echoed into HTML.

use SiteFerry\Backups;
use SiteFerry\Jobs\Job;
use SiteFerry\Jobs\Job_Exception;
use SiteFerry\Security\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Creates "send" jobs (a stored backup to a destination) and "fetch" jobs (a backup from a
 * destination into the backups folder).
 */
final class Transfer {

	const SEND_STEPS  = array( 'send.upload' );
	const FETCH_STEPS = array( 'fetch.download' );
	const LINK_STEPS  = array( 'fetch.link' );

	/** Free space kept on top of a download. */
	const SPARE_BYTES = 67108864;

	/**
	 * Starts sending a backup.
	 *
	 * @param string $destination Destination id.
	 * @param string $file        Backup file.
	 * @return array{0:Job,1:string} The job and its token.
	 * @throws Job_Exception If the destination is not set up.
	 */
	public static function send( string $destination, string $file ): array {
		Destinations::require_ready( $destination );
		return Job::create(
			Storage::jobs_dir(),
			'send',
			self::SEND_STEPS,
			array(
				'send_to' => $destination,
				'file'    => $file,
			)
		);
	}

	/**
	 * Starts downloading a backup.
	 *
	 * @param string $destination Destination id.
	 * @param string $name        Backup file name on the storage.
	 * @return array{0:Job,1:string} The job and its token.
	 * @throws Job_Exception If the backup is not there or there is not enough disk space.
	 */
	public static function fetch( string $destination, string $name ): array {
		if ( ! preg_match( Backups::SAFE_NAME, $name ) ) {
			throw new Job_Exception( __( 'Unknown backup.', 'siteferry' ), Job_Exception::NOT_FOUND );
		}
		Destinations::require_ready( $destination );
		$found = Parts::find( Destinations::driver( $destination ), $name ); // Whole, or all its parts.
		if ( null === $found ) {
			throw new Job_Exception( __( 'That backup is not on the storage (any more).', 'siteferry' ), Job_Exception::NOT_FOUND );
		}
		if ( ! $found['complete'] ) {
			throw new Job_Exception( sprintf( /* translators: %d: a number */ __( 'Parts of that backup are missing on the storage (%d of them are there).', 'siteferry' ), $found['parts'] ), Job_Exception::STEP );
		}

		$dir = self::room_for( $found['size'] );
		return Job::create(
			Storage::jobs_dir(),
			'fetch',
			self::FETCH_STEPS,
			array(
				'source'     => $destination,
				'name'       => $name,
				'size'       => $found['size'],
				'pieces'     => $found['pieces'],
				'output_dir' => $dir,
			)
		);
	}

	/**
	 * Starts downloading a backup from a link: a Google Drive or Dropbox share link, or a direct
	 * link to the file. The first byte is asked for now, so a wrong link is reported at once.
	 *
	 * @param string         $link      The link as pasted.
	 * @param Transport|null $transport HTTP (tests).
	 * @return array{0:Job,1:string} The job and its token.
	 * @throws Job_Exception If nothing SiteFerry can restore comes from there.
	 */
	public static function fetch_link( string $link, ?Transport $transport = null ): array {
		try {
			$source = Link::parse( $link );
			$file   = Link::probe( $transport ? $transport : Wp_Transport::for_links(), $source['url'], $source['from'] );
		} catch ( Storage_Exception $e ) {
			throw new Job_Exception( $e->getMessage(), Job_Exception::STEP );
		}
		return self::start_download(
			array(
				'via'  => 'link',
				'url'  => $source['url'],
				'from' => $source['from'],
			),
			$file['name'],
			$file['size']
		);
	}

	/**
	 * Starts downloading a file chosen in Google's file picker.
	 *
	 * @param string $id Drive file id.
	 * @return array{0:Job,1:string} The job and its token.
	 * @throws Job_Exception If Google Drive is not connected or the file cannot be read.
	 */
	public static function fetch_drive_file( string $id ): array {
		Destinations::require_ready( 'gdrive' );
		$driver = Destinations::driver( 'gdrive' );
		if ( ! $driver instanceof Gdrive_Driver ) {
			throw new Job_Exception( __( 'Google Drive is not set up.', 'siteferry' ), Job_Exception::NOT_FOUND );
		}
		try {
			$file = $driver->file_info( $id );
		} catch ( Storage_Exception $e ) {
			throw new Job_Exception( $e->getMessage(), Job_Exception::STEP );
		}
		return self::start_download(
			array(
				'via'     => 'gdrive',
				'file_id' => $id,
				'from'    => 'Google Drive',
			),
			$file['name'],
			$file['size']
		);
	}

	/**
	 * Creates the job of a download from a link or a chosen Drive file.
	 *
	 * @param array  $options Where it comes from.
	 * @param string $name    File name there.
	 * @param int    $size    Bytes.
	 * @return array{0:Job,1:string} The job and its token.
	 * @throws Job_Exception If it cannot be a backup or does not fit.
	 */
	private static function start_download( array $options, string $name, int $size ): array {
		if ( ! preg_match( '/\.(tar|tar\.gz|tgz|wpress)(\.enc)?$/i', $name ) ) {
			throw new Job_Exception(
				'' === $name
					? __( 'That link does not give the file a name, so SiteFerry cannot tell whether it is a backup. Paste a link to a .tar, .tar.gz or .wpress file.', 'siteferry' )
					: sprintf( /* translators: %s: a file name */ __( '%s is not a backup file SiteFerry can restore (.tar, .tar.gz or .wpress).', 'siteferry' ), $name ),
				Job_Exception::STEP
			);
		}
		if ( $size < 512 ) {
			throw new Job_Exception( __( 'That file is empty or too small to be a backup.', 'siteferry' ), Job_Exception::STEP );
		}
		$dir = self::room_for( $size );
		return Job::create(
			Storage::jobs_dir(),
			'fetch',
			self::LINK_STEPS,
			$options + array(
				'name'       => $name,
				'size'       => $size,
				'output_dir' => $dir,
			)
		);
	}

	/**
	 * The backups folder, if a download of $size bytes fits on its disk.
	 *
	 * @param int $size Bytes.
	 * @throws Job_Exception If it does not.
	 */
	private static function room_for( int $size ): string {
		$dir  = Storage::backups_dir();
		$free = function_exists( 'disk_free_space' ) ? @disk_free_space( $dir ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false !== $free && $free < $size + self::SPARE_BYTES ) {
			throw new Job_Exception( sprintf( /* translators: 1: a size, such as 12 MB, 2: a size, such as 12 MB */ __( 'Not enough disk space: the backup needs %1$s, %2$s is free.', 'siteferry' ), size_format( $size, 1 ), size_format( $free, 1 ) ), Job_Exception::STEP );
		}
		return $dir;
	}
}
