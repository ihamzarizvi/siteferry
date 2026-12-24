<?php
/**
 * What changed in the staging copy's tables, and bringing it to the live ones.
 *
 * @package SiteFerry
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

namespace SiteFerry\Staging;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text: they are returned as JSON (the admin page shows them with textContent), printed by WP-CLI or sent in plain-text emails, never echoed into HTML.

use SiteFerry\Database\Raw_Query;
use SiteFerry\Database\Replacer;
use SiteFerry\Database\Sql;
use SiteFerry\Database\Table_Replacer;
use SiteFerry\Jobs\Job_Exception;

defined( 'ABSPATH' ) || exit;

/**
 * A three-way comparison, row by row. When a copy is made, fingerprints of every row are kept in
 * the table "sfbase" next to the staging tables: of the row as it was on the live site, and as it
 * is in the copy (with the copy's addresses). Later:
 *
 * - a row is changed in the copy when its fingerprint is not the copy's any more;
 * - it can be brought over when the live row still is what it was. If the live row changed too,
 *   that is a conflict, and the user chose which side wins (the live site unless said otherwise);
 * - everything else on the live site stays, whatever was added there meanwhile.
 *
 * Comments, orders, form entries, logs and sessions are never brought over: what visitors do is
 * the live site's. New rows of the copy get numbers far above the live site's (reserve()), so a new
 * page here and a new order there never share one; if they do after all, nothing is changed.
 *
 * All helper tables carry the staging prefix and go with the copy.
 */
final class Push_Tables {

	/** Helper tables, after the staging prefix. */
	const BASE      = 'sfbase';
	const CHANGES   = 'sfchg';
	const NOW       = 'sfnow';
	const CONFLICTS = 'sfconf';
	const ROWS      = 'sfrows';
	const GONE      = 'sfgone';
	const HELPERS   = '/^sf(base|chg|now|conf|gone|rows\d+)$/';

	/** What happened to a row in the copy. */
	const ADDED   = 1;
	const CHANGED = 2;
	const DELETED = 3;

	/** What to do with it. */
	const SKIP      = 0;
	const APPLY     = 1;
	const CONFLICT  = 2;
	const COLLISION = 3;

	/** Tables that visitors, orders, forms, logs and queues fill: the live site's always stay. */
	const LIVE_ONLY = '/^(comments|commentmeta|actionscheduler_|woocommerce_(sessions|order_|payment_token|api_keys|downloadable_|log)|wc_(orders|order_|customer_lookup|download_log|reserved_stock|webhooks|admin_note|rate_limits)|gf_(entry|form_view|draft)|rg_lead|rg_incomplete|wpforms_(entr|tasks|payment|logs)|e_submissions|e_events|fluentform_(submission|entry|logs)|frm_item|nf3_upgrades|redirection_(logs|404)|simple_history|wsal_|wf|statistics_|matomo_|mailpoet_(statistics|sending|scheduled|log)|siteferry)/';

	/** Posts that are records of the live site, or only WordPress's own clutter. */
	const LIVE_POSTS = array( 'revision', 'shop_order', 'shop_order_refund', 'shop_order_placehold', 'shop_subscription', 'flamingo_inbound', 'customize_changeset', 'oembed_cache', 'user_request' );

	/** Settings that belong to one site or change by themselves. */
	const LIVE_OPTIONS = array( 'cron', 'home', 'siteurl', 'blog_public', 'rewrite_rules', 'recovery_keys', 'recently_edited', 'recently_activated', 'auto_core_update_notified', 'db_version', 'db_upgraded', 'auto_updater.lock', 'core_updater.lock', 'user_count', 'fresh_site', 'recovery_mode_email_last_sent', 'https_detection_errors', 'can_compress_scripts', 'action_scheduler_lock_async-request-runner' );

	/** Columns that only count things: not a change, and never brought over for existing rows. */
	const COUNTERS = array(
		'posts'         => array( 'comment_count' ),
		'term_taxonomy' => array( 'count' ),
	);

	/** Numbers left free for the live site: for posts, users and terms, and for other tables. */
	const RESERVE      = 10000;
	const RESERVE_ROWS = 1000000;

	/**
	 * Connection.
	 *
	 * @var \wpdb
	 */
	private $db;

	/**
	 * Live and staging prefix.
	 *
	 * @var string
	 */
	private $live;

	/**
	 * Staging prefix.
	 *
	 * @var string
	 */
	private $stage;

	/**
	 * Suffix => {i: number, sig: structure, cols, key, auto}, as when the copy was made.
	 *
	 * @var array<string,array>
	 */
	private $base;

	/**
	 * Replaces the copy's addresses with the live ones.
	 *
	 * @var array<string,string>
	 */
	private $pairs;

