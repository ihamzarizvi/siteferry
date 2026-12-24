<?php
/**
 * What changed in the staging copy's files, and bringing it to the live site.
 *
 * @package SiteFerry
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

namespace SiteFerry\Staging;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text: they are returned as JSON (the admin page shows them with textContent), printed by WP-CLI or sent in plain-text emails, never echoed into HTML.

use SiteFerry\Archive\Io;
use SiteFerry\Database\Replacer;
use SiteFerry\Export\Scanner;
use SiteFerry\Import\Journal;
use SiteFerry\Import\Swap_Step;
use SiteFerry\Jobs\Job_Exception;

defined( 'ABSPATH' ) || exit;

/**
 * Compares three lists: the files as they were when the copy was made (kept then, with sizes and
 * dates), the copy's now, and the live site's now. A plugin, a theme and a must-use plugin go as a
 * whole, so the files of two versions never mix; in the uploads and languages folders each file goes
 * by itself. Anything else in wp-content, and WordPress itself, stays.
 *
 * What the live site changed too is a conflict: it stays unless the copy was chosen to win.
 */
final class Push_Files {

	/** Folders whose entries go as a whole, and folders whose files go one by one. */
	const WHOLE  = array( 'plugins', 'themes', 'mu-plugins' );
	const SINGLE = array( 'uploads', 'languages' );

	/** Text files in the uploads folder that plugins write with the site's address in them. */
	const TEXT      = array( 'css', 'json', 'svg' );
	const TEXT_SIZE = 5242880;

	/**
	 * The copy's and the live site's wp-content, no slash at the end.
	 *
	 * @var string
	 */
	private $stage;

	/**
	 * Live wp-content.
	 *
	 * @var string
	 */
	private $live;

	/**
	 * Items never touched (relative to wp-content) => true.
	 *
	 * @var array<string,bool>
	 */
	private $own;

	/**
	 * Replaces the copy's addresses in text files.
	 *
	 * @var Replacer
	 */
	private $replacer;

	/**
	 * Constructor.
	 *
	 * @param string                $stage The copy's wp-content.
	 * @param string                $live  Live wp-content.
	 * @param string[]              $own   Items never touched, such as "plugins/siteferry".
	 * @param array<string,string>  $pairs Search and replace pairs, copy to live.
	 */
	public function __construct( string $stage, string $live, array $own, array $pairs ) {
		$this->stage    = rtrim( $stage, '/' );
		$this->live     = rtrim( $live, '/' );
		$this->own      = array_fill_keys( $own, true );
		$this->replacer = new Replacer( $pairs );
	}

	/**
	 * The item a file belongs to ("plugins/akismet", "uploads/2026/12/a.jpg"), or '' for files that
	 * are not brought over.
	 *
	 * @param string $path Relative to wp-content.
	 */
	public function item( string $path ): string {
		$parts = explode( '/', $path );
		if ( count( $parts ) < 2 ) {
			return '';
		}
		$item = in_array( $parts[0], self::WHOLE, true ) ? $parts[0] . '/' . $parts[1] : ( in_array( $parts[0], self::SINGLE, true ) ? $path : '' );
		return '' === $item || isset( $this->own[ $item ] ) || ( 'uploads' === $parts[0] && 0 === strpos( $parts[1], 'siteferry-' ) ) ? '' : $item;
	}

	/**
	 * Items whose files in the copy are not what they were, or are gone.
	 *
	 * @param iterable<string> $base   Lines of the list kept with the copy (Scanner's, relative to wp-content).
	 * @param iterable<string> $stage  Lines of the copy's list now.
	 * @return string[]
	 */
	public function changed( iterable $base, iterable $stage ): array {
		$were  = array();
		$items = array();
		foreach ( $base as $line ) {
			$entry = Scanner::parse_line( rtrim( $line, "\r\n" ) );
			if ( null !== $entry && 'f' === $entry['type'] && '' !== $this->item( $entry['path'] ) ) {
				$were[ $entry['path'] ] = $entry['size'] . ' ' . $entry['mtime'];
			}
		}
		foreach ( $stage as $line ) {
			$entry = Scanner::parse_line( rtrim( $line, "\r\n" ) );
			if ( null === $entry || 'f' !== $entry['type'] ) {
				continue;
			}
			$item = $this->item( $entry['path'] );
			if ( '' !== $item && ( ! isset( $were[ $entry['path'] ] ) || $were[ $entry['path'] ] !== $entry['size'] . ' ' . $entry['mtime'] ) ) {
				$items[ $item ] = true;
			}
			unset( $were[ $entry['path'] ] );
		}
		foreach ( array_keys( $were ) as $path ) {
			$items[ $this->item( (string) $path ) ] = true;
		}
		$items = array_map( 'strval', array_keys( $items ) );
		sort( $items );
		return $items;
	}

	/**
	 * What to do about one changed item, or null when both sides are the same already.
	 *
	 * @param string            $item Item.
	 * @param array<string,string> $were Its files when the copy was made: path => "size mtime".
	 * @return array{item:string,kind:string,conflict:bool,bytes:int}|null kind: added, changed or deleted.
	 */
	public function decide( string $item, array $were ): ?array {
		$stage = self::files( $this->stage, $item );
		$live  = self::files( $this->live, $item );
		if ( array() === $stage && array() === $live ) {
			return null;
		}
		$same = array_keys( $stage ) === array_keys( $live );
		if ( $same ) {
			foreach ( array_keys( $stage ) as $path ) {
				if ( ! $this->equal( (string) $path ) ) {
					$same = false;
					break;
				}
			}
		}
		if ( $same ) {
			return null;
		}
		ksort( $were );
		if ( array() === $stage && array() === $were ) {
			return null;
		}
		$bytes = 0;
		foreach ( $stage as $facts ) {
			$bytes += (int) $facts;
		}
		return array(
			'item'     => $item,
			'kind'     => array() === $stage ? 'deleted' : ( array() === $live ? 'added' : 'changed' ),
			'conflict' => $live !== $were,
			'bytes'    => $bytes,
		);
	}

