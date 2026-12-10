<?php
/**
 * Backups downloaded from a link: Google Drive and Dropbox share links, or any direct link.
 *
 * @package SiteFerry
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

namespace SiteFerry\Storage;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text: they are returned as JSON (the admin page shows them with textContent), printed by WP-CLI or sent in plain-text emails, never echoed into HTML.

defined( 'ABSPATH' ) || exit;

/**
 * Turns a pasted link into the address the file itself comes from, asks that address for the
 * file's size and name, and reads it in ranges. Share pages are turned into download addresses:
 * Google Drive's into drive.usercontent.google.com (with the "download anyway" answer to the
 * virus-scan page of large files), Dropbox's into the same link with dl=1. Redirects are
 * followed here (at most MAX_REDIRECTS, http and https only), each one checked again.
 *
 * The server must answer Range requests: large files are read 8 MB at a time, so a download
 * continues where it stopped.
 */
final class Link {

	const MAX_REDIRECTS = 8;

	/** Seconds for one range. */
	const TIMEOUT = 120;

	/**
	 * Where the file comes from: the download address and what to call the place.
	 *
	 * @param string $input The pasted link.
	 * @return array{url:string,from:string}
	 * @throws Storage_Exception If it is not a link SiteFerry can download.
	 */
	public static function parse( string $input ): array {
		$input = trim( $input );
		$parts = wp_parse_url( $input );
		if ( ! is_array( $parts ) || ! isset( $parts['scheme'], $parts['host'] ) || ! in_array( strtolower( $parts['scheme'] ), array( 'http', 'https' ), true ) || strlen( $input ) > 2000 ) {
			throw new Storage_Exception( __( 'Paste a link that starts with https:// (or http://).', 'siteferry' ), Storage_Exception::CONFIG );
		}
		$host  = strtolower( $parts['host'] );
		$path  = isset( $parts['path'] ) ? $parts['path'] : '';
		$query = array();
		if ( isset( $parts['query'] ) ) {
			parse_str( $parts['query'], $query );
		}

		if ( in_array( $host, array( 'drive.google.com', 'docs.google.com', 'drive.usercontent.google.com' ), true ) ) {
			if ( preg_match( '#/(drive/(u/\d+/)?folders|folderview)#', $path ) ) {
				throw new Storage_Exception( __( 'That is a link to a Google Drive folder. Share the backup file itself and paste its link.', 'siteferry' ), Storage_Exception::CONFIG );
			}
			if ( preg_match( '#^/(document|spreadsheets|presentation|forms)/#', $path ) ) {
				throw new Storage_Exception( __( 'That is a link to a Google document, not to a backup file.', 'siteferry' ), Storage_Exception::CONFIG );
			}
			$id = '';
			if ( preg_match( '#/file/(?:u/\d+/)?d/([A-Za-z0-9_-]+)#', $path, $match ) ) {
				$id = $match[1];
			} elseif ( isset( $query['id'] ) && is_string( $query['id'] ) ) {
				$id = $query['id'];
			}
			if ( ! preg_match( '/^[A-Za-z0-9_-]{10,200}$/', $id ) ) {
				throw new Storage_Exception( __( 'SiteFerry cannot find the file in that Google Drive link. In Drive, use Share › Copy link on the backup file.', 'siteferry' ), Storage_Exception::CONFIG );
			}
			return array(
				'url'  => 'https://drive.usercontent.google.com/download?id=' . $id . '&export=download&confirm=t',
				'from' => 'Google Drive',
			);
		}

		if ( in_array( $host, array( 'dropbox.com', 'www.dropbox.com' ), true ) ) {
			if ( preg_match( '#^/(home|sh)(/|$)#', $path ) ) {
				throw new Storage_Exception( __( 'That is a link to a Dropbox folder or page. Share the backup file itself and paste its link.', 'siteferry' ), Storage_Exception::CONFIG );
			}
			unset( $query['dl'], $query['raw'] );
			$query['dl'] = '1';
			return array(
				'url'  => 'https://www.dropbox.com' . $path . '?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 ),
				'from' => 'Dropbox',
			);
		}

		return array(
			'url'  => $input,
			'from' => $host,
		);
	}

