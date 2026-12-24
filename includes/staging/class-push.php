<?php
/**
 * Bringing the staging copy's changes to the live site: starting it, and what it works with.
 *
 * @package SiteFerry
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

namespace SiteFerry\Staging;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text: they are returned as JSON (the admin page shows them with textContent), printed by WP-CLI or sent in plain-text emails, never echoed into HTML.

use SiteFerry\Export\Site_Info;
use SiteFerry\Jobs\Job;
use SiteFerry\Jobs\Job_Exception;
use SiteFerry\Plugin;
use SiteFerry\Security\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Two jobs: "staging-compare" only looks and reports; "staging-push" looks again, makes a full
 * backup, readies the changed rows and files, and brings them over in one go under maintenance
 * mode. A failure puts the site back; afterwards "Undo" does, for some days (Import\Undo_Copy).
 */
final class Push {

	/** Facts of the tables when the copy was made ({id, tables}). */
	const OPTION = 'siteferry_staging_base';

	/** Steps of the two jobs. */
	const COMPARE_STEPS = array( 'push.compare' );
	const PUSH_STEPS    = array( 'push.compare', 'push.backup', 'push.files', 'push.apply' );

	/**
	 * Why the copy's changes cannot come to the live site, or '' when they can.
	 *
	 * @param array|null $record Staging record.
	 */
	public static function blocker( ?array $record ): string {
		if ( null === $record || 'ready' !== $record['status'] ) {
			return __( 'There is no finished staging copy.', 'siteferry' );
		}
		$base = get_option( self::OPTION );
		if ( ! is_array( $base ) || ! isset( $base['id'], $base['tables'] ) || $base['id'] !== $record['id'] || ! is_file( self::list_file( (string) $record['id'] ) ) ) {
			return __( 'This staging copy was made before SiteFerry could bring changes back to the live site. Make a new staging copy.', 'siteferry' );
		}
		return '';
	}

	/**
	 * Starts looking for changes.
	 *
	 * @return array{0:Job,1:string}
	 */
	public static function start_compare(): array {
		return Job::create( Storage::jobs_dir(), 'staging-compare', self::COMPARE_STEPS, self::options( true, true, false ) );
	}

	/**
	 * Starts bringing the changes over.
	 *
	 * @param bool $database  Pages, settings and other rows.
	 * @param bool $files     Plugins, themes, uploads and languages.
	 * @param bool $copy_wins What changed on both sides: take the copy's.
	 * @return array{0:Job,1:string}
	 * @throws Job_Exception If nothing is chosen, or it cannot start.
	 */
	public static function start( bool $database, bool $files, bool $copy_wins ): array {
		if ( ! $database && ! $files ) {
			throw new Job_Exception( __( 'Choose the database, the files or both.', 'siteferry' ), Job_Exception::STEP );
		}
		return Job::create( Storage::jobs_dir(), 'staging-push', self::PUSH_STEPS, self::options( $database, $files, $copy_wins ) );
	}

	/**
	 * Options of both jobs.
	 *
	 * @param bool $database  Compare the database.
	 * @param bool $files     Compare the files.
	 * @param bool $copy_wins The copy wins conflicts.
	 * @throws Job_Exception If the copy cannot be used.
	 */
	private static function options( bool $database, bool $files, bool $copy_wins ): array {
		$record  = Staging::record();
		$blocker = is_multisite() ? __( 'This site is a multisite network. Staging copies of networks are not supported yet.', 'siteferry' ) : self::blocker( $record );
		if ( '' !== $blocker ) {
			throw new Job_Exception( $blocker, Job_Exception::STEP );
		}
		Staging::check_target( $record );
		$tag    = Storage::random_hex( 3 );
		$active = (array) get_option( 'active_plugins', array() );
		return array(
			'staging'     => $record,
			'database'    => $database,
			'files'       => $files,
			'copy_wins'   => $copy_wins,
			'site'        => Site_Info::collect(),
			'temp_prefix' => 'sft' . $tag . '_',
			'old_prefix'  => 'sfo' . $tag . '_',
			'own_plugin'  => in_array( Plugin::basename(), $active, true ) ? Plugin::basename() : '',
			'own_folder'  => Plugin::folder(),
		);
	}

