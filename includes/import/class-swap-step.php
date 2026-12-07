<?php
/**
 * Import step: switch the site over to the imported tables and files.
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
use SiteFerry\Jobs\Slice_Budget;
use SiteFerry\Jobs\Step;
use SiteFerry\Security\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Under maintenance mode, in one request:
 *
 * 1. moves every live item the backup replaces (or the media it does not have) aside, before
 *    anything else changes (journalled). On Windows a folder cannot be moved while a program
 *    watches a folder in it (an editor with one of its files open) or has a file in it open: each
 *    move is tried again for a few seconds, then such a folder stays and its contents go aside
 *    one by one (the backup's contents later go into it the same way). Only a file a program
 *    keeps open stops this: everything moved so far goes straight back, maintenance mode ends and
 *    the step waits for the program (the next slice tries again, for up to WAIT_LIMIT) with the
 *    site unchanged;
 * 2. copies SiteFerry's own settings into the imported options and keeps SiteFerry active;
 * 3. swaps the tables with one RENAME TABLE statement (atomic): each live table that the backup
 *    replaces becomes <old prefix><name>, each temporary table takes its place. Live tables the
 *    backup does not contain are left alone;
 * 4. moves the staged files into place (journalled);
 * 5. checks the result, clears caches and rewrite rules, and leaves maintenance mode.
 *
 * Any failure after step 1 triggers Rollback, which reverses the moves and the renames.
 */
final class Swap_Step implements Step {

	const JOURNAL = 'swap.journal';

	/** Seconds to keep trying to move a live item aside as a whole. */
	const ASIDE_PATIENCE = 3.0;

	/** Seconds to keep trying to move one item of a folder whose contents go aside one by one. */
	const ITEM_PATIENCE = 1.0;

	/** Seconds to keep trying to move a staged item into place. */
	const MOVE_PATIENCE = 10.0;

	/** Seconds to wait, over several slices, for a program to let go of a file before giving up. */
	const WAIT_LIMIT = 180;

	/**
	 * Live folders that stay in place while their contents go aside one by one, because they cannot
	 * be moved as a whole (path => true). The backup's contents go into them the same way.
	 *
	 * @var array<string,bool>
	 */
	private $kept = array();

