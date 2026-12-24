<?php
/**
 * A small WebDAV server on disk, for tests: plain, or with Nextcloud's chunked uploads.
 *
 * @package SiteFerry
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

use SiteFerry\Storage\Storage_Exception;
use SiteFerry\Storage\Transport;

/**
 * Files live in "files" and chunks in "uploads" under the data folder.
 */
final class Fake_Webdav {

	/** Paths of the two trees, as Nextcloud has them. */
	const FILES   = '/remote.php/dav/files/tester';
	const UPLOADS = '/remote.php/dav/uploads/tester';

	/** @var string Data folder. */
	public $dir;

	/** @var array user, pass, cloud (chunked uploads), max_body (0: any), ranges. */
	public $config;

	/** @var int[] Status codes to answer the next requests with. */
	public $fail_next = array();

	/** @var string[] Requests handled: "METHOD path". */
	public $log = array();

	/** @var bool Answer the next MOVE with 504 although it works, as a proxy does. */
	public $slow_move = false;

	/**
	 * Constructor.
	 *
	 * @param string $dir    Data folder.
	 * @param array  $config Settings.
	 */
	public function __construct( string $dir, array $config ) {
		$this->dir    = rtrim( str_replace( '\\', '/', $dir ), '/' );
		$this->config = $config + array( 'cloud' => true, 'max_body' => 0, 'ranges' => true );
		foreach ( array( '/files', '/uploads' ) as $sub ) {
			is_dir( $this->dir . $sub ) || mkdir( $this->dir . $sub, 0755, true );
		}
	}

	/** File on disk for a URL path, or null when it is outside both trees. */
	private function local( string $path ): ?string {
		$path = rawurldecode( rtrim( $path, '/' ) );
		if ( false !== strpos( $path, '..' ) ) {
			return null;
		}
		foreach ( array( self::FILES => '/files', self::UPLOADS => '/uploads' ) as $url => $sub ) {
			if ( $path === $url || 0 === strpos( $path, $url . '/' ) ) {
				return '/uploads' === $sub && ! $this->config['cloud'] ? null : $this->dir . $sub . substr( $path, strlen( $url ) );
			}
		}
		return null;
	}

	/** An answer. */
	private static function answer( int $status, string $body = '', array $headers = array() ): array {
		return array( 'status' => $status, 'headers' => $headers, 'body' => $body );
	}

	/** Handles one request; header names in lower case. */
	public function handle( string $method, string $uri, array $headers, string $body ): array {
		$path        = (string) parse_url( $uri, PHP_URL_PATH );
		$this->log[] = $method . ' ' . $path;
		if ( array() !== $this->fail_next ) {
			return self::answer( array_shift( $this->fail_next ) );
		}
		if ( ( $headers['authorization'] ?? '' ) !== 'Basic ' . base64_encode( $this->config['user'] . ':' . $this->config['pass'] ) ) {
			return self::answer( 401, '', array( 'www-authenticate' => 'Basic realm="test"' ) );
		}
		$file = $this->local( $path );
		if ( null === $file ) {
			return self::answer( 'GET' === $method ? 404 : 405 );
		}
		if ( $this->config['max_body'] > 0 && strlen( $body ) > $this->config['max_body'] ) {
			return self::answer( 413 );
		}
		switch ( $method ) {
			case 'MKCOL':
				if ( file_exists( $file ) ) {
					return self::answer( 405 );
				}
				if ( ! is_dir( dirname( $file ) ) ) {
					return self::answer( 409 );
				}
				mkdir( $file );
				return self::answer( 201 );
			case 'PUT':
				if ( ! is_dir( dirname( $file ) ) ) {
					return self::answer( 0 === strpos( $path, self::UPLOADS ) ? 404 : 409 );
				}
				$new = ! is_file( $file );
				file_put_contents( $file, $body );
				return self::answer( $new ? 201 : 204 );
			case 'GET':
				if ( ! is_file( $file ) ) {
					return self::answer( 404 );
				}
				$size = filesize( $file );
				if ( $this->config['ranges'] && preg_match( '/^bytes=(\d+)-(\d+)$/', $headers['range'] ?? '', $m ) ) {
					if ( (int) $m[1] >= $size ) {
						return self::answer( 416 );
					}
					$end = min( (int) $m[2], $size - 1 );
					return self::answer( 206, (string) file_get_contents( $file, false, null, (int) $m[1], $end - (int) $m[1] + 1 ), array( 'content-range' => "bytes {$m[1]}-$end/$size" ) );
				}
				return self::answer( 200, (string) file_get_contents( $file ) );
			case 'DELETE':
				if ( ! file_exists( $file ) ) {
					return self::answer( 404 );
				}
				$this->remove( $file );
				return self::answer( 204 );
			case 'MOVE':
				return $this->move( $path, $headers );
			case 'PROPFIND':
				return $this->propfind( $path, $file, (string) ( $headers['depth'] ?? '1' ) );
		}
		return self::answer( 405 );
	}

