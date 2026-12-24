<?php
/**
 * Export step: write the archive.
 *
 * @package SiteFerry
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

namespace SiteFerry\Export;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text: they are returned as JSON (the admin page shows them with textContent), printed by WP-CLI or sent in plain-text emails, never echoed into HTML.

use SiteFerry\Archive\Archive_Exception;
use SiteFerry\Archive\Io;
use SiteFerry\Archive\Tar_Writer;
use SiteFerry\Jobs\Job;
use SiteFerry\Jobs\Job_Exception;
use SiteFerry\Jobs\Slice_Budget;
use SiteFerry\Jobs\Step;

defined( 'ABSPATH' ) || exit;

/**
 * Writes <backup>.part: siteferry.json, database.sql, wp-content/..., then siteferry.sha256.
 *
 * Checksum lines are appended to checksums.tmp as files are stored; like the archive, the file
 * is cut back to its saved size when a slice resumes.
 */
final class Pack_Step implements Step {

	/** Extra space required beyond the estimated archive size. */
	const SPACE_MARGIN = 52428800;

	/** Opening and reading a small file takes this long (seconds) on a slow disk, or with a virus scanner looking at each. */
	const SLOW_FILE = 0.004;

	/** Small files measured before that is decided. */
	const SLOW_SAMPLE = 100;

	/** Files up to this size are measured, and read ahead. */
	const SMALL_FILE = 1048576;

	/** Requests that read ahead at the same time, on such a disk. */
	const HELPERS = 2;

	/**
	 * Small files packed in this slice, and the seconds they took.
	 *
	 * @var array{0:int,1:float}
	 */
	private $small = array( 0, 0.0 );

