<?php
/**
 * A small Microsoft sign-in and Graph (app folder) on disk, for tests. It enforces the documented
 * rules: secret and PKCE, exact redirect address without a query, refresh tokens used once, parts
 * that are multiples of 320 KiB in order, and no Authorization header on session addresses.
 *
 * @package SiteFerry
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

use SiteFerry\Storage\Transport;

/**
 * State is in state.json, files in "files", upload sessions in "sessions" under the data folder.
 */
final class Fake_Onedrive {

	/** @var string Data folder. */
	public $dir;

	/** @var array base, client_id, client_secret, redirect_uris, account, page_size. */
	public $config;

	/** @var int[] Status codes to answer the next requests to files with. */
	public $fail_next = array();

	/** @var bool Store the next part, but answer 503. */
	public $lose_answer = false;

	/** @var array Codes, tokens, download addresses. */
	private $state;

	/** Constructor. */
	public function __construct( string $dir, array $config ) {
		$this->dir    = rtrim( str_replace( '\\', '/', $dir ), '/' );
		$this->config = $config + array( 'redirect_uris' => array(), 'account' => 'tester@example.com', 'page_size' => 2 );
		foreach ( array( '/files', '/sessions' ) as $sub ) {
			is_dir( $this->dir . $sub ) || mkdir( $this->dir . $sub, 0755, true );
		}
	}

	/** An answer; arrays become JSON. */
	private static function answer( int $status, $body = '', array $headers = array() ): array {
		return array(
			'status'  => $status,
			'headers' => $headers + ( is_array( $body ) ? array( 'content-type' => 'application/json' ) : array() ),
			'body'    => is_array( $body ) ? (string) json_encode( $body ) : $body,
		);
	}

	/** A Graph error. */
	private static function fail( int $status, string $code ): array {
		return self::answer( $status, array( 'error' => array( 'code' => $code, 'message' => 'Fake: ' . $code ) ) );
	}

