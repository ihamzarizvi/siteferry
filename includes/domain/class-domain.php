<?php
/**
 * Changing this site's address without moving it.
 *
 * @package SiteFerry
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

namespace SiteFerry\Domain;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text: they are returned as JSON (the admin page shows them with textContent), never echoed into HTML.

use SiteFerry\Database\Raw_Query;
use SiteFerry\Database\Replacer;
use SiteFerry\Database\Table_Replacer;
use SiteFerry\Import\Replacements;
use SiteFerry\Jobs\Job;
use SiteFerry\Jobs\Job_Exception;
use SiteFerry\Plugin;
use SiteFerry\Security\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * What a new address would change (shown before it starts), whether it reaches this site, and
 * starting the job.
 *
 * Only the scheme, host and port can change: another folder would need the files moved. The tables
 * that hold the old address are copied first, so "Undo" can put them back for a few days.
 */
final class Domain {

	const STEPS = array( Copy_Step::STEP, Replace_Step::STEP );

	/** Transient: what the new address must know to prove that it leads to this site. */
	const PROOF = 'siteferry_domain_proof';

	/** Seconds spent counting rows for the preview. */
	const COUNT_SECONDS = 12.0;

	/**
	 * What the page shows at first.
	 */
	public static function overview(): array {
		return array(
			'blockers' => self::blockers(),
			'home'     => untrailingslashit( (string) get_option( 'home' ) ),
		);
	}

	/**
	 * Why the address cannot be changed here (empty when it can).
	 *
	 * @return string[]
	 */
	public static function blockers(): array {
		if ( is_multisite() ) {
			return array( __( 'This site is a multisite network. Changing the address of a network is not supported.', 'siteferry' ) );
		}
		if ( ! in_array( 'administrator', (array) wp_get_current_user()->roles, true ) ) {
			return array( __( 'Only an administrator can change the site\'s address.', 'siteferry' ) );
		}
		if ( defined( 'WP_HOME' ) || defined( 'WP_SITEURL' ) ) {
			return array( __( 'The address is set in wp-config.php (WP_HOME or WP_SITEURL). Remove those lines first; WordPress then uses the address from its settings.', 'siteferry' ) );
		}
		return array();
	}