	/**
	 * The tables half for a job.
	 *
	 * @param Job $job The job.
	 */
	public static function tables( Job $job ): Push_Tables {
		global $wpdb;
		$record = (array) $job->option( 'staging' );
		$site   = (array) $job->option( 'site' );
		$base   = get_option( self::OPTION );
		if ( (string) $site['prefix'] !== $wpdb->prefix ) {
			throw new Job_Exception( __( 'This site\'s table prefix changed since this started. Nothing has changed.', 'siteferry' ), Job_Exception::STEP );
		}
		return new Push_Tables( $wpdb, (string) $site['prefix'], (string) $record['prefix'], is_array( $base ) && $base['id'] === $record['id'] ? (array) $base['tables'] : array(), Fix_Step::pairs( $site, $record, true ) );
	}

	/**
	 * The files half for a job.
	 *
	 * @param Job $job The job.
	 */
	public static function files( Job $job ): Push_Files {
		$record = (array) $job->option( 'staging' );
		$site   = (array) $job->option( 'site' );
		return new Push_Files(
			$record['path'] . '/wp-content',
			(string) $site['wp_content_dir'],
			array( 'plugins/' . $job->option( 'own_folder' ), 'plugins/siteferry', 'mu-plugins/' . Mu_Plugin::FILE ),
			Fix_Step::pairs( $site, $record, true )
		);
	}

	/**
	 * The list of the copy's files as they were when it was made.
	 *
	 * @param string $id Staging id.
	 */
	public static function list_file( string $id ): string {
		return Storage::root() . '/staging-' . preg_replace( '/[^a-f0-9]/', '', $id ) . '.list';
	}

	/**
	 * Keeps the facts of a new copy.
	 *
	 * @param array  $record Staging record.
	 * @param array  $tables Push_Tables::base().
	 * @param string $list   The file list of the copying job (relative to WordPress's folder).
	 */
	public static function remember( array $record, array $tables, string $list ): void {
		$in  = \SiteFerry\Archive\Io::open_or_fail( $list, 'rb' );
		$out = \SiteFerry\Archive\Io::open_or_fail( self::list_file( (string) $record['id'] ), 'wb' );
		// phpcs:disable WordPress.WP.AlternativeFunctions -- large lists are streamed.
		while ( false !== ( $line = fgets( $in ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
			$entry = \SiteFerry\Export\Scanner::parse_line( rtrim( $line, "\r\n" ) );
			if ( null !== $entry && 'f' === $entry['type'] && preg_match( '#^wp-content/(plugins|themes|mu-plugins|uploads|languages)/#', $entry['path'] ) ) {
				fwrite( $out, sprintf( "f\t%d\t%d\t%s\n", $entry['size'], $entry['mtime'], substr( $entry['path'], 11 ) ) );
			}
		}
		fclose( $in );
		fclose( $out );
		// phpcs:enable
		update_option(
			self::OPTION,
			array(
				'id'     => (string) $record['id'],
				'tables' => $tables,
			),
			false
		);
	}

	/**
	 * Forgets a copy's facts (the copy is being deleted).
	 *
	 * @param array $record Staging record.
	 */
	public static function forget( array $record ): void {
		$base = get_option( self::OPTION );
		if ( is_array( $base ) && isset( $base['id'] ) && $base['id'] === $record['id'] ) {
			delete_option( self::OPTION );
		}
		$list = self::list_file( (string) $record['id'] );
		if ( is_file( $list ) ) {
			wp_delete_file( $list );
		}
	}

	/**
	 * WordPress's version in a folder ('' if it cannot be read).
	 *
	 * @param string $root WordPress's folder.
	 */
	public static function version( string $root ): string {
		$file = $root . '/wp-includes/version.php';
		return is_file( $file ) && preg_match( '/^\$wp_version\s*=\s*[\'"]([^\'"]+)/m', (string) file_get_contents( $file ), $match ) ? $match[1] : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file.
	}
}