	/**
	 * Constructor.
	 *
	 * @param \wpdb                $db    Connection.
	 * @param string               $live  Live prefix.
	 * @param string               $stage Staging prefix.
	 * @param array                $base  Facts of the tables (snapshot()).
	 * @param array<string,string> $pairs Search and replace pairs, copy to live.
	 * @throws Job_Exception If the prefixes are not two different ones.
	 */
	public function __construct( $db, string $live, string $stage, array $base = array(), array $pairs = array() ) {
		if ( ! preg_match( '/^stg[a-f0-9]{4}_$/', $stage ) || '' === $live || $live === $stage || 0 === strpos( $live, $stage ) ) {
			throw new Job_Exception( __( 'The staging record does not match a staging copy SiteFerry made; nothing was changed.', 'siteferry' ), Job_Exception::STEP );
		}
		$this->db    = $db;
		$this->live  = $live;
		$this->stage = $stage;
		$this->base  = $base;
		$this->pairs = $pairs;
	}

	/**
	 * What the tables looked like when the copy was made.
	 */
	public function base(): array {
		return $this->base;
	}

	// ------------------------------------------------------------ When the copy is made.

	/**
	 * Before anything is replaced in the copy: keeps the fingerprints of one table's rows, which are
	 * the live site's as copied. Can be repeated.
	 *
	 * @param string $suffix Table without prefix.
	 */
	public function snapshot( string $suffix ): void {
		$this->query( 'CREATE TABLE IF NOT EXISTS ' . $this->helper( self::BASE ) . ' (t SMALLINT UNSIGNED NOT NULL, k BINARY(16) NOT NULL, live BINARY(16) NULL, stage BINARY(16) NULL, sent BINARY(16) NULL, sent_stage BINARY(16) NULL, PRIMARY KEY (t, k))' );
		if ( ! isset( $this->base[ $suffix ] ) ) {
			$this->base[ $suffix ] = array( 'i' => count( $this->base ) + 1 ) + $this->facts( $this->stage . $suffix, $suffix );
		}
		$facts = $this->base[ $suffix ];
		$this->query( 'DELETE FROM ' . $this->helper( self::BASE ) . ' WHERE t = ' . (int) $facts['i'] );
		if ( array() !== $facts['key'] && ! self::live_only( $suffix ) ) {
			$this->query( 'INSERT INTO ' . $this->helper( self::BASE ) . ' (t, k, live) SELECT ' . (int) $facts['i'] . ', ' . $this->key( $facts, $suffix, 'r' ) . ', ' . self::hash( $facts['cols'], 'r' ) . ' FROM ' . $this->table( $this->stage, $suffix ) . ' r' );
		}
	}

	/**
	 * When the copy has its addresses: keeps the fingerprints of its rows as they are now, and
	 * leaves numbers free for the live site.
	 *
	 * @param string $suffix Table without prefix.
	 */
	public function seal( string $suffix ): void {
		$facts = $this->base[ $suffix ];
		if ( array() === $facts['key'] || self::live_only( $suffix ) ) {
			return;
		}
		$this->query(
			'INSERT INTO ' . $this->helper( self::BASE ) . ' (t, k, stage) SELECT ' . (int) $facts['i'] . ', ' . $this->key( $facts, $suffix, 'r' ) . ', ' . self::hash( $facts['cols'], 'r' ) . ' FROM ' . $this->table( $this->stage, $suffix ) . ' r'
			. ' ON DUPLICATE KEY UPDATE stage = VALUES(stage)'
		);
		// What the copy left out on purpose, or got of its own, is not a change.
		$this->query( 'DELETE FROM ' . $this->helper( self::BASE ) . ' WHERE t = ' . (int) $facts['i'] . ' AND (stage IS NULL OR live IS NULL)' );
		$this->reserve( $suffix, $facts );
	}

	/**
	 * Lets new rows of the copy start far above the live site's numbers.
	 *
	 * @param string $suffix Table.
	 * @param array  $facts  Its facts.
	 */
	private function reserve( string $suffix, array $facts ): void {
		if ( ! $facts['auto'] ) {
			return;
		}
		$column = Sql::identifier( $facts['key'][0] );
		$table  = $this->table( $this->stage, $suffix );
		$last   = (int) ( $this->values( "SELECT MAX($column) FROM $table" )[0] ?? 0 );
		$free   = in_array( $suffix, array( 'posts', 'users', 'terms', 'term_taxonomy' ), true ) ? self::RESERVE : self::RESERVE_ROWS;
		if ( $last + $free < 2000000000 ) {
			$this->query( "ALTER TABLE $table AUTO_INCREMENT = " . ( $last + $free + 1 ) );
		}
	}

	// ------------------------------------------------------------ What changed in the copy.

	/**
	 * Starts a comparison: empties the helper tables.
	 *
	 * @throws Job_Exception If the copy has no fingerprints.
	 */
	public function begin(): void {
		if ( array() === $this->base || array() === $this->values( 'SHOW TABLES LIKE ' . $this->text( addcslashes( $this->stage . self::BASE, '_%\\' ) ) ) ) {
			throw new Job_Exception( __( 'This staging copy was made before SiteFerry could bring changes back to the live site. Make a new staging copy.', 'siteferry' ), Job_Exception::STEP );
		}
		$this->end();
		$this->query( 'CREATE TABLE ' . $this->helper( self::CHANGES ) . ' (t SMALLINT UNSIGNED NOT NULL, k BINARY(16) NOT NULL, kind TINYINT NOT NULL, s BINARY(16) NULL, p BINARY(16) NULL, act TINYINT NOT NULL DEFAULT 0, PRIMARY KEY (t, k))' );
		$this->query( 'CREATE TABLE ' . $this->helper( self::NOW ) . ' (k BINARY(16) NOT NULL PRIMARY KEY, h BINARY(16) NOT NULL, x TINYINT NOT NULL)' );
		$this->query( 'CREATE TABLE ' . $this->helper( self::CONFLICTS ) . ' (id BIGINT UNSIGNED NOT NULL PRIMARY KEY)' );
	}

