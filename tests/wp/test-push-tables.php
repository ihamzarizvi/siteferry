<?php
/**
 * Bringing a staging copy's changes to the live tables, on MySQL. Uses only tables of its own
 * ("sfpt_" as the live site, "stg0f0f_" as its copy, "sfo0f0f0f_" for undoing); the site this runs
 * on is not touched.
 *
 *     wp eval-file tests/wp/test-push-tables.php
 *
 * @package SiteFerry
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

require_once dirname( __DIR__ ) . '/lib/class-sf-test.php';

use SiteFerry\Staging\Push_Tables;

echo "Staging push, tables\n";

const SF_LIVE  = 'sfpt_';
const SF_STAGE = 'stg0f0f_';
const SF_OLD   = 'sfo0f0f0f_';

/** Drops this test's tables. */
function sf_pt_drop(): void {
	global $wpdb;
	foreach ( array( SF_LIVE, SF_STAGE, SF_OLD ) as $prefix ) {
		foreach ( $wpdb->get_col( "SHOW TABLES LIKE '" . addcslashes( $prefix, '_' ) . "%'" ) as $table ) {
			$wpdb->query( "DROP TABLE `$table`" ); // phpcs:ignore
		}
	}
}

/** One value. */
function sf_pt_value( string $sql ) {
	global $wpdb;
	return $wpdb->get_var( $sql ); // phpcs:ignore
}

/** Runs a statement that must work. */
function sf_pt_run( string $sql ): void {
	global $wpdb;
	Sf_Test::ok( false !== $wpdb->query( $sql ), $sql . ': ' . $wpdb->last_error ); // phpcs:ignore
}

/** A live site with some content, and its sealed copy. */
function sf_pt_site(): Push_Tables {
	global $wpdb;
	sf_pt_drop();
	$suffixes = array( 'posts', 'postmeta', 'options', 'users', 'usermeta', 'terms', 'term_taxonomy', 'term_relationships', 'comments', 'commentmeta' );
	foreach ( $suffixes as $suffix ) {
		sf_pt_run( 'CREATE TABLE ' . SF_LIVE . $suffix . ' LIKE ' . $wpdb->prefix . $suffix );
	}
	$long = str_repeat( 'x', 300 );
	foreach ( array( 1 => 'Home', 2 => 'About', 3 => 'Shop', 4 => 'Old page' ) as $id => $title ) {
		sf_pt_run( 'INSERT INTO ' . SF_LIVE . "posts (ID, post_title, post_type, post_status, post_content, guid, post_excerpt, to_ping, pinged, post_content_filtered) VALUES ($id, '$title', 'page', 'publish', 'See http://live.test/$title $long', 'http://live.test/?p=$id', '', '', '', '')" );
		sf_pt_run( 'INSERT INTO ' . SF_LIVE . "postmeta (meta_id, post_id, meta_key, meta_value) VALUES ($id, $id, 'color', 'red')" );
	}
	sf_pt_run( 'INSERT INTO ' . SF_LIVE . "options (option_id, option_name, option_value, autoload) VALUES (1, 'home', 'http://live.test', 'yes'), (2, 'blogname', 'Live', 'yes'), (3, 'sfpt_user_roles', 'roles', 'yes'), (4, 'theme_mods', '" . serialize( array( 'logo' => 'http://live.test/logo.png' ) ) . "', 'yes'), (5, 'siteferry_x', '1', 'yes'), (6, 'tagline', 'Old', 'yes')" );
	sf_pt_run( 'INSERT INTO ' . SF_LIVE . "terms (term_id, name, slug) VALUES (1, 'News', 'news')" );
	sf_pt_run( 'INSERT INTO ' . SF_LIVE . "term_taxonomy (term_taxonomy_id, term_id, taxonomy, description, count) VALUES (1, 1, 'category', '', 1)" );
	sf_pt_run( 'INSERT INTO ' . SF_LIVE . 'term_relationships (object_id, term_taxonomy_id) VALUES (2, 1)' );
	sf_pt_run( 'CREATE TABLE ' . SF_LIVE . 'shapes (code VARCHAR(20) NOT NULL PRIMARY KEY, size INT NULL)' );
	sf_pt_run( 'INSERT INTO ' . SF_LIVE . "shapes VALUES ('round', NULL), ('square', 4)" );

	$push = new Push_Tables( $wpdb, SF_LIVE, SF_STAGE );
	foreach ( array_merge( $suffixes, array( 'shapes' ) ) as $suffix ) {
		sf_pt_run( 'CREATE TABLE ' . SF_STAGE . $suffix . ' LIKE ' . SF_LIVE . $suffix );
		sf_pt_run( 'INSERT INTO ' . SF_STAGE . $suffix . ' SELECT * FROM ' . SF_LIVE . $suffix );
		$push->snapshot( $suffix );
	}
	// As Fix_Step does.
	sf_pt_run( 'UPDATE ' . SF_STAGE . "posts SET post_content = REPLACE(post_content, 'http://live.test', 'http://live.test/staging')" );
	sf_pt_run( 'UPDATE ' . SF_STAGE . "options SET option_name = 'stg0f0f_user_roles' WHERE option_name = 'sfpt_user_roles'" );
	sf_pt_run( 'UPDATE ' . SF_STAGE . "options SET option_value = '" . serialize( array( 'logo' => 'http://live.test/staging/logo.png' ) ) . "' WHERE option_name = 'theme_mods'" );
	sf_pt_run( 'UPDATE ' . SF_STAGE . "options SET option_value = 'http://live.test/staging' WHERE option_name = 'home'" );
	sf_pt_run( 'DELETE FROM ' . SF_STAGE . "options WHERE option_name LIKE 'siteferry%'" );
	foreach ( array_merge( $suffixes, array( 'shapes' ) ) as $suffix ) {
		$push->seal( $suffix );
	}
	return new Push_Tables( $wpdb, SF_LIVE, SF_STAGE, json_decode( json_encode( $push->base() ), true ), array( 'http://live.test/staging' => 'http://live.test' ) );
}

