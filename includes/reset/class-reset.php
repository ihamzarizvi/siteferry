<?php
/**
 * Resetting the site: "Start fresh" and "Clean up parts".
 *
 * @package SiteFerry
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

namespace SiteFerry\Reset;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text: they are returned as JSON (the admin page shows them with textContent), never echoed into HTML.

use SiteFerry\Archive\Io;
use SiteFerry\Database\Raw_Query;
use SiteFerry\Database\Sql;
use SiteFerry\Jobs\Job;
use SiteFerry\Jobs\Job_Exception;
use SiteFerry\Plugin;
use SiteFerry\Security\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * What a reset would do (shown before it starts), and starting one.
 *
 * Nothing is deleted while it runs: replaced tables are renamed and files moved aside, as in a
 * restore, so the same "Undo" brings them back for a few days (see Import\Undo_Copy). A full
 * backup is always made first.
 */
final class Reset {

	const FRESH = 'fresh';
	const WIPE  = 'wipe';
	const CLEAN = 'clean';

	const STEPS = array( Backup_Step::STEP, Reset_Step::STEP );

	/** WordPress's own tables on a single site, without the prefix. */
	const CORE = array( 'commentmeta', 'comments', 'links', 'options', 'postmeta', 'posts', 'term_relationships', 'term_taxonomy', 'termmeta', 'terms', 'usermeta', 'users' );

	/** Parts "Clean up parts" can clear (tables are chosen one by one). */
	const PARTS = array( 'comments', 'media', 'plugins', 'themes', 'temporary' );

	/** Comment types that go. Others hold data of plugins, such as WooCommerce's order notes and reviews. */
	const COMMENT_TYPES = array( '', 'comment', 'pingback', 'trackback' );

	/**
	 * What the page shows: why it cannot run here, the name to type, and what would go.
	 */
	public static function overview(): array {
		global $wpdb;

		$blockers = self::blockers();
		if ( array() !== $blockers ) {
			return array( 'blockers' => $blockers );
		}
		$site   = \SiteFerry\Export\Site_Info::collect();
		$prefix = (string) $wpdb->prefix;
		$tables = self::tables( $wpdb, $prefix );
		$count  = static function ( string $sql ) use ( $wpdb ): int {
			return (int) ( Raw_Query::column( $wpdb, $sql )[0] ?? 0 );
		};
		$posts  = Sql::identifier( $prefix . 'posts' );
		$kept   = 'post_status NOT IN (\'auto-draft\', \'inherit\')';
		$user   = wp_get_current_user();
		return array(
			'blockers'  => array(),
			'name'      => self::site_name(),
			'user'      => (string) $user->user_login,
			'theme'     => self::fresh_theme( $site ),
			'counts'    => array(
				'posts'    => $count( "SELECT COUNT(*) FROM $posts WHERE post_type = 'post' AND $kept" ),
				'pages'    => $count( "SELECT COUNT(*) FROM $posts WHERE post_type = 'page' AND $kept" ),
				'media'    => $count( "SELECT COUNT(*) FROM $posts WHERE post_type = 'attachment'" ),
				'comments' => $count( 'SELECT COUNT(*) FROM ' . Sql::identifier( $prefix . 'comments' ) . ' WHERE ' . self::comments_where( $wpdb ) ),
				'users'    => max( 0, $count( 'SELECT COUNT(*) FROM ' . Sql::identifier( $prefix . 'users' ) ) - 1 ),
				'active'   => count( array_diff( (array) $site['active_plugins'], array( Plugin::basename() ) ) ),
			),
			'plugins'   => array_values( self::unused_plugins( $site ) ),
			'themes'    => array_values( self::unused_themes( $site ) ),
			'files'     => self::may_delete_files(),
			'wipe'      => self::wiped( $site, self::fresh_theme( $site ) ),
			'temporary' => $count( 'SELECT COUNT(*) FROM ' . Sql::identifier( $prefix . 'options' ) . ' WHERE ' . self::temporary_where( $wpdb ) ),
			'tables'    => $tables,
		);
	}