	/** Handles one request; header names in lower case. */
	public function handle( string $method, string $url, array $headers, string $body ): array {
		$file        = $this->dir . '/state.json';
		$this->state = ( is_file( $file ) ? json_decode( (string) file_get_contents( $file ), true ) : array() ) + array( 'codes' => array(), 'refresh' => array(), 'access' => array(), 'downloads' => array(), 'renewals' => 0 );
		$path        = (string) parse_url( $url, PHP_URL_PATH );
		parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $query );
		$answer = $this->route( $method, $path, $query, $headers, $body );
		file_put_contents( $file, json_encode( $this->state ) );
		return $answer;
	}

	/** Picks what a request is for. */
	private function route( string $method, string $path, array $query, array $headers, string $body ): array {
		if ( '/authorize' === $path ) {
			return $this->consent( $query );
		}
		if ( '/token' === $path ) {
			return $this->token( $body );
		}
		if ( array() !== $this->fail_next ) {
			return self::fail( array_shift( $this->fail_next ), 'injected' );
		}
		$auth = isset( $headers['authorization'] );
		if ( preg_match( '#^/(session|download)/([a-f0-9]+)$#', $path, $m ) ) {
			if ( $auth ) {
				return self::fail( 401, 'noTokenHere' );
			}
			return 'session' === $m[1] ? $this->session( $method, $m[2], $headers, $body ) : $this->download( $m[2], $headers );
		}
		$token = substr( (string) ( $headers['authorization'] ?? '' ), 7 );
		if ( ! isset( $this->state['access'][ $token ] ) || $this->state['access'][ $token ] < time() ) {
			return self::fail( 401, 'InvalidAuthenticationToken' );
		}
		$root = '/v1.0/me/drive/special/approot';
		if ( ! preg_match( '#^' . preg_quote( $root, '#' ) . '(?::/(.+?))?(?::?/(children|content|createUploadSession))?$#', $path, $m ) ) {
			return self::fail( 400, 'invalidRequest' );
		}
		return $this->item( $method, rawurldecode( $m[1] ?? '' ), $m[2] ?? '', $query, (array) json_decode( $body, true ) );
	}

	/** The app folder. */
	private function item( string $method, string $name, string $what, array $query, array $json ): array {
		$local = $this->dir . '/files' . ( '' === $name ? '' : '/' . $name );
		if ( 'createUploadSession' === $what && 'POST' === $method ) {
			if ( ! is_dir( dirname( $local ) ) ) {
				return self::fail( 404, 'itemNotFound' );
			}
			$id = bin2hex( random_bytes( 8 ) );
			file_put_contents( $this->dir . '/sessions/' . $id . '.json', json_encode( array( 'name' => $name ) ) );
			touch( $this->dir . '/sessions/' . $id . '.part' );
			return self::answer( 200, array( 'uploadUrl' => $this->config['base'] . '/session/' . $id, 'expirationDateTime' => gmdate( 'c', time() + 3600 ) ) );
		}
		if ( ! file_exists( $local ) ) {
			return self::fail( 404, 'itemNotFound' );
		}
		if ( 'children' === $what && 'POST' === $method ) {
			if ( file_exists( $local . '/' . $json['name'] ) ) {
				return self::fail( 409, 'nameAlreadyExists' );
			}
			mkdir( $local . '/' . $json['name'] );
			return self::answer( 201, array( 'name' => $json['name'], 'folder' => array( 'childCount' => 0 ) ) );
		}
		if ( 'children' === $what ) {
			$all  = array_values( array_diff( scandir( $local ), array( '.', '..' ) ) );
			$from = (int) ( $query['$skiptoken'] ?? 0 );
			$page = array( 'value' => array() );
			foreach ( array_slice( $all, $from, $this->config['page_size'] ) as $entry ) {
				$page['value'][] = $this->meta( $local . '/' . $entry );
			}
			if ( $from + $this->config['page_size'] < count( $all ) ) {
				$page['@odata.nextLink'] = $this->config['base'] . '/v1.0/me/drive/special/approot' . ( '' === $name ? '' : ':/' . implode( '/', array_map( 'rawurlencode', explode( '/', $name ) ) ) . ':' ) . '/children?$skiptoken=' . ( $from + $this->config['page_size'] );
			}
			return self::answer( 200, $page );
		}
		if ( 'content' === $what ) {
			$id                              = bin2hex( random_bytes( 8 ) );
			$this->state['downloads'][ $id ] = $local;
			return self::answer( 302, '', array( 'location' => $this->config['base'] . '/download/' . $id ) );
		}
		if ( 'DELETE' === $method ) {
			unlink( $local );
			return self::answer( 204 );
		}
		return self::answer( 200, $this->meta( $local ) );
	}

	/** A file or folder as Graph describes it. */
	private function meta( string $local ): array {
		clearstatcache();
		return array( 'name' => basename( $local ), 'size' => is_dir( $local ) ? 0 : filesize( $local ), 'lastModifiedDateTime' => gmdate( 'Y-m-d\TH:i:s\Z', filemtime( $local ) ) ) + ( is_dir( $local ) ? array( 'folder' => array( 'childCount' => 1 ) ) : array( 'file' => array( 'mimeType' => 'application/x-tar' ) ) );
	}

	/** An upload session. */
	private function session( string $method, string $id, array $headers, string $body ): array {
		$part = $this->dir . '/sessions/' . $id . '.part';
		if ( ! is_file( $part ) ) {
			return self::fail( 404, 'itemNotFound' );
		}
		clearstatcache();
		$have = filesize( $part );
		if ( 'DELETE' === $method ) {
			unlink( $part );
			unlink( $this->dir . '/sessions/' . $id . '.json' );
			return self::answer( 204 );
		}
		if ( 'GET' === $method ) {
			return self::answer( 200, array( 'nextExpectedRanges' => array( $have . '-' ) ) );
		}
		if ( ! preg_match( '#^bytes (\d+)-(\d+)/(\d+)$#', $headers['content-range'] ?? '', $m ) || (int) $m[2] - (int) $m[1] + 1 !== strlen( $body ) || strlen( $body ) >= 62914560 ) {
			return self::fail( 400, 'invalidRequest' );
		}
		$last = (int) $m[2] + 1 === (int) $m[3];
		if ( ! $last && 0 !== strlen( $body ) % 327680 ) {
			return self::fail( 400, 'fragmentNotMultipleOf320KiB' );
		}
		if ( (int) $m[1] !== $have ) {
			return self::fail( 416, 'invalidRange' );
		}
		file_put_contents( $part, $body, FILE_APPEND );
		$name = json_decode( (string) file_get_contents( $this->dir . '/sessions/' . $id . '.json' ), true )['name'];
		if ( $last ) {
			rename( $part, $this->dir . '/files/' . $name );
			unlink( $this->dir . '/sessions/' . $id . '.json' );
		}
		if ( $this->lose_answer ) {
			$this->lose_answer = false;
			return self::fail( 503, 'serviceNotAvailable' );
		}
		return $last ? self::answer( 201, $this->meta( $this->dir . '/files/' . $name ) ) : self::answer( 202, array( 'nextExpectedRanges' => array( ( (int) $m[2] + 1 ) . '-' ) ) );
	}

	/** A file by its download address. */
	private function download( string $id, array $headers ): array {
		$local = $this->state['downloads'][ $id ] ?? '';
		if ( ! is_file( $local ) ) {
			return self::fail( 404, 'itemNotFound' );
		}
		$size = filesize( $local );
		if ( ! preg_match( '/^bytes=(\d+)-(\d+)$/', $headers['range'] ?? '', $m ) ) {
			return self::answer( 200, (string) file_get_contents( $local ) );
		}
		$end = min( (int) $m[2], $size - 1 );
		return self::answer( 206, (string) file_get_contents( $local, false, null, (int) $m[1], $end - (int) $m[1] + 1 ), array( 'content-range' => "bytes {$m[1]}-$end/$size" ) );
	}

	/** The sign-in page. */
	private function consent( array $query ): array {
		$redirect = (string) ( $query['redirect_uri'] ?? '' );
		if ( ( $query['client_id'] ?? '' ) !== $this->config['client_id'] || false !== strpos( $redirect, '?' )
			|| ( array() !== $this->config['redirect_uris'] && ! in_array( $redirect, $this->config['redirect_uris'], true ) ) ) {
			return self::answer( 400, 'AADSTS50011: The redirect URI does not match.' );
		}
		if ( 'S256' !== ( $query['code_challenge_method'] ?? '' ) || false === strpos( (string) ( $query['scope'] ?? '' ), 'offline_access' ) ) {
			return self::answer( 400, 'PKCE and offline_access are needed.' );
		}
		if ( 'deny' === ( $query['decision'] ?? '' ) ) {
			return self::answer( 302, '', array( 'location' => $redirect . '?' . http_build_query( array( 'error' => 'access_denied', 'state' => $query['state'] ) ) ) );
		}
		if ( 'allow' !== ( $query['decision'] ?? '' ) ) {
			return self::answer( 200, '<h1>Fake Microsoft: allow access?</h1>' );
		}
		$code                          = 'M.' . bin2hex( random_bytes( 12 ) );
		$this->state['codes'][ $code ] = array( $redirect, $query['code_challenge'], $query['scope'] );
		return self::answer( 302, '', array( 'location' => $redirect . '?' . http_build_query( array( 'code' => $code, 'state' => $query['state'] ) ) ) );
	}

	/** The token endpoint. */
	private function token( string $body ): array {
		parse_str( $body, $form );
		$refuse = static function ( string $error ): array {
			return self::answer( 400, array( 'error' => $error, 'error_description' => "AADSTS70000: Fake $error.\r\nTrace ID: 1" ) );
		};
		if ( ( $form['client_id'] ?? '' ) !== $this->config['client_id'] || ( $form['client_secret'] ?? '' ) !== $this->config['client_secret'] ) {
			return $refuse( 'invalid_client' );
		}
		if ( 'authorization_code' === ( $form['grant_type'] ?? '' ) ) {
			$saved = $this->state['codes'][ $form['code'] ?? '' ] ?? null;
			unset( $this->state['codes'][ $form['code'] ?? '' ] );
			if ( null === $saved || $saved[0] !== ( $form['redirect_uri'] ?? '' ) || rtrim( strtr( base64_encode( hash( 'sha256', (string) ( $form['code_verifier'] ?? '' ), true ) ), '+/', '-_' ), '=' ) !== $saved[1] ) {
				return $refuse( 'invalid_grant' );
			}
		} else {
			$old = (string) ( $form['refresh_token'] ?? '' );
			if ( empty( $this->state['refresh'][ $old ] ) ) {
				return $refuse( 'invalid_grant' );
			}
			unset( $this->state['refresh'][ $old ] ); // Stricter than Microsoft: the new one must be kept.
			++$this->state['renewals'];
		}
		$access                            = 'EwB' . bin2hex( random_bytes( 16 ) );
		$refresh                           = 'M.R3_' . bin2hex( random_bytes( 16 ) );
		$this->state['access'][ $access ]  = time() + 3600;
		$this->state['refresh'][ $refresh ] = 1;
		$claims                            = rtrim( strtr( base64_encode( (string) json_encode( array( 'email' => $this->config['account'] ) ) ), '+/', '-_' ), '=' );
		return self::answer( 200, array( 'access_token' => $access, 'refresh_token' => $refresh, 'expires_in' => 3600, 'scope' => 'openid email profile Files.ReadWrite.AppFolder', 'id_token' => 'e30.' . $claims . '.x' ) );
	}

	/** What the server keeps: codes, tokens, renewals. */
	public function state(): array {
		return (array) json_decode( (string) file_get_contents( $this->dir . '/state.json' ), true );
	}

	/** Makes every access token invalid. */
	public function expire(): void {
		$state           = $this->state();
		$state['access'] = array();
		file_put_contents( $this->dir . '/state.json', json_encode( $state ) );
	}
}

/**
 * Hands requests straight to a Fake_Onedrive.
 */
final class Fake_Onedrive_Transport implements Transport {

	/** @var Fake_Onedrive The fake. */
	public $fake;

	/** Constructor. */
	public function __construct( Fake_Onedrive $fake ) {
		$this->fake = $fake;
	}

	/** Sends a request. */
	public function request( string $method, string $url, array $headers, string $body = '', int $timeout = 60 ): array {
		return $this->fake->handle( $method, $url, array_change_key_case( $headers ), $body );
	}
}