	/**
	 * {@inheritDoc}
	 *
	 * @param Job          $job    The job.
	 * @param Slice_Budget $budget Work limit (unused: the swap is done in one go).
	 * @throws Job_Exception On any failure (the runner then rolls back).
	 */
	public function run( Job $job, Slice_Budget $budget ): bool {
		global $wpdb;

		$state = $job->state( 'swap' );
		if ( ! empty( $state['done'] ) ) {
			return true;
		}
		self::more_time();

		$site    = $job->option( 'site' );
		$inspect = $job->state( 'inspect' );
		$temp    = (string) $job->option( 'temp_prefix' );
		$old     = (string) $job->option( 'old_prefix' );
		$live    = (string) $site['prefix'];
		$first   = empty( $state['waiting'] );
		$plan    = $this->plan( $job, $site, $inspect, $first );

		Maintenance::enable();
		$state = array_merge(
			$state,
			array(
				'started' => true,
				'done'    => false,
				'tables'  => array(),
			)
		);
		$job->set_state( 'swap', $state );
		$job->save();
		if ( $first ) {
			$job->log( 'info', 'Maintenance mode on; swapping tables and files.' );
		}

		// 1. What the backup replaces goes aside before anything else changes.
		$rollback = self::rollback_folder( $job );
		$journal  = new Journal( $job->path( self::JOURNAL ) );
		$busy     = $this->set_aside( $plan, $journal, $rollback, $job, $site );
		if ( null !== $busy ) {
			return $this->wait( $job, $state, $busy[0], $busy[1], $site );
		}
		if ( ! $first ) {
			$job->log( 'info', 'The folder is free again; swapping tables and files.' );
		}
		unset( $state['waiting'] );
		$job->set_state( 'swap', $state );

		// SiteFerry's settings travel into the imported options table, when there is one (a partial
		// restore may leave the options, or the whole database, as they are).
		$loaded = (array) $job->state( 'database' )['tables'];
		if ( in_array( $temp . 'options', $loaded, true ) ) {
			self::keep_own_settings( $wpdb, $temp, $live, (string) $job->option( 'own_plugin' ) );
		}
		self::keep_network_activation( $wpdb, $temp, $loaded, (bool) $job->option( 'own_network', false ) );

		// 3. Tables.
		$existing = array_flip( Raw_Query::column( $wpdb, 'SHOW TABLES LIKE ' . Raw_Query::quote( $wpdb, addcslashes( $live, '_%\\' ) . '%' ) ) );
		$renames  = array();
		foreach ( $loaded as $table ) {
			$suffix                     = substr( $table, strlen( $temp ) );
			$state['tables'][ $suffix ] = isset( $existing[ $live . $suffix ] );
			if ( $state['tables'][ $suffix ] ) {
				$renames[] = Sql::identifier( $live . $suffix ) . ' TO ' . Sql::identifier( $old . $suffix );
			}
			$renames[] = Sql::identifier( $table ) . ' TO ' . Sql::identifier( $live . $suffix );
		}
		// A network: the tables of subsites the backup does not have (made after it) go aside too,
		// so a subsite made later with the same number starts empty. They come back on a rollback.
		$state['aside'] = array();
		if ( ! empty( $inspect['network'] ) ) {
			$ids = array_column( (array) $inspect['network']['blogs'], 'id' );
			foreach ( array_keys( $existing ) as $table ) {
				$suffix = substr( (string) $table, strlen( $live ) );
				if ( preg_match( '/^(\d+)_/', $suffix, $match ) && ! in_array( (int) $match[1], $ids, true ) && ! isset( $state['tables'][ $suffix ] ) ) {
					$state['aside'][] = $suffix;
					$renames[]        = Sql::identifier( $live . $suffix ) . ' TO ' . Sql::identifier( $old . $suffix );
				}
			}
			if ( array() !== $state['aside'] ) {
				$job->log( 'info', sprintf( '%d tables of subsites that are not in the backup set aside.', count( $state['aside'] ) ) );
			}
		}
		$job->set_state( 'swap', $state );
		$job->save();
		if ( array() !== $renames ) {
			Raw_Query::run( $wpdb, 'RENAME TABLE ' . implode( ', ', $renames ) );
			wp_cache_flush();
		}
		$job->log( 'info', sprintf( 'Tables swapped (%d).', count( $state['tables'] ) ) );

		// 4. Files: the staged items go into place; into a folder that stayed, item by item.
		$moved = 0;
		foreach ( $plan as $move ) {
			if ( null === $move[0] ) {
				continue;
			}
			if ( isset( $this->kept[ $move[1] ] ) ) {
				if ( ! is_dir( $move[0] ) || is_link( $move[0] ) ) {
					throw new Job_Exception( sprintf( /* translators: %s: a folder, such as wp-content/themes/mytheme */ __( 'Cannot replace %s: a program keeps it open.', 'siteferry' ), self::shown( $move[1], $site ) ), Job_Exception::STEP );
				}
				$moved += $this->merge( $move[0], $move[1], $journal, $rollback );
				continue;
			}
			$this->move( $move[0], $move[1], $journal, $rollback );
			++$moved;
		}
		$job->log( 'info', sprintf( 'Files moved into place (%d items).', $moved ) );
		$this->note_empty( $job, $site );

		if ( defined( 'SITEFERRY_TEST_FAIL_AFTER_SWAP' ) && SITEFERRY_TEST_FAIL_AFTER_SWAP ) {
			throw new Job_Exception( __( 'Simulated failure after the swap (test).', 'siteferry' ), Job_Exception::STEP );
		}

		// 5. Check, clean caches, reopen the site.
		$home = Raw_Query::column( $wpdb, 'SELECT option_value FROM ' . Sql::identifier( $live . 'options' ) . " WHERE option_name = 'home'" );
		if ( ! isset( $home[0] ) || untrailingslashit( (string) $home[0] ) !== untrailingslashit( (string) $inspect['target']['home'] ) ) {
			throw new Job_Exception( __( 'After the swap the site address is not the expected one; rolling back.', 'siteferry' ), Job_Exception::STEP );
		}
		Raw_Query::run( $wpdb, 'DELETE FROM ' . Sql::identifier( $live . 'options' ) . " WHERE option_name = 'rewrite_rules'" );
		wp_cache_flush();
		if ( function_exists( 'opcache_reset' ) ) {
			Io::quiet( 'opcache_reset' );
		}
		Maintenance::disable();

		$state['done'] = true;
		$job->set_state( 'swap', $state );
		$job->set_progress( __( 'Site switched over', 'siteferry' ) );
		$job->log( 'info', 'Swap complete; maintenance mode off.' );
		return true;
	}