	/**
	 * Asks for the first byte: the file's size and name, and whether it can be read in ranges.
	 *
	 * @param Transport $transport HTTP.
	 * @param string    $url       Download address.
	 * @param string    $from      What to call the place, for messages.
	 * @return array{size:int,name:string}
	 * @throws Storage_Exception If no backup file comes from there.
	 */
	public static function probe( Transport $transport, string $url, string $from ): array {
		list( $response, $final ) = self::get( $transport, $url, array( 'Range' => 'bytes=0-0' ), $from );
		$status = $response['status'];
		self::refuse_page( $response, $from );
		$name = self::file_name( $response, $final );
		if ( 206 === $status && preg_match( '#^bytes 0-0/(\d+)$#', trim( self::header( $response, 'content-range' ) ), $match ) ) {
			return array(
				'size'   => (int) $match[1],
				'name'   => $name,
			);
		}
		throw new Storage_Exception( sprintf( /* translators: %s: where the link points, such as Dropbox or example.com */ __( '%s does not send files in pieces, which SiteFerry needs to download large files safely. Download the backup to your computer and use Restore from a file.', 'siteferry' ), $from ), Storage_Exception::REMOTE );
	}

	/**
	 * Reads $length bytes from $offset.
	 *
	 * @param Transport $transport HTTP.
	 * @param string    $url       Download address.
	 * @param string    $from      What to call the place.
	 * @param int       $offset    First byte.
	 * @param int       $length    Bytes.
	 * @throws Storage_Exception If something else comes back.
	 */
	public static function range( Transport $transport, string $url, string $from, int $offset, int $length ): string {
		list( $response ) = self::get( $transport, $url, array( 'Range' => sprintf( 'bytes=%d-%d', $offset, $offset + $length - 1 ) ), $from );
		self::refuse_page( $response, $from );
		if ( 206 !== $response['status'] || ! preg_match( '#^bytes ' . $offset . '-#', trim( self::header( $response, 'content-range' ) ) ) ) {
			throw new Storage_Exception( sprintf( /* translators: %s: where the link points, such as Dropbox or example.com */ __( '%s sent a different part of the file than requested.', 'siteferry' ), $from ), Storage_Exception::TRANSIENT );
		}
		return $response['body'];
	}

	/**
	 * A GET that follows redirects; returns the last response and its address.
	 *
	 * @param Transport            $transport HTTP.
	 * @param string               $url       Address.
	 * @param array<string,string> $headers   Request headers.
	 * @param string               $from      What to call the place.
	 * @return array{0:array,1:string}
	 * @throws Storage_Exception On errors and refusals.
	 */
	private static function get( Transport $transport, string $url, array $headers, string $from ): array {
		for ( $hops = 0; ; ++$hops ) {
			$response = $transport->request( 'GET', $url, $headers, '', self::TIMEOUT );
			$status   = $response['status'];
			if ( in_array( $status, array( 301, 302, 303, 307, 308 ), true ) ) {
				$location = self::header( $response, 'location' );
				if ( '' === $location || $hops >= self::MAX_REDIRECTS ) {
					throw new Storage_Exception( sprintf( /* translators: %s: where the link points, such as Dropbox or example.com */ __( '%s sent the download round in circles.', 'siteferry' ), $from ), Storage_Exception::REMOTE );
				}
				$url = self::resolve( $url, $location );
				continue;
			}
			if ( 200 === $status || 206 === $status ) {
				return array( $response, $url );
			}
			if ( 429 === $status || $status >= 500 ) {
				throw new Storage_Exception( sprintf( /* translators: 1: where the link points, such as Dropbox, 2: an HTTP status code */ __( '%1$s is busy or had a problem (HTTP %2$d). Try again in a while.', 'siteferry' ), $from, $status ), Storage_Exception::TRANSIENT );
			}
			if ( 401 === $status || 403 === $status ) {
				throw new Storage_Exception( sprintf( /* translators: 1: where the link points, such as Dropbox, 2: an HTTP status code */ __( '%1$s refused the download (HTTP %2$d). Share the file with "Anyone with the link" and try again.', 'siteferry' ), $from, $status ), Storage_Exception::AUTH );
			}
			if ( 404 === $status || 410 === $status ) {
				throw new Storage_Exception( sprintf( /* translators: 1: where the link points, such as Dropbox, 2: an HTTP status code */ __( 'There is no file at that link on %1$s (HTTP %2$d).', 'siteferry' ), $from, $status ), Storage_Exception::NOT_FOUND );
			}
			throw new Storage_Exception( sprintf( /* translators: 1: where the link points, such as Dropbox, 2: an HTTP status code */ __( '%1$s answered with HTTP %2$d instead of the file.', 'siteferry' ), $from, $status ), Storage_Exception::REMOTE );
		}
	}