/** Compares; answers the plan. */
function sf_pt_plan( Push_Tables $push, bool $copy_wins = false ): array {
	$push->begin();
	$plan = array();
	foreach ( $push->tables() as $n => $suffix ) {
		$plan[ $suffix ] = $push->compare( $suffix, $n );
	}
	$push->decide( $plan, $copy_wins );
	return $plan;
}

/** The report by table: [added, changed, deleted, conflicts]. */
function sf_pt_counts( Push_Tables $push, array $plan ): array {
	$out = array();
	foreach ( $push->report( $plan ) as $entry ) {
		$out[ $entry['table'] ] = array_merge( $entry['apply'], array( array_sum( $entry['conflict'] ) ) );
	}
	ksort( $out );
	return $out;
}

/** Everything in the live tables. */
function sf_pt_dump( string $prefix ): array {
	global $wpdb;
	$out = array();
	foreach ( $wpdb->get_col( "SHOW TABLES LIKE '" . addcslashes( $prefix, '_' ) . "%'" ) as $table ) {
		$rows = array_map( 'json_encode', $wpdb->get_results( "SELECT * FROM `$table`", ARRAY_N ) ); // phpcs:ignore
		sort( $rows );
		$out[ substr( $table, strlen( $prefix ) ) ] = $rows;
	}
	return $out;
}

/** A title on a side. */
function sf_pt_title( string $prefix, int $id ) {
	return sf_pt_value( "SELECT post_title FROM {$prefix}posts WHERE ID = $id" );
}