	/**
	 * A typed address in the form WordPress stores.
	 *
	 * @param string $typed What was typed, with or without http(s)://.
	 * @param string $home  This site's present address.
	 * @throws Job_Exception If it cannot be used.
	 */
	public static function normalize( string $typed, string $home ): string {
		$typed = trim( $typed );
		$now   = (array) wp_parse_url( $home );
		$path  = rtrim( (string) ( $now['path'] ?? '' ), '/' );
		if ( '' !== $typed && ! preg_match( '#^[a-z][a-z0-9+.-]*://#i', $typed ) ) {
			$typed = ( $now['scheme'] ?? 'http' ) . '://' . $typed;
		}
		$new    = wp_parse_url( $typed );
		$scheme = is_array( $new ) ? strtolower( (string) ( $new['scheme'] ?? '' ) ) : '';
		$host   = is_array( $new ) ? strtolower( (string) ( $new['host'] ?? '' ) ) : '';
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) || isset( $new['user'] ) || isset( $new['query'] ) || isset( $new['fragment'] )
			|| in_array( $host, array( 'http', 'https' ), true )
			|| ! preg_match( '/^(?=.{1,253}$)[a-z0-9_]([a-z0-9_-]*[a-z0-9])?(\.[a-z0-9_]([a-z0-9_-]*[a-z0-9])?)*$/', $host ) ) {
			throw new Job_Exception( __( 'Type an address such as https://example.com.', 'siteferry' ), Job_Exception::STEP );
		}
		if ( ! in_array( rtrim( (string) ( $new['path'] ?? '' ), '/' ), array( '', $path ), true ) ) {
			throw new Job_Exception( __( 'Only the domain can change here, not the folder. To put the site in another folder, make a backup and restore it there.', 'siteferry' ), Job_Exception::STEP );
		}
		$url = $scheme . '://' . $host . ( isset( $new['port'] ) ? ':' . (int) $new['port'] : '' ) . $path;
		if ( $url === $home ) {
			throw new Job_Exception( __( 'That is the address the site has now.', 'siteferry' ), Job_Exception::STEP );
		}
		return $url;
	}

	/**
	 * This site's addresses now, and with the new one.
	 *
	 * @param string $new New address, normalized.
	 * @return array{0:array<string,string>,1:array<string,string>}
	 */
	public static function addresses( string $new ): array {
		$from = array_intersect_key( \SiteFerry\Export\Site_Info::collect(), array_flip( array_merge( Replacements::URL_KEYS, Replacements::PATH_KEYS ) ) );
		$old  = (string) $from['home'];
		$root = self::root( $old );
		$to   = $from;
		foreach ( Replacements::URL_KEYS as $key ) {
			// The WordPress folder, media and wp-content move along when they are on the same host.
			if ( isset( $from[ $key ] ) && 0 === strcasecmp( self::root( (string) $from[ $key ] ), $root ) ) {
				$to[ $key ] = self::root( $new ) . substr( (string) $from[ $key ], strlen( $root ) );
			}
		}
		return array( $from, $to );
	}

	/**
	 * Scheme, host and port of an address.
	 *
	 * @param string $url Address.
	 */
	private static function root( string $url ): string {
		return preg_match( '#^[a-z][a-z0-9+.-]*://[^/]+#i', $url, $match ) ? $match[0] : $url;
	}

	/**
	 * What to replace. The new address maps to itself, so that text done already is not changed
	 * again when it starts with the old one (example.com and example.com.au).
	 *
	 * @param array<string,string> $from Addresses now.
	 * @param array<string,string> $to   New addresses.
	 * @return array<string,string>
	 */
	public static function pairs( array $from, array $to ): array {
		$pairs = Replacements::build( $from, $to );
		foreach ( array_values( $pairs ) as $done ) {
			$pairs[ $done ] = $pairs[ $done ] ?? $done;
		}
		return $pairs;
	}

	/**
	 * What changing to an address would do.
	 *
	 * @param string $typed New address, as typed.
	 * @throws Job_Exception If it cannot be used.
	 */
	public static function preview( string $typed ): array {
		global $wpdb;
		self::refuse_if_blocked();
		$home              = untrailingslashit( (string) get_option( 'home' ) );
		$new               = self::normalize( $typed, $home );
		list( $from, $to ) = self::addresses( $new );
		$runner            = new Table_Replacer( $wpdb, new Replacer( Replacements::build( $from, $to ) ) );
		$until             = microtime( true ) + self::COUNT_SECONDS;
		$rows              = 0;
		$tables            = 0;
		$whole             = true;
		foreach ( self::tables( $wpdb ) as $table ) {
			if ( microtime( true ) > $until ) {
				$whole = false;
				break;
			}
			$plan = $runner->plan( $table, self::skip( $wpdb, $table ) );
			$n    = null === $plan ? 0 : $runner->count( $plan );
			if ( $n > 0 ) {
				$rows += $n;
				++$tables;
			}
		}
		$reach = self::reach( $new );
		return array(
			'from'    => $home,
			'to'      => $new,
			'rows'    => $rows,
			'tables'  => $tables,
			'whole'   => $whole,
			'reaches' => '' === $reach,
			'why'     => $reach,
		);
	}

	/**
	 * Asks the new address for a secret only this site's database holds right now.
	 *
	 * @param string $url New address.
	 * @return string '' when it leads to this site, else why not.
	 */
	public static function reach( string $url ): string {
		$proof = Storage::random_hex( 16 );
		set_transient( self::PROOF, $proof, 2 * MINUTE_IN_SECONDS );
		$answer = wp_remote_get(
			add_query_arg(
				array(
					'rest_route' => '/siteferry/v1/domain/hello',
					'proof'      => $proof,
				),
				$url . '/'
			),
			array(
				'timeout'     => 10,
				'redirection' => 0,
				'headers'     => array( 'Cache-Control' => 'no-cache' ),
			)
		);
		delete_transient( self::PROOF );
		if ( is_wp_error( $answer ) ) {
			/* translators: %s: an error message */
			return sprintf( __( 'The new address does not answer: %s', 'siteferry' ), $answer->get_error_message() );
		}
		$data = json_decode( (string) wp_remote_retrieve_body( $answer ), true );
		if ( is_array( $data ) && ! empty( $data['here'] ) ) {
			return '';
		}
		$code = (int) wp_remote_retrieve_response_code( $answer );
		if ( $code >= 300 && $code < 400 ) {
			return __( 'The new address sends visitors on to another address instead of showing this site.', 'siteferry' );
		}
		return __( 'The new address answers, but it does not show this site.', 'siteferry' );
	}

	/**
	 * Whether a request carries the present secret (asked through the new address).
	 *
	 * @param string $proof What it carries.
	 */
	public static function proves( string $proof ): bool {
		$have = get_transient( self::PROOF );
		return is_string( $have ) && '' !== $have && hash_equals( $have, $proof );
	}

	/**
	 * Starts changing the address.
	 *
	 * @param string $typed New address, as typed.
	 * @param bool   $force Also when it does not lead to this site yet.
	 * @return array{0:Job,1:string} The job and its token.
	 * @throws Job_Exception If it cannot start.
	 */
	public static function start( string $typed, bool $force ): array {
		self::refuse_if_blocked();
		$new = self::normalize( $typed, untrailingslashit( (string) get_option( 'home' ) ) );
		if ( ! $force ) {
			$why = self::reach( $new );
			if ( '' !== $why ) {
				throw new Job_Exception( $why . ' ' . __( 'Nothing has changed.', 'siteferry' ), Job_Exception::STEP );
			}
		}
		list( $from, $to ) = self::addresses( $new );
		$tag               = Storage::random_hex( 3 );
		$active            = (array) get_option( 'active_plugins', array() );
		return Job::create(
			Storage::jobs_dir(),
			'domain',
			self::STEPS,
			array(
				'from'        => $from,
				'to'          => $to,
				'pairs'       => self::pairs( $from, $to ),
				'site'        => \SiteFerry\Export\Site_Info::collect(),
				'temp_prefix' => 'sft' . $tag . '_',
				'old_prefix'  => 'sfo' . $tag . '_',
				'own_plugin'  => in_array( Plugin::basename(), $active, true ) ? Plugin::basename() : '',
			)
		);
	}

	/**
	 * This site's tables: WordPress's own and those of plugins, the options last (they hold the
	 * address itself).
	 *
	 * @param \wpdb $db Connection.
	 * @return string[] Full names.
	 */
	public static function tables( $db ): array {
		$prefix = (string) $db->prefix;
		$have   = Raw_Query::column( $db, 'SHOW TABLES LIKE ' . Raw_Query::quote( $db, addcslashes( $prefix, '_%\\' ) . '%' ) );
		$core   = array();
		foreach ( \SiteFerry\Reset\Reset::CORE as $suffix ) {
			if ( 'options' !== $suffix && in_array( $prefix . $suffix, $have, true ) ) {
				$core[] = $prefix . $suffix;
			}
		}
		return array_merge( $core, array_column( \SiteFerry\Reset\Reset::tables( $db, $prefix ), 'name' ), array( $prefix . 'options' ) );
	}

	/**
	 * Columns left alone: a post's GUID never changes.
	 *
	 * @param \wpdb  $db    Connection.
	 * @param string $table Table.
	 * @return string[]
	 */
	public static function skip( $db, string $table ): array {
		return $db->prefix . 'posts' === $table ? array( 'guid' ) : array();
	}

	/**
	 * Stops where the address cannot be changed.
	 *
	 * @throws Job_Exception With the reason.
	 */
	private static function refuse_if_blocked(): void {
		$blockers = self::blockers();
		if ( array() !== $blockers ) {
			throw new Job_Exception( $blockers[0], Job_Exception::STEP );
		}
	}
}