	/**
	 * Undoes a swap that did not complete.
	 *
	 * @param Job $job The job.
	 */
	public function cleanup( Job $job ): void {
		Rollback::run( $job );
	}

	/**
	 * Copies siteferry_* options from the live site into the imported options (settings and
	 * storage credentials stay with this site) and keeps SiteFerry active if it is now.
	 *
	 * @param \wpdb  $db     Connection.
	 * @param string $temp   Temporary prefix.
	 * @param string $live   Live prefix.
	 * @param string $plugin SiteFerry's basename if it is active, else ''.
	 */
	public static function keep_own_settings( $db, string $temp, string $live, string $plugin ): void {
		$imported = Sql::identifier( $temp . 'options' );
		$current  = Sql::identifier( $live . 'options' );
		Raw_Query::run(
			$db,
			"INSERT INTO $imported (option_name, option_value, autoload) SELECT option_name, option_value, autoload FROM $current"
			. ' WHERE option_name LIKE ' . Raw_Query::quote( $db, 'siteferry\\_%' )
			. ' ON DUPLICATE KEY UPDATE option_value = VALUES(option_value), autoload = VALUES(autoload)'
		);

		if ( '' === $plugin ) {
			return;
		}
		$value  = Raw_Query::column( $db, "SELECT option_value FROM $imported WHERE option_name = 'active_plugins'" );
		$active = isset( $value[0] ) ? Io::quiet(
			static function () use ( $value ) {
				return unserialize( (string) $value[0], array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
			}
		) : array();
		$active = is_array( $active ) ? array_values( $active ) : array();
		if ( ! in_array( $plugin, $active, true ) ) {
			$active[] = $plugin;
			$data     = serialize( $active ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
			if ( isset( $value[0] ) ) {
				Raw_Query::run( $db, "UPDATE $imported SET option_value = " . Raw_Query::quote( $db, $data ) . " WHERE option_name = 'active_plugins'" );
			} else {
				Raw_Query::run( $db, "INSERT INTO $imported (option_name, option_value, autoload) VALUES ('active_plugins', " . Raw_Query::quote( $db, $data ) . ", 'yes')" );
			}
		}
	}

	/**
	 * A network: SiteFerry stays network-activated when it was.
	 *
	 * @param \wpdb    $db             Connection.
	 * @param string   $temp           Temporary prefix.
	 * @param string[] $loaded         Loaded temporary tables.
	 * @param bool     $network_active Whether SiteFerry is network-activated here.
	 */
	public static function keep_network_activation( $db, string $temp, array $loaded, bool $network_active ): void {
		$plugin = \SiteFerry\Plugin::basename();
		// A network: SiteFerry stays network-activated if it was.
		if ( $network_active && in_array( $temp . 'sitemeta', (array) $loaded, true ) ) {
			$meta    = Sql::identifier( $temp . 'sitemeta' );
			$value   = Raw_Query::column( $db, "SELECT meta_value FROM $meta WHERE meta_key = 'active_sitewide_plugins'" );
			$plugins = isset( $value[0] ) ? Io::quiet(
				static function () use ( $value ) {
					return unserialize( (string) $value[0], array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
				}
			) : array();
			$plugins = is_array( $plugins ) ? $plugins : array();
			if ( '' !== $plugin && ! isset( $plugins[ $plugin ] ) ) {
				$plugins[ $plugin ] = time();
				$data               = serialize( $plugins ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
				if ( isset( $value[0] ) ) {
					Raw_Query::run( $db, "UPDATE $meta SET meta_value = " . Raw_Query::quote( $db, $data ) . " WHERE meta_key = 'active_sitewide_plugins'" );
				} else {
					Raw_Query::run( $db, "INSERT INTO $meta (site_id, meta_key, meta_value) VALUES (1, 'active_sitewide_plugins', " . Raw_Query::quote( $db, $data ) . ')' );
				}
			}
		}
	}

	/**
	 * Puts back what went aside, reopens the site and waits for the program that has a folder
	 * open: the next slice tries again. After WAIT_LIMIT, or at once where waiting cannot help
	 * (not Windows), the restore stops with the site unchanged.
	 *
	 * @param Job       $job   The job.
	 * @param array     $state Swap state.
	 * @param string    $path  The live item (a file, normally) that could not be moved aside.
	 * @param Throwable $error Why.
	 * @param array     $site  This site's facts.
	 * @throws Job_Exception When it is time to give up, or if something cannot be put back (then
	 *                       the runner's rollback tries again).
	 */
	private function wait( Job $job, array $state, string $path, \Throwable $error, array $site ): bool {
		Rollback::put_back( $job );
		$waiting          = isset( $state['waiting']['since'] );
		$since            = $waiting ? (int) $state['waiting']['since'] : time();
		$state['started'] = false;
		$state['waiting'] = array(
			'since' => $since,
			'item'  => $path,
		);
		$job->set_state( 'swap', $state );
		$job->save();
		Maintenance::disable();
		$shown = self::shown( $path, $site );
		if ( PHP_OS_FAMILY !== 'Windows' ) {
			throw new Job_Exception( $error->getMessage() . ' ' . __( 'Nothing on this site was changed.', 'siteferry' ), Job_Exception::STEP );
		}
		if ( time() - $since >= self::WAIT_LIMIT ) {
			throw new Job_Exception( sprintf( /* translators: %s: a file, such as wp-content/themes/mytheme/logo.psd */ __( '%s stayed open in another program, so nothing on this site was changed. Close that program and restore again.', 'siteferry' ), $shown ), Job_Exception::STEP );
		}
		if ( ! $waiting ) {
			$job->log( 'warning', sprintf( '%s is open in another program (%s). Everything was put back; waiting for it.', $shown, $error->getMessage() ) );
		}
		$job->set_progress( sprintf( /* translators: %s: a file, such as wp-content/themes/mytheme/logo.psd */ __( 'Waiting for %s: another program has it open, such as an image or document editor, or a program running from that folder. Close it and the restore goes on by itself. Nothing on this site has changed yet.', 'siteferry' ), $shown ) );
		usleep( 2000000 ); // A pause with the site open, before the next slice tries again.
		return false;
	}

	/**
	 * Moves aside every live item the plan replaces or removes.
	 *
	 * A folder that cannot be moved as a whole (on Windows: a program watches a folder in it, such
	 * as an editor with one of its files open, or has a file in it open) stays, and its contents go
	 * aside one by one; a folder in it that cannot be moved either is emptied the same way. Only a
	 * file that a program keeps open stops this.
	 *
	 * @param array<int,array{0:?string,1:string}> $plan     The moves.
	 * @param Journal                              $journal  Journal.
	 * @param string                               $rollback Rollback folder.
	 * @param Job                                  $job      The job.
	 * @param array                                $site     This site's facts.
	 * @return array{0:string,1:Throwable}|null The item a program keeps open and why, or null when all went aside.
	 */
	private function set_aside( array $plan, Journal $journal, string $rollback, Job $job, array $site ): ?array {
		$this->kept = array();
		foreach ( $plan as $move ) {
			$to = $move[1];
			if ( ! file_exists( $to ) && ! is_link( $to ) ) {
				continue;
			}
			$aside = $rollback . '/' . sprintf( '%05d', $journal->count() ) . '-' . basename( $to );
			try {
				self::rename( $to, $aside, self::ASIDE_PATIENCE );
			} catch ( Job_Exception $e ) {
				$busy = is_dir( $to ) && ! is_link( $to ) ? $this->aside_items( $to, $aside, $journal ) : $to;
				if ( null !== $busy ) {
					return array( $busy, $e );
				}
				$job->log( 'info', sprintf( '%s could not be moved as a whole (a program is watching a folder in it, such as an editor with one of its files open); what is in it was moved aside item by item.', self::shown( $to, $site ) ) );
				continue;
			}
			$journal->add( 'backup', $to, $aside );
		}
		return null;
	}

	/**
	 * Moves a folder's contents aside one by one; the folder stays. A folder in it that cannot be
	 * moved is emptied the same way and stays too.
	 *
	 * @param string  $dir     Live folder.
	 * @param string  $aside   Where its contents go.
	 * @param Journal $journal Journal.
	 * @return string|null The item a program keeps open, or null when everything went aside.
	 * @throws Job_Exception If a folder cannot be created.
	 */
	private function aside_items( string $dir, string $aside, Journal $journal ): ?string {
		if ( ! is_dir( $aside ) && ! mkdir( $aside, 0755, true ) && ! is_dir( $aside ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
			throw new Job_Exception( sprintf( /* translators: %s: parent */ __( 'Cannot create the folder %s.', 'siteferry' ), $aside ), Job_Exception::STEP );
		}
		$this->kept[ $dir ] = true;
		foreach ( self::entries( $dir ) as $name ) {
			$from = $dir . '/' . $name;
			$to   = $aside . '/' . $name;
			try {
				self::rename( $from, $to, self::ITEM_PATIENCE );
			} catch ( Job_Exception $e ) {
				if ( is_link( $from ) || ! is_dir( $from ) ) {
					return $from;
				}
				$busy = $this->aside_items( $from, $to, $journal );
				if ( null !== $busy ) {
					return $busy;
				}
				continue;
			}
			$journal->add( 'backup', $from, $to );
		}
		return null;
	}

	/**
	 * Moves a staged folder's contents, item by item, into a live folder that stayed in place.
	 *
	 * @param string  $from     Staged folder.
	 * @param string  $into     Live folder that stayed.
	 * @param Journal $journal  Journal.
	 * @param string  $rollback Rollback folder.
	 * @return int Items moved.
	 */
	private function merge( string $from, string $into, Journal $journal, string $rollback ): int {
		$moved = 0;
		foreach ( self::entries( $from ) as $name ) {
			$source = $from . '/' . $name;
			$target = $into . '/' . $name;
			if ( isset( $this->kept[ $target ] ) && is_dir( $source ) && ! is_link( $source ) ) {
				$moved += $this->merge( $source, $target, $journal, $rollback );
				continue;
			}
			$this->move( $source, $target, $journal, $rollback );
			++$moved;
		}
		return $moved;
	}

	/**
	 * Folders that stayed in place but are not in the backup are left empty: says so once.
	 *
	 * @param Job   $job  The job.
	 * @param array $site This site's facts.
	 */
	private function note_empty( Job $job, array $site ): void {
		$empty = array();
		foreach ( array_keys( $this->kept ) as $dir ) {
			if ( is_dir( $dir ) && array() === self::entries( $dir ) ) {
				$empty[] = self::shown( $dir, $site );
			}
		}
		if ( array() !== $empty ) {
			$job->warn( sprintf( /* translators: %s: list of folders, such as wp-content/themes/mytheme/old */ __( 'These folders are not in the backup but stayed, empty, because a program was watching them: %s. Delete them once that program is closed.', 'siteferry' ), implode( ', ', $empty ) ) );
		}
	}

	/**
	 * The moves of this restore: each staged wp-content item with the live path it goes to, and
	 * live items that only go aside ([null, path]: media the backup does not have).
	 *
	 * Plugins, themes and (if chosen) must-use plugins are moved one by one, so SiteFerry itself
	 * and items the backup does not contain stay. The media folder is replaced item by item: what
	 * the backup does not contain goes aside, except SiteFerry's storage folder (with this job's
	 * own files), which stays. Other top-level items are replaced whole. Server-specific drop-ins
	 * are only copied when asked for.
	 *
	 * @param Job   $job     The job.
	 * @param array $site    This site's facts.
	 * @param array $inspect Inspection state.
	 * @param bool  $note    Whether to log what is left out (once, not on every try).
	 * @return array<int,array{0:?string,1:string}>
	 */
	private function plan( Job $job, array $site, array $inspect, bool $note ): array {
		$staged = Extract_Step::staging( $job ) . '/wp-content';
		if ( ! is_dir( $staged ) ) {
			return array();
		}

		$source_content = (string) $inspect['source']['wp_content_dir'];
		$groups         = array(
			self::relative( (string) $inspect['plugins'], $source_content, 'plugins' ) => array( $site['plugins_dir'], true ),
			self::relative( (string) $inspect['themes'], $source_content, 'themes' )   => array( $site['themes_dir'], true ),
			self::relative( (string) $inspect['source']['uploads_dir'], $source_content, 'uploads' ) => array( $site['uploads_dir'], false ),
		);
		if ( $job->option( 'include_mu_plugins' ) ) {
			$groups['mu-plugins'] = array( \SiteFerry\Paths::mu_plugins(), true );
		}
		$skip_plugins = array( (string) $job->option( 'own_folder' ), 'siteferry' );
		$plugins_name = self::relative( (string) $inspect['plugins'], $source_content, 'plugins' );
		$uploads_name = self::relative( (string) $inspect['source']['uploads_dir'], $source_content, 'uploads' );
		$moves        = array();

		foreach ( self::entries( $staged ) as $name ) {
			$from = $staged . '/' . $name;
			if ( 0 === strpos( $name, 'siteferry-' ) ) {
				continue;
			}
			if ( 'mu-plugins' === $name && ! $job->option( 'include_mu_plugins' ) ) {
				if ( $note ) {
					$job->log( 'info', 'Must-use plugins in the backup were not copied (not chosen).' );
				}
				continue;
			}
			if ( in_array( $name, Import::DROP_INS, true ) && ! $job->option( 'include_drop_ins' ) ) {
				if ( $note ) {
					$job->warn( sprintf( /* translators: %s: a file or backup name */ __( 'The drop-in wp-content/%s was not copied; it is tied to the old server. Copy it yourself if this server needs it.', 'siteferry' ), $name ) );
				}
				continue;
			}
			if ( isset( $groups[ $name ] ) ) {
				list( $into, $each ) = $groups[ $name ];
				if ( $name === $uploads_name ) {
					$moves = array_merge( $moves, $this->plan_uploads( $from, $into ) );
					continue;
				}
				if ( ! $each ) {
					$moves[] = array( $from, $into );
					continue;
				}
				foreach ( self::entries( $from ) as $entry ) {
					if ( $name === $plugins_name && in_array( $entry, $skip_plugins, true ) ) {
						continue;
					}
					$moves[] = array( $from . '/' . $entry, $into . '/' . $entry );
				}
				continue;
			}
			$moves[] = array( $from, $site['wp_content_dir'] . '/' . $name );
		}
		return $moves;
	}

	/**
	 * The media folder is replaced item by item. SiteFerry's storage folders stay (this job's
	 * files are in one of them); every other item the backup does not have goes aside.
	 *
	 * @param string $from Staged media folder.
	 * @param string $into Live media folder.
	 * @return array<int,array{0:?string,1:string}>
	 */
	private function plan_uploads( string $from, string $into ): array {
		$moves  = array();
		$staged = array();
		foreach ( self::entries( $from ) as $entry ) {
			if ( 0 === strpos( $entry, 'siteferry-' ) ) {
				continue;
			}
			$staged[ $entry ] = true;
			$moves[]          = array( $from . '/' . $entry, $into . '/' . $entry );
		}
		foreach ( self::entries( $into ) as $entry ) {
			if ( isset( $staged[ $entry ] ) || preg_match( Storage::NAME_PATTERN, $entry ) ) {
				continue;
			}
			$moves[] = array( null, $into . '/' . $entry );
		}
		return $moves;
	}

	/**
	 * Moves one item into place, moving any existing item aside first (normally done already).
	 *
	 * @param string  $from     Staged path.
	 * @param string  $to       Live path.
	 * @param Journal $journal  Journal.
	 * @param string  $rollback Rollback folder.
	 * @throws Job_Exception If a rename fails.
	 */
	private function move( string $from, string $to, Journal $journal, string $rollback ): void {
		if ( file_exists( $to ) || is_link( $to ) ) {
			$aside = $rollback . '/' . sprintf( '%05d', $journal->count() ) . '-' . basename( $to );
			self::rename( $to, $aside, self::MOVE_PATIENCE );
			$journal->add( 'backup', $to, $aside );
		}
		$parent = dirname( $to );
		if ( ! is_dir( $parent ) && ! mkdir( $parent, 0755, true ) && ! is_dir( $parent ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
			throw new Job_Exception( sprintf( /* translators: %s: parent */ __( 'Cannot create the folder %s.', 'siteferry' ), $parent ), Job_Exception::STEP );
		}
		self::rename( $from, $to, self::MOVE_PATIENCE );
		$journal->add( 'install', $from, $to );
	}

	/**
	 * Renames, trying again for a while, or throws. On Windows a folder cannot be renamed while a
	 * program has a file in it open: a virus scanner or search indexer looking at new files, a
	 * request that was already loading a plugin when maintenance mode began, an editor or File
	 * Explorer. The first ones let go within moments.
	 *
	 * @param string $from     From.
	 * @param string $to       To.
	 * @param float  $patience Seconds to keep trying.
	 * @throws Job_Exception On failure.
	 */
	public static function rename( string $from, string $to, float $patience = 0.0 ): void {
		$until = microtime( true ) + $patience;
		$pause = 50000; // Microseconds, doubled after each try up to one second.
		for ( ;; ) {
			$done = Io::quiet(
				static function () use ( $from, $to ) {
					return rename( $from, $to ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
				}
			);
			if ( $done ) {
				return;
			}
			clearstatcache();
			if ( microtime( true ) + $pause / 1000000 > $until || ( ! file_exists( $from ) && ! is_link( $from ) ) ) {
				break;
			}
			usleep( $pause );
			$pause = min( 1000000, $pause * 2 );
		}
		throw new Job_Exception( sprintf( /* translators: 1: a folder path, 2: a folder path */ __( 'Cannot move %1$s to %2$s (a file inside may be in use).', 'siteferry' ), $from, $to ), Job_Exception::STEP );
	}

	/**
	 * Gives this request time to wait for programs that keep files open (on Windows the time
	 * limit counts waiting too).
	 */
	public static function more_time(): void {
		Io::quiet(
			static function () {
				return set_time_limit( 300 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- moving folders may wait for a program to let go of them.
			}
		);
	}

	/**
	 * The job's rollback folder, created if needed.
	 *
	 * @param Job $job The job.
	 * @throws Job_Exception If it cannot be created.
	 */
	private static function rollback_folder( Job $job ): string {
		$rollback = $job->path( 'rollback' );
		if ( ! is_dir( $rollback ) && ! mkdir( $rollback, 0755, true ) && ! is_dir( $rollback ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
			throw new Job_Exception( __( 'Cannot create the rollback folder.', 'siteferry' ), Job_Exception::STEP );
		}
		return $rollback;
	}

	/**
	 * A live path as people know it: "wp-content/themes/mytheme".
	 *
	 * @param string $path Absolute path.
	 * @param array  $site This site's facts.
	 */
	public static function shown( string $path, array $site ): string {
		$path    = str_replace( '\\', '/', $path );
		$content = rtrim( str_replace( '\\', '/', (string) ( $site['wp_content_dir'] ?? '' ) ), '/' );
		if ( '' !== $content && 0 === strpos( $path, $content . '/' ) ) {
			return basename( $content ) . '/' . substr( $path, strlen( $content ) + 1 );
		}
		return $path;
	}

	/**
	 * Names in a folder without "." and "..".
	 *
	 * @param string $dir Folder.
	 * @return string[]
	 */
	private static function entries( string $dir ): array {
		$names = is_dir( $dir ) ? scandir( $dir ) : false;
		return false === $names ? array() : array_values( array_diff( $names, array( '.', '..' ) ) );
	}

	/**
	 * Path of a source folder relative to the source wp-content, or a default.
	 *
	 * @param string $path     Absolute source path.
	 * @param string $content  Absolute source wp-content path.
	 * @param string $fallback Default name.
	 */
	private static function relative( string $path, string $content, string $fallback ): string {
		$prefix = rtrim( $content, '/' ) . '/';
		return '' !== $path && 0 === stripos( $path, $prefix ) ? substr( $path, strlen( $prefix ) ) : $fallback;
	}
}