	/** Puts the chunks of an upload together. */
	private function move( string $path, array $headers ): array {
		$folder = $this->local( dirname( $path ) );
		$target = $this->local( (string) parse_url( $headers['destination'] ?? '', PHP_URL_PATH ) );
		if ( '.file' !== basename( $path ) || null === $target || ! is_dir( $folder ) ) {
			return self::answer( 404 );
		}
		$out = fopen( $target . '.tmp', 'wb' );
		foreach ( array_diff( scandir( $folder ), array( '.', '..' ) ) as $chunk ) {
			fwrite( $out, file_get_contents( $folder . '/' . $chunk ) );
		}
		fclose( $out );
		if ( filesize( $target . '.tmp' ) !== (int) ( $headers['oc-total-length'] ?? -1 ) ) {
			unlink( $target . '.tmp' );
			return self::answer( 400 );
		}
		rename( $target . '.tmp', $target );
		$this->remove( $folder );
		if ( $this->slow_move ) {
			$this->slow_move = false;
			return self::answer( 504 );
		}
		return self::answer( 201 );
	}

	/** Lists a file or folder, with another namespace prefix than the client's. */
	private function propfind( string $path, string $file, string $depth ): array {
		if ( ! file_exists( $file ) ) {
			return self::answer( 404 );
		}
		clearstatcache();
		$list = array( rtrim( $path, '/' ) . ( is_dir( $file ) ? '/' : '' ) => $file );
		if ( '1' === $depth && is_dir( $file ) ) {
			foreach ( array_diff( scandir( $file ), array( '.', '..' ) ) as $name ) {
				$list[ rtrim( $path, '/' ) . '/' . rawurlencode( $name ) ] = $file . '/' . $name;
			}
		}
		$xml = '<?xml version="1.0"?><D:multistatus xmlns:D="DAV:" xmlns:oc="http://owncloud.org/ns">';
		foreach ( $list as $href => $item ) {
			$folder = is_dir( $item );
			$xml   .= '<D:response><D:href>' . htmlspecialchars( $href, ENT_XML1 ) . '</D:href><D:propstat><D:prop>'
				. ( $folder ? '<D:resourcetype><D:collection/></D:resourcetype>' : '<D:getcontentlength>' . filesize( $item ) . '</D:getcontentlength><D:resourcetype/>' )
				. '<D:getlastmodified>' . gmdate( 'D, d M Y H:i:s', filemtime( $item ) ) . ' GMT</D:getlastmodified></D:prop><D:status>HTTP/1.1 200 OK</D:status></D:propstat>'
				. ( $folder ? '<D:propstat><D:prop><D:getcontentlength/></D:prop><D:status>HTTP/1.1 404 Not Found</D:status></D:propstat>' : '' ) . '</D:response>';
		}
		return self::answer( 207, $xml . '</D:multistatus>', array( 'content-type' => 'application/xml; charset=utf-8' ) );
	}

	/** Removes a file or folder. */
	private function remove( string $path ): void {
		if ( is_dir( $path ) ) {
			foreach ( array_diff( scandir( $path ), array( '.', '..' ) ) as $name ) {
				$this->remove( $path . '/' . $name );
			}
			rmdir( $path );
		} else {
			unlink( $path );
		}
	}
}

/**
 * Hands requests straight to a Fake_Webdav.
 */
final class Fake_Webdav_Transport implements Transport {

	/** @var Fake_Webdav The fake. */
	public $dav;

	/** Constructor. */
	public function __construct( Fake_Webdav $dav ) {
		$this->dav = $dav;
	}

	/** Sends a request. */
	public function request( string $method, string $url, array $headers, string $body = '', int $timeout = 60 ): array {
		return $this->dav->handle( $method, substr( $url, strlen( 'https://dav.test' ) ), array_change_key_case( $headers ), $body );
	}
}