	/**
	 * Removes the helper tables of a comparison (not the fingerprints).
	 */
	public function end(): void {
		foreach ( $this->values( 'SHOW TABLES LIKE ' . $this->text( addcslashes( $this->stage, '_%\\' ) . 'sf%' ) ) as $table ) {
			$suffix = substr( $table, strlen( $this->stage ) );
			if ( self::BASE !== $suffix && preg_match( self::HELPERS, $suffix ) ) {
				$this->query( 'DROP TABLE IF EXISTS ' . Sql::identifier( $table ) );
			}
		}
	}

	/**
	 * The copy's tables now, posts first (their conflicts decide about their fields and terms).
	 *
	 * @return string[] Without prefix.
	 */
	public function tables(): array {
		$out = array();
		foreach ( $this->values( 'SHOW TABLES LIKE ' . $this->text( addcslashes( $this->stage, '_%\\' ) . '%' ) ) as $table ) {
			$suffix = substr( $table, strlen( $this->stage ) );
			if ( ! self::live_only( $suffix ) && ! preg_match( self::HELPERS, $suffix ) ) {
				$out[] = $suffix;
			}
		}
		usort(
			$out,
			static function ( string $a, string $b ): int {
				return ( 'posts' === $b ) <=> ( 'posts' === $a ) ?: strcmp( $a, $b );
			}
		);
		return $out;
	}

	/**
	 * Finds what changed in one table of the copy and readies those rows for the live site.
	 *
	 * @param string $suffix Table.
	 * @param int    $number Its number for this comparison's helper table.
	 * @return array{mode:string,number:int,note:string} mode: none, rows, whole (the table is new, or
	 *               was changed in structure while the live one is as it was), stop (cannot be brought
	 *               over: note says why) or left (stays as it is on the live site: note says why).
	 */
	public function compare( string $suffix, int $number ): array {
		$none    = array(
			'mode'   => 'none',
			'number' => $number,
			'note'   => '',
		);
		$stage   = $this->facts( $this->stage . $suffix, $suffix );
		$on_live = $this->exists( $this->live . $suffix );
		if ( ! isset( $this->base[ $suffix ] ) ) {
			if ( $on_live ) {
				return $none; // Made on both sides since: each keeps its own.
			}
			$this->ready_rows( $suffix, $number, $stage, '' );
			return array( 'mode' => 'whole' ) + $none;
		}
		$base = $this->base[ $suffix ];
		if ( array() === $base['key'] ) {
			return $none;
		}
		$i       = (int) $base['i'];
		$changes = $this->helper( self::CHANGES );
		$now     = $this->helper( self::NOW );
		$fprints = $this->helper( self::BASE );
		if ( $stage['sig'] !== $base['sig'] ) {
			if ( ! $on_live ) {
				return $none;
			}
			$live = $this->facts( $this->live . $suffix, $suffix );
			if ( $live['sig'] === $stage['sig'] ) {
				return array(
					'mode' => 'left',
					/* translators: %s: a database table */
					'note' => sprintf( __( 'The table %s was rebuilt on both sides, for example by the same plugin update. The live site keeps its own rows.', 'siteferry' ), $suffix ),
				) + $none;
			}
			if ( $live['sig'] !== $base['sig'] || $this->live_differs( $suffix, $base ) ) {
				return array(
					'mode' => 'stop',
					/* translators: %s: a database table */
					'note' => sprintf( __( 'The table %s was rebuilt in the copy (usually by a plugin update), and the live one has new entries since. Update that plugin on the live site first, then make a new copy.', 'siteferry' ), $suffix ),
				) + $none;
			}
			$this->ready_rows( $suffix, $number, $stage, '' );
			return array( 'mode' => 'whole' ) + $none;
		}

		$this->look( $this->stage, $suffix, $base );
		$this->query( "INSERT INTO $changes (t, k, kind, s) SELECT $i, n.k, IF(b.live IS NULL, " . self::ADDED . ', ' . self::CHANGED . "), n.h FROM $now n LEFT JOIN $fprints b ON b.t = $i AND b.k = n.k WHERE n.x = 0 AND (b.k IS NULL OR b.stage IS NULL OR b.stage <> n.h)" );
		$this->query( "INSERT INTO $changes (t, k, kind) SELECT $i, b.k, " . self::DELETED . " FROM $fprints b LEFT JOIN $now n ON n.k = b.k WHERE b.t = $i AND n.k IS NULL" );
		if ( 0 === (int) $this->values( "SELECT COUNT(*) FROM $changes WHERE t = $i" )[0] ) {
			return $none;
		}
		if ( ! $on_live ) {
			return array(
				'mode' => 'left',
				/* translators: %s: a database table */
				'note' => sprintf( __( 'The table %s is not on the live site any more; its changes were left out.', 'siteferry' ), $suffix ),
			) + $none;
		}
		if ( $this->facts( $this->live . $suffix, $suffix )['sig'] !== $base['sig'] ) {
			$this->query( "DELETE FROM $changes WHERE t = $i" );
			return array(
				'mode' => 'stop',
				/* translators: %s: a database table */
				'note' => sprintf( __( 'The table %s was rebuilt on the live site since the copy was made (usually by a plugin update), and it changed in the copy too. Make a new copy.', 'siteferry' ), $suffix ),
			) + $none;
		}
		$this->ready_rows( $suffix, $number, $base, " JOIN $changes c ON c.t = $i AND c.kind <> " . self::DELETED . ' AND c.k = ' . $this->key( $base, $suffix, 'r' ) );
		$rows = $this->helper( self::ROWS . $number );
		$this->query( "UPDATE $changes c JOIN (SELECT " . $this->key( $base, $suffix, 'r' ) . ' AS k, ' . self::hash( $base['cols'], 'r' ) . " AS h FROM $rows r) v ON v.k = c.k SET c.p = v.h WHERE c.t = $i" );
		return array( 'mode' => 'rows' ) + $none;
	}

