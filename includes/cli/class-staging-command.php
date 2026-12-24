<?php
/**
 * WP-CLI commands: wp siteferry staging ...
 *
 * @package SiteFerry
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

namespace SiteFerry\Cli;

use SiteFerry\Jobs\Job;
use SiteFerry\Jobs\Job_Exception;
use SiteFerry\Security\Storage;
use SiteFerry\Staging\Push;
use SiteFerry\Staging\Staging;
use WP_CLI;

defined( 'ABSPATH' ) || exit;

/**
 * Makes, shows and deletes the staging copy: this site in a subfolder, with its own tables, kept
 * out of search engines and holding back email. One copy at a time; single sites only.
 */
final class Staging_Command {

	/**
	 * Makes a staging copy.
	 *
	 * ## OPTIONS
	 *
	 * [--folder=<name>]
	 * : Subfolder for the copy (lower-case letters, digits, hyphens). Default: staging.
	 *
	 * [--[no-]media]
	 * : Copy the media library (default). --no-media leaves it out; the copy's images will be missing.
	 *
	 * [--porcelain]
	 * : Print only the copy's address.
	 *
	 * [--format=<format>]
	 * : json: print only a JSON object (ok, url, path, prefix, nginx, warnings). Same as --json.
	 *
	 * [--json]
	 * : The same as --format=json.
	 *
	 * ## EXAMPLES
	 *
	 *     wp siteferry staging create --folder=test
	 *     wp siteferry staging create --no-media --json
	 *
	 * @param string[] $args       Positional arguments (none).
	 * @param array    $assoc_args Options.
	 */
	public function create( $args, $assoc_args ): void {
		unset( $args );
		$mode = Output::mode( $assoc_args );
		$this->idle( $mode );
		try {
			list( $job ) = Staging::start( isset( $assoc_args['folder'] ) ? (string) $assoc_args['folder'] : 'staging', isset( $assoc_args['media'] ) && ! $assoc_args['media'] );
		} catch ( Job_Exception $e ) {
			Output::fail( $mode, $e->getMessage() );
			return;
		}
		Command::drive( $job, Output::HUMAN !== $mode );
		if ( Job::STATUS_DONE !== $job->status() ) {
			Output::fail( $mode, 'The staging copy was not finished: ' . (string) $job->error() );
		}
		$result  = $job->result();
		$staging = (array) $result['staging'];
		Output::done(
			$mode,
			array(
				'url'    => (string) $staging['url'],
				'path'   => isset( $staging['path'] ) ? (string) $staging['path'] : '',
				'prefix' => isset( $staging['prefix'] ) ? (string) $staging['prefix'] : '',
				'nginx'  => (string) $result['nginx'],
			),
			(string) $staging['url'],
			'Staging copy ready: ' . $staging['url'],
			$job->warnings()
		);
		if ( Output::HUMAN === $mode && '' !== (string) $result['nginx'] ) {
			WP_CLI::log( "This server runs nginx. For pretty permalinks in the copy, add to the site's nginx configuration:\n" . $result['nginx'] );
		}
	}

	/**
	 * Shows the staging copy, or why one cannot be made.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table: in words (default). json or yaml: record (url, path, prefix, status, created, size; null
	 * when there is none) and blockers.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp siteferry staging status
	 *     wp siteferry staging status --format=json
	 *
	 * @param string[] $args       Positional arguments (none).
	 * @param array    $assoc_args Options.
	 */
	public function status( $args, $assoc_args = array() ): void {
		unset( $args );
		$format   = Output::list_format( (array) $assoc_args, array( 'table', 'json', 'yaml' ) );
		$overview = Staging::overview();
		$record   = $overview['record'];
		if ( 'table' !== $format ) {
			$data = array(
				'record'   => null === $record ? null : array(
					'url'     => (string) $record['url'],
					'path'    => (string) $record['path'],
					'prefix'  => (string) $record['prefix'],
					'status'  => (string) $record['status'],
					'created' => gmdate( 'Y-m-d\TH:i:s\Z', (int) $record['created'] ),
					'size'    => (int) $record['bytes'],
				),
				'blockers' => array_values( (array) $overview['blockers'] ),
			);
			if ( 'json' === $format ) {
				WP_CLI::line( Output::encode( $data ) );
			} else {
				\WP_CLI\Utils\format_items( 'yaml', array( $data ), array_keys( $data ) );
			}
			return;
		}
		if ( null === $record ) {
			WP_CLI::log( 'No staging copy.' );
			foreach ( $overview['blockers'] as $reason ) {
				WP_CLI::log( 'Cannot make one here: ' . $reason );
			}
			return;
		}
		WP_CLI::log( sprintf( 'Staging copy (%s): %s', $record['status'], $record['url'] ) );
		WP_CLI::log( sprintf( 'Folder: %s; tables: %s*; made %s; %s.', $record['path'], $record['prefix'], wp_date( 'Y-m-d H:i T', (int) $record['created'] ), size_format( (int) $record['bytes'], 1 ) ?: 'size not known yet' ) );
	}

