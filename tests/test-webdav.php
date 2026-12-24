<?php
/**
 * WebDAV driver against a fake server on disk: plain WebDAV, and Nextcloud's chunked uploads.
 *
 * Run: php tests/test-webdav.php [--keep]
 *
 * @package SiteFerry
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/lib/class-fake-webdav.php';

use SiteFerry\Storage\Parts;
use SiteFerry\Storage\Storage_Exception;
use SiteFerry\Storage\Webdav_Driver;

ini_set( 'memory_limit', '512M' ); // The test holds whole files; the driver only one part.
echo "WebDAV driver tests\n";

const SF_DAV_NAME = 'a-example-2026-12-24-abcdefabcdef.tar';

/** Stand-in for WordPress' function. */
function size_format( $bytes ) {
	return round( $bytes / 1048576 ) . ' MB';
}

/** A driver on a fresh fake: [driver, fake]. */
function sf_dav( array $config = array(), array $settings = array(), string $password = 'app pass:wörd' ): array {
	$dav    = new Fake_Webdav( Sf_Test::temp_dir( 'fake-dav' ), $config + array( 'user' => 'tester', 'pass' => 'app pass:wörd' ) );
	$normal = Webdav_Driver::normalize( $settings + array( 'url' => 'https://dav.test' . Fake_Webdav::FILES . '/', 'username' => 'tester', 'password' => $password, 'folder' => 'My backups/site' ) );
	return array( new Webdav_Driver( $normal['settings'], $password, new Fake_Webdav_Transport( $dav ), static function () {} ), $dav );
}

/** Sends bytes as Send_Step does. */
function sf_dav_send( Webdav_Driver $driver, string $name, string $bytes ): void {
	foreach ( Parts::pieces( $name, strlen( $bytes ), $driver->piece_limit( strlen( $bytes ) ) ) as list( $piece, $offset, $length ) ) {
		$state = json_decode( json_encode( $driver->begin( $piece, $length ) ), true );
		for ( $i = 0, $at = 0; $at < $length; $i++, $at += $state['part_size'] ) {
			$state = $driver->put_part( $state, $i, substr( $bytes, $offset + $at, min( $state['part_size'], $length - $at ) ) );
		}
		$driver->finish( $state );
	}
}

/** The error a callback ends with. */
function sf_dav_error( callable $callback ): Storage_Exception {
	try {
		$callback();
	} catch ( Storage_Exception $e ) {
		return $e;
	}
	throw new RuntimeException( 'It was not refused.' );
}

Sf_Test::run(
	'settings: the address is cleaned, bad ones are refused',
	static function () {
		$ok = static function ( array $in ): array {
			return Webdav_Driver::normalize( $in + array( 'url' => 'https://a.example/dav', 'username' => 'u', 'password' => 'p' ) );
		};
		Sf_Test::same( 'https://cloud.example/remote.php/dav/files/J%C3%B6rg%20M', $ok( array( 'url' => ' cloud.example/remote.php/dav/files/Jörg%20M/ ' ) )['settings']['url'] );
		Sf_Test::same( 'http://192.168.1.5:5005/home', $ok( array( 'url' => 'http://192.168.1.5:5005/./home/' ) )['settings']['url'] );
		Sf_Test::same( 'siteferry', $ok( array() )['settings']['folder'] );
		Sf_Test::same( null, $ok( array( 'password' => '' ) )['secrets']['password'], 'empty: the saved one stays' );
		foreach ( array( array( 'url' => '' ), array( 'url' => 'ftp://a.example' ), array( 'url' => 'https://u:p@a.example/' ), array( 'url' => 'https://a.example/?x=1' ), array( 'username' => '' ), array( 'username' => 'a:b' ), array( 'folder' => 'a/<b>' ), array( 'password' => "a\nb" ) ) as $bad ) {
			sf_dav_error(
				static function () use ( $ok, $bad ) {
					$ok( $bad );
				}
			);
		}
	}
);