	/**
	 * Decides about each changed row by what the live site has now.
	 *
	 * @param array<string,array> $plan Suffix => compare()'s answer.
	 * @param bool                $copy_wins In a conflict: the copy's row instead of the live one.
	 */
	public function decide( array $plan, bool $copy_wins ): void {
		$changes   = $this->helper( self::CHANGES );
		$now       = $this->helper( self::NOW );
		$fprints   = $this->helper( self::BASE );
		$conflicts = $this->helper( self::CONFLICTS );
		$this->query( "DELETE FROM $conflicts" );
		foreach ( $plan as $suffix => $table ) {
			if ( 'rows' !== $table['mode'] ) {
				continue;
			}
			$base = $this->base[ $suffix ];
			$i    = (int) $base['i'];
			$this->look( $this->live, $suffix, $base );
			$taken = $base['auto'] ? self::COLLISION : self::CONFLICT;
			$this->query(
				"UPDATE $changes c LEFT JOIN $now n ON n.k = c.k LEFT JOIN $fprints b ON b.t = c.t AND b.k = c.k SET c.act = CASE"
				. ' WHEN n.x = 1 THEN ' . self::SKIP                                      // The live site's own record.
				. ' WHEN n.k IS NULL AND c.kind = ' . self::ADDED . ' THEN ' . self::APPLY
				. ' WHEN n.k IS NULL AND c.kind = ' . self::DELETED . ' THEN ' . self::SKIP
				. ' WHEN n.k IS NULL THEN ' . self::CONFLICT                              // Changed here, deleted there.
				. ' WHEN n.h = c.p THEN ' . self::SKIP                                    // The same already.
				. ' WHEN n.h = b.live OR n.h = b.sent THEN ' . self::APPLY
				. ' WHEN c.s = b.sent_stage THEN ' . self::SKIP                           // Brought over before; edited there since.
				. ' WHEN c.kind = ' . self::ADDED . " AND b.sent IS NULL THEN $taken"
				. ' ELSE ' . self::CONFLICT . " END WHERE c.t = $i"
			);
			$rows = $this->helper( self::ROWS . $table['number'] );
			$key  = $this->key( $base, $suffix, 'r' );
			if ( 'posts' === $suffix ) {
				$this->query( "INSERT IGNORE INTO $conflicts SELECT r.ID FROM $rows r JOIN $changes c ON c.t = $i AND c.act = " . self::CONFLICT . " AND c.k = $key" );
				$this->query( "INSERT IGNORE INTO $conflicts SELECT r.ID FROM " . $this->table( $this->live, $suffix ) . " r JOIN $changes c ON c.t = $i AND c.act = " . self::CONFLICT . " AND c.k = $key" );
			}
			$owner = array(
				'postmeta'           => 'post_id',
				'term_relationships' => 'object_id',
			);
			if ( isset( $owner[ $suffix ] ) ) {
				// A page with a conflict goes or stays with its fields and terms.
				foreach ( array( $rows, $this->table( $this->live, $suffix ) ) as $from ) {
					$this->query( "UPDATE $changes c JOIN $from r ON c.k = $key JOIN $conflicts x ON x.id = r." . $owner[ $suffix ] . ' SET c.act = ' . self::CONFLICT . " WHERE c.t = $i AND c.act = " . self::APPLY );
				}
			}
		}
		if ( $copy_wins ) {
			$this->query( "UPDATE $changes SET act = " . self::APPLY . ' WHERE act = ' . self::CONFLICT );
		}
	}

	/**
	 * New rows whose number the live site has given to something else meanwhile.
	 */
	public function collisions(): int {
		return (int) $this->values( 'SELECT COUNT(*) FROM ' . $this->helper( self::CHANGES ) . ' WHERE act = ' . self::COLLISION )[0];
	}