	/**
	 * Shows what changed in the staging copy since it was made. Changes nothing.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : json: print only a JSON object (ok, tables, files, stop, notes, empty). Same as --json.
	 *
	 * [--json]
	 * : The same as --format=json.
	 *
	 * ## EXAMPLES
	 *
	 *     wp siteferry staging compare
	 *
	 * @param string[] $args       Positional arguments (none).
	 * @param array    $assoc_args Options.
	 */
	public function compare( $args, $assoc_args ): void {
		unset( $args );
		$mode = Output::mode( $assoc_args );
		$this->idle( $mode );
		try {
			list( $job ) = Push::start_compare();
		} catch ( Job_Exception $e ) {
			Output::fail( $mode, $e->getMessage() );
			return;
		}
		Command::drive( $job, Output::HUMAN !== $mode );
		if ( Job::STATUS_DONE !== $job->status() ) {
			Output::fail( $mode, 'The comparison was not finished: ' . (string) $job->error() );
		}
		$found = (array) $job->result()['push'];
		if ( Output::HUMAN === $mode ) {
			foreach ( $found['tables'] as $table ) {
				WP_CLI::log( sprintf( '%s: %d added, %d changed, %d deleted; %d also changed on the live site', $table['table'], $table['apply'][0], $table['apply'][1], $table['apply'][2], array_sum( $table['conflict'] ) ) );
			}
			foreach ( $found['files'] as $file ) {
				WP_CLI::log( sprintf( 'wp-content/%s: %s%s', $file['item'], $file['kind'], $file['conflict'] ? ' (also changed on the live site)' : '' ) );
			}
			foreach ( array_merge( $found['stop'], $found['notes'] ) as $note ) {
				WP_CLI::warning( $note );
			}
		}
		Output::done( $mode, $found, $found['empty'] ? 'none' : 'changes', $found['empty'] ? 'The staging copy has no changes to bring over.' : 'Bring them to the live site with: wp siteferry staging push', $job->warnings() );
	}