Sf_Test::run(
	'an untouched copy has nothing to bring over, whatever happens on the live site or by itself in the copy',
	static function () {
		$push = sf_pt_site();
		Sf_Test::same( array(), sf_pt_counts( $push, sf_pt_plan( $push ) ) );
		sf_pt_run( 'UPDATE ' . SF_LIVE . "posts SET post_title = 'Edited live', comment_count = 5 WHERE ID = 1" );
		sf_pt_run( 'INSERT INTO ' . SF_LIVE . "options (option_name, option_value) VALUES ('new_live', '1')" );
		sf_pt_run( 'INSERT INTO ' . SF_STAGE . "options (option_name, option_value) VALUES ('_transient_x', '1'), ('siteferry_y', '1')" );
		sf_pt_run( 'INSERT INTO ' . SF_STAGE . "comments (comment_post_ID, comment_author, comment_content) VALUES (1, 'test', 'test')" );
		sf_pt_run( 'INSERT INTO ' . SF_STAGE . "posts (post_title, post_type, post_content, post_excerpt, to_ping, pinged, post_content_filtered) VALUES ('Test order', 'shop_order', '', '', '', '', '')" );
		$order = (int) sf_pt_value( 'SELECT MAX(ID) FROM ' . SF_STAGE . 'posts' );
		Sf_Test::ok( $order > 10000, 'numbers are left free for the live site' );
		sf_pt_run( 'INSERT INTO ' . SF_STAGE . "postmeta (post_id, meta_key, meta_value) VALUES ($order, '_total', '9'), (1, '_edit_lock', '1:1')" );
		Sf_Test::same( array(), sf_pt_counts( $push, sf_pt_plan( $push ) ) );
	}
);

