<?php
/**
 * OneDrive driver against a fake Microsoft sign-in and Graph on disk.
 *
 * Run: php tests/test-onedrive.php [--keep]
 *
 * @package SiteFerry
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/lib/class-fake-onedrive.php';

use SiteFerry\Storage\Oauth_State;
use SiteFerry\Storage\Onedrive_Driver;
use SiteFerry\Storage\Storage_Exception;

ini_set( 'memory_limit', '512M' ); // The test holds whole files; the driver only one part.
echo "OneDrive driver tests\n";

if ( ! function_exists( 'wp_json_encode' ) ) {
	/** Stand-in for WordPress' function. */
	function wp_json_encode( $data ) {
		return json_encode( $data );
	}
}

const SF_O_CLIENT = '11111111-2222-3333-4444-555555555555';
const SF_O_NAME   = 'a-example-2026-12-24-abcdefabcdef.tar';
const SF_O_BACK   = 'https://site.example/wp-admin/index.php';

/** A connected driver on a fresh fake: [driver, fake, saved auth (reference)]. */
function sf_one( ?array &$saved = null, string $folder = 'My sites/a.example' ): array {
	$base   = 'https://graph.test';
	$fake   = new Fake_Onedrive( Sf_Test::temp_dir( 'fake-one' ), array( 'base' => $base, 'client_id' => SF_O_CLIENT, 'client_secret' => 's3cret~x', 'redirect_uris' => array( SF_O_BACK ) ) );
	$normal = Onedrive_Driver::normalize( array( 'client_id' => SF_O_CLIENT, 'client_secret' => 's3cret~x', 'folder' => $folder ) );
	$driver = new Onedrive_Driver( $normal['settings'], $normal['secrets']['client_secret'], new Fake_Onedrive_Transport( $fake ), array( 'auth' => $base . '/authorize', 'token' => $base . '/token', 'api' => $base . '/v1.0' ), static function () {} );
	$driver->use_auth(
		array(),
		static function ( array $auth ) use ( &$saved ) {
			$saved = $auth;
		}
	);
	$verifier = Oauth_State::base64url( random_bytes( 48 ) );
	$url      = $driver->authorization_url( SF_O_BACK, str_repeat( 'ab', 24 ), Oauth_State::base64url( hash( 'sha256', $verifier, true ) ) );
	$answer   = $fake->handle( 'GET', $url . '&decision=allow', array(), '' );
	Sf_Test::same( 302, $answer['status'], $answer['body'] );
	parse_str( (string) parse_url( $answer['headers']['location'], PHP_URL_QUERY ), $query );
	Sf_Test::same( str_repeat( 'ab', 24 ), $query['state'] );
	$driver->connect( $query['code'], $verifier, SF_O_BACK );
	return array( $driver, $fake );
}

/** Sends bytes as Send_Step does. */
function sf_one_send( Onedrive_Driver $driver, string $name, string $bytes ): void {
	$state = json_decode( json_encode( $driver->begin( $name, strlen( $bytes ) ) ), true );
	for ( $i = 0; $i * $state['part_size'] < strlen( $bytes ); $i++ ) {
		$state = $driver->put_part( $state, $i, substr( $bytes, $i * $state['part_size'], $state['part_size'] ) );
	}
	$driver->finish( $state );
}

/** The error a callback ends with. */
function sf_one_error( callable $callback ): Storage_Exception {
	try {
		$callback();
	} catch ( Storage_Exception $e ) {
		return $e;
	}
	throw new RuntimeException( 'It was not refused.' );
}

Sf_Test::run(
	'settings: IDs and folders are checked; one-click sign-in is not offered yet; the ID of a secret is recognized',
	static function () {
		$ok = array( 'client_id' => strtoupper( SF_O_CLIENT ), 'client_secret' => 'a~b', 'folder' => ' a / b ' );
		Sf_Test::same( array( 'mode' => 'own', 'client_id' => SF_O_CLIENT, 'folder' => 'a/b' ), Onedrive_Driver::normalize( $ok )['settings'] );
		Sf_Test::same( null, Onedrive_Driver::normalize( array( 'client_secret' => '' ) + $ok )['secrets']['client_secret'] );
		foreach ( array( array( 'mode' => 'relay' ), array( 'client_id' => 'x' ), array( 'client_secret' => SF_O_CLIENT ), array( 'folder' => 'a:b' ), array( 'folder' => 'a/..' ), array( 'folder' => 'a.' ) ) as $bad ) {
			sf_one_error(
				static function () use ( $bad, $ok ) {
					Onedrive_Driver::normalize( $bad + $ok );
				}
			);
		}
	}
);