	/**
	 * What decide() came to: for each table, and by name for pages and settings.
	 *
	 * @param array<string,array> $plan  Suffix => compare()'s answer.
	 * @param int                 $names Names to give at most, per list.
	 * @return array<int,array{table:string,mode:string,apply:int[],conflict:int[],names:array,conflicts:array}>
	 */
	public function report( array $plan, int $names = 25 ): array {
		$out     = array();
		$changes = $this->helper( self::CHANGES );
		foreach ( $plan as $suffix => $table ) {
			if ( 'whole' === $table['mode'] ) {
				$count = (int) $this->values( 'SELECT COUNT(*) FROM ' . $this->helper( self::ROWS . $table['number'] ) )[0];
				$out[] = array(
					'table'     => $suffix,
					'mode'      => 'whole',
					'apply'     => array( $count, 0, 0 ),
					'conflict'  => array( 0, 0, 0 ),
					'names'     => array(),
					'conflicts' => array(),
				);
			}
			if ( 'rows' !== $table['mode'] ) {
				continue;
			}
			$base  = $this->base[ $suffix ];
			$i     = (int) $base['i'];
			$entry = array(
				'table'     => $suffix,
				'mode'      => 'rows',
				'apply'     => array( 0, 0, 0 ),
				'conflict'  => array( 0, 0, 0 ),
				'names'     => array(),
				'conflicts' => array(),
			);
			foreach ( $this->lines( "SELECT act, kind, COUNT(*) FROM $changes WHERE t = $i AND act IN (1, 2) GROUP BY act, kind" ) as $row ) {
				$entry[ self::APPLY === (int) $row[0] ? 'apply' : 'conflict' ][ (int) $row[1] - 1 ] = (int) $row[2];
			}
			if ( 0 === array_sum( $entry['apply'] ) + array_sum( $entry['conflict'] ) ) {
				continue;
			}
			$shown = array(
				'posts'   => array( 'post_title', 'post_type' ),
				'options' => array( 'option_name', "''" ),
				'users'   => array( 'user_login', "''" ),
				'terms'   => array( 'name', "''" ),
			);
			if ( isset( $shown[ $suffix ] ) ) {
				foreach ( array( self::APPLY => 'names', self::CONFLICT => 'conflicts' ) as $act => $list ) {
					foreach ( array( $this->helper( self::ROWS . $table['number'] ) => '<> ' . self::DELETED, $this->table( $this->live, $suffix ) => '= ' . self::DELETED ) as $from => $kind ) {
						$left = $names - count( $entry[ $list ] );
						if ( $left <= 0 ) {
							break;
						}
						foreach ( $this->lines( "SELECT r.{$shown[$suffix][0]}, {$shown[$suffix][1]}, c.kind FROM $from r JOIN $changes c ON c.t = $i AND c.act = $act AND c.kind $kind AND c.k = " . $this->key( $base, $suffix, 'r' ) . " LIMIT $left" ) as $row ) {
							$entry[ $list ][] = array(
								'name' => (string) $row[0],
								'type' => (string) $row[1],
								'kind' => (int) $row[2],
							);
						}
					}
				}
			}
			$out[] = $entry;
		}
		return $out;
	}

	// ------------------------------------------------------------ To the live site.

	/**
	 * Tables that will change on the live site.
	 *
	 * @param array<string,array> $plan Suffix => compare()'s answer.
	 * @return array<string,bool> Suffix => whether the live site has it now.
	 */
	public function touched( array $plan ): array {
		$out = array();
		foreach ( $plan as $suffix => $table ) {
			if ( 'whole' === $table['mode'] ) {
				$out[ $suffix ] = $this->exists( $this->live . $suffix );
			} elseif ( 'rows' === $table['mode'] && (int) $this->values( 'SELECT COUNT(*) FROM ' . $this->helper( self::CHANGES ) . ' WHERE t = ' . (int) $this->base[ $suffix ]['i'] . ' AND act = ' . self::APPLY )[0] > 0 ) {
				$out[ $suffix ] = true;
			}
		}
		return $out;
	}

	/**
	 * Copies the live tables that will change to another prefix, for putting them back.
	 *
	 * @param array<string,bool> $touched touched().
	 * @param string             $old     Prefix.
	 * @throws Job_Exception If a name gets too long.
	 */
	public function keep( array $touched, string $old ): void {
		foreach ( array_keys( $touched ) as $suffix ) {
			if ( ! $touched[ $suffix ] && strlen( $this->live . $suffix ) > 64 ) {
				throw new Job_Exception( sprintf( /* translators: %s: a table name */ __( 'The table %s cannot be made on the live site: its name gets too long. Nothing was changed.', 'siteferry' ), $suffix ), Job_Exception::STEP );
			}
		}
		foreach ( array_keys( array_filter( $touched ) ) as $suffix ) {
			if ( strlen( $old . $suffix ) > 64 ) {
				throw new Job_Exception( sprintf( /* translators: %s: a table name */ __( 'The table %s cannot be kept for undoing (its name is too long), so nothing was changed.', 'siteferry' ), $suffix ), Job_Exception::STEP );
			}
			$columns = $this->columns( $this->live . $suffix );
			$this->query( 'CREATE TABLE ' . $this->table( $old, $suffix ) . ' LIKE ' . $this->table( $this->live, $suffix ) );
			$this->query( 'INSERT INTO ' . $this->table( $old, $suffix ) . " ($columns) SELECT $columns FROM " . $this->table( $this->live, $suffix ) );
		}
	}