	/**
	 * {@inheritDoc}
	 *
	 * @param Job          $job    The job.
	 * @param Slice_Budget $budget Work limit.
	 * @throws Archive_Exception On write errors.
	 */
	public function run( Job $job, Slice_Budget $budget ): bool {
		$state = $job->state( 'pack' );
		if ( array() === $state ) {
			$this->check_space( $job );
			$state = array(
				'phase'       => 'manifest',
				'writer'      => null,
				'list_offset' => 0,
				'sums_size'   => 0,
				'files'       => 0,
				'bytes'       => 0,
				'changed'     => 0,
				'skipped'     => 0,
				'unhashed'    => 0,
			);
		}

		if ( ! empty( $state['slow'] ) && 'files' === $state['phase'] ) {
			$helpers = (int) \SiteFerry\Hooks::filter( 'siteferry_read_ahead', self::HELPERS );
			if ( $helpers > 0 ) {
				\SiteFerry\Jobs\Background::read_ahead( $job, (int) $state['list_offset'], min( 8, $helpers ), (int) ceil( $budget->seconds_left( 1.0, 0.0 ) ) );
			}
		}

		$part   = self::part_path( $job );
		$target = \SiteFerry\Security\Archive_Keys::path( $job, $part ); // Through the encrypting stream for a password-protected backup.
		$writer = null === $state['writer']
			? Tar_Writer::create(
				$target,
				array(
					'compress' => (bool) $job->option( 'compress' ),
					'level'    => (int) $job->option( 'level' ),
				)
			)
			: Tar_Writer::resume( $target, $state['writer'] );
		$sums   = Io::open_or_fail( $job->path( 'checksums.tmp' ), 'c+b' );

		try {
			if ( ! ftruncate( $sums, $state['sums_size'] ) || 0 !== fseek( $sums, $state['sums_size'] ) ) {
				throw new Archive_Exception( __( 'Cannot rewind the checksum list.', 'siteferry' ), Archive_Exception::IO );
			}
			$done = $this->work( $job, $writer, $sums, $state, $budget );
			fflush( $sums );
			$state['sums_size'] = (int) ftell( $sums );

			if ( $done ) {
				$final           = $writer->finish();
				$state['size']   = (int) $final['output']['size'];
				$state['writer'] = null;
			} else {
				$state['writer'] = $writer->checkpoint();
			}
		} finally {
			// Always release the archive, so a failed job can delete it (Windows cannot delete open files).
			$writer->close();
			fclose( $sums ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
		if ( $done && $target !== $part ) {
			\SiteFerry\Archive\Crypto::seal( $part, (string) \SiteFerry\Security\Archive_Keys::key( $job ) );
		}
		if ( $this->small[0] >= self::SLOW_SAMPLE && $this->small[1] / $this->small[0] > self::SLOW_FILE ) {
			$state['slow'] = true; // From the next slice on, other requests read ahead.
		}
		$job->set_state( 'pack', $state );

		$total = (int) $job->state( 'scan' )['bytes'] + (int) $job->state( 'database' )['size'];
		$job->set_progress(
			sprintf( /* translators: 1: a size, such as 12 MB, 2: a size, such as 12 MB */ __( 'Packing: %1$s of %2$s', 'siteferry' ), size_format( $state['bytes'], 1 ), size_format( $total, 1 ) ),
			$state['bytes'],
			$total
		);
		if ( $done ) {
			$job->log( 'info', sprintf( 'Archive written: %d files, %s.', $state['files'], size_format( $state['size'], 1 ) ) );
		}
		return $done;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param Job $job The job.
	 */
	public function cleanup( Job $job ): void {
		$part = self::part_path( $job );
		if ( is_file( $part ) ) {
			Io::quiet(
				static function () use ( $part ) {
					return unlink( $part ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
				}
			);
		}
		$job->delete_file( 'checksums.tmp' );
	}

	/**
	 * Path of the archive while it is being written.
	 *
	 * @param Job $job The job.
	 */
	public static function part_path( Job $job ): string {
		return $job->option( 'output_dir' ) . '/' . $job->option( 'archive' ) . '.part';
	}

	/**
	 * Adds entries phase by phase until done or out of budget.
	 *
	 * @param Job          $job    The job.
	 * @param Tar_Writer   $writer Archive.
	 * @param resource     $sums   Checksum list.
	 * @param array        $state  Pack state.
	 * @param Slice_Budget $budget Work limit.
	 * @return bool True when every entry is written.
	 */
	private function work( Job $job, Tar_Writer $writer, $sums, array &$state, Slice_Budget $budget ): bool {
		$list      = null;
		$unchanged = Base_Step::unchanged( $job ); // A changes-only backup leaves these out.
		try {
			while ( true ) {
				if ( $writer->has_pending() ) {
					$result = $writer->continue_file( $budget );
					if ( null === $result ) {
						return false;
					}
					$this->record( $job, $state, $sums, $result );
				}

				switch ( $state['phase'] ) {
					case 'manifest':
						$json = wp_json_encode( Manifest::build( $job ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
						if ( false === $json ) {
							throw new Job_Exception( __( 'Cannot encode the manifest.', 'siteferry' ), Job_Exception::STEP );
						}
						$writer->add_string( Manifest::ENTRY, $json . "\n", $job->created() );
						if ( null !== $job->option( 'base' ) ) {
							// What a restore takes from the full backup.
							$writer->add_string( Manifest::BASE_LIST, implode( "\n", array_keys( $unchanged ) ) . "\n", $job->created() );
						}
						$state['phase'] = 'database';
						break;

					case 'database':
						$state['phase'] = 'files';
						$result         = $writer->add_file( $job->path( 'database.sql' ), Manifest::DATABASE, $budget );
						if ( null === $result ) {
							return false;
						}
						$this->record( $job, $state, $sums, $result );
						break;

					case 'files':
						if ( null === $list ) {
							$list = Io::open_or_fail( $job->path( 'files.list' ), 'rb' );
							fseek( $list, $state['list_offset'] );
						}
						$line = fgets( $list );
						if ( false === $line ) {
							$state['phase'] = 'checksums';
							break;
						}
						$state['list_offset'] = (int) ftell( $list );
						if ( ! $this->add_listed( $job, $writer, $sums, $state, rtrim( $line, "\n" ), $budget, $unchanged ) ) {
							return false;
						}
						break;

					case 'checksums':
						fflush( $sums );
						$state['phase'] = 'end';
						if ( null === $writer->add_file( $job->path( 'checksums.tmp' ), Manifest::CHECKSUMS, $budget ) ) {
							return false;
						}
						break;

					default:
						return true;
				}

				if ( $budget->exhausted() ) {
					return 'end' === $state['phase'] && ! $writer->has_pending();
				}
			}
		} finally {
			if ( null !== $list ) {
				fclose( $list ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			}
		}
	}

	/**
	 * Adds one entry from files.list.
	 *
	 * @param Job          $job    The job.
	 * @param Tar_Writer   $writer Archive.
	 * @param resource     $sums   Checksum list.
	 * @param array        $state  Pack state.
	 * @param string       $line   List line.
	 * @param Slice_Budget $budget Work limit.
	 * @param array        $unchanged Files a changes-only backup leaves out: path => sha256.
	 * @return bool False if a file was left partly written for the next slice.
	 * @throws Job_Exception On a damaged list.
	 */
	private function add_listed( Job $job, Tar_Writer $writer, $sums, array &$state, string $line, Slice_Budget $budget, array $unchanged = array() ): bool {
		$item = Scanner::parse_line( $line );
		if ( null === $item ) {
			throw new Job_Exception( __( 'The file list is damaged.', 'siteferry' ), Job_Exception::STEP );
		}
		$name = '' === $item['path'] ? 'wp-content' : 'wp-content/' . $item['path'];

		if ( 'd' === $item['type'] ) {
			$writer->add_directory( $name, $item['mtime'] );
			return true;
		}
		if ( isset( $unchanged[ $name ] ) ) {
			// Unchanged since the full backup: the restore takes it from there; its checksum is carried.
			Io::write_all( $sums, $unchanged[ $name ] . '  ' . $name . "\n" );
			$state['carried'] = ( isset( $state['carried'] ) ? (int) $state['carried'] : 0 ) + 1;
			$state['bytes']  += $item['size'];
			return true;
		}

		$source = $job->option( 'site' )['wp_content_dir'] . '/' . $item['path'];
		$began  = microtime( true );
		$result = $writer->add_file( $source, $name, $budget );
		if ( null === $result ) {
			return false;
		}
		if ( $item['size'] <= self::SMALL_FILE ) {
			++$this->small[0];
			$this->small[1] += microtime( true ) - $began;
		}
		$this->record( $job, $state, $sums, $result );
		return true;
	}

	/**
	 * Reads files that are about to be packed, in a request of its own next to the packing one.
	 *
	 * On a slow disk, or where a virus scanner looks at each file as it is opened, most of a backup
	 * is waiting for one small file after the other. Read once, they come from memory. Nothing is
	 * written or kept, and the backup does not depend on it.
	 *
	 * @param Job          $job    The job.
	 * @param int          $offset Where the packing is in files.list.
	 * @param int          $part   Which of the parallel readers this is (0 is the first).
	 * @param int          $parts  How many there are: each takes every so-manieth file.
	 * @param Slice_Budget $budget Work limit.
	 * @return int Files read.
	 */
	public static function read_ahead( Job $job, int $offset, int $part, int $parts, Slice_Budget $budget ): int {
		$list = $job->finished() || 'export' !== $job->type() ? false : Io::open( $job->path( 'files.list' ), 'rb' );
		if ( false === $list ) {
			return 0;
		}
		$budget->stop_on( $job->path( \SiteFerry\Jobs\Runner::STOP ) );
		$root = $job->option( 'site' )['wp_content_dir'] . '/';
		$read = 0;
		$at   = 0;
		if ( $offset > 0 ) {
			fseek( $list, $offset - 1 );
			fgets( $list ); // The line break before the offset: a wrong offset still starts at a whole line.
		}
		while ( ! $budget->exhausted() && false !== ( $line = fgets( $list ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition, WordPress.CodeAnalysis.AssignmentInCondition
			$item = Scanner::parse_line( rtrim( $line, "\n" ) );
			if ( null === $item || 'f' !== $item['type'] || $item['size'] > self::SMALL_FILE || ( $at++ % $parts ) !== $part ) {
				continue;
			}
			$file = Io::open( $root . $item['path'], 'rb' );
			if ( false !== $file ) {
				stream_get_contents( $file );
				fclose( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				++$read;
			}
		}
		fclose( $list ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		return $read;
	}

	/**
	 * Books a stored (or skipped) file: counters, warnings and its checksum line.
	 *
	 * @param Job      $job    The job.
	 * @param array    $state  Pack state.
	 * @param resource $sums   Checksum list.
	 * @param array    $result Tar_Writer result.
	 */
	private function record( Job $job, array &$state, $sums, array $result ): void {
		if ( isset( $result['skipped'] ) ) {
			++$state['skipped'];
			$job->warn( sprintf( /* translators: %s: a file or backup name */ __( '"%s" disappeared or could not be read; it was left out.', 'siteferry' ), $result['name'] ) );
			return;
		}
		if ( Manifest::CHECKSUMS === $result['name'] ) {
			return;
		}

		++$state['files'];
		$state['bytes'] += $result['size'];

		if ( $result['changed'] ) {
			++$state['changed'];
			$job->warn( sprintf( /* translators: %s: a file or backup name */ __( '"%s" changed while it was being saved; the backup holds the bytes that were read.', 'siteferry' ), $result['name'] ) );
		}
		if ( null === $result['sha256'] ) {
			++$state['unhashed'];
			$job->warn( sprintf( /* translators: %s: a file or backup name */ __( '"%s" has no checksum because it changed while being saved.', 'siteferry' ), $result['name'] ) );
			return;
		}
		Io::write_all( $sums, $result['sha256'] . '  ' . $result['name'] . "\n" );
	}

	/**
	 * Refuses to start when the disk cannot hold the archive.
	 *
	 * @param Job $job The job.
	 * @throws Job_Exception If space is short.
	 */
	private function check_space( Job $job ): void {
		$needed = (int) $job->state( 'scan' )['bytes'] + (int) $job->state( 'database' )['size'];
		$needed = (int) ( $needed * 1.01 ) + self::SPACE_MARGIN;
		$dir    = $job->option( 'output_dir' );
		$free   = function_exists( 'disk_free_space' ) ? Io::quiet(
			static function () use ( $dir ) {
				return disk_free_space( $dir );
			}
		) : false;

		if ( false !== $free && $free < $needed ) {
			throw new Job_Exception(
				sprintf( /* translators: 1: a size, such as 12 MB, 2: a size, such as 12 MB */ __( 'Not enough disk space: the backup needs up to %1$s, but only %2$s is free.', 'siteferry' ), size_format( $needed, 1 ), size_format( $free, 1 ) ),
				Job_Exception::STEP
			);
		}
	}
}