	/**
	 * Why this site cannot be reset here (empty when it can).
	 *
	 * @return string[]
	 */
	public static function blockers(): array {
		global $wpdb;
		if ( is_multisite() ) {
			return array( __( 'This site is a multisite network. Resetting networks is not supported.', 'siteferry' ) );
		}
		if ( ! in_array( 'administrator', (array) wp_get_current_user()->roles, true ) ) {
			return array( __( 'Only an administrator can reset the site.', 'siteferry' ) );
		}
		if ( $wpdb->users !== $wpdb->prefix . 'users' || $wpdb->usermeta !== $wpdb->prefix . 'usermeta' ) {
			return array( __( 'This site shares its users with another WordPress site, so it cannot be reset here.', 'siteferry' ) );
		}
		return array();
	}

	/**
	 * Starts a reset.
	 *
	 * @param string   $mode    FRESH, WIPE or CLEAN.
	 * @param string[] $parts   For CLEAN: some of PARTS.
	 * @param string[] $tables  For CLEAN: plugin tables to remove, full names.
	 * @param string   $confirm The site's name, as typed.
	 * @return array{0:Job,1:string} The job and its token.
	 * @throws Job_Exception If it cannot start.
	 */
	public static function start( string $mode, array $parts, array $tables, string $confirm ): array {
		global $wpdb;

		$blockers = self::blockers();
		if ( array() !== $blockers ) {
			throw new Job_Exception( $blockers[0], Job_Exception::STEP );
		}
		if ( ! self::matches( $confirm, self::site_name() ) ) {
			throw new Job_Exception( __( 'The name you typed is not this site\'s name. Nothing has changed.', 'siteferry' ), Job_Exception::STEP );
		}
		if ( ! in_array( $mode, array( self::FRESH, self::WIPE, self::CLEAN ), true ) ) {
			throw new Job_Exception( __( 'Choose "Start fresh", "Full wipe" or "Clean up parts".', 'siteferry' ), Job_Exception::STEP );
		}
		if ( self::WIPE === $mode && ! self::may_delete_files() ) {
			throw new Job_Exception( __( 'This site does not allow deleting plugins and themes.', 'siteferry' ), Job_Exception::STEP );
		}
		if ( self::CLEAN !== $mode ) {
			$parts  = array();
			$tables = array();
		} else {
			$parts = array_values( array_intersect( self::PARTS, $parts ) );
			if ( ! self::may_delete_files() ) {
				$parts = array_values( array_diff( $parts, array( 'plugins', 'themes' ) ) );
			}
			$known = array_column( self::tables( $wpdb, (string) $wpdb->prefix ), 'name' );
			if ( array() !== array_diff( $tables, $known ) ) {
				throw new Job_Exception( __( 'One of the chosen tables cannot be removed here. Reload the page and choose again.', 'siteferry' ), Job_Exception::STEP );
			}
			$tables = array_values( array_unique( $tables ) );
			if ( array() === $parts && array() === $tables ) {
				throw new Job_Exception( __( 'Choose at least one thing to clear.', 'siteferry' ), Job_Exception::STEP );
			}
		}
		$tag    = Storage::random_hex( 3 );
		$active = (array) get_option( 'active_plugins', array() );
		return Job::create(
			Storage::jobs_dir(),
			'reset',
			self::STEPS,
			array(
				'mode'        => $mode,
				'parts'       => $parts,
				'tables'      => $tables,
				'user'        => get_current_user_id(),
				'site'        => \SiteFerry\Export\Site_Info::collect(),
				'temp_prefix' => 'sft' . $tag . '_',
				'old_prefix'  => 'sfo' . $tag . '_',
				'own_plugin'  => in_array( Plugin::basename(), $active, true ) ? Plugin::basename() : '',
				'own_folder'  => Plugin::folder(),
			)
		);
	}

	/**
	 * The name to type: the site's title, or its host when it has none.
	 */
	public static function site_name(): string {
		$name = self::plain( (string) get_option( 'blogname' ) );
		return '' !== $name ? $name : (string) wp_parse_url( home_url(), PHP_URL_HOST );
	}

	/**
	 * Whether a typed name is the site's (letter case and extra spaces do not matter).
	 *
	 * @param string $typed Typed.
	 * @param string $name  The site's name.
	 */
	public static function matches( string $typed, string $name ): bool {
		$fold = static function ( string $text ): string {
			$text = self::plain( $text );
			return function_exists( 'mb_strtolower' ) ? mb_strtolower( $text, 'UTF-8' ) : strtolower( $text );
		};
		return '' !== $fold( $name ) && $fold( $typed ) === $fold( $name );
	}