	/**
	 * Makes the tables the live site does not have yet, empty, so that putting everything back
	 * always finds each table it knows of.
	 *
	 * @param array<string,bool>  $touched touched().
	 * @param array<string,array> $plan    Suffix => compare()'s answer.
	 */
	public function place( array $touched, array $plan ): void {
		foreach ( $touched as $suffix => $had ) {
			if ( ! $had ) {
				$this->query( 'CREATE TABLE ' . $this->table( $this->live, $suffix ) . ' LIKE ' . $this->helper( self::ROWS . $plan[ $suffix ]['number'] ) );
			}
		}
	}

	/**
	 * Brings the decided rows to the live tables.
	 *
	 * @param array<string,array> $plan      Suffix => compare()'s answer.
	 * @param bool                $copy_wins As for decide().
	 * @return int Rows added, changed and deleted.
	 */
	public function apply( array $plan, bool $copy_wins ): int {
		$changes = $this->helper( self::CHANGES );
		$total   = 0;
		foreach ( $this->touched( $plan ) as $suffix => $had ) {
			$rows = $this->helper( self::ROWS . $plan[ $suffix ]['number'] );
			$live = $this->table( $this->live, $suffix );
			if ( 'whole' === $plan[ $suffix ]['mode'] ) {
				$total += (int) $this->values( "SELECT COUNT(*) FROM $rows" )[0];
				$this->query( 'RENAME TABLE ' . ( $had ? "$live TO " . $this->helper( self::GONE ) . ', ' : '' ) . "$rows TO $live" );
				$this->query( 'DROP TABLE IF EXISTS ' . $this->helper( self::GONE ) );
				continue;
			}
			$base = $this->base[ $suffix ];
			$on   = "c.t = {$base['i']} AND c.act = " . self::APPLY . ' AND c.k = ';
			$same = implode(
				' AND ',
				array_map(
					static function ( string $column ): string {
						return 'l.' . Sql::identifier( $column ) . ' = r.' . Sql::identifier( $column );
					},
					$base['key']
				)
			);
			$total += $this->query( "DELETE l FROM $live l JOIN $changes c ON c.kind = " . self::DELETED . " AND $on" . $this->key( $base, $suffix, 'l' ) );
			if ( 'postmeta' === $suffix && $copy_wins ) {
				// Fields the live site gave the same page meanwhile would otherwise be there twice.
				$fprints = $this->helper( self::BASE );
				$this->query(
					"DELETE l FROM $live l JOIN " . $this->helper( self::CONFLICTS ) . " x ON x.id = l.post_id JOIN (SELECT DISTINCT r.post_id, r.meta_key FROM $rows r JOIN $changes c ON c.kind = " . self::ADDED . " AND $on" . $this->key( $base, $suffix, 'r' ) . ') a ON a.post_id = l.post_id AND a.meta_key = l.meta_key'
					. " LEFT JOIN $fprints b ON b.t = {$base['i']} AND b.k = " . $this->key( $base, $suffix, 'l' ) . ' WHERE b.k IS NULL'
				);
			}
			$set = array();
			foreach ( array_diff( $base['cols'], $base['key'] ) as $column ) {
				$set[] = 'l.' . Sql::identifier( $column ) . ' = r.' . Sql::identifier( $column );
			}
			if ( array() !== $set ) {
				$total += $this->query( "UPDATE $live l JOIN $rows r ON $same JOIN $changes c ON $on" . $this->key( $base, $suffix, 'r' ) . ' SET ' . implode( ', ', $set ) );
			}
			$names = array_map( array( Sql::class, 'identifier' ), array_merge( $base['cols'], isset( self::COUNTERS[ $suffix ] ) ? self::COUNTERS[ $suffix ] : array() ) );
			$first = Sql::identifier( $base['key'][0] );
			$total += $this->query( "INSERT INTO $live (" . implode( ', ', $names ) . ') SELECT r.' . implode( ', r.', $names ) . " FROM $rows r JOIN $changes c ON $on" . $this->key( $base, $suffix, 'r' ) . " LEFT JOIN $live l ON $same WHERE l.$first IS NULL" );
		}
		return $total;
	}

	/**
	 * Remembers what was brought over, so the next push starts from there.
	 */
	public function remember(): void {
		$this->query(
			'INSERT INTO ' . $this->helper( self::BASE ) . ' (t, k, sent, sent_stage) SELECT t, k, p, s FROM ' . $this->helper( self::CHANGES ) . ' WHERE act = ' . self::APPLY . ' AND kind <> ' . self::DELETED
			. ' ON DUPLICATE KEY UPDATE sent = VALUES(sent), sent_stage = VALUES(sent_stage)'
		);
	}

	// ------------------------------------------------------------ Helpers.

	/**
	 * Whether a table always stays the live site's.
	 *
	 * @param string $suffix Table without prefix.
	 */
	public static function live_only( string $suffix ): bool {
		$keep = (bool) preg_match( self::LIVE_ONLY, $suffix );
		/**
		 * Filters whether a table is left out when changes of a staging copy go to the live site.
		 *
		 * @param bool   $keep   Whether the live site keeps its own.
		 * @param string $suffix The table, without prefix.
		 */
		return (bool) apply_filters( 'siteferry_push_live_only_table', $keep, $suffix );
	}

