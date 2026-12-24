<?php
/**
 * Microsoft OneDrive storage.
 *
 * @package SiteFerry
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

namespace SiteFerry\Storage;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text: they are returned as JSON (the admin page shows them with textContent), printed by WP-CLI or sent in plain-text emails, never echoed into HTML.

defined( 'ABSPATH' ) || exit;

/**
 * OneDrive through Microsoft Graph.
 *
 * Only the app folder is asked for (Files.ReadWrite.AppFolder): SiteFerry sees OneDrive > Apps >
 * the app's name, and nothing else there. Signing in uses OAuth 2 with PKCE; Microsoft also wants
 * the app's secret from a server, so in one-click mode ("relay") SiteFerry's sign-in service adds
 * it, as for Google. In "own" mode the administrator uses an app of their own.
 *
 * Uploads use upload sessions in parts of 10 MiB. After an interruption the session says what it
 * still needs. The addresses of an upload session and of a download carry their own permission:
 * the bearer token goes to Microsoft Graph only.
 */
final class Onedrive_Driver implements Driver, Oauth_Driver {

	/** Bytes per upload part: 32 x 320 KiB (Microsoft requires a multiple of 320 KiB). */
	const PART_SIZE = 10485760;

	/** Microsoft's unit for upload parts. */
	const CHUNK_UNIT = 327680;

	/** The app folder; the rest is for the account's name and for renewing the access. */
	const SCOPE = 'offline_access openid email profile Files.ReadWrite.AppFolder';

	/** Seconds for a request that carries a part, and for other requests. */
	const TIMEOUT       = 120;
	const SHORT_TIMEOUT = 30;

	/** Microsoft's endpoints (the filter "siteferry_onedrive_endpoints" can point them elsewhere for tests). */
	const ENDPOINTS = array(
		'auth'  => 'https://login.microsoftonline.com/common/oauth2/v2.0/authorize',
		'token' => 'https://login.microsoftonline.com/common/oauth2/v2.0/token',
		'api'   => 'https://graph.microsoft.com/v1.0',
	);

	/** Modes: one-click sign-in through the relay, or the site owner's own app. */
	const MODES = array( 'relay', 'own' );

	/**
	 * Whether one-click sign-in is offered. Off until SiteFerry's own Microsoft app is registered
	 * and set up on the sign-in service (relay/README.md); see one_click().
	 */
	const ONE_CLICK = false;

	/**
	 * Settings: mode, client_id, folder.
	 *
	 * @var array
	 */
	private $settings;

	/**
	 * Client secret ("own" mode).
	 *
	 * @var string
	 */
	private $client_secret;

	/**
	 * HTTP.
	 *
	 * @var Transport
	 */
	private $transport;

	/**
	 * Endpoint URLs.
	 *
	 * @var array<string,string>
	 */
	private $endpoints;

	/**
	 * Waits between retries (tests).
	 *
	 * @var callable|null
	 */
	private $sleep;

	/**
	 * Returns the current Unix time.
	 *
	 * @var callable
	 */
	private $clock;

	/**
	 * Auth record: refresh_token, access_token, expires, account.
	 *
	 * @var array
	 */
	private $auth = array();

	/**
	 * Saves the auth record when it changes.
	 *
	 * @var callable|null
	 */
	private $saver = null;

	/**
	 * Off during a connection test: errors show at once.
	 *
	 * @var bool
	 */
	private $retry = true;

	/**
	 * File name => download address, valid for some minutes.
	 *
	 * @var array<string,string>
	 */
	private $downloads = array();