	/**
	 * A title as plain text with single spaces.
	 *
	 * @param string $text Text, perhaps with HTML entities.
	 */
	private static function plain( string $text ): string {
		$text  = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$clean = preg_replace( '/\s+/u', ' ', $text );
		return trim( null === $clean ? $text : $clean );
	}

	/**
	 * Plugins' tables of this site: not WordPress's own, not of another WordPress in the same
	 * database whose prefix starts with this one's ("wp_" and "wp_shop_").
	 *
	 * @param \wpdb  $db     Connection.
	 * @param string $prefix This site's prefix.
	 * @return array<int,array{name:string,rows:int,bytes:int}>
	 */
	public static function tables( $db, string $prefix ): array {
		$sizes = array();
		foreach ( Raw_Query::rows( $db, 'SHOW TABLE STATUS LIKE ' . Raw_Query::quote( $db, addcslashes( $prefix, '_%\\' ) . '%' ) ) as $row ) {
			// 0 Name, 1 Engine (none for a view, which has nothing of its own), 4 Rows, 6 Data_length, 8 Index_length.
			if ( null !== $row[1] ) {
				$sizes[ (string) $row[0] ] = array(
					'name'  => (string) $row[0],
					'rows'  => (int) $row[4],
					'bytes' => (int) $row[6] + (int) $row[8],
				);
			}
		}
		$mine = self::plugin_tables( array_keys( $sizes ), $prefix );
		return array_values( array_intersect_key( $sizes, array_flip( $mine ) ) );
	}

	/**
	 * The names in a list of tables that belong to this site's plugins.
	 *
	 * @param string[] $names  Table names.
	 * @param string   $prefix This site's prefix.
	 * @return string[]
	 */
	public static function plugin_tables( array $names, string $prefix ): array {
		$names  = array_map( 'strval', $names );
		$have   = array_flip( $names );
		$others = array();
		foreach ( $names as $name ) {
			if ( strlen( $name ) > strlen( $prefix . 'options' ) && 'options' === substr( $name, -7 ) ) {
				$other = substr( $name, 0, -7 );
				if ( isset( $have[ $other . 'posts' ], $have[ $other . 'postmeta' ] ) ) {
					$others[] = $other;
				}
			}
		}
		return array_values(
			array_filter(
				$names,
				static function ( string $name ) use ( $prefix, $others ): bool {
					if ( '' === $prefix || 0 !== strpos( $name, $prefix ) || in_array( substr( $name, strlen( $prefix ) ), self::CORE, true ) ) {
						return false;
					}
					foreach ( $others as $other ) {
						if ( 0 === strpos( $name, $other ) ) {
							return false;
						}
					}
					return true;
				}
			)
		);
	}

	/**
	 * SQL condition for the comments that go.
	 *
	 * @param \wpdb $db Connection.
	 */
	public static function comments_where( $db ): string {
		$types = array();
		foreach ( self::COMMENT_TYPES as $type ) {
			$types[] = Raw_Query::quote( $db, $type );
		}
		return 'comment_type IN (' . implode( ', ', $types ) . ')';
	}

	/**
	 * SQL condition for temporary data in the options table (made again when needed).
	 *
	 * @param \wpdb $db Connection.
	 */
	public static function temporary_where( $db ): string {
		return '( option_name LIKE ' . Raw_Query::quote( $db, '\\_transient\\_%' ) . ' OR option_name LIKE ' . Raw_Query::quote( $db, '\\_site\\_transient\\_%' )
			. ' ) AND option_name NOT LIKE ' . Raw_Query::quote( $db, '%siteferry%' );
	}

	/**
	 * Whether plugins and themes may be deleted on this site (DISALLOW_FILE_MODS and its filter).
	 */
	public static function may_delete_files(): bool {
		return ! function_exists( 'wp_is_file_mod_allowed' ) || wp_is_file_mod_allowed( 'siteferry_reset' );
	}

