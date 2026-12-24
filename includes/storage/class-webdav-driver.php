<?php
/**
 * WebDAV storage: Nextcloud, ownCloud, a NAS and other servers.
 *
 * @package SiteFerry
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

namespace SiteFerry\Storage;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text: they are returned as JSON (the admin page shows them with textContent), printed by WP-CLI or sent in plain-text emails, never echoed into HTML.

defined( 'ABSPATH' ) || exit;

/**
 * Plain WebDAV has no way to send a file in several requests, so a backup is stored there as
 * numbered parts (see Parts), one request each, small enough for the memory and time limits of
 * shared hosting. Nextcloud and ownCloud can put chunks together themselves; there a backup stays
 * one file. Which of the two applies is asked when a transfer starts.
 */
final class Webdav_Driver implements Driver {

	/** Bytes per request when the server puts chunks together. */
	const CHUNK = 8388608;

	/** Smallest part of a backup on other servers, and the largest it grows to for huge backups. */
	const PART     = 20971520;
	const PART_MAX = 104857600;

	/** Seconds for a request with data, and for a small one. */
	const TIMEOUT       = 120;
	const SHORT_TIMEOUT = 30;

	/** How often to look whether the server has put a large file together, five seconds apart. */
	const ASSEMBLY_CHECKS = 24;

	/** Nextcloud's and ownCloud's address of a user's files. */
	const CLOUD = '#^(https?://.+/remote\.php/dav)/files/([^/]+)$#';

	/**
	 * Settings from normalize().
	 *
	 * @var array
	 */
	private $settings;

	/**
	 * Password.
	 *
	 * @var string
	 */
	private $password;

	/**
	 * HTTP.
	 *
	 * @var Transport
	 */
	private $transport;

	/**
	 * Waits between attempts (tests).
	 *
	 * @var callable|null
	 */
	private $sleep;

	/**
	 * Off during a connection test: errors show at once.
	 *
	 * @var bool
	 */
	private $retry = true;

	/**
	 * Constructor.
	 *
	 * @param array         $settings  Settings.
	 * @param string        $password  Password.
	 * @param Transport     $transport HTTP.
	 * @param callable|null $sleep     Receives seconds to wait (tests).
	 */
	public function __construct(
		array $settings,
		#[\SensitiveParameter]
		string $password,
		Transport $transport,
		?callable $sleep = null
	) {
		$this->settings  = $settings;
		$this->password  = $password;
		$this->transport = $transport;
		$this->sleep     = $sleep;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array                $settings  Settings.
	 * @param array<string,string> $secrets   Secrets.
	 * @param Transport            $transport HTTP.
	 */
	public static function create( array $settings, array $secrets, Transport $transport ): Driver {
		return new self( $settings, isset( $secrets['password'] ) ? $secrets['password'] : '', $transport );
	}

	/**
	 * {@inheritDoc}
	 */
	public static function secrets(): array {
		return array( 'password' => __( 'password', 'siteferry' ) );
	}

	/**
	 * {@inheritDoc}
	 */
	public static function info(): array {
		return array( 'available' => function_exists( 'simplexml_load_string' ) );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array $input Raw input.
	 * @throws Storage_Exception On invalid input.
	 */
	public static function normalize( array $input ): array {
		$raw = trim( isset( $input['url'] ) && is_scalar( $input['url'] ) ? (string) $input['url'] : '' );
		if ( '' !== $raw && ! preg_match( '#^[a-z][a-z0-9+.-]*://#i', $raw ) ) {
			$raw = 'https://' . $raw;
		}
		$parts  = wp_parse_url( $raw );
		$scheme = is_array( $parts ) ? strtolower( (string) ( $parts['scheme'] ?? '' ) ) : '';
		$host   = is_array( $parts ) ? strtolower( (string) ( $parts['host'] ?? '' ) ) : '';
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) || ! preg_match( '/^[a-z0-9]([a-z0-9_-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9_-]*[a-z0-9])?)*$/', $host )
			|| isset( $parts['user'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] ) || strlen( $raw ) > 500 ) {
			throw new Storage_Exception( __( 'Enter the WebDAV address, such as https://cloud.example.com/remote.php/dav/files/USERNAME (no user name or password in it).', 'siteferry' ), Storage_Exception::CONFIG );
		}
		$url = $scheme . '://' . $host . ( isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '' );
		foreach ( self::segments( rawurldecode( (string) ( $parts['path'] ?? '' ) ) ) as $segment ) {
			$url .= '/' . rawurlencode( $segment );
		}

		$username = trim( isset( $input['username'] ) && is_scalar( $input['username'] ) ? (string) $input['username'] : '' );
		if ( '' === $username || strlen( $username ) > 200 || preg_match( '/[:\x00-\x1f\x7f]/', $username ) ) {
			throw new Storage_Exception( __( 'Enter the user name.', 'siteferry' ), Storage_Exception::CONFIG );
		}
		$password = isset( $input['password'] ) && is_scalar( $input['password'] ) ? (string) $input['password'] : '';
		if ( strlen( $password ) > 500 || preg_match( '/[\x00-\x1f\x7f]/', $password ) ) {
			throw new Storage_Exception( __( 'The password contains characters that are not allowed.', 'siteferry' ), Storage_Exception::CONFIG );
		}
		$folder = self::segments( str_replace( '\\', '/', isset( $input['folder'] ) && is_scalar( $input['folder'] ) ? (string) $input['folder'] : 'siteferry' ) );
		foreach ( $folder as $segment ) {
			if ( ! preg_match( '/^[\p{L}\p{N}_-][\p{L}\p{N}._ -]{0,99}$/u', $segment ) ) {
				throw new Storage_Exception( __( 'The folder may contain only letters, digits, spaces, ".", "-", "_" and "/" between folder names.', 'siteferry' ), Storage_Exception::CONFIG );
			}
		}
		return array(
			'settings' => array(
				'url'      => $url,
				'username' => $username,
				'folder'   => implode( '/', $folder ),
			),
			'secrets'  => array( 'password' => '' === $password ? null : $password ),
		);
	}