Sf_Test::run(
	'what changed in the copy arrives with the live addresses; new orders and comments of the live site stay; undoing is exact',
	static function () {
		$push = sf_pt_site();
		// In the copy.
		sf_pt_run( 'UPDATE ' . SF_STAGE . "posts SET post_title = 'Home 2', post_content = 'Now http://live.test/staging/new' WHERE ID = 1" );
		sf_pt_run( 'INSERT INTO ' . SF_STAGE . "posts (post_title, post_type, post_status, post_content, guid, post_excerpt, to_ping, pinged, post_content_filtered) VALUES ('Landing', 'page', 'publish', 'http://live.test/staging/landing', 'http://live.test/staging/?p=1', '', '', '', '')" );
		$new = (int) sf_pt_value( 'SELECT MAX(ID) FROM ' . SF_STAGE . 'posts' );
		sf_pt_run( 'INSERT INTO ' . SF_STAGE . "postmeta (post_id, meta_key, meta_value) VALUES ($new, 'color', 'blue')" );
		sf_pt_run( 'INSERT INTO ' . SF_STAGE . "term_relationships (object_id, term_taxonomy_id) VALUES ($new, 1)" );
		sf_pt_run( 'DELETE FROM ' . SF_STAGE . 'posts WHERE ID = 4' );
		sf_pt_run( 'DELETE FROM ' . SF_STAGE . 'postmeta WHERE post_id = 4' );
		sf_pt_run( 'UPDATE ' . SF_STAGE . "options SET option_value = 'roles 2' WHERE option_name = 'stg0f0f_user_roles'" );
		sf_pt_run( 'UPDATE ' . SF_STAGE . "options SET option_value = '" . serialize( array( 'logo' => 'http://live.test/staging/logo-2.png' ) ) . "' WHERE option_name = 'theme_mods'" );
		sf_pt_run( 'INSERT INTO ' . SF_STAGE . "options (option_name, option_value) VALUES ('plugin_new', 'on')" );
		sf_pt_run( 'INSERT INTO ' . SF_STAGE . "usermeta (user_id, meta_key, meta_value) VALUES (1, 'stg0f0f_capabilities', 'editor')" );
		sf_pt_run( 'UPDATE ' . SF_STAGE . "shapes SET size = 5 WHERE code = 'round'" );
		sf_pt_run( 'CREATE TABLE ' . SF_STAGE . 'plugin_new (id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, url VARCHAR(100))' );
		sf_pt_run( 'INSERT INTO ' . SF_STAGE . "plugin_new (url) VALUES ('http://live.test/staging/a')" );
		// On the live site meanwhile.
		sf_pt_run( 'INSERT INTO ' . SF_LIVE . "posts (post_title, post_type, post_status, post_content, post_excerpt, to_ping, pinged, post_content_filtered) VALUES ('Order 5', 'shop_order', 'wc-processing', '', '', '', '', '')" );
		sf_pt_run( 'INSERT INTO ' . SF_LIVE . "postmeta (post_id, meta_key, meta_value) VALUES (5, '_total', '99')" );
		sf_pt_run( 'INSERT INTO ' . SF_LIVE . "comments (comment_post_ID, comment_author, comment_content) VALUES (1, 'Ann', 'Nice')" );
		sf_pt_run( 'UPDATE ' . SF_LIVE . 'posts SET comment_count = 1 WHERE ID = 1' );
		sf_pt_run( 'UPDATE ' . SF_LIVE . "posts SET post_title = 'About us' WHERE ID = 2" );
		sf_pt_run( 'INSERT INTO ' . SF_LIVE . "options (option_name, option_value) VALUES ('live_new', '1')" );
		$before = sf_pt_dump( SF_LIVE );

		$plan = sf_pt_plan( $push );
		Sf_Test::same(
			array(
				'options'            => array( 1, 2, 0, 0 ),
				'plugin_new'         => array( 1, 0, 0, 0 ),
				'postmeta'           => array( 1, 0, 1, 0 ),
				'posts'              => array( 1, 1, 1, 0 ),
				'shapes'             => array( 0, 1, 0, 0 ),
				'term_relationships' => array( 1, 0, 0, 0 ),
				'usermeta'           => array( 1, 0, 0, 0 ),
			),
			sf_pt_counts( $push, $plan )
		);
		Sf_Test::same( $before, sf_pt_dump( SF_LIVE ), 'comparing changes nothing:' );
		$touched = $push->touched( $plan );
		Sf_Test::same( false, $touched['plugin_new'] );
		$push->keep( $touched, SF_OLD );
		$kept = sf_pt_dump( SF_OLD );
		foreach ( $kept as $suffix => $rows ) {
			Sf_Test::same( $before[ $suffix ], $rows, 'kept for undoing: ' . $suffix );
		}
		$push->apply( $plan, false );
		$push->remember();

		Sf_Test::same( 'Home 2', sf_pt_title( SF_LIVE, 1 ) );
		Sf_Test::same( 'Now http://live.test/new', sf_pt_value( 'SELECT post_content FROM ' . SF_LIVE . 'posts WHERE ID = 1' ) );
		Sf_Test::same( '1', (string) sf_pt_value( 'SELECT comment_count FROM ' . SF_LIVE . 'posts WHERE ID = 1' ), 'the live comment count stays:' );
		Sf_Test::same( 'About us', sf_pt_title( SF_LIVE, 2 ), 'an edit on the live site stays:' );
		Sf_Test::same( 'Order 5', sf_pt_title( SF_LIVE, 5 ), 'the new order stays:' );
		Sf_Test::same( '99', sf_pt_value( 'SELECT meta_value FROM ' . SF_LIVE . 'postmeta WHERE post_id = 5' ) );
		Sf_Test::same( '1', (string) sf_pt_value( 'SELECT COUNT(*) FROM ' . SF_LIVE . 'comments' ) );
		Sf_Test::same( null, sf_pt_title( SF_LIVE, 4 ), 'deleted in the copy:' );
		Sf_Test::same( 'http://live.test/landing|http://live.test/?p=1', sf_pt_value( "SELECT CONCAT(post_content, '|', guid) FROM " . SF_LIVE . "posts WHERE ID = $new" ) );
		Sf_Test::same( 'roles 2', sf_pt_value( 'SELECT option_value FROM ' . SF_LIVE . "options WHERE option_name = 'sfpt_user_roles'" ) );
		Sf_Test::same( serialize( array( 'logo' => 'http://live.test/logo-2.png' ) ), sf_pt_value( 'SELECT option_value FROM ' . SF_LIVE . "options WHERE option_name = 'theme_mods'" ) );
		Sf_Test::same( 'http://live.test', sf_pt_value( 'SELECT option_value FROM ' . SF_LIVE . "options WHERE option_name = 'home'" ) );
		Sf_Test::same( '1', sf_pt_value( 'SELECT option_value FROM ' . SF_LIVE . "options WHERE option_name = 'siteferry_x'" ) );
		Sf_Test::same( '1', sf_pt_value( 'SELECT option_value FROM ' . SF_LIVE . "options WHERE option_name = 'live_new'" ) );
		Sf_Test::same( 'sfpt_capabilities', sf_pt_value( 'SELECT meta_key FROM ' . SF_LIVE . 'usermeta' ) );
		Sf_Test::same( 'http://live.test/a', sf_pt_value( 'SELECT url FROM ' . SF_LIVE . 'plugin_new' ) );
		Sf_Test::same( '5', (string) sf_pt_value( 'SELECT size FROM ' . SF_LIVE . "shapes WHERE code = 'round'" ) );
		foreach ( sf_pt_dump( SF_LIVE ) as $suffix => $rows ) {
			Sf_Test::ok( false === strpos( implode( '', $rows ), 'staging' ) && false === strpos( implode( '', $rows ), 'stg0f0f' ), 'no trace of the copy in ' . $suffix );
		}

		// Again: nothing left. Then an edit on the live site is not undone by the next push.
		Sf_Test::same( array(), sf_pt_counts( $push, sf_pt_plan( $push ) ) );
		sf_pt_run( 'UPDATE ' . SF_LIVE . "posts SET post_title = 'Home live' WHERE ID = 1" );
		Sf_Test::same( array(), sf_pt_counts( $push, sf_pt_plan( $push ) ) );
		sf_pt_run( 'UPDATE ' . SF_LIVE . "posts SET post_title = 'Home 2' WHERE ID = 1" );
		sf_pt_run( 'UPDATE ' . SF_STAGE . "posts SET post_title = 'Home 3' WHERE ID = 1" );
		Sf_Test::same( array( 'posts' => array( 0, 1, 0, 0 ) ), sf_pt_counts( $push, sf_pt_plan( $push ) ), 'a second push has only the new change:' );
	}
);