	/**
	 * What "Full wipe" moves away, as names in the plugins, themes and uploads folders. SiteFerry,
	 * the theme the site then uses, SiteFerry's folders with the backups, the small guard files
	 * WordPress and hosts put there, and links to elsewhere stay.
	 *
	 * @param array $site  Site_Info::collect().
	 * @param array $theme The theme that stays: template and stylesheet.
	 * @return array{plugins:string[],themes:string[],uploads:string[]}
	 */
	public static function wiped( array $site, array $theme ): array {
		$guards = array( 'index.php', 'index.html', '.htaccess', 'web.config' );
		$list   = static function ( string $dir, array $keep ) use ( $guards ): array {
			$out = array();
			foreach ( is_dir( $dir ) ? (array) scandir( $dir ) : array() as $name ) {
				$name = (string) $name;
				$path = $dir . '/' . $name;
				if ( ! in_array( $name, array_merge( array( '.', '..' ), $guards, $keep ), true ) && ! is_link( $path ) && ! Io::is_link_or_junction( $path ) ) {
					$out[] = $name;
				}
			}
			return $out;
		};
		$own    = str_replace( '\\', '/', Storage::root() ) . '/';
		$up     = $site['uploads_dir'];
		return array(
			'plugins' => $list( $site['plugins_dir'], array( Plugin::folder(), 'siteferry' ) ),
			'themes'  => $list( $site['themes_dir'], array( $theme['template'], $theme['stylesheet'] ) ),
			'uploads' => array_values(
				array_filter(
					$list( $up, array() ),
					static function ( string $name ) use ( $up, $own ): bool {
						return 0 !== stripos( $name, 'siteferry-' ) && 0 !== stripos( $own, str_replace( '\\', '/', $up . '/' . $name ) . '/' );
					}
				)
			),
		);
	}

	/**
	 * Plugins that are switched off, as path in the plugins folder => name. A folder with an active
	 * plugin in it, SiteFerry and links to elsewhere are left out.
	 *
	 * @param array $site Site_Info::collect().
	 * @return array<string,string>
	 */
	public static function unused_plugins( array $site ): array {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$top  = static function ( string $file ): string {
			return explode( '/', str_replace( '\\', '/', $file ) )[0];
		};
		$keep = array_flip( array_map( $top, array_map( 'strval', (array) $site['active_plugins'] ) ) );
		$keep += array(
			Plugin::folder() => true,
			'siteferry'      => true,
		);
		$out  = array();
		foreach ( get_plugins() as $file => $data ) {
			$name = $top( (string) $file );
			$path = $site['plugins_dir'] . '/' . $name;
			if ( ! isset( $keep[ $name ] ) && ! isset( $out[ $name ] ) && file_exists( $path ) && ! is_link( $path ) && ! Io::is_link_or_junction( $path ) ) {
				$out[ $name ] = '' !== (string) $data['Name'] ? wp_strip_all_tags( (string) $data['Name'] ) : $name;
			}
		}
		return $out;
	}

	/**
	 * Themes that are neither active nor the active theme's parent, as folder => name.
	 *
	 * @param array $site Site_Info::collect().
	 * @return array<string,string>
	 */
	public static function unused_themes( array $site ): array {
		$out = array();
		foreach ( wp_get_themes( array( 'errors' => null ) ) as $folder => $theme ) {
			$folder = (string) $folder;
			$path   = $site['themes_dir'] . '/' . $folder;
			if ( in_array( $folder, array( $site['stylesheet'], $site['template'] ), true ) || false !== strpos( $folder, '/' ) || ! is_dir( $path ) || is_link( $path ) || Io::is_link_or_junction( $path ) ) {
				continue;
			}
			$name           = wp_strip_all_tags( (string) $theme->get( 'Name' ) );
			$out[ $folder ] = '' !== $name ? $name : $folder;
		}
		return $out;
	}

	/**
	 * The theme a fresh site uses: WordPress's default one if it is installed, else the present one.
	 *
	 * @param array $site Site_Info::collect().
	 * @return array{template:string,stylesheet:string,name:string}
	 */
	public static function fresh_theme( array $site ): array {
		$theme = wp_get_theme( WP_DEFAULT_THEME );
		if ( ! $theme->exists() ) {
			$theme = \WP_Theme::get_core_default_theme();
		}
		if ( ! $theme || ! $theme->exists() ) {
			$theme = wp_get_theme( (string) $site['stylesheet'] );
		}
		return array(
			'template'   => $theme->get_template(),
			'stylesheet' => $theme->get_stylesheet(),
			'name'       => wp_strip_all_tags( (string) $theme->get( 'Name' ) ),
		);
	}
}
