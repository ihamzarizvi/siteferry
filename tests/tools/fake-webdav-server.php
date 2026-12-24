<?php
/**
 * Fake WebDAV server (like Nextcloud) over HTTP, for WordPress and browser tests:
 *
 *     php -n -S 127.0.0.1:18775 tests/tools/fake-webdav-server.php
 *
 * SITEFERRY_FAKE_WEBDAV_DIR names its data folder, with config.json (user, pass). Use only on
 * 127.0.0.1. Test data only.
 *
 * @package SiteFerry
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

if ( 'cli-server' !== PHP_SAPI ) {
	exit( 1 );
}

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
require dirname( __DIR__, 2 ) . '/includes/class-autoloader.php';
require dirname( __DIR__ ) . '/lib/i18n-stub.php';
SiteFerry\Autoloader::register();
require dirname( __DIR__ ) . '/lib/class-fake-webdav.php';

$sf_dir    = (string) getenv( 'SITEFERRY_FAKE_WEBDAV_DIR' );
$sf_dav    = new Fake_Webdav( $sf_dir . '/data', (array) json_decode( (string) file_get_contents( $sf_dir . '/config.json' ), true ) );
$sf_faults = $sf_dir . '/faults.json';
$sf_next   = is_file( $sf_faults ) ? (array) json_decode( (string) file_get_contents( $sf_faults ), true ) : array();
if ( array() !== $sf_next ) {
	$sf_dav->fail_next = array( (int) array_shift( $sf_next ) );
	file_put_contents( $sf_faults, json_encode( $sf_next ) );
}
$sf_headers = array_change_key_case( getallheaders() );
if ( ! isset( $sf_headers['authorization'] ) && isset( $_SERVER['PHP_AUTH_USER'] ) ) {
	$sf_headers['authorization'] = 'Basic ' . base64_encode( $_SERVER['PHP_AUTH_USER'] . ':' . $_SERVER['PHP_AUTH_PW'] );
}
$sf_answer = $sf_dav->handle( $_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_URI'], $sf_headers, (string) file_get_contents( 'php://input' ) );
http_response_code( $sf_answer['status'] );
foreach ( $sf_answer['headers'] as $sf_name => $sf_value ) {
	header( $sf_name . ': ' . $sf_value );
}
if ( 204 !== $sf_answer['status'] ) {
	header( 'Content-Length: ' . strlen( $sf_answer['body'] ) );
}
echo $sf_answer['body'];
return true;
