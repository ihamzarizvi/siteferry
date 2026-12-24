<?php
/**
 * Reset step: put the fresh (or cleaned) tables in place and set the old ones aside.
 *
 * @package SiteFerry
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

namespace SiteFerry\Reset;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text: they are returned as JSON (the admin page shows them with textContent), never echoed into HTML.

use SiteFerry\Archive\Io;
use SiteFerry\Database\Raw_Query;
use SiteFerry\Database\Sql;
use SiteFerry\Import\Database_Step;
use SiteFerry\Import\Journal;
use SiteFerry\Import\Maintenance;
use SiteFerry\Import\Rollback;
use SiteFerry\Import\Swap_Step;
use SiteFerry\Import\Undo_Copy;
use SiteFerry\Jobs\Job;
use SiteFerry\Jobs\Job_Exception;
use SiteFerry\Jobs\Slice_Budget;
use SiteFerry\Jobs\Step;

defined( 'ABSPATH' ) || exit;

/**
 * Under maintenance mode, in one request:
 *
 * 1. files that go are moved into the job's rollback folder (journalled);
 * 2. the new tables are made next to the live ones, under the job's temporary prefix: empty ones
 *    filled with WordPress's own starting content, or copies without what is cleared;
 * 3. one RENAME TABLE (atomic) gives the live tables the job's old prefix and the new ones the
 *    live names. Plugins' tables only go aside.
 *
 * "Full wipe" does 2 and 3 like "Start fresh", and then 1 in the next request: by then no plugin is
 * active, so none is running while its files leave.
 *
 * It records what it did the way a restore's swap does (state "swap", the journal, the prefixes),
 * so Rollback undoes a failure and Undo_Copy undoes a finished reset. Nothing is deleted here.
 */
final class Reset_Step implements Step {

	const STEP = 'reset.apply';

	/** Seconds to keep trying to move one item aside. */
	const PATIENCE = 5.0;

	/** Longest table name MySQL allows. */
	const NAME_LIMIT = 64;

	/** Settings a fresh site keeps: its address and name, language, time, visibility, links, upload folder, login keys. */
	const KEEP_OPTIONS = array(
		'siteurl', 'home', 'blogname', 'blogdescription', 'admin_email', 'WPLANG', 'timezone_string', 'gmt_offset', 'date_format', 'time_format', 'start_of_week',
		'blog_public', 'permalink_structure', 'upload_path', 'upload_url_path', 'uploads_use_yearmonth_folders', 'db_version',
		'secret_key', 'auth_key', 'auth_salt', 'secure_auth_key', 'secure_auth_salt', 'logged_in_key', 'logged_in_salt', 'nonce_key', 'nonce_salt', 'secure_auth_cookie',
	);

	/** What stays of the kept user besides the account: profile, preferences and the present login. */
	const KEEP_USER_META = array( 'nickname', 'first_name', 'last_name', 'description', 'rich_editing', 'syntax_highlighting', 'comment_shortcuts', 'admin_color', 'use_ssl', 'show_admin_bar_front', 'locale', 'session_tokens' );