Sf_Test::run(
	'sign-in: the account is known, each new refresh token is kept, a refused one asks to connect again',
	static function () {
		$saved                 = null;
		list( $driver, $fake ) = sf_one( $saved );
		Sf_Test::same( 'tester@example.com', $saved['account'] );
		$first = $saved['refresh_token'];
		$fake->expire();
		Sf_Test::same( array(), $driver->list(), 'a refused token is renewed:' );
		$fake->expire();
		$driver->list();
		Sf_Test::ok( $first !== $saved['refresh_token'] && 2 === $fake->state()['renewals'], 'renewed twice' );
		$driver->use_auth( array( 'refresh_token' => 'gone' ), null );
		$error = sf_one_error( array( $driver, 'list' ) );
		Sf_Test::same( Storage_Exception::AUTH, $error->getCode() );
		Sf_Test::ok( false === strpos( $error->getMessage(), 'Trace ID' ), $error->getMessage() );
	}
);

Sf_Test::run(
	'connection test leaves nothing behind',
	static function () {
		foreach ( array( '', 'My sites/a.example' ) as $folder ) {
			$saved                 = null;
			list( $driver, $fake ) = sf_one( $saved, $folder );
			Sf_Test::same( 5, count( $driver->test() ) );
			Sf_Test::same( array( '.', '..' ), scandir( $fake->dir . '/files/' . $folder ) );
			Sf_Test::same( array( '.', '..' ), scandir( $fake->dir . '/sessions' ) );
		}
	}
);

Sf_Test::run(
	'a backup in parts reads back the same, also when answers are lost; expired download addresses are renewed',
	static function () {
		list( $driver, $fake ) = sf_one();
		$bytes                 = str_repeat( random_bytes( 1048576 ), 21 ) . 'end';
		foreach ( array( false, true ) as $lose ) {
			$state = $driver->begin( SF_O_NAME, strlen( $bytes ) );
			for ( $i = 0; $i < 3; $i++ ) {
				$fake->lose_answer = $lose; // The middle and the last part are stored, but the answer is an error.
				$state             = $driver->put_part( $state, $i, substr( $bytes, $i * $state['part_size'], $state['part_size'] ) );
			}
			$driver->finish( $state );
			Sf_Test::ok( file_get_contents( $fake->dir . '/files/My sites/a.example/' . SF_O_NAME ) === $bytes, 'the same bytes' );
		}
		Sf_Test::ok( $driver->download_range( SF_O_NAME, 5, 100 ) === substr( $bytes, 5, 100 ), 'range' );
		$state              = $fake->state();
		$state['downloads'] = array();
		file_put_contents( $fake->dir . '/state.json', json_encode( $state ) );
		Sf_Test::ok( $driver->download_range( SF_O_NAME, 105, 100 ) === substr( $bytes, 105, 100 ), 'range after the address expired' );
	}
);

Sf_Test::run(
	'listing goes over pages and shows only backups; delete, abort and errors',
	static function () {
		list( $driver, $fake ) = sf_one();
		foreach ( array( 'a', 'b', 'c' ) as $site ) {
			sf_one_send( $driver, $site . '-example-2026-12-24-abcdefabcdef.tar', $site );
		}
		file_put_contents( $fake->dir . '/files/My sites/a.example/photo.jpg', 'x' );
		mkdir( $fake->dir . '/files/My sites/a.example/d-example-2026-12-24-abcdefabcdef.tar' );
		Sf_Test::same( 3, count( $driver->list() ) );
		$driver->delete( SF_O_NAME );
		$driver->delete( SF_O_NAME );
		Sf_Test::same( 2, count( $driver->list() ) );
		$state = $driver->begin( SF_O_NAME, 100 );
		$driver->abort( $state );
		$driver->abort( $state );
		Sf_Test::same( array( '.', '..' ), scandir( $fake->dir . '/sessions' ) );
		$fake->fail_next = array( 429, 503 );
		Sf_Test::same( 2, count( $driver->list() ), 'tried again after temporary errors:' );
		$fake->fail_next = array( 507 );
		Sf_Test::ok( false !== strpos( sf_one_error( array( $driver, 'list' ) )->getMessage(), 'full' ), 'a full OneDrive is named' );
	}
);

exit( Sf_Test::finish( 'test-onedrive' ) );