	/**
	 * The folder names of a path; "." and ".." are dropped.
	 *
	 * @param string $path Path.
	 * @return string[]
	 */
	private static function segments( string $path ): array {
		return array_values(
			array_filter(
				array_map( 'trim', explode( '/', $path ) ),
				static function ( string $segment ): bool {
					return ! in_array( $segment, array( '', '.', '..' ), true );
				}
			)
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function describe(): string {
		$host = (string) wp_parse_url( $this->settings['url'], PHP_URL_HOST );
		return '' === $this->settings['folder']
			/* translators: %s: a host name */
			? sprintf( __( 'WebDAV on %s', 'siteferry' ), $host )
			/* translators: 1: a host name, 2: a folder */
			: sprintf( __( 'WebDAV on %1$s, folder "%2$s"', 'siteferry' ), $host, $this->settings['folder'] );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @throws Storage_Exception Naming the check that failed.
	 */
	public function test(): array {
		$this->retry = false;
		Test_Progress::total( 4 );
		$url   = $this->url( '.siteferry-test-' . bin2hex( random_bytes( 6 ) ) . '.txt' );
		$body  = 'SiteFerry connection test, ' . gmdate( 'Y-m-d H:i:s' ) . " UTC.\n";
		$lines = array();
		try {
			Test_Progress::check(
				__( 'Writing a test file', 'siteferry' ),
				function () use ( $url, $body ) {
					$this->ensure_folder();
					$this->call( 'PUT', $url, array( 'Content-Type' => 'text/plain' ), $body, array( 200, 201, 204 ) );
				}
			);
			$lines[] = sprintf( /* translators: %s: where it is stored, such as Dropbox */ __( 'Wrote a test file to %s.', 'siteferry' ), $this->describe() );
			Test_Progress::check(
				__( 'Reading the test file back', 'siteferry' ),
				function () use ( $url, $body ) {
					if ( $body !== $this->call( 'GET', $url )['body'] ) {
						throw new Storage_Exception( __( 'The file read back differs from what was written.', 'siteferry' ), Storage_Exception::REMOTE );
					}
				}
			);
			$lines[] = __( 'Read it back unchanged.', 'siteferry' );
			$count   = Test_Progress::check(
				__( 'Listing the folder', 'siteferry' ),
				function (): int {
					return count( Parts::group( $this->list() ) );
				}
			);
			$lines[] = sprintf( /* translators: %d: a number */ __( 'Listed the folder: %d SiteFerry backup(s).', 'siteferry' ), $count );
			Test_Progress::check(
				__( 'Deleting the test file', 'siteferry' ),
				function () use ( $url ) {
					$this->call( 'DELETE', $url, array(), '', array( 200, 204 ) );
				}
			);
			$lines[] = __( 'Deleted the test file.', 'siteferry' );
			$lines[] = $this->chunks()
				? __( 'This server puts chunks together: each backup is stored as one file.', 'siteferry' )
				: __( 'Larger backups are stored as numbered parts of about 20 MB; SiteFerry shows and restores them as one backup.', 'siteferry' );
			return $lines;
		} finally {
			$this->retry = true;
		}
	}

	/**
	 * Largest file to store, for a backup of a size: 0 where the server puts chunks together.
	 *
	 * @param int $size Backup size.
	 */
	public function piece_limit( int $size ): int {
		if ( $size <= self::PART || $this->chunks() ) {
			return 0;
		}
		// At most 900 parts; beyond that each part grows.
		$part = max( self::PART, (int) ( ceil( $size / 900 / 1048576 ) * 1048576 ) );
		if ( $part > self::PART_MAX ) {
			/* translators: %s: a size, such as 90 GB */
			throw new Storage_Exception( sprintf( __( 'This WebDAV server takes backups up to %s; use another storage for larger ones.', 'siteferry' ), size_format( 900 * self::PART_MAX ) ), Storage_Exception::CONFIG );
		}
		return $part;
	}

	/**
	 * Whether the server puts chunks together (Nextcloud, ownCloud): asked by making an upload
	 * folder and removing it.
	 */
	private function chunks(): bool {
		if ( ! preg_match( self::CLOUD, $this->settings['url'] ) ) {
			return false;
		}
		$folder = $this->upload_folder( 'siteferry-' . bin2hex( random_bytes( 8 ) ) );
		try {
			$this->call( 'MKCOL', $folder, array(), '', array( 201 ) );
			$this->call( 'DELETE', $folder, array(), '', array( 200, 204 ) );
			return true;
		} catch ( Storage_Exception $e ) {
			if ( $e->retryable() ) {
				throw $e; // Not an answer to the question.
			}
			return false;
		}
	}

	/**
	 * Address of a folder for the chunks of one upload.
	 *
	 * @param string $id Upload id.
	 */
	private function upload_folder( string $id ): string {
		return (string) preg_replace( self::CLOUD, '$1/uploads/$2/', $this->settings['url'] ) . $id;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $size File size.
	 */
	public function part_size( int $size ): int {
		return $size <= self::CHUNK ? max( 1, $size ) : self::CHUNK; // begin() decides; see there.
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $name File name.
	 * @param int    $size File size.
	 * @throws Storage_Exception If the upload cannot be started.
	 */
	public function begin( string $name, int $size ): array {
		$state = array(
			'name'      => $name,
			'size'      => $size,
			'chunks'    => '',
			'part_size' => $size, // One request.
		);
		if ( $size > self::CHUNK && $this->chunks() ) {
			$state['chunks']    = 'siteferry-' . bin2hex( random_bytes( 8 ) );
			$state['part_size'] = max( self::CHUNK, (int) ( ceil( $size / 9000 / 1048576 ) * 1048576 ) );
			$this->ensure_folder();
			$this->call( 'MKCOL', $this->upload_folder( $state['chunks'] ), array( 'Destination' => $this->url( $name ) ), '', array( 201 ) );
		} elseif ( $size > self::PART_MAX ) {
			// Only if a server stops putting chunks together between piece_limit() and now.
			throw new Storage_Exception( __( 'This server does not take such a large file in one request.', 'siteferry' ), Storage_Exception::REMOTE );
		}
		return $state;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array  $state Upload state.
	 * @param int    $index Part number from 0.
	 * @param string $bytes Data.
	 * @throws Storage_Exception If the data is refused.
	 */
	public function put_part( array $state, int $index, string $bytes ): array {
		if ( '' !== $state['chunks'] ) {
			$this->call(
				'PUT',
				$this->upload_folder( $state['chunks'] ) . sprintf( '/%05d', $index + 1 ),
				array(
					'Destination'     => $this->url( $state['name'] ),
					'OC-Total-Length' => (string) $state['size'],
					'Content-Type'    => 'application/octet-stream',
				),
				$bytes,
				array( 200, 201, 204 )
			);
			return $state;
		}
		$put = function () use ( $state, $bytes ) {
			$this->call( 'PUT', $this->url( $state['name'] ), array( 'Content-Type' => 'application/octet-stream' ), $bytes, array( 200, 201, 204 ) );
		};
		try {
			$put();
		} catch ( Storage_Exception $e ) {
			if ( Storage_Exception::NOT_FOUND !== $e->getCode() ) {
				throw $e;
			}
			$this->ensure_folder(); // First backup here.
			$put();
		}
		return $state;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array $state Upload state.
	 * @throws Storage_Exception If the file is not complete.
	 */
	public function finish( array $state ): void {
		if ( '' === $state['chunks'] ) {
			$this->verify( $state );
			return;
		}
		try {
			$this->request(
				'MOVE',
				$this->upload_folder( $state['chunks'] ) . '/.file',
				array(
					'Destination'     => $this->url( $state['name'] ),
					'OC-Total-Length' => (string) $state['size'],
				),
				'',
				array( 200, 201, 202, 204 ),
				self::TIMEOUT
			);
		} catch ( Storage_Exception $e ) {
			if ( ! $e->retryable() ) {
				throw $e;
			}
			// A large file can take longer than one request may: look whether it appears.
			for ( $i = 0; $i < self::ASSEMBLY_CHECKS; $i++ ) {
				$this->wait( 5.0 );
				if ( $this->stored_size( $state['name'] ) === (int) $state['size'] ) {
					return;
				}
			}
			throw $e;
		}
		$this->verify( $state );
	}

	/**
	 * Checks the size of a stored file.
	 *
	 * @param array $state Upload state.
	 * @throws Storage_Exception If it differs.
	 */
	private function verify( array $state ): void {
		$stored = $this->stored_size( $state['name'] );
		if ( $stored !== (int) $state['size'] ) {
			throw new Storage_Exception( sprintf( /* translators: 1: a number, 2: a number */ __( 'The stored file has %1$d bytes instead of %2$d.', 'siteferry' ), $stored, $state['size'] ), Storage_Exception::REMOTE );
		}
	}

	/**
	 * Size of a stored file, or -1 if it is not there.
	 *
	 * @param string $name File name.
	 */
	private function stored_size( string $name ): int {
		foreach ( $this->properties( $this->url( $name ), 0 ) as $item ) {
			return $item['size'];
		}
		return -1;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array $state Upload state.
	 */
	public function abort( array $state ): void {
		$url = '' !== $state['chunks'] ? $this->upload_folder( $state['chunks'] ) : $this->url( $state['name'] );
		$this->call( 'DELETE', $url, array(), '', array( 200, 204, 404 ) );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @throws Storage_Exception If the listing fails.
	 */
	public function list(): array {
		$items = array_values(
			array_filter(
				$this->properties( $this->url( '' ), 1 ),
				static function ( array $item ): bool {
					return $item['size'] >= 0 && Parts::stored_name( $item['name'] );
				}
			)
		);
		usort(
			$items,
			static function ( array $a, array $b ): int {
				return $b['modified'] - $a['modified'];
			}
		);
		return $items;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $name   File name.
	 * @param int    $offset First byte.
	 * @param int    $length Number of bytes.
	 * @throws Storage_Exception If the range cannot be read.
	 */
	public function download_range( string $name, int $offset, int $length ): string {
		$response = $this->call( 'GET', $this->url( $name ), array( 'Range' => sprintf( 'bytes=%d-%d', $offset, $offset + $length - 1 ) ), '', array( 206, 200 ) );
		if ( 200 === $response['status'] ) {
			return (string) substr( $response['body'], $offset, $length ); // The server ignored the range.
		}
		if ( ! preg_match( '/^bytes ' . $offset . '-/', $response['headers']['content-range'] ?? '' ) ) {
			throw new Storage_Exception( __( 'The storage sent a different part of the file than requested.', 'siteferry' ), Storage_Exception::REMOTE );
		}
		return $response['body'];
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $name File name.
	 */
	public function delete( string $name ): void {
		$this->call( 'DELETE', $this->url( $name ), array(), '', array( 200, 204 ) );
	}

	/**
	 * Makes the folder, and those above it, where missing.
	 */
	private function ensure_folder(): void {
		$url = $this->settings['url'];
		foreach ( '' === $this->settings['folder'] ? array() : explode( '/', $this->settings['folder'] ) as $segment ) {
			$url .= '/' . rawurlencode( $segment );
			// 405: it exists already. Some servers answer 301 (to the same address with a slash).
			$this->call( 'MKCOL', $url . '/', array(), '', array( 200, 201, 301, 405 ) );
		}
	}

	/**
	 * Address of a file in the folder ('' for the folder itself, which ends with a slash).
	 *
	 * @param string $name File name.
	 */
	public function url( string $name ): string {
		$path = '' === $this->settings['folder'] ? '' : '/' . implode( '/', array_map( 'rawurlencode', explode( '/', $this->settings['folder'] ) ) );
		return $this->settings['url'] . $path . '/' . rawurlencode( $name );
	}

	/**
	 * Name, size (-1 for a folder) and time of a file, or of everything in a folder.
	 *
	 * @param string $url   Address.
	 * @param int    $depth 0 for the item itself, 1 for a folder's content.
	 * @return array<int,array{name:string,size:int,modified:int}>
	 * @throws Storage_Exception If the answer cannot be read.
	 */
	private function properties( string $url, int $depth ): array {
		$body     = '<?xml version="1.0" encoding="utf-8"?><d:propfind xmlns:d="DAV:"><d:prop><d:getcontentlength/><d:getlastmodified/><d:resourcetype/></d:prop></d:propfind>';
		$response = $this->call(
			'PROPFIND',
			$url,
			array(
				'Depth'        => (string) $depth,
				'Content-Type' => 'application/xml; charset=utf-8',
			),
			$body,
			array( 207, 404 )
		);
		if ( 404 === $response['status'] ) {
			return array(); // Nothing was ever stored here.
		}
		$xml = self::xml( $response['body'] );
		if ( null === $xml || 'multistatus' !== $xml->getName() ) {
			throw new Storage_Exception( __( 'This address does not answer like a WebDAV server. Check it.', 'siteferry' ), Storage_Exception::REMOTE );
		}
		$items = array();
		foreach ( $xml->children( 'DAV:' )->response as $entry ) {
			$path = (string) wp_parse_url( trim( (string) $entry->href ), PHP_URL_PATH );
			$item = array(
				'name'     => basename( rawurldecode( rtrim( $path, '/' ) ) ),
				'size'     => -1,
				'modified' => 0,
			);
			foreach ( $entry->propstat as $propstat ) {
				if ( false === strpos( (string) $propstat->status, ' 200' ) ) {
					continue; // Properties this server does not have.
				}
				$prop = $propstat->prop;
				if ( isset( $prop->resourcetype->collection ) ) {
					continue 2;
				}
				if ( isset( $prop->getcontentlength ) ) {
					$item['size'] = (int) (string) $prop->getcontentlength;
				}
				if ( isset( $prop->getlastmodified ) ) {
					$item['modified'] = (int) strtotime( (string) $prop->getlastmodified );
				}
			}
			$items[] = $item;
		}
		return $items;
	}

	/**
	 * Sends a request, again after temporary failures.
	 *
	 * @param string               $method  HTTP method.
	 * @param string               $url     Address.
	 * @param array<string,string> $headers Headers.
	 * @param string               $body    Body.
	 * @param int[]                $ok      Accepted status codes.
	 * @return array{status:int,headers:array,body:string}
	 */
	private function call( string $method, string $url, array $headers = array(), string $body = '', array $ok = array( 200 ) ): array {
		$timeout = strlen( $body ) > 1048576 || isset( $headers['Range'] ) ? self::TIMEOUT : self::SHORT_TIMEOUT;
		$attempt = function () use ( $method, $url, $headers, $body, $ok, $timeout ): array {
			return $this->request( $method, $url, $headers, $body, $ok, $timeout );
		};
		return $this->retry ? Retry::run( $attempt, $this->sleep ) : $attempt();
	}

	/**
	 * Sends one request.
	 *
	 * @param string               $method  HTTP method.
	 * @param string               $url     Address.
	 * @param array<string,string> $headers Headers.
	 * @param string               $body    Body.
	 * @param int[]                $ok      Accepted status codes.
	 * @param int                  $timeout Seconds.
	 * @return array{status:int,headers:array,body:string}
	 * @throws Storage_Exception If it is refused.
	 */
	private function request( string $method, string $url, array $headers, string $body, array $ok, int $timeout ): array {
		$headers['Authorization'] = 'Basic ' . base64_encode( $this->settings['username'] . ':' . $this->password ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP basic authentication.
		$response                 = $this->transport->request( $method, $url, $headers, $body, $timeout );
		if ( ! in_array( $response['status'], $ok, true ) ) {
			throw self::error( $response );
		}
		return $response;
	}

	/**
	 * An error answer in words.
	 *
	 * @param array{status:int,headers:array,body:string} $response Response.
	 */
	private static function error( array $response ): Storage_Exception {
		$status = (int) $response['status'];
		if ( 401 === $status && 0 === stripos( ltrim( $response['headers']['www-authenticate'] ?? '' ), 'digest' ) ) {
			return new Storage_Exception( __( 'This server accepts only "digest" sign-in, which SiteFerry does not support. Turn on basic authentication over https there.', 'siteferry' ), Storage_Exception::AUTH );
		}
		if ( 401 === $status ) {
			return new Storage_Exception( __( 'The server refused the user name or password. With two-step sign-in, make an app password there and use that.', 'siteferry' ), Storage_Exception::AUTH );
		}
		if ( 403 === $status ) {
			return new Storage_Exception( __( 'This user may not do that in this folder (HTTP 403).', 'siteferry' ), Storage_Exception::AUTH );
		}
		if ( 404 === $status || 409 === $status ) {
			return new Storage_Exception( __( 'The file or folder does not exist there. Check the address.', 'siteferry' ), Storage_Exception::NOT_FOUND );
		}
		if ( 413 === $status ) {
			return new Storage_Exception( __( 'The server refuses files of this size (HTTP 413). Allow larger requests there.', 'siteferry' ), Storage_Exception::REMOTE );
		}
		if ( 507 === $status ) {
			return new Storage_Exception( __( 'The storage is full.', 'siteferry' ), Storage_Exception::REMOTE );
		}
		if ( $status >= 300 && $status < 400 ) {
			$to = (string) wp_parse_url( (string) ( $response['headers']['location'] ?? '' ), PHP_URL_HOST );
			/* translators: %s: a host name */
			return new Storage_Exception( sprintf( __( 'The server sends SiteFerry on to another address (%s). Enter the final address, with https if it has it.', 'siteferry' ), '' === $to ? '?' : $to ), Storage_Exception::REMOTE );
		}
		$kind = $status >= 500 || in_array( $status, array( 423, 429 ), true ) ? Storage_Exception::TRANSIENT : Storage_Exception::REMOTE;
		/* translators: %d: an HTTP status code */
		return new Storage_Exception( 405 === $status || 501 === $status ? __( 'This address does not answer like a WebDAV server. Check it.', 'siteferry' ) : sprintf( __( 'The storage answered HTTP %d.', 'siteferry' ), $status ), 501 === $status ? Storage_Exception::REMOTE : $kind );
	}

	/**
	 * Waits.
	 *
	 * @param float $seconds Seconds.
	 */
	private function wait( float $seconds ): void {
		if ( null === $this->sleep ) {
			usleep( (int) ( $seconds * 1000000 ) );
		} else {
			call_user_func( $this->sleep, $seconds );
		}
	}

	/**
	 * Parses an XML answer; one with a DOCTYPE or entities is refused.
	 *
	 * @param string $body Response body.
	 */
	private static function xml( string $body ): ?\SimpleXMLElement {
		$body = ltrim( $body );
		if ( '' === $body || false !== stripos( $body, '<!DOCTYPE' ) || false !== stripos( $body, '<!ENTITY' ) || ! function_exists( 'simplexml_load_string' ) ) {
			return null;
		}
		$previous = libxml_use_internal_errors( true );
		$xml      = simplexml_load_string( $body, 'SimpleXMLElement', LIBXML_NONET );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		return false === $xml ? null : $xml;
	}
}