	/**
	 * {@inheritDoc}
	 *
	 * @param Job          $job    The job.
	 * @param Slice_Budget $budget Work limit (unused: done in one go).
	 * @throws Job_Exception On any failure (the site is then put back as it was).
	 */
	public function run( Job $job, Slice_Budget $budget ): bool {
		global $wpdb;

		$state = $job->state( 'swap' );
		if ( ! empty( $state['done'] ) ) {
			return true;
		}
		Swap_Step::more_time();
		$site  = (array) $job->option( 'site' );
		$live  = (string) $site['prefix'];
		$temp  = (string) $job->option( 'temp_prefix' );
		$old   = (string) $job->option( 'old_prefix' );
		$fresh = Reset::CLEAN !== $job->option( 'mode' );
		$wipe  = Reset::WIPE === $job->option( 'mode' );
		if ( '' === $live || $live !== $wpdb->prefix ) {
			throw new Job_Exception( __( 'This site\'s table prefix changed since the reset started. Nothing has changed.', 'siteferry' ), Job_Exception::STEP );
		}

		if ( ! empty( $state['swapped'] ) ) {
			return $this->wipe( $job, $site, $state );
		}

		Maintenance::enable();
		$state = array(
			'started' => true,
			'done'    => false,
			'tables'  => array(),
			'aside'   => array(),
		);
		$job->set_state( 'swap', $state );
		$job->set_progress( $fresh ? __( 'Resetting the site...', 'siteferry' ) : __( 'Clearing what you chose...', 'siteferry' ) );
		$job->save();
		$job->log( 'info', 'Maintenance mode on.' );

		// 1. Files.
		$moved = $this->set_aside( $job, $site, $fresh ? array() : $this->files( $wpdb, $job, $site ) );

		// 2. New tables under the temporary prefix.
		Database_Step::drop_prefixed( $wpdb, $temp );
		$made = $fresh ? $this->build_fresh( $wpdb, $job, $site, $live, $temp ) : $this->build_clean( $wpdb, (array) $job->option( 'parts' ), $live, $temp );

		// 3. Swap.
		$renames = array();
		foreach ( $made as $suffix ) {
			$state['tables'][ $suffix ] = true;
			$renames[]                  = Sql::identifier( $live . $suffix ) . ' TO ' . Sql::identifier( $old . $suffix );
			$renames[]                  = Sql::identifier( $temp . $suffix ) . ' TO ' . Sql::identifier( $live . $suffix );
		}
		$plugins = array_column( Reset::tables( $wpdb, $live ), 'name' );
		$plugins = $fresh ? $plugins : array_values( array_intersect( (array) $job->option( 'tables' ), $plugins ) );
		foreach ( $plugins as $table ) {
			$suffix = substr( $table, strlen( $live ) );
			if ( strlen( $old . $suffix ) > self::NAME_LIMIT ) {
				$job->warn( sprintf( /* translators: %s: a table name */ __( 'The table %s was left as it is: its name is too long to set it aside.', 'siteferry' ), $table ) );
				continue;
			}
			$state['aside'][] = $suffix;
			$renames[]        = Sql::identifier( $live . $suffix ) . ' TO ' . Sql::identifier( $old . $suffix );
		}
		$job->set_state( 'swap', $state );
		$job->save();
		if ( array() !== $renames ) {
			Raw_Query::run( $wpdb, 'RENAME TABLE ' . implode( ', ', $renames ) );
		}
		wp_cache_flush();
		$job->log( 'info', sprintf( '%d tables replaced, %d tables of plugins set aside, %d files and folders moved aside.', count( $made ), count( $state['aside'] ), $moved ) );

		if ( defined( 'SITEFERRY_TEST_FAIL_AFTER_SWAP' ) && SITEFERRY_TEST_FAIL_AFTER_SWAP ) {
			throw new Job_Exception( __( 'Simulated failure after the swap (test).', 'siteferry' ), Job_Exception::STEP );
		}

		$options = Sql::identifier( $live . 'options' );
		$home    = Raw_Query::column( $wpdb, "SELECT option_value FROM $options WHERE option_name = 'home'" );
		if ( ! isset( $home[0] ) || '' === $home[0] ) {
			throw new Job_Exception( __( 'The site has no address after the reset; putting it back as it was.', 'siteferry' ), Job_Exception::STEP );
		}
		Raw_Query::run( $wpdb, "DELETE FROM $options WHERE option_name = 'rewrite_rules'" );
		if ( in_array( 'temporary', (array) $job->option( 'parts' ), true ) ) {
			Raw_Query::run( $wpdb, "DELETE FROM $options WHERE " . Reset::temporary_where( $wpdb ) ); // WordPress and plugins make it again.
		}
		wp_cache_flush();
		if ( function_exists( 'opcache_reset' ) ) {
			Io::quiet( 'opcache_reset' );
		}
		Maintenance::disable();
		if ( $wipe ) {
			$state['swapped'] = true;
			$job->set_state( 'swap', $state );
			$job->set_progress( __( 'Moving files away...', 'siteferry' ) );
			return false;
		}
		$state['done'] = true;
		$job->set_state( 'swap', $state );
		$this->finish( $job, $site, $fresh, count( $state['aside'] ), $moved );
		return true;
	}

