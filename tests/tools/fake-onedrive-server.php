<?php
/**
 * Fake Microsoft sign-in and Graph over HTTP, for WordPress and browser tests:
 *
 *     php -n -S 127.0.0.1:18777 tests/tools/fake-onedrive-server.php
 *
 * SITEFERRY_FAKE_ONEDRIVE_DIR names its data folder, with config.json (base, client_id,
 * client_secret, optionally redirect_uris). Use only on 127.0.0.1. Test data only.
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
require dirname( __DIR__ ) . '/lib/class-fake-onedrive.php';

$sf_dir    = (string) getenv( 'SITEFERRY_FAKE_ONEDRIVE_DIR' );
$sf_fake   = new Fake_Onedrive( $sf_dir . '/data', (array) json_decode( (string) file_get_contents( $sf_dir . '/config.json' ), true ) );
$sf_faults = $sf_dir . '/faults.json';
$sf_next   = is_file( $sf_faults ) ? (array) json_decode( (string) file_get_contents( $sf_faults ), true ) : array();
if ( array() !== $sf_next ) {
	$sf_fake->fail_next = array( (int) array_shift( $sf_next ) );
	file_put_contents( $sf_faults, json_encode( $sf_next ) );
}
$sf_answer = $sf_fake->handle( $_SERVER['REQUEST_METHOD'], 'http://' . $_SERVER['HTTP_HOST'] . $_SERVER['REQUEST_URI'], array_change_key_case( getallheaders() ), (string) file_get_contents( 'php://input' ) );
foreach ( $sf_answer['headers'] as $sf_name => $sf_value ) {
	header( $sf_name . ': ' . $sf_value );
}
if ( 204 !== $sf_answer['status'] ) {
	header( 'Content-Length: ' . strlen( $sf_answer['body'] ) );
}
// Last: a Location header would otherwise change the status code PHP sends.
http_response_code( $sf_answer['status'] );
echo $sf_answer['body'];
return true;