Sf_Test::run(
	'the same page changed on both sides: the live one stays with its fields, or the copy\'s wins when chosen',
	static function () {
		foreach ( array( false, true ) as $copy_wins ) {
			$push = sf_pt_site();
			sf_pt_run( 'UPDATE ' . SF_STAGE . "posts SET post_title = 'Copy' WHERE ID IN (1, 2)" );
			sf_pt_run( 'UPDATE ' . SF_STAGE . "postmeta SET meta_value = 'copy' WHERE post_id IN (1, 2)" );
			sf_pt_run( 'INSERT INTO ' . SF_STAGE . "postmeta (post_id, meta_key, meta_value) VALUES (1, 'image', 'copy')" );
			sf_pt_run( 'UPDATE ' . SF_STAGE . "options SET option_value = 'Copy' WHERE option_name = 'tagline'" );
			sf_pt_run( 'DELETE FROM ' . SF_STAGE . 'posts WHERE ID = 3' );
			sf_pt_run( 'UPDATE ' . SF_LIVE . "posts SET post_title = 'Live' WHERE ID IN (1, 3)" );
			sf_pt_run( 'INSERT INTO ' . SF_LIVE . "postmeta (post_id, meta_key, meta_value) VALUES (1, 'image', 'live')" );
			sf_pt_run( 'UPDATE ' . SF_LIVE . "options SET option_value = 'Live' WHERE option_name = 'tagline'" );
			$plan = sf_pt_plan( $push, false );
			Sf_Test::same( array( 'options' => array( 0, 0, 0, 1 ), 'postmeta' => array( 0, 1, 0, 2 ), 'posts' => array( 0, 1, 0, 2 ) ), sf_pt_counts( $push, $plan ) );
			$names = array_column( $push->report( $plan ), null, 'table' );
			Sf_Test::same( 'Copy', $names['posts']['conflicts'][0]['name'] );
			$push->decide( $plan, $copy_wins );
			$push->apply( $plan, $copy_wins );
			Sf_Test::same( $copy_wins ? 'Copy' : 'Live', sf_pt_title( SF_LIVE, 1 ) );
			Sf_Test::same( 'Copy', sf_pt_title( SF_LIVE, 2 ) );
			Sf_Test::same( $copy_wins ? null : 'Live', sf_pt_title( SF_LIVE, 3 ) );
			Sf_Test::same( $copy_wins ? 'copy' : 'red', sf_pt_value( 'SELECT meta_value FROM ' . SF_LIVE . "postmeta WHERE post_id = 1 AND meta_key = 'color'" ) );
			Sf_Test::same( $copy_wins ? 'copy' : 'live', sf_pt_value( 'SELECT GROUP_CONCAT(meta_value) FROM ' . SF_LIVE . "postmeta WHERE post_id = 1 AND meta_key = 'image'" ), 'one image only:' );
			Sf_Test::same( $copy_wins ? 'Copy' : 'Live', sf_pt_value( 'SELECT option_value FROM ' . SF_LIVE . "options WHERE option_name = 'tagline'" ) );
		}
	}
);