	/**
	 * Fills the "now" table with one table's keys, fingerprints and whether a row is left out.
	 *
	 * @param string $prefix Whose table.
	 * @param string $suffix Table.
	 * @param array  $facts  Facts.
	 */
	private function look( string $prefix, string $suffix, array $facts ): void {
		$now = $this->helper( self::NOW );
		$this->query( "TRUNCATE TABLE $now" );
		$this->query( "INSERT INTO $now SELECT " . $this->key( $facts, $suffix, 'r' ) . ', ' . self::hash( $facts['cols'], 'r' ) . ', ' . $this->left_out( $prefix, $suffix ) . ' FROM ' . $this->table( $prefix, $suffix ) . ' r' );
	}

	/**
	 * Whether any row of a live table is not what it was when the copy was made.
	 *
	 * @param string $suffix Table.
	 * @param array  $base   Facts.
	 */
	private function live_differs( string $suffix, array $base ): bool {
		$this->look( $this->live, $suffix, $base );
		$now  = $this->helper( self::NOW );
		$i    = (int) $base['i'];
		$same = (int) $this->values( "SELECT COUNT(*) FROM $now n JOIN " . $this->helper( self::BASE ) . " b ON b.t = $i AND b.k = n.k AND b.live = n.h" )[0];
		return (int) $this->values( "SELECT COUNT(*) FROM $now" )[0] !== $same || (int) $this->values( 'SELECT COUNT(*) FROM ' . $this->helper( self::BASE ) . " WHERE t = $i AND live IS NOT NULL" )[0] !== $same;
	}

	/**
	 * Copies rows of the copy into a helper table and gives them the live site's addresses and names.
	 *
	 * @param string $suffix Table.
	 * @param int    $number Helper table's number.
	 * @param array  $facts  Facts.
	 * @param string $join   SQL that picks the rows ('' for all).
	 */
	private function ready_rows( string $suffix, int $number, array $facts, string $join ): void {
		$rows    = $this->helper( self::ROWS . $number );
		$from    = $this->table( $this->stage, $suffix );
		$columns = $this->columns( $this->stage . $suffix );
		$this->query( "DROP TABLE IF EXISTS $rows" );
		$this->query( "CREATE TABLE $rows LIKE $from" );
		$this->query( "INSERT INTO $rows ($columns) SELECT r." . str_replace( ', ', ', r.', $columns ) . " FROM $from r$join" );
		$runner = new Table_Replacer( $this->db, new Replacer( $this->pairs ) );
		$plan   = $runner->plan( $this->stage . self::ROWS . $number );
		while ( null !== $plan && ! $runner->run( $plan ) ) {
			continue;
		}
		$named = array(
			'options'  => 'option_name',
			'usermeta' => 'meta_key',
		);
		if ( isset( $named[ $suffix ] ) ) {
			$column = $named[ $suffix ];
			$this->query( "UPDATE $rows SET $column = CONCAT(" . $this->text( $this->live ) . ", SUBSTRING($column, " . ( strlen( $this->stage ) + 1 ) . ")) WHERE $column LIKE " . $this->text( addcslashes( $this->stage, '_%\\' ) . '%' ) );
		}
	}

	/**
	 * SQL: 1 for rows that are not brought over (or not touched), else 0.
	 *
	 * @param string $prefix Whose table (alias r).
	 * @param string $suffix Table.
	 */
	private function left_out( string $prefix, string $suffix ): string {
		$in    = function ( array $values ): string {
			return 'IN (' . implode( ', ', array_map( array( $this, 'text' ), $values ) ) . ')';
		};
		$posts = 'SELECT q.ID FROM ' . $this->table( $prefix, 'posts' ) . ' q WHERE q.post_type ' . $in( self::LIVE_POSTS ) . " OR q.post_status = 'auto-draft'";
		switch ( $suffix ) {
			case 'options':
				return 'IF(r.option_name ' . $in( self::LIVE_OPTIONS ) . ' OR r.option_name LIKE ' . $this->text( 'siteferry\\_%' ) . ' OR r.option_name LIKE ' . $this->text( '\\_transient\\_%' ) . ' OR r.option_name LIKE ' . $this->text( '\\_site\\_transient\\_%' ) . ', 1, 0)';
			case 'posts':
				// An empty draft of the live site may have become a page in the copy.
				return 'IF(r.post_type ' . $in( self::LIVE_POSTS ) . ( $prefix === $this->stage ? " OR r.post_status = 'auto-draft'" : '' ) . ', 1, 0)';
			case 'postmeta':
				return 'IF(r.meta_key ' . $in( array( '_edit_lock', '_edit_last', '_encloseme', '_pingme' ) ) . " OR r.post_id IN ($posts), 1, 0)";
			case 'term_relationships':
				return "IF(r.object_id IN ($posts), 1, 0)";
			case 'usermeta':
				return 'IF(r.meta_key ' . $in( array( 'session_tokens', 'community-events-location' ) ) . ' OR r.meta_key LIKE ' . $this->text( 'siteferry\\_%' ) . ', 1, 0)';
		}
		return '0';
	}