	/**
	 * Brings what changed in the staging copy to the live site.
	 *
	 * Orders, comments and form entries always stay as they are on the live site, and so does
	 * everything else added there meanwhile. A full backup is made first.
	 *
	 * ## OPTIONS
	 *
	 * [--only=<part>]
	 * : Bring over only the database (pages, settings) or only the files (plugins, themes, uploads).
	 * ---
	 * options:
	 *   - database
	 *   - files
	 * ---
	 *
	 * [--conflicts=<side>]
	 * : What changed on both sides: keep the live site's (default) or take the copy's.
	 * ---
	 * default: live
	 * options:
	 *   - live
	 *   - copy
	 * ---
	 *
	 * [--yes]
	 * : Do not ask for confirmation.
	 *
	 * [--porcelain]
	 * : Print only the number of rows and of files or folders. Needs --yes.
	 *
	 * [--format=<format>]
	 * : json: print only a JSON object (ok, rows, files, backup). Needs --yes. Same as --json.
	 *
	 * [--json]
	 * : The same as --format=json.
	 *
	 * ## EXAMPLES
	 *
	 *     wp siteferry staging push
	 *     wp siteferry staging push --only=files --yes
	 *
	 * @param string[] $args       Positional arguments (none).
	 * @param array    $assoc_args Options.
	 */
	public function push( $args, $assoc_args ): void {
		unset( $args );
		$mode = Output::mode( $assoc_args );
		if ( Output::HUMAN !== $mode && empty( $assoc_args['yes'] ) ) {
			Output::fail( $mode, '--json and --porcelain need --yes (they cannot ask for confirmation).' );
		}
		$only = isset( $assoc_args['only'] ) ? (string) $assoc_args['only'] : '';
		$side = isset( $assoc_args['conflicts'] ) ? (string) $assoc_args['conflicts'] : 'live';
		if ( ! in_array( $only, array( '', 'database', 'files' ), true ) || ! in_array( $side, array( 'live', 'copy' ), true ) ) {
			Output::fail( $mode, '--only takes database or files; --conflicts takes live or copy.' );
		}
		WP_CLI::confirm( 'Bring the changes of the staging copy to the live site (' . home_url() . ')?', $assoc_args );
		$this->idle( $mode );
		try {
			list( $job ) = Push::start( 'files' !== $only, 'database' !== $only, 'copy' === $side );
		} catch ( Job_Exception $e ) {
			Output::fail( $mode, $e->getMessage() );
			return;
		}
		Command::drive( $job, Output::HUMAN !== $mode );
		if ( Job::STATUS_DONE !== $job->status() ) {
			Output::fail( $mode, 'The changes were not brought over: ' . (string) $job->error() );
		}
		$result = $job->result();
		Output::done(
			$mode,
			(array) $result['pushed'] + array( 'backup' => (string) $result['safety']['name'] ),
			$result['pushed']['rows'] . ' ' . $result['pushed']['files'],
			sprintf( 'Done: %d rows, %d files or folders. "Undo" is on the Backups tab for 7 days.', $result['pushed']['rows'], $result['pushed']['files'] ),
			$job->warnings()
		);
	}

	/**
	 * Deletes the staging copy: its tables and its folder.
	 *
	 * ## OPTIONS
	 *
	 * [--yes]
	 * : Do not ask for confirmation.
	 *
	 * [--porcelain]
	 * : Print only "deleted". Needs --yes.
	 *
	 * [--format=<format>]
	 * : json: print only a JSON object (ok, url, path, prefix). Needs --yes. Same as --json.
	 *
	 * [--json]
	 * : The same as --format=json.
	 *
	 * ## EXAMPLES
	 *
	 *     wp siteferry staging delete --yes
	 *
	 * @param string[] $args       Positional arguments (none).
	 * @param array    $assoc_args Options.
	 */
	public function delete( $args, $assoc_args ): void {
		unset( $args );
		$mode = Output::mode( $assoc_args );
		if ( Output::HUMAN !== $mode && empty( $assoc_args['yes'] ) ) {
			Output::fail( $mode, '--json and --porcelain need --yes (they cannot ask for confirmation).' );
		}
		$record = Staging::record();
		if ( null === $record ) {
			Output::fail( $mode, 'There is no staging copy.' );
			return;
		}
		WP_CLI::confirm( sprintf( 'Delete the staging copy at %s (folder %s, tables %s*)?', $record['url'], $record['path'], $record['prefix'] ), $assoc_args );
		$this->idle( $mode );
		try {
			list( $job ) = Staging::start_delete();
		} catch ( Job_Exception $e ) {
			Output::fail( $mode, $e->getMessage() );
			return;
		}
		Command::drive( $job, Output::HUMAN !== $mode );
		if ( Job::STATUS_DONE !== $job->status() ) {
			Output::fail( $mode, 'The staging copy was not fully deleted: ' . (string) $job->error() . ' Run the command again to continue.' );
		}
		Output::done(
			$mode,
			array(
				'url'    => (string) $record['url'],
				'path'   => (string) $record['path'],
				'prefix' => (string) $record['prefix'],
			),
			'deleted',
			'Staging copy deleted.'
		);
	}

	/**
	 * Stops when another job runs.
	 *
	 * @param string $mode Output mode.
	 */
	private function idle( string $mode = Output::HUMAN ): void {
		$active = Job::active( Storage::jobs_dir() );
		if ( null !== $active ) {
			Output::fail( $mode, sprintf( 'Another %s is still in progress (job %s). Finish or cancel it first.', $active->type(), $active->id() ) );
		}
	}
}