	/**
	 * Files of an item under a wp-content folder: path => "size mtime", by path. Links are not followed.
	 *
	 * @param string $root wp-content.
	 * @param string $item Item.
	 * @return array<string,string>
	 */
	public static function files( string $root, string $item ): array {
		$path = $root . '/' . $item;
		clearstatcache();
		if ( is_link( $path ) || Io::is_link_or_junction( $path ) ) {
			return array( $item => '0 link' );
		}
		if ( is_file( $path ) ) {
			return array( $item => filesize( $path ) . ' ' . filemtime( $path ) );
		}
		$out = array();
		foreach ( is_dir( $path ) ? (array) scandir( $path ) : array() as $name ) {
			if ( '.' !== $name && '..' !== $name && ! in_array( $name, \SiteFerry\Export\Exclusions::NAMES, true ) ) {
				$out += self::files( $root, $item . '/' . $name );
			}
		}
		ksort( $out );
		return $out;
	}

	/**
	 * Copies one file of an item to the working folder, as it will be on the live site.
	 *
	 * @param string $path Relative to wp-content.
	 * @param string $into Working folder.
	 * @throws Job_Exception If it cannot be copied.
	 */
	public function ready( string $path, string $into ): void {
		$from = $this->stage . '/' . $path;
		$to   = $into . '/' . $path;
		if ( ! is_dir( dirname( $to ) ) && ! mkdir( dirname( $to ), 0755, true ) && ! is_dir( dirname( $to ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- runs in cron and WP-CLI, where WP_Filesystem may need credentials.
			throw new Job_Exception( sprintf( /* translators: %s: a folder path */ __( 'Cannot create the folder "%s".', 'siteferry' ), dirname( $to ) ), Job_Exception::STEP );
		}
		$text = $this->text( $path );
		$done = Io::quiet(
			static function () use ( $from, $to, $text ) {
				$ok = null === $text ? copy( $from, $to ) : strlen( $text ) === file_put_contents( $to, $text ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
				return $ok && touch( $to, (int) filemtime( $from ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch -- keeps the file's date.
			}
		);
		if ( ! $done ) {
			throw new Job_Exception( sprintf( /* translators: %s: a file path */ __( 'Cannot copy "%s" from the staging copy.', 'siteferry' ), 'wp-content/' . $path ), Job_Exception::STEP );
		}
	}

	/**
	 * Puts the readied items into the live site; what was there goes to the rollback folder.
	 *
	 * @param array   $items    decide()'s answers to carry out.
	 * @param string  $from     Working folder (ready()).
	 * @param string  $rollback Rollback folder.
	 * @param Journal $journal  Journal.
	 * @throws Job_Exception If something is in use (the caller rolls back).
	 */
	public function apply( array $items, string $from, string $rollback, Journal $journal ): void {
		foreach ( $items as $entry ) {
			$target = $this->live . '/' . $entry['item'];
			try {
				if ( file_exists( $target ) || is_link( $target ) ) {
					$aside = $rollback . '/' . sprintf( '%05d', $journal->count() ) . '-' . basename( $target );
					Swap_Step::rename( $target, $aside, 5.0 );
					$journal->add( 'backup', $target, $aside );
				}
				if ( 'deleted' !== $entry['kind'] ) {
					if ( ! is_dir( dirname( $target ) ) ) {
						mkdir( dirname( $target ), 0755, true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
					}
					Swap_Step::rename( $from . '/' . $entry['item'], $target, 5.0 );
					$journal->add( 'install', $from . '/' . $entry['item'], $target );
				}
			} catch ( Job_Exception $e ) {
				throw new Job_Exception( sprintf( /* translators: %s: a file or folder, such as wp-content/themes/mytheme */ __( '%s is in use by another program (an editor, File Explorer or a backup tool), so nothing was changed. Close it and try again.', 'siteferry' ), 'wp-content/' . $entry['item'] ), Job_Exception::STEP );
			}
		}
	}

	/**
	 * Whether a file has the same contents on both sides (with the copy's addresses replaced).
	 *
	 * @param string $path Relative to wp-content.
	 */
	private function equal( string $path ): bool {
		$live = $this->live . '/' . $path;
		$text = $this->text( $path );
		if ( null !== $text ) {
			return filesize( $live ) === strlen( $text ) && file_get_contents( $live ) === $text; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		}
		$stage = $this->stage . '/' . $path;
		return is_file( $live ) && is_file( $stage ) && filesize( $live ) === filesize( $stage ) && md5_file( $live ) === md5_file( $stage );
	}

	/**
	 * A text file of the uploads folder with the live addresses, or null for other files.
	 *
	 * @param string $path Relative to wp-content.
	 */
	private function text( string $path ): ?string {
		$file = $this->stage . '/' . $path;
		if ( 0 !== strpos( $path, 'uploads/' ) || ! in_array( strtolower( (string) pathinfo( $path, PATHINFO_EXTENSION ) ), self::TEXT, true ) || ! is_file( $file ) || filesize( $file ) > self::TEXT_SIZE ) {
			return null;
		}
		return $this->replacer->replace( (string) file_get_contents( $file ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	}
}