	/**
	 * Constructor.
	 *
	 * @param array         $settings      Normalized settings.
	 * @param string        $client_secret Client secret.
	 * @param Transport     $transport     HTTP.
	 * @param array         $endpoints     Endpoint overrides.
	 * @param callable|null $sleep         Retry wait (tests).
	 * @param callable|null $clock         Current time (tests).
	 */
	public function __construct(
		array $settings,
		#[\SensitiveParameter]
		string $client_secret,
		Transport $transport,
		array $endpoints = array(),
		?callable $sleep = null,
		?callable $clock = null
	) {
		$known               = self::ENDPOINTS + array( 'relay' => Gdrive_Driver::RELAY_URL );
		$this->settings      = $settings;
		$this->client_secret = $client_secret;
		$this->transport     = $transport;
		$this->endpoints     = array_map(
			static function ( string $url ): string {
				return rtrim( $url, '/' );
			},
			array_intersect_key( $endpoints, $known ) + $known
		);
		$this->sleep         = $sleep;
		$this->clock         = null === $clock ? 'time' : $clock;
		$this->use_auth( array(), null );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array                $settings  Settings.
	 * @param array<string,string> $secrets   Secrets.
	 * @param Transport            $transport HTTP.
	 */
	public static function create( array $settings, array $secrets, Transport $transport ): Driver {
		$endpoints = (array) apply_filters( 'siteferry_onedrive_endpoints', self::ENDPOINTS );
		foreach ( $endpoints as $key => $url ) {
			if ( ! is_string( $url ) || ! preg_match( '#^https?://[^/\s]+(/\S*)?$#', $url ) ) {
				unset( $endpoints[ $key ] );
			}
		}
		$endpoints['relay'] = Gdrive_Driver::relay_url();
		return new self( $settings, isset( $secrets['client_secret'] ) ? $secrets['client_secret'] : '', $transport, $endpoints );
	}

	/**
	 * Whether "Sign in with Microsoft" through SiteFerry's sign-in service is offered.
	 */
	public static function one_click(): bool {
		return (bool) ( function_exists( 'apply_filters' ) ? apply_filters( 'siteferry_onedrive_one_click', self::ONE_CLICK ) : self::ONE_CLICK );
	}

	/**
	 * Which app a connection belongs to (another one drops the saved connection).
	 *
	 * @param array $settings Normalized settings.
	 */
	public static function client_key( array $settings ): string {
		return 'relay' === $settings['mode'] ? 'relay' : (string) $settings['client_id'];
	}

	/**
	 * {@inheritDoc}
	 */
	public static function secrets(): array {
		return array( 'client_secret' => __( 'client secret', 'siteferry' ) );
	}

	/**
	 * {@inheritDoc}
	 */
	public static function token_fields(): array {
		return array( 'refresh_token', 'access_token' );
	}

	/**
	 * {@inheritDoc}
	 */
	public static function info(): array {
		return array(
			'oauth'      => true,
			'one_click'  => self::one_click(),
			'relay_host' => (string) wp_parse_url( Gdrive_Driver::relay_url(), PHP_URL_HOST ),
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array $input Raw input: mode, client_id, client_secret, folder.
	 * @throws Storage_Exception On invalid input.
	 */
	public static function normalize( array $input ): array {
		$text = static function ( string $key ) use ( $input ): string {
			return trim( isset( $input[ $key ] ) && is_scalar( $input[ $key ] ) ? (string) $input[ $key ] : '' );
		};
		$mode = '' === $text( 'mode' ) ? 'own' : $text( 'mode' );
		if ( ! in_array( $mode, self::MODES, true ) || ( 'relay' === $mode && ! self::one_click() ) ) {
			throw new Storage_Exception( __( 'Choose how to sign in to OneDrive.', 'siteferry' ), Storage_Exception::CONFIG );
		}
		$folder = array_values( array_filter( array_map( 'trim', explode( '/', $text( 'folder' ) ) ), 'strlen' ) );
		foreach ( $folder as $part ) {
			// OneDrive refuses " * : < > ? / \ |, and names that start with a space or end with a dot.
			if ( count( $folder ) > 5 || ! preg_match( '/^[^\x00-\x1f\x7f"*:<>?\\\\|#%~]{1,100}$/u', $part ) || '.' === substr( $part, -1 ) ) {
				throw new Storage_Exception( __( 'The folder may be up to five folders deep, with "/" between them, and without the characters " * : < > ? \ | # % ~ or a dot at the end.', 'siteferry' ), Storage_Exception::CONFIG );
			}
		}
		$settings = array(
			'mode'      => $mode,
			'client_id' => '',
			'folder'    => implode( '/', $folder ),
		);
		if ( 'relay' === $mode ) {
			return array(
				'settings' => $settings,
				'secrets'  => array(), // The sign-in service holds the app's.
			);
		}
		$settings['client_id'] = strtolower( $text( 'client_id' ) );
		if ( ! preg_match( '/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/', $settings['client_id'] ) ) {
			throw new Storage_Exception( __( 'Enter the application (client) ID: 32 letters and digits with hyphens, from the Overview of your app in Microsoft Entra.', 'siteferry' ), Storage_Exception::CONFIG );
		}
		$secret = $text( 'client_secret' );
		if ( '' !== $secret && ! preg_match( '/^[\x21-\x7e]{1,200}$/', $secret ) ) {
			throw new Storage_Exception( __( 'The client secret contains characters that are not allowed.', 'siteferry' ), Storage_Exception::CONFIG );
		}
		if ( preg_match( '/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i', $secret ) ) {
			throw new Storage_Exception( __( 'That is the ID of the secret. Enter its Value, which Microsoft shows only once, right after you make it.', 'siteferry' ), Storage_Exception::CONFIG );
		}
		return array(
			'settings' => $settings,
			'secrets'  => array( 'client_secret' => '' === $secret ? null : $secret ),
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array         $auth  Auth record.
	 * @param callable|null $saver Saver.
	 */
	public function use_auth( array $auth, ?callable $saver ): void {
		$this->auth  = $auth + array(
			'refresh_token' => '',
			'access_token'  => '',
			'expires'       => 0,
			'account'       => '',
		);
		$this->saver = $saver;
	}

	/**
	 * {@inheritDoc}
	 */
	public function connected(): bool {
		return '' !== (string) $this->auth['refresh_token'];
	}

	/**
	 * {@inheritDoc}
	 */
	public function describe(): string {
		$folder = '' === $this->settings['folder'] ? __( 'the app folder', 'siteferry' ) : '"' . str_replace( '/', ' / ', $this->settings['folder'] ) . '"';
		return '' === $this->auth['account']
			/* translators: %s: a folder */
			? sprintf( __( 'OneDrive, folder %s', 'siteferry' ), $folder )
			/* translators: 1: an email address, 2: a folder */
			: sprintf( __( 'OneDrive of %1$s, folder %2$s', 'siteferry' ), $this->auth['account'], $folder );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $redirect  Redirect URI.
	 * @param string $state     State.
	 * @param string $challenge PKCE challenge.
	 */
	public function authorization_url( string $redirect, string $state, string $challenge ): string {
		if ( $this->relayed() ) {
			return $this->endpoints['relay'] . '/microsoft/start?' . self::query(
				array(
					'return'    => $redirect,
					'state'     => $state,
					'challenge' => $challenge,
				)
			);
		}
		return $this->endpoints['auth'] . '?' . self::query(
			array(
				'client_id'             => $this->settings['client_id'],
				'redirect_uri'          => $redirect,
				'response_type'         => 'code',
				'response_mode'         => 'query',
				'scope'                 => self::SCOPE,
				'prompt'                => 'select_account',
				'state'                 => $state,
				'code_challenge'        => $challenge,
				'code_challenge_method' => 'S256',
			)
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $code     Code.
	 * @param string $verifier PKCE verifier.
	 * @param string $redirect Redirect URI.
	 * @throws Storage_Exception If Microsoft refuses or the access was not granted.
	 */
	public function connect( string $code, string $verifier, string $redirect ): array {
		$data = $this->token_request(
			array(
				'grant_type'    => 'authorization_code',
				'code'          => $code,
				'code_verifier' => $verifier,
				'redirect_uri'  => $redirect,
			)
		);
		if ( empty( $data['refresh_token'] ) || false === stripos( (string) ( $data['scope'] ?? '' ), 'Files.ReadWrite' ) ) {
			throw new Storage_Exception( __( 'Access to the app folder was not granted. Connect again and accept what SiteFerry asks for.', 'siteferry' ), Storage_Exception::AUTH );
		}
		$this->use_auth( array( 'account' => self::account_of( (string) ( $data['id_token'] ?? '' ) ) ), $this->saver );
		$this->keep( $data );
		return $this->auth;
	}

	/**
	 * {@inheritDoc}
	 *
	 * Microsoft has no way to end one app's access from outside: the tokens are forgotten here, and
	 * the user can remove the app in the Microsoft account.
	 */
	public function disconnect(): void {
		$this->use_auth( array(), $this->saver );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @throws Storage_Exception Naming the check that failed.
	 */
	public function test(): array {
		$this->retry = false;
		Test_Progress::total( 5 );
		$name  = '.siteferry-test-' . bin2hex( random_bytes( 6 ) ) . '.bin';
		$data  = random_bytes( self::CHUNK_UNIT ) . 'SiteFerry connection test, ' . gmdate( 'Y-m-d H:i:s' ) . ' UTC.';
		$lines = array();
		try {
			Test_Progress::check(
				__( 'Signing in to Microsoft', 'siteferry' ),
				function () {
					$this->token( true );
				}
			);
			/* translators: %s: an email address */
			$lines[] = '' === $this->auth['account'] ? __( 'Signed in to OneDrive.', 'siteferry' ) : sprintf( __( 'Signed in to OneDrive as %s.', 'siteferry' ), $this->auth['account'] );
			Test_Progress::check(
				__( 'Writing a test file with an upload session', 'siteferry' ),
				function () use ( $name, $data ) {
					$state = array( 'part_size' => self::CHUNK_UNIT ) + $this->begin( $name, strlen( $data ) );
					$state = $this->put_part( $state, 0, substr( $data, 0, self::CHUNK_UNIT ) );
					$this->finish( $this->put_part( $state, 1, substr( $data, self::CHUNK_UNIT ) ) );
				}
			);
			$lines[] = sprintf( /* translators: %s: where it is stored, such as Dropbox */ __( 'Wrote a test file to %s.', 'siteferry' ), $this->describe() );
			Test_Progress::check(
				__( 'Reading the test file back', 'siteferry' ),
				function () use ( $name, $data ) {
					if ( $data !== $this->download_range( $name, 0, strlen( $data ) ) ) {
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
				function () use ( $name ) {
					$this->delete( $name );
				}
			);
			$lines[] = __( 'Deleted the test file.', 'siteferry' );
			return $lines;
		} finally {
			$this->retry = true;
		}
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $size File size.
	 */
	public function part_size( int $size ): int {
		return self::PART_SIZE;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $name File name.
	 * @param int    $size File size.
	 * @throws Storage_Exception If the upload cannot be started.
	 */
	public function begin( string $name, int $size ): array {
		$this->ensure_folder();
		$response = $this->graph(
			'POST',
			$this->item( $name, 'createUploadSession' ),
			array( 200, 201 ),
			array( 'item' => array( '@microsoft.graph.conflictBehavior' => 'replace' ) )
		);
		$session  = (string) ( self::json( $response )['uploadUrl'] ?? '' );
		if ( ! $this->safe( $session ) ) {
			throw new Storage_Exception( __( 'OneDrive did not start the upload (no address in its answer).', 'siteferry' ), Storage_Exception::REMOTE );
		}
		return array(
			'name'      => $name,
			'size'      => $size,
			'part_size' => $this->part_size( $size ),
			'session'   => $session,
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array  $state Upload state.
	 * @param int    $index Part number from 0.
	 * @param string $bytes Data.
	 * @throws Storage_Exception If the part is refused.
	 */
	public function put_part( array $state, int $index, string $bytes ): array {
		$offset = $index * (int) $state['part_size'];
		$end    = $offset + strlen( $bytes );
		$again  = false;
		$this->retrying(
			function () use ( $state, $offset, $end, $bytes, &$again ) {
				$start = $offset;
				if ( $again ) {
					// The last try may have stored all of this part, or some of it.
					$start = $this->received( $state );
					if ( $start >= $end ) {
						return;
					}
					if ( $start < $offset ) {
						throw new Storage_Exception( __( 'OneDrive lost part of the upload; start the transfer again.', 'siteferry' ), Storage_Exception::REMOTE );
					}
				}
				$again    = true;
				$response = $this->plain(
					'PUT',
					$state['session'],
					array(
						'Content-Range' => sprintf( 'bytes %d-%d/%d', $start, $end - 1, $state['size'] ),
						'Content-Type'  => 'application/octet-stream',
					),
					0 === $start - $offset ? $bytes : (string) substr( $bytes, $start - $offset )
				);
				if ( 416 === $response['status'] ) {
					throw new Storage_Exception( __( 'OneDrive already has this part.', 'siteferry' ), Storage_Exception::TRANSIENT ); // Looked up in the next try.
				}
				if ( ! in_array( $response['status'], array( 200, 201, 202 ), true ) ) {
					throw self::error( $response );
				}
			}
		);
		return $state;
	}

	/**
	 * Bytes an upload session has.
	 *
	 * @param array $state Upload state.
	 * @throws Storage_Exception If the session is gone and the file is not there either.
	 */
	private function received( array $state ): int {
		$response = $this->plain( 'GET', $state['session'] );
		if ( 200 === $response['status'] ) {
			$ranges = self::json( $response )['nextExpectedRanges'] ?? array();
			return is_array( $ranges ) && isset( $ranges[0] ) ? (int) $ranges[0] : (int) $state['size'];
		}
		if ( in_array( $response['status'], array( 404, 410 ), true ) ) {
			// A session ends with its last part.
			if ( $this->stored_size( $state['name'] ) === (int) $state['size'] ) {
				return (int) $state['size'];
			}
			throw new Storage_Exception( __( 'The unfinished upload no longer exists on OneDrive; start the transfer again.', 'siteferry' ), Storage_Exception::REMOTE );
		}
		throw self::error( $response );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array $state Upload state.
	 * @throws Storage_Exception If the stored size differs.
	 */
	public function finish( array $state ): void {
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
		$response = $this->graph( 'GET', $this->item( $name ) . '?' . self::query( array( '$select' => 'id,name,size' ) ), array( 200, 404 ) );
		return 200 === $response['status'] ? (int) ( self::json( $response )['size'] ?? -1 ) : -1;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array $state Upload state.
	 */
	public function abort( array $state ): void {
		$this->retrying(
			function () use ( $state ) {
				$response = $this->plain( 'DELETE', $state['session'] );
				if ( ! in_array( $response['status'], array( 200, 204, 404, 410 ), true ) ) {
					throw self::error( $response );
				}
			}
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function list(): array {
		$items = array();
		$url   = $this->item( '', 'children' ) . '?' . self::query(
			array(
				'$select' => 'name,size,lastModifiedDateTime,file',
				'$top'    => '200',
			)
		);
		for ( $page = 0; '' !== $url && $page < 500; $page++ ) {
			$response = $this->graph( 'GET', $url, array( 200, 404 ) );
			if ( 404 === $response['status'] ) {
				return array(); // Nothing was ever stored here.
			}
			$data = self::json( $response );
			foreach ( isset( $data['value'] ) && is_array( $data['value'] ) ? $data['value'] : array() as $file ) {
				$name = isset( $file['name'] ) ? (string) $file['name'] : '';
				if ( isset( $file['file'] ) && Parts::stored_name( $name ) ) {
					$items[] = array(
						'name'     => $name,
						'size'     => (int) ( $file['size'] ?? 0 ),
						'modified' => (int) strtotime( (string) ( $file['lastModifiedDateTime'] ?? '' ) ),
					);
				}
			}
			$url = isset( $data['@odata.nextLink'] ) ? (string) $data['@odata.nextLink'] : '';
		}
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
		return $this->retrying(
			function () use ( $name, $offset, $length ): string {
				if ( ! isset( $this->downloads[ $name ] ) ) {
					$to = (string) ( $this->once( 'GET', $this->item( $name, 'content' ), array( 302 ) )['headers']['location'] ?? '' );
					if ( ! $this->safe( $to ) ) {
						throw new Storage_Exception( __( 'OneDrive did not say where the file can be downloaded.', 'siteferry' ), Storage_Exception::REMOTE );
					}
					$this->downloads[ $name ] = $to;
				}
				$response = $this->plain( 'GET', $this->downloads[ $name ], array( 'Range' => sprintf( 'bytes=%d-%d', $offset, $offset + $length - 1 ) ) );
				if ( 200 === $response['status'] ) {
					return (string) substr( $response['body'], $offset, $length );
				}
				if ( 206 === $response['status'] && preg_match( '/^bytes ' . $offset . '-/', $response['headers']['content-range'] ?? '' ) ) {
					return $response['body'];
				}
				unset( $this->downloads[ $name ] ); // These addresses expire: the next try asks for a new one.
				if ( in_array( $response['status'], array( 401, 403, 404, 410 ), true ) ) {
					throw new Storage_Exception( __( 'The download address of OneDrive expired.', 'siteferry' ), Storage_Exception::TRANSIENT );
				}
				throw self::error( $response );
			}
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * OneDrive keeps deleted files in its recycle bin for a while.
	 *
	 * @param string $name File name.
	 */
	public function delete( string $name ): void {
		$this->graph( 'DELETE', $this->item( $name ), array( 204, 404 ) );
	}

	/**
	 * Makes the folder, and those above it, where missing.
	 */
	private function ensure_folder(): void {
		$path = '';
		foreach ( '' === $this->settings['folder'] ? array() : explode( '/', $this->settings['folder'] ) as $part ) {
			$this->graph(
				'POST',
				$this->endpoints['api'] . '/me/drive/special/approot' . ( '' === $path ? '' : ':' . $path . ':' ) . '/children',
				array( 200, 201, 409 ), // 409: it is there already.
				array(
					'name'                              => $part,
					'folder'                            => new \stdClass(),
					'@microsoft.graph.conflictBehavior' => 'fail',
				)
			);
			$path .= '/' . rawurlencode( $part );
		}
	}

	/**
	 * Address of a file in the folder ('' for the folder itself), or of something about it.
	 *
	 * @param string $name File name.
	 * @param string $what children, content or createUploadSession.
	 */
	private function item( string $name, string $what = '' ): string {
		$path = implode( '/', array_map( 'rawurlencode', array_filter( array_merge( explode( '/', $this->settings['folder'] ), array( $name ) ), 'strlen' ) ) );
		$url  = $this->endpoints['api'] . '/me/drive/special/approot';
		if ( '' === $path ) {
			return $url . ( '' === $what ? '' : '/' . $what );
		}
		return $url . ':/' . $path . ( '' === $what ? '' : ':/' . $what );
	}

	/**
	 * A valid access token, renewed when it ends within five minutes (or when forced).
	 *
	 * @param bool $force Renew it even if it seems valid.
	 * @throws Storage_Exception If the storage is not connected or Microsoft refuses.
	 */
	private function token( bool $force = false ): string {
		if ( ! $force && '' !== $this->auth['access_token'] && (int) $this->auth['expires'] - 300 > $this->now() ) {
			return (string) $this->auth['access_token'];
		}
		if ( ! $this->connected() ) {
			throw new Storage_Exception( __( 'OneDrive is not connected yet. Sign in on the Storage tab.', 'siteferry' ), Storage_Exception::AUTH );
		}
		$this->keep(
			$this->token_request(
				array(
					'grant_type'    => 'refresh_token',
					'refresh_token' => $this->auth['refresh_token'],
				)
			)
		);
		return (string) $this->auth['access_token'];
	}

	/**
	 * Keeps the tokens of an answer (Microsoft sends a new refresh token each time).
	 *
	 * @param array $data The answer.
	 */
	private function keep( array $data ): void {
		$this->auth['access_token'] = (string) $data['access_token'];
		$this->auth['expires']      = $this->now() + (int) ( $data['expires_in'] ?? 3600 );
		if ( ! empty( $data['refresh_token'] ) ) {
			$this->auth['refresh_token'] = (string) $data['refresh_token'];
		}
		if ( null !== $this->saver ) {
			call_user_func( $this->saver, $this->auth );
		}
	}

	/**
	 * A request to the token endpoint, or to the sign-in service in front of it.
	 *
	 * @param array $fields Form fields.
	 * @return array The answer.
	 * @throws Storage_Exception If it is refused.
	 */
	private function token_request( array $fields ): array {
		$relayed = $this->relayed();
		$url     = $relayed ? $this->endpoints['relay'] . '/microsoft/token' : $this->endpoints['token'];
		$service = $relayed ? (string) wp_parse_url( $url, PHP_URL_HOST ) : 'Microsoft';
		if ( $relayed ) {
			unset( $fields['redirect_uri'] );
		} else {
			$fields += array(
				'client_id'     => $this->settings['client_id'],
				'client_secret' => $this->client_secret,
				'scope'         => self::SCOPE,
			);
		}
		return $this->retrying(
			function () use ( $fields, $url, $service ): array {
				$response = $this->transport->request( 'POST', $url, array( 'Content-Type' => 'application/x-www-form-urlencoded' ), http_build_query( $fields, '', '&' ), self::SHORT_TIMEOUT );
				$data     = self::json( $response );
				if ( 200 === $response['status'] && ! empty( $data['access_token'] ) ) {
					return $data;
				}
				if ( $response['status'] >= 500 || 429 === $response['status'] ) {
					throw new Storage_Exception( sprintf( /* translators: 1: a service, such as Google, 2: an HTTP status code */ __( '%1$s answered HTTP %2$d; try again later.', 'siteferry' ), $service, $response['status'] ), Storage_Exception::TRANSIENT );
				}
				$code = is_string( $data['error'] ?? null ) ? $data['error'] : '';
				// Microsoft's text goes on with ids and times on further lines: the first says it.
				$text = trim( (string) preg_replace( '/[\x00-\x1f\x7f]+/', ' ', (string) strtok( is_string( $data['error_description'] ?? null ) ? $data['error_description'] : '', "\r\n" ) ) );
				$text = strlen( $text ) > 300 ? substr( $text, 0, 300 ) . '...' : $text;
				if ( in_array( $code, array( 'invalid_grant', 'interaction_required', 'consent_required' ), true ) ) {
					/* translators: %s: the message of Microsoft */
					throw new Storage_Exception( trim( sprintf( __( 'Microsoft no longer accepts the saved sign-in. Connect OneDrive again on the Storage tab. %s', 'siteferry' ), $text ) ), Storage_Exception::AUTH );
				}
				if ( in_array( $code, array( 'invalid_client', 'unauthorized_client' ), true ) ) {
					/* translators: %s: the message of Microsoft */
					throw new Storage_Exception( trim( sprintf( __( 'Microsoft refused the client ID or secret (a secret expires after at most two years; make a new one then). %s', 'siteferry' ), $text ) ), Storage_Exception::AUTH );
				}
				/* translators: 1: a service, such as Google, 2: an HTTP status code, 3: the error message */
				throw new Storage_Exception( trim( sprintf( __( '%1$s refused the sign-in (HTTP %2$d). %3$s', 'siteferry' ), $service, $response['status'], $text ) ), Storage_Exception::REMOTE );
			}
		);
	}

	/**
	 * Whether sign-in and renewals go through the relay.
	 */
	private function relayed(): bool {
		return 'relay' === $this->settings['mode'];
	}

	/**
	 * A Microsoft Graph request, again after temporary failures.
	 *
	 * @param string     $method Method.
	 * @param string     $url    URL.
	 * @param int[]      $ok     Accepted status codes.
	 * @param array|null $json   Body.
	 * @return array{status:int,headers:array,body:string}
	 */
	private function graph( string $method, string $url, array $ok, ?array $json = null ): array {
		return $this->retrying(
			function () use ( $method, $url, $ok, $json ): array {
				return $this->once( $method, $url, $ok, $json );
			}
		);
	}

	/**
	 * One Microsoft Graph request; a refused token is renewed and the request sent once more.
	 *
	 * @param string     $method Method.
	 * @param string     $url    URL.
	 * @param int[]      $ok     Accepted status codes.
	 * @param array|null $json   Body.
	 * @return array{status:int,headers:array,body:string}
	 * @throws Storage_Exception On errors.
	 */
	private function once( string $method, string $url, array $ok, ?array $json = null ): array {
		if ( 0 !== strpos( $url, $this->endpoints['api'] . '/' ) ) {
			throw new Storage_Exception( __( 'Refusing to send the OneDrive token to another address.', 'siteferry' ), Storage_Exception::REMOTE );
		}
		$headers = null === $json ? array() : array( 'Content-Type' => 'application/json' );
		$body    = null === $json ? '' : (string) wp_json_encode( $json );
		$answer  = $this->transport->request( $method, $url, array( 'Authorization' => 'Bearer ' . $this->token() ) + $headers, $body, self::SHORT_TIMEOUT );
		if ( 401 === $answer['status'] ) {
			$answer = $this->transport->request( $method, $url, array( 'Authorization' => 'Bearer ' . $this->token( true ) ) + $headers, $body, self::SHORT_TIMEOUT );
		}
		if ( ! in_array( $answer['status'], $ok, true ) ) {
			throw self::error( $answer );
		}
		return $answer;
	}

	/**
	 * A request to an address Microsoft gave for one upload or download, without the token.
	 *
	 * @param string               $method  Method.
	 * @param string               $url     URL.
	 * @param array<string,string> $headers Headers.
	 * @param string               $body    Body.
	 * @return array{status:int,headers:array,body:string}
	 */
	private function plain( string $method, string $url, array $headers = array(), string $body = '' ): array {
		return $this->transport->request( $method, $url, $headers, $body, '' !== $body || isset( $headers['Range'] ) ? self::TIMEOUT : self::SHORT_TIMEOUT );
	}

	/**
	 * Whether an address Microsoft gave may be used: https (or the test server's own origin).
	 *
	 * @param string $url URL.
	 */
	private function safe( string $url ): bool {
		$api = (array) wp_parse_url( $this->endpoints['api'] );
		return (bool) preg_match( '#^https://[^/\s]+/\S*$#i', $url )
			|| ( 'http' === $api['scheme'] && 0 === strpos( $url, 'http://' . $api['host'] . ':' . ( $api['port'] ?? 80 ) . '/' ) );
	}

	/**
	 * An error answer in words.
	 *
	 * @param array{status:int,headers:array,body:string} $response Response.
	 */
	private static function error( array $response ): Storage_Exception {
		$status  = (int) $response['status'];
		$error   = self::json( $response )['error'] ?? array();
		$code    = is_array( $error ) && isset( $error['code'] ) ? (string) $error['code'] : '';
		$message = is_array( $error ) && isset( $error['message'] ) ? trim( (string) preg_replace( '/[\x00-\x1f\x7f]+/', ' ', (string) $error['message'] ) ) : '';
		if ( 507 === $status || 'quotaLimitReached' === $code ) {
			return new Storage_Exception( __( 'The OneDrive is full.', 'siteferry' ), Storage_Exception::REMOTE );
		}
		if ( $status >= 500 || 429 === $status || 408 === $status ) {
			$kind = Storage_Exception::TRANSIENT;
		} elseif ( 401 === $status || 403 === $status ) {
			$kind = Storage_Exception::AUTH;
		} else {
			$kind = 404 === $status ? Storage_Exception::NOT_FOUND : Storage_Exception::REMOTE;
		}
		$text = trim( $code . ( '' !== $code && '' !== $message ? ': ' : '' ) . $message );
		$text = strlen( $text ) > 300 ? substr( $text, 0, 300 ) . '...' : $text;
		/* translators: 1: an HTTP status code, 2: the error message */
		return new Storage_Exception( trim( sprintf( __( 'OneDrive answered HTTP %1$d. %2$s', 'siteferry' ), $status, $text ) ), $kind );
	}

	/**
	 * Runs an operation again after temporary failures (not during a connection test).
	 *
	 * @param callable $operation Operation.
	 * @return mixed What it returns.
	 */
	private function retrying( callable $operation ) {
		return $this->retry ? Retry::run( $operation, $this->sleep ) : $operation();
	}

	/**
	 * Current Unix time.
	 */
	private function now(): int {
		return (int) call_user_func( $this->clock );
	}

	/**
	 * The account in an ID token, to show it (the token came straight over https, so its signature
	 * is not looked at; nothing is decided by it).
	 *
	 * @param string $token ID token.
	 */
	private static function account_of( string $token ): string {
		$parts = explode( '.', $token );
		$data  = isset( $parts[1] ) ? json_decode( (string) base64_decode( strtr( $parts[1], '-_', '+/' ) ), true ) : null; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- the encoding of a JSON web token.
		foreach ( array( 'email', 'preferred_username', 'name' ) as $key ) {
			if ( is_array( $data ) && ! empty( $data[ $key ] ) && is_string( $data[ $key ] ) ) {
				return substr( (string) preg_replace( '/[\x00-\x1f\x7f]+/', '', $data[ $key ] ), 0, 200 );
			}
		}
		return '';
	}

	/**
	 * A query string.
	 *
	 * @param array<string,string> $fields Fields.
	 */
	private static function query( array $fields ): string {
		return http_build_query( $fields, '', '&', PHP_QUERY_RFC3986 );
	}

	/**
	 * A JSON answer as an array (empty when it is none).
	 *
	 * @param array $response Response.
	 */
	private static function json( array $response ): array {
		$data = json_decode( $response['body'], true );
		return is_array( $data ) ? $data : array();
	}
}