	/**
	 * The second part of "Full wipe": plugins, themes and uploads leave. A failure puts them and
	 * the tables back (see cleanup).
	 *
	 * @param Job   $job   The job.
	 * @param array $site  This site's facts.
	 * @param array $state The swap state.
	 */
	private function wipe( Job $job, array $site, array $state ): bool {
		Maintenance::enable();
		$goes  = Reset::wiped(
			$site,
			array(
				'template'   => (string) get_option( 'template' ),
				'stylesheet' => (string) get_option( 'stylesheet' ),
			)
		);
		$paths = array();
		foreach ( $goes as $kind => $names ) {
			foreach ( $names as $name ) {
				$paths[] = $site[ $kind . '_dir' ] . '/' . $name;
			}
		}
		$moved = $this->set_aside( $job, $site, $paths );
		$job->log( 'info', sprintf( '%d files and folders moved aside.', $moved ) );
		if ( defined( 'SITEFERRY_TEST_FAIL_AFTER_WIPE' ) && SITEFERRY_TEST_FAIL_AFTER_WIPE ) {
			throw new Job_Exception( __( 'Simulated failure after the swap (test).', 'siteferry' ), Job_Exception::STEP );
		}
		wp_cache_flush();
		if ( function_exists( 'opcache_reset' ) ) {
			Io::quiet( 'opcache_reset' );
		}
		Maintenance::disable();
		$state['done'] = true;
		$job->set_state( 'swap', $state );
		$this->finish( $job, $site, true, count( $state['aside'] ), $moved );
		return true;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param Job $job The job.
	 */
	public function cleanup( Job $job ): void {
		global $wpdb;

		$state = $job->state( 'swap' );
		if ( empty( $state['started'] ) || ! empty( $state['done'] ) ) {
			return;
		}
		$old = (string) $job->option( 'old_prefix' );
		if ( array() === Raw_Query::column( $wpdb, 'SHOW TABLES LIKE ' . Raw_Query::quote( $wpdb, addcslashes( $old, '_%\\' ) . '%' ) ) ) {
			// The swap (one statement) never happened: no table to put back.
			$state['tables'] = array();
			$state['aside']  = array();
			$job->set_state( 'swap', $state );
		}
		Rollback::run( $job );
		Database_Step::drop_prefixed( $wpdb, (string) $job->option( 'temp_prefix' ) );
	}

	/**
	 * Records the result and the undo point.
	 *
	 * @param Job   $job    The job.
	 * @param array $site   This site's facts.
	 * @param bool  $fresh  Whether it started fresh.
	 * @param int   $tables Tables of plugins set aside.
	 * @param int   $moved  Files and folders set aside.
	 */
	private function finish( Job $job, array $site, bool $fresh, int $tables, int $moved ): void {
		$result          = $job->result();
		$result['reset'] = array(
			'mode'   => (string) $job->option( 'mode' ),
			'parts'  => (array) $job->option( 'parts' ),
			'tables' => $tables,
			'files'  => $moved,
		);
		$job->set_result( $result );
		$home = untrailingslashit( (string) $site['home'] );
		Undo_Copy::keep(
			$job,
			array(
				'kind'   => (string) $job->option( 'mode' ),
				'safety' => isset( $result['safety']['name'] ) ? (string) $result['safety']['name'] : '',
				'backup' => '',
				'time'   => time(),
				'from'   => $home,
				'to'     => $home,
			)
		);
		$job->set_progress( $fresh ? __( 'Site reset', 'siteferry' ) : __( 'Cleaned up', 'siteferry' ), 1, 1 );
	}

	/**
	 * Moves files and folders into the job's rollback folder.
	 *
	 * @param Job      $job   The job.
	 * @param array    $site  This site's facts.
	 * @param string[] $paths Absolute paths.
	 * @return int How many moved.
	 * @throws Job_Exception If one is in use (what moved comes back).
	 */
	private function set_aside( Job $job, array $site, array $paths ): int {
		if ( array() === $paths ) {
			return 0;
		}
		$folder = $job->path( 'rollback' );
		if ( ! is_dir( $folder ) && ! wp_mkdir_p( $folder ) ) {
			throw new Job_Exception( __( 'Cannot create the rollback folder.', 'siteferry' ), Job_Exception::STEP );
		}
		$journal = new Journal( $job->path( Swap_Step::JOURNAL ) );
		foreach ( $paths as $path ) {
			$aside = $folder . '/' . sprintf( '%05d', $journal->count() ) . '-' . basename( $path );
			try {
				Swap_Step::rename( $path, $aside, self::PATIENCE );
			} catch ( Job_Exception $e ) {
				$job->log( 'warning', $e->getMessage() );
				throw new Job_Exception( sprintf( /* translators: %s: a file or folder, such as wp-content/themes/mytheme */ __( '%s is in use by another program (an editor, File Explorer or a backup tool), so nothing was changed. Close it and try again.', 'siteferry' ), Swap_Step::shown( $path, $site ) ), Job_Exception::STEP );
			}
			$journal->add( 'backup', $path, $aside );
		}
		return count( $paths );
	}

	/**
	 * The files and folders that go with the chosen parts.
	 *
	 * @param \wpdb $db   Connection.
	 * @param Job   $job  The job.
	 * @param array $site This site's facts.
	 * @return string[] Absolute paths.
	 */
	private function files( $db, Job $job, array $site ): array {
		$parts = (array) $job->option( 'parts' );
		$paths = array();
		if ( in_array( 'plugins', $parts, true ) ) {
			foreach ( array_keys( Reset::unused_plugins( $site ) ) as $name ) {
				$paths[] = $site['plugins_dir'] . '/' . $name;
			}
		}
		if ( in_array( 'themes', $parts, true ) ) {
			foreach ( array_keys( Reset::unused_themes( $site ) ) as $name ) {
				$paths[] = $site['themes_dir'] . '/' . $name;
			}
		}
		if ( in_array( 'media', $parts, true ) ) {
			$paths = array_merge( $paths, $this->media_files( $db, (string) $site['prefix'], (string) $site['uploads_dir'] ) );
		}
		return $paths;
	}

	/**
	 * The media library's files: the year folders WordPress makes, and the files (with their sizes)
	 * of media kept elsewhere in the uploads folder. Plugins' own folders there stay, and so does
	 * SiteFerry's, with the backups.
	 *
	 * @param \wpdb  $db      Connection.
	 * @param string $prefix  This site's prefix.
	 * @param string $uploads Uploads folder.
	 * @return string[] Absolute paths.
	 */
	private function media_files( $db, string $prefix, string $uploads ): array {
		$paths = array();
		foreach ( is_dir( $uploads ) ? (array) scandir( $uploads ) : array() as $name ) {
			if ( preg_match( '/^(19|20)\d\d$/', (string) $name ) && is_dir( $uploads . '/' . $name ) ) {
				$paths[ $uploads . '/' . $name ] = true;
			}
		}
		$rows = Raw_Query::rows(
			$db,
			'SELECT f.meta_value AS main, d.meta_value AS sizes, b.meta_value AS edits FROM ' . Sql::identifier( $prefix . 'postmeta' ) . ' f'
			. ' LEFT JOIN ' . Sql::identifier( $prefix . 'postmeta' ) . " d ON d.post_id = f.post_id AND d.meta_key = '_wp_attachment_metadata'"
			. ' LEFT JOIN ' . Sql::identifier( $prefix . 'postmeta' ) . " b ON b.post_id = f.post_id AND b.meta_key = '_wp_attachment_backup_sizes'"
			. " WHERE f.meta_key = '_wp_attached_file' AND f.meta_value NOT REGEXP '^(19|20)[0-9][0-9]/'"
		);
		foreach ( $rows as $row ) {
			foreach ( self::attachment_files( (string) $row[0], (string) $row[1], (string) $row[2] ) as $file ) {
				$path = $uploads . '/' . $file;
				if ( is_file( $path ) ) {
					$paths[ $path ] = true;
				}
			}
		}
		return array_keys( $paths );
	}

	/**
	 * One attachment's files, relative to the uploads folder: the file, its sizes, the original.
	 * Paths that leave that folder, or are in SiteFerry's own, are dropped.
	 *
	 * @param string $file    _wp_attached_file.
	 * @param string $data    _wp_attachment_metadata, serialized.
	 * @param string $backups _wp_attachment_backup_sizes, serialized.
	 * @return string[]
	 */
	public static function attachment_files( string $file, string $data, string $backups ): array {
		$read  = static function ( string $text ): array {
			$value = Io::quiet(
				static function () use ( $text ) {
					return unserialize( $text, array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
				}
			);
			return is_array( $value ) ? $value : array();
		};
		$meta  = $read( $data );
		$names = array();
		foreach ( array_merge( isset( $meta['sizes'] ) && is_array( $meta['sizes'] ) ? array_values( $meta['sizes'] ) : array(), array_values( $read( $backups ) ) ) as $size ) {
			if ( is_array( $size ) && isset( $size['file'] ) && is_string( $size['file'] ) ) {
				$names[] = basename( $size['file'] );
			}
		}
		if ( isset( $meta['original_image'] ) && is_string( $meta['original_image'] ) ) {
			$names[] = basename( $meta['original_image'] );
		}
		$folder = dirname( $file );
		$files  = array( $file );
		foreach ( $names as $name ) {
			$files[] = '.' === $folder ? $name : $folder . '/' . $name;
		}
		$safe = array();
		foreach ( array_unique( $files ) as $path ) {
			try {
				$path = \SiteFerry\Archive\Path_Guard::check( $path, false );
			} catch ( \SiteFerry\Archive\Archive_Exception $e ) {
				continue;
			}
			if ( 0 !== stripos( $path, 'siteferry-' ) ) {
				$safe[] = $path;
			}
		}
		return $safe;
	}

	/**
	 * Makes a new table like a live one.
	 *
	 * @param \wpdb  $db     Connection.
	 * @param string $live   Live prefix.
	 * @param string $temp   Temporary prefix.
	 * @param string $suffix Table.
	 * @param string $where  Rows to copy (SQL condition), or '' for none.
	 */
	private function copy_table( $db, string $live, string $temp, string $suffix, string $where ): void {
		$from = Sql::identifier( $live . $suffix );
		$to   = Sql::identifier( $temp . $suffix );
		Raw_Query::run( $db, "CREATE TABLE $to LIKE $from" );
		if ( '' !== $where ) {
			Raw_Query::run( $db, "INSERT INTO $to SELECT * FROM $from WHERE $where" );
		}
	}

	/**
	 * Copies of the tables a clean-up changes, without what goes.
	 *
	 * @param \wpdb    $db    Connection.
	 * @param string[] $parts Chosen parts.
	 * @param string   $live  Live prefix.
	 * @param string   $temp  Temporary prefix.
	 * @return string[] Tables made, without prefix.
	 */
	private function build_clean( $db, array $parts, string $live, string $temp ): array {
		$comments = in_array( 'comments', $parts, true );
		$media    = in_array( 'media', $parts, true );
		$made     = array();
		if ( $media ) {
			$ids = 'SELECT ID FROM ' . Sql::identifier( $live . 'posts' ) . " WHERE post_type = 'attachment'";
			$this->copy_table( $db, $live, $temp, 'postmeta', "post_id NOT IN ( $ids ) AND NOT ( meta_key = '_thumbnail_id' AND meta_value IN ( $ids ) )" );
			$this->copy_table( $db, $live, $temp, 'term_relationships', '1 = 1' );
			Raw_Query::run(
				$db,
				'DELETE r FROM ' . Sql::identifier( $temp . 'term_relationships' ) . ' r JOIN ' . Sql::identifier( $live . 'posts' ) . " p ON p.ID = r.object_id AND p.post_type = 'attachment'"
				. ' JOIN ' . Sql::identifier( $live . 'term_taxonomy' ) . " t ON t.term_taxonomy_id = r.term_taxonomy_id AND t.taxonomy <> 'link_category'"
			);
			$made[] = 'postmeta';
			$made[] = 'term_relationships';
		}
		if ( $comments ) {
			$goes = Reset::comments_where( $db );
			$this->copy_table( $db, $live, $temp, 'comments', "NOT ( $goes )" );
			$this->copy_table( $db, $live, $temp, 'commentmeta', 'comment_id NOT IN ( SELECT comment_ID FROM ' . Sql::identifier( $live . 'comments' ) . " WHERE $goes )" );
			$made[] = 'comments';
			$made[] = 'commentmeta';
		}
		if ( $comments || $media ) {
			$posts = Sql::identifier( $temp . 'posts' );
			$this->copy_table( $db, $live, $temp, 'posts', $media ? "post_type <> 'attachment'" : '1 = 1' );
			if ( $comments ) {
				Raw_Query::run( $db, "UPDATE $posts p SET p.comment_count = ( SELECT COUNT(*) FROM " . Sql::identifier( $temp . 'comments' ) . " c WHERE c.comment_post_ID = p.ID AND c.comment_approved = '1' ) WHERE p.comment_count <> 0" );
			}
			$made[] = 'posts';
		}
		return $made;
	}

	/**
	 * WordPress's tables as on a new site, with this site's address, name and the user's account.
	 *
	 * WordPress's own functions fill them: they write to whatever tables $wpdb names, which are the
	 * temporary ones while this runs.
	 *
	 * @param \wpdb  $db   Connection.
	 * @param Job    $job  The job.
	 * @param array  $site This site's facts.
	 * @param string $live Live prefix.
	 * @param string $temp Temporary prefix.
	 * @return string[] Tables made, without prefix.
	 * @throws Job_Exception If the user is not there any more.
	 */
	private function build_fresh( $db, Job $job, array $site, string $live, string $temp ): array {
		$user  = (int) $job->option( 'user' );
		$have  = array_flip( Raw_Query::column( $db, 'SHOW TABLES LIKE ' . Raw_Query::quote( $db, addcslashes( $live, '_%\\' ) . '%' ) ) );
		$made  = array();
		$quote = static function ( string $text ) use ( $db ): string {
			return Raw_Query::quote( $db, $text );
		};
		foreach ( Reset::CORE as $suffix ) {
			if ( ! isset( $have[ $live . $suffix ] ) ) {
				continue;
			}
			$where = '';
			if ( 'users' === $suffix ) {
				$where = 'ID = ' . $user;
			} elseif ( 'usermeta' === $suffix ) {
				$where = 'user_id = ' . $user . ' AND ( meta_key IN (' . implode( ', ', array_map( $quote, self::KEEP_USER_META ) ) . ') OR meta_key LIKE ' . $quote( 'siteferry\\_%' ) . ' )';
			}
			$this->copy_table( $db, $live, $temp, $suffix, $where );
			$made[] = $suffix;
		}
		if ( $user <= 0 || array( (string) $user ) !== Raw_Query::column( $db, 'SELECT ID FROM ' . Sql::identifier( $temp . 'users' ) ) ) {
			throw new Job_Exception( __( 'Your user account could not be found, so the site was not reset.', 'siteferry' ), Job_Exception::STEP );
		}

		$keep = array();
		foreach ( Raw_Query::rows( $db, 'SELECT option_name, option_value FROM ' . Sql::identifier( $live . 'options' ) . ' WHERE option_name IN (' . implode( ', ', array_map( $quote, self::KEEP_OPTIONS ) ) . ')' ) as $row ) {
			$keep[ (string) $row[0] ] = (string) $row[1];
		}
		$theme               = Reset::fresh_theme( $site );
		$keep['template']    = $theme['template'];
		$keep['stylesheet']  = $theme['stylesheet'];

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$roles = isset( $GLOBALS['wp_roles'] ) ? $GLOBALS['wp_roles'] : null;
		$was   = $db->set_prefix( $temp );
		try {
			wp_cache_flush();
			$GLOBALS['wp_roles'] = new \WP_Roles(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- WordPress's roles are made anew in the new table; put back below.
			populate_options( $keep );
			populate_roles();
			wp_install_defaults( $user );
		} finally {
			$db->set_prefix( $was );
			$GLOBALS['wp_roles'] = $roles; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			wp_cache_flush();
		}

		// Names that hold the prefix, and values a plugin's filter may have changed on the way in.
		$options = Sql::identifier( $temp . 'options' );
		$meta    = Sql::identifier( $temp . 'usermeta' );
		Raw_Query::run( $db, "UPDATE $options SET option_name = " . $quote( $live . 'user_roles' ) . ' WHERE option_name = ' . $quote( $temp . 'user_roles' ) );
		foreach ( $keep as $name => $value ) {
			Raw_Query::run( $db, "INSERT INTO $options (option_name, option_value, autoload) VALUES (" . $quote( $name ) . ', ' . $quote( $value ) . ", 'yes') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)" );
		}
		Raw_Query::run( $db, "UPDATE $options SET option_value = 'a:0:{}' WHERE option_name = 'active_plugins'" );
		Raw_Query::run( $db, "DELETE FROM $meta WHERE meta_key IN (" . $quote( $live . 'capabilities' ) . ', ' . $quote( $live . 'user_level' ) . ')' );
		Raw_Query::run( $db, "INSERT INTO $meta (user_id, meta_key, meta_value) VALUES ($user, " . $quote( $live . 'capabilities' ) . ", 'a:1:{s:13:\"administrator\";b:1;}'), ($user, " . $quote( $live . 'user_level' ) . ", '10')" );
		Swap_Step::keep_own_settings( $db, $temp, $live, (string) $job->option( 'own_plugin' ) );

		$ready = Raw_Query::column( $db, "SELECT COUNT(*) FROM $options WHERE option_name IN ('siteurl', 'home', " . $quote( $live . 'user_roles' ) . ") AND option_value <> ''" );
		if ( 3 !== (int) ( $ready[0] ?? 0 ) ) {
			throw new Job_Exception( __( 'WordPress could not prepare the new tables, so the site was not reset.', 'siteferry' ), Job_Exception::STEP );
		}
		return $made;
	}
}