Sf_Test::run(
	'a number used on both sides is noticed; rebuilt tables come over only while the live one is as it was',
	static function () {
		$push = sf_pt_site();
		foreach ( array( SF_STAGE => 'New here', SF_LIVE => 'New there' ) as $prefix => $title ) {
			sf_pt_run( "INSERT INTO {$prefix}posts (ID, post_title, post_type, post_content, post_excerpt, to_ping, pinged, post_content_filtered) VALUES (50, '$title', 'page', '', '', '', '', '')" );
		}
		sf_pt_plan( $push );
		Sf_Test::same( 1, $push->collisions() );
		sf_pt_plan( $push, true );
		Sf_Test::same( 1, $push->collisions(), 'whoever wins:' );

		foreach ( array( 'whole', 'stop' ) as $mode ) {
			$push = sf_pt_site();
			sf_pt_run( 'ALTER TABLE ' . SF_STAGE . 'shapes ADD color VARCHAR(10) NULL' );
			sf_pt_run( 'UPDATE ' . SF_STAGE . "shapes SET color = 'red'" );
			if ( 'stop' === $mode ) {
				sf_pt_run( 'INSERT INTO ' . SF_LIVE . "shapes VALUES ('oval', 1)" );
			}
			$plan = sf_pt_plan( $push );
			Sf_Test::same( $mode, $plan['shapes']['mode'] );
			$push->apply( $plan, false );
			Sf_Test::same( 'whole' === $mode ? '3' : '2', (string) count( $GLOBALS['wpdb']->get_col( 'SHOW COLUMNS FROM ' . SF_LIVE . 'shapes' ) ) );
			Sf_Test::same( 'whole' === $mode ? '2' : '3', (string) sf_pt_value( 'SELECT COUNT(*) FROM ' . SF_LIVE . 'shapes' ) );
		}
	}
);

$sf_pt_code = Sf_Test::finish( 'wp/test-push-tables' );
sf_pt_drop();
if ( 0 !== $sf_pt_code ) {
	exit( $sf_pt_code );
}