	/**
	 * SQL: a row's key as 16 bytes. Settings go by their name (their numbers differ between two
	 * sites), with the staging prefix in it read as the live one.
	 *
	 * @param array  $facts  Facts.
	 * @param string $suffix Table.
	 * @param string $alias  Alias.
	 */
	private function key( array $facts, string $suffix, string $alias ): string {
		if ( 'options' === $suffix ) {
			$length = strlen( $this->stage );
			return "UNHEX(MD5(CAST(IF(LEFT($alias.option_name, $length) = " . $this->text( $this->stage ) . ', CONCAT(' . $this->text( $this->live ) . ", SUBSTRING($alias.option_name, " . ( $length + 1 ) . ")), $alias.option_name) AS BINARY)))";
		}
		return self::hash( $facts['key'], $alias );
	}

	/**
	 * SQL: 16 bytes that stand for the values of some columns.
	 *
	 * @param string[] $columns Columns.
	 * @param string   $alias   Alias.
	 */
	private static function hash( array $columns, string $alias ): string {
		$parts = array();
		foreach ( $columns as $column ) {
			$parts[] = "IFNULL(MD5(CAST($alias." . Sql::identifier( $column ) . " AS BINARY)), '-')";
		}
		return "UNHEX(MD5(CONCAT_WS(',', " . implode( ', ', $parts ) . ')))';
	}

	/**
	 * A table's structure: compared columns, key, and whether the key is a number the database gives.
	 *
	 * @param string $table  Table.
	 * @param string $suffix Without prefix.
	 * @return array{sig:string,cols:string[],key:string[],auto:bool}
	 */
	private function facts( string $table, string $suffix ): array {
		$cols = array();
		$sig  = array();
		$auto = false;
		// SHOW COLUMNS: 0 Field, 1 Type, 2 Null, 5 Extra.
		foreach ( $this->lines( 'SHOW COLUMNS FROM ' . Sql::identifier( $table ) ) as $row ) {
			$sig[] = strtolower( $row[0] . ' ' . $row[1] . ' ' . $row[2] );
			$extra = (string) ( isset( $row[5] ) ? $row[5] : '' );
			$auto  = $auto || false !== stripos( $extra, 'auto_increment' );
			if ( false === stripos( $extra, 'GENERATED' ) && ! in_array( $row[0], isset( self::COUNTERS[ $suffix ] ) ? self::COUNTERS[ $suffix ] : array(), true ) ) {
				$cols[] = (string) $row[0];
			}
		}
		$key = array();
		// SHOW KEYS: 2 Key_name, 4 Column_name.
		foreach ( $this->lines( 'SHOW KEYS FROM ' . Sql::identifier( $table ) ) as $row ) {
			if ( 'PRIMARY' === (string) $row[2] ) {
				$key[] = (string) $row[4];
			}
		}
		if ( 'options' === $suffix ) {
			$cols = array( 'option_name', 'option_value', 'autoload' );
			$key  = array( 'option_name' );
			$auto = false;
		}
		return array(
			'sig'  => md5( implode( '|', $sig ) ),
			'cols' => $cols,
			'key'  => $key,
			'auto' => $auto && 1 === count( $key ),
		);
	}

	/**
	 * A table's columns that hold values of their own, as an SQL list.
	 *
	 * @param string $table Table.
	 */
	private function columns( string $table ): string {
		$out = array();
		foreach ( $this->lines( 'SHOW COLUMNS FROM ' . Sql::identifier( $table ) ) as $row ) {
			if ( false === stripos( (string) ( isset( $row[5] ) ? $row[5] : '' ), 'GENERATED' ) ) {
				$out[] = Sql::identifier( (string) $row[0] );
			}
		}
		return implode( ', ', $out );
	}

	/**
	 * Whether a table exists.
	 *
	 * @param string $table Table.
	 */
	private function exists( string $table ): bool {
		return array() !== $this->values( 'SHOW TABLES LIKE ' . $this->text( addcslashes( $table, '_%\\' ) ) );
	}

	/**
	 * A quoted table name.
	 *
	 * @param string $prefix Prefix.
	 * @param string $suffix Rest.
	 */
	private function table( string $prefix, string $suffix ): string {
		return Sql::identifier( $prefix . $suffix );
	}

	/**
	 * A quoted helper table name.
	 *
	 * @param string $name One of the constants.
	 */
	private function helper( string $name ): string {
		return Sql::identifier( $this->stage . $name );
	}

	/**
	 * A quoted text.
	 *
	 * @param string $value Text.
	 */
	private function text( string $value ): string {
		return Raw_Query::quote( $this->db, $value );
	}

	/**
	 * Runs a statement.
	 *
	 * @param string $sql Statement.
	 */
	private function query( string $sql ): int {
		return Raw_Query::run( $this->db, $sql );
	}

	/**
	 * First column of an answer.
	 *
	 * @param string $sql Query.
	 */
	private function values( string $sql ): array {
		return Raw_Query::column( $this->db, $sql );
	}

	/**
	 * Rows of an answer.
	 *
	 * @param string $sql Query.
	 */
	private function lines( string $sql ): array {
		return Raw_Query::rows( $this->db, $sql );
	}
}
