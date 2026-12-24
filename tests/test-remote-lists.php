<?php
/**
 * The remembered lists of backups on storages.
 *
 * Run: php tests/test-remote-lists.php
 *
 * @package SiteFerry
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

require __DIR__ . '/bootstrap.php';

use SiteFerry\Storage\Remote_Lists;

echo "Remembered list tests\n";

/**
 * One storage, as Destinations::overview() gives it, and the stored list that belongs to it.
 *
 * @param array $change Values to change in the storage.
 */
function sf_storage( array $change = array() ): array {
	return $change + array(
		'id'       => 'gdrive',
		'ready'    => true,
		'settings' => array( 'folder' => 'Backups' ),
		'oauth'    => array( 'account' => 'a@example.com' ),
	);
}

$key   = new ReflectionMethod( Remote_Lists::class, 'key' );
if ( PHP_VERSION_ID < 80100 ) {
	$key->setAccessible( true );
}
$saved = array(
	'gdrive' => array(
		'for'     => $key->invoke( null, sf_storage() ),
		'time'    => 1000,
		'backups' => array( array( 'name' => 'a.tar' ) ),
	),
);

Sf_Test::run(
	'a list is used only for the storage, settings and account it was made with',
	static function () use ( $saved ) {
		$list = Remote_Lists::pick( array( sf_storage() ), $saved );
		Sf_Test::same( array( 'time' => 1000, 'backups' => array( array( 'name' => 'a.tar' ) ) ), $list['gdrive'] );
		Sf_Test::same( array(), Remote_Lists::pick( array( sf_storage( array( 'settings' => array( 'folder' => 'Other' ) ) ) ), $saved ), 'another folder:' );
		Sf_Test::same( array(), Remote_Lists::pick( array( sf_storage( array( 'oauth' => array( 'account' => 'b@example.com' ) ) ) ), $saved ), 'another account:' );
		Sf_Test::same( array(), Remote_Lists::pick( array( sf_storage( array( 'ready' => false ) ) ), $saved ), 'not connected any more:' );
	}
);

Sf_Test::run(
	'nothing or something damaged in the option means no list',
	static function () use ( $saved ) {
		foreach ( array( false, '', array(), array( 'gdrive' => 'x' ), array( 'gdrive' => array( 'for' => 'x', 'backups' => 'y' ) ) ) as $stored ) {
			Sf_Test::same( array(), Remote_Lists::pick( array( sf_storage() ), $stored ) );
		}
		Sf_Test::same( array(), Remote_Lists::pick( array(), $saved ), 'no storages:' );
	}
);

exit( Sf_Test::finish( 'test-remote-lists' ) );