	/**
	 * A redirect target as a full http(s) address.
	 *
	 * @param string $base     The address that redirected.
	 * @param string $location Its Location header.
	 * @throws Storage_Exception If it leads anywhere but http(s).
	 */
	private static function resolve( string $base, string $location ): string {
		if ( preg_match( '#^https?://#i', $location ) ) {
			return $location;
		}
		$parts = wp_parse_url( $base );
		if ( preg_match( '#^[a-z][a-z0-9+.-]*:#i', $location ) || ! is_array( $parts ) || ! isset( $parts['scheme'], $parts['host'] ) ) {
			throw new Storage_Exception( __( 'The link redirects to an address SiteFerry cannot download from.', 'siteferry' ), Storage_Exception::REMOTE );
		}
		$origin = $parts['scheme'] . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
		if ( 0 === strpos( $location, '//' ) ) {
			return $parts['scheme'] . ':' . $location;
		}
		if ( 0 === strpos( $location, '/' ) ) {
			return $origin . $location;
		}
		$dir = isset( $parts['path'] ) ? (string) preg_replace( '#/[^/]*$#', '/', $parts['path'] ) : '/';
		return $origin . ( '' === $dir ? '/' : $dir ) . $location;
	}

	/**
	 * Refuses a web page where the file should be (a sign-in page, Google's "quota exceeded" page).
	 *
	 * @param array  $response Response.
	 * @param string $from     What to call the place.
	 * @throws Storage_Exception If it is one.
	 */
	private static function refuse_page( array $response, string $from ): void {
		if ( preg_match( '#^\s*(text/html|application/xhtml)#i', self::header( $response, 'content-type' ) ) ) {
			throw new Storage_Exception(
				'Google Drive' === $from
					? __( 'Google Drive sent a web page instead of the file. Check that the file is shared with "Anyone with the link"; if it was downloaded many times today, Google may refuse more downloads for a while.', 'siteferry' )
					: sprintf( /* translators: %s: where the link points, such as Dropbox or example.com */ __( '%s sent a web page instead of the file. Paste a link to the file itself, shared with anyone who has the link.', 'siteferry' ), $from ),
				Storage_Exception::REMOTE
			);
		}
	}

	/**
	 * The file name from Content-Disposition, else from the address.
	 *
	 * @param array  $response Response.
	 * @param string $url      Address it came from.
	 */
	private static function file_name( array $response, string $url ): string {
		$disposition = self::header( $response, 'content-disposition' );
		if ( preg_match( "/filename\\*\\s*=\\s*(?:UTF-8|utf-8)''([^;\\s]+)/", $disposition, $match ) ) {
			return self::base( rawurldecode( $match[1] ) );
		}
		if ( preg_match( '/filename\s*=\s*"([^"]+)"/', $disposition, $match ) || preg_match( '/filename\s*=\s*([^;\s]+)/', $disposition, $match ) ) {
			return self::base( $match[1] );
		}
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		return self::base( rawurldecode( $path ) );
	}

	/**
	 * The last part of a path, without anything a file name cannot hold.
	 *
	 * @param string $name Name or path.
	 */
	private static function base( string $name ): string {
		$name = (string) preg_replace( '#^.*[/\\\\]#', '', $name );
		return substr( (string) preg_replace( '/[\x00-\x1f]/', '', $name ), 0, 200 );
	}

	/**
	 * A response header ('' when missing).
	 *
	 * @param array  $response Response.
	 * @param string $name     Lower-case name.
	 */
	private static function header( array $response, string $name ): string {
		return isset( $response['headers'][ $name ] ) ? (string) $response['headers'][ $name ] : '';
	}
}