Sf_Test::run(
	'connection test: makes the folders, leaves nothing behind; a wrong password and a wrong address are named',
	static function () {
		foreach ( array( true, false ) as $cloud ) {
			list( $driver, $dav ) = sf_dav( array( 'cloud' => $cloud ) );
			$lines                = $driver->test();
			Sf_Test::same( 5, count( $lines ) );
			Sf_Test::ok( false !== strpos( $lines[4], $cloud ? 'one file' : 'numbered parts' ), $lines[4] );
			Sf_Test::same( array( '.', '..' ), scandir( $dav->dir . '/files/My backups/site' ) );
			Sf_Test::same( array( '.', '..' ), scandir( $dav->dir . '/uploads' ) );
		}
		$wrong = sf_dav( array(), array(), 'nope' )[0];
		Sf_Test::same( Storage_Exception::AUTH, sf_dav_error( array( $wrong, 'test' ) )->getCode() );
		$else = sf_dav( array(), array( 'url' => 'https://dav.test/elsewhere' ) )[0];
		Sf_Test::ok( false !== strpos( sf_dav_error( array( $else, 'list' ) )->getMessage(), 'WebDAV' ), 'named' );
	}
);

Sf_Test::run(
	'plain WebDAV: a large backup becomes numbered parts, one request each, and reads back whole',
	static function () {
		list( $driver, $dav ) = sf_dav( array( 'cloud' => false, 'max_body' => Webdav_Driver::PART ) );
		$bytes                = random_bytes( 1048576 );
		$bytes                = str_repeat( $bytes, 41 ) . 'end';
		sf_dav_send( $driver, SF_DAV_NAME, $bytes );
		$stored = Parts::group( $driver->list() );
		Sf_Test::same( array( SF_DAV_NAME, strlen( $bytes ), 3, true ), array( $stored[0]['name'], $stored[0]['size'], $stored[0]['parts'], $stored[0]['complete'] ) );
		$read = '';
		foreach ( $stored[0]['pieces'] as list( $name, $size ) ) {
			for ( $at = 0; $at < $size; $at += 8388608 ) {
				$read .= $driver->download_range( $name, $at, min( 8388608, $size - $at ) );
			}
		}
		Sf_Test::ok( $read === $bytes, 'the same bytes' );
		Parts::delete( $driver, SF_DAV_NAME );
		Sf_Test::same( array(), $driver->list() );
		Sf_Test::same( 0, $driver->piece_limit( 1000 ), 'small ones stay whole:' );
		Sf_Test::ok( $driver->piece_limit( 60 * 1073741824 ) * Parts::MAX > 60 * 1073741824, 'parts grow for huge backups' );
		sf_dav_error(
			static function () use ( $driver ) {
				$driver->piece_limit( 200 * 1073741824 );
			}
		);
	}
);

Sf_Test::run(
	'Nextcloud: one file from chunks; also when the answer to the last step is lost',
	static function () {
		foreach ( array( false, true ) as $slow ) {
			list( $driver, $dav ) = sf_dav();
			$dav->slow_move       = $slow;
			$bytes                = str_repeat( random_bytes( 1048576 ), 25 ) . 'end';
			Sf_Test::same( 0, $driver->piece_limit( strlen( $bytes ) ) );
			sf_dav_send( $driver, SF_DAV_NAME, $bytes );
			Sf_Test::ok( file_get_contents( $dav->dir . '/files/My backups/site/' . SF_DAV_NAME ) === $bytes, 'the same bytes' );
			Sf_Test::same( array( '.', '..' ), scandir( $dav->dir . '/uploads' ), 'chunks gone:' );
		}
	}
);

Sf_Test::run(
	'a stopped upload is removed; temporary errors are tried again; other files are not listed',
	static function () {
		list( $driver, $dav ) = sf_dav();
		$state                = $driver->begin( SF_DAV_NAME, 30 * 1048576 );
		$driver->put_part( $state, 0, 'x' );
		$driver->abort( $state );
		Sf_Test::same( array( '.', '..' ), scandir( $dav->dir . '/uploads' ) );
		$dav->fail_next = array( 503, 423 );
		sf_dav_send( $driver, SF_DAV_NAME, 'small' );
		file_put_contents( $dav->dir . '/files/My backups/site/holiday.jpg', 'x' );
		mkdir( $dav->dir . '/files/My backups/site/b-example-2026-12-24-abcdefabcdef.tar' );
		Sf_Test::same( array( SF_DAV_NAME ), array_column( $driver->list(), 'name' ) );
		$dav->fail_next = array( 507 );
		Sf_Test::ok( false !== strpos( sf_dav_error( array( $driver, 'list' ) )->getMessage(), 'full' ), 'a full storage is named' );
		$empty = sf_dav()[0];
		Sf_Test::same( array(), $empty->list(), 'no folder yet: no backups' );
	}
);

exit( Sf_Test::finish( 'test-webdav' ) );
