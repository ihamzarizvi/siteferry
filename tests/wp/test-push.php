<?php
/**
 * Staging copy to live, end to end. Run by tests/wp-push-check.ps1 on a throwaway WordPress
 * (it refuses any other site).
 *
 * @package SiteFerry
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

require_once dirname( __DIR__ ) . '/lib/class-sf-test.php';

use SiteFerry\Import\Undo_Copy;
use SiteFerry\Jobs\Job;
use SiteFerry\Jobs\Runner;
use SiteFerry\Jobs\Slice_Budget;
use SiteFerry\Staging\Push;
use SiteFerry\Staging\Staging;

global $wpdb;
if ( 'sfbox_' !== $wpdb->prefix || 'http://box.test' !== get_option( 'home' ) ) {
	echo "This test runs only on the throwaway site of tests/wp-push-check.ps1.\n";
	exit( 1 );
}
echo "Staging copy to live\n";
add_filter( 'pre_http_request', static function () { return new WP_Error( 'off', 'No requests in this test.' ); } ); // phpcs:ignore

/** Runs a job to its end in short slices. */
function sf_push_run( array $started ): Job {
	$job = $started[0];
	for ( $i = 0; $i < 2000 && ! $job->finished(); $i++ ) {
		Runner::run_slice( $job, new Slice_Budget( 0.5 ) );
	}
	wp_cache_flush();
	return $job;
}

/** A finished job, or its error. */
function sf_push_done( array $started ): Job {
	$job = sf_push_run( $started );
	Sf_Test::same( Job::STATUS_DONE, $job->status(), (string) $job->error() );
	return $job;
}

/** Files (hashes) and tables of the live site, without SiteFerry's own and what changes by itself. */
function sf_push_state(): array {
	global $wpdb;
	$out  = array();
	$root = WP_CONTENT_DIR;
	foreach ( array( 'plugins', 'themes', 'uploads' ) as $folder ) {
		foreach ( (array) scandir( $root . '/' . $folder ) as $name ) {
			if ( '.' === $name || '..' === $name || 0 === strpos( $name, 'siteferry' ) ) {
				continue;
			}
			foreach ( \SiteFerry\Staging\Push_Files::files( $root, $folder . '/' . $name ) as $path => $facts ) {
				$out[ $path ] = md5_file( $root . '/' . $path );
			}
		}
	}
	foreach ( $wpdb->get_col( "SHOW TABLES LIKE 'sfbox\\_%'" ) as $table ) {
		$where = 'sfbox_options' === $table ? " WHERE option_name NOT LIKE 'siteferry%' AND option_name NOT LIKE '%transient%' AND option_name NOT IN ('cron', 'rewrite_rules')" : '';
		$rows  = array_map( 'json_encode', $wpdb->get_results( "SELECT * FROM `$table`$where", ARRAY_N ) ); // phpcs:ignore
		sort( $rows );
		$out[ $table ] = $rows;
	}
	ksort( $out );
	return $out;
}

/** Writes a file. */
function sf_push_file( string $path, string $text ): void {
	is_dir( dirname( $path ) ) || mkdir( dirname( $path ), 0755, true );
	file_put_contents( $path, $text );
}

$sf_live  = str_replace( '\\', '/', WP_CONTENT_DIR );
$sf_copy  = str_replace( '\\', '/', ABSPATH ) . 'staging/wp-content';
$sf_page  = wp_insert_post( array( 'post_title' => 'Offer', 'post_type' => 'page', 'post_status' => 'publish', 'post_content' => 'See http://box.test/shop' ) );
$sf_other = wp_insert_post( array( 'post_title' => 'Both', 'post_type' => 'page', 'post_status' => 'publish' ) );
foreach ( array( 'good', 'both', 'old' ) as $sf_name ) {
	sf_push_file( "$sf_live/plugins/$sf_name/$sf_name.php", "<?php // $sf_name 1\n" );
	sf_push_file( "$sf_live/plugins/$sf_name/lib/a.php", "<?php // a\n" );
}
sf_push_file( "$sf_live/uploads/2026/12/photo.jpg", 'photo' );
sf_push_file( "$sf_live/cache/x.css", 'x' );
$sf_stage = '';
$sf_after = array();
$sf_before = array();

Sf_Test::run(
	'a new copy can be compared at once: no changes',
	static function () use ( &$sf_stage, $sf_copy ) {
		sf_push_done( Staging::start( 'staging', false ) );
		Sf_Test::same( '', Push::blocker( Staging::record() ) );
		$sf_stage = Staging::record()['prefix'];
		Sf_Test::ok( is_file( "$sf_copy/plugins/good/good.php" ), 'the copy has its files' );
		Sf_Test::same( true, sf_push_done( Push::start_compare() )->result()['push']['empty'] );
		$job = sf_push_run( Push::start( true, true, false ) );
		Sf_Test::same( Job::STATUS_FAILED, $job->status() );
		Sf_Test::ok( false !== strpos( (string) $job->error(), 'no changes' ), (string) $job->error() );
	}
);

Sf_Test::run(
	'changes on both sides are found: pages, settings, plugins, uploads',
	static function () use ( &$sf_stage, &$sf_before, $sf_copy, $sf_live, $sf_page, $sf_other ) {
		global $wpdb;
		// In the copy, as its WordPress would write it.
		$live = $wpdb->set_prefix( $sf_stage );
		wp_cache_flush();
		wp_update_post( array( 'ID' => $sf_page, 'post_title' => 'Offer 2', 'post_content' => 'See http://box.test/staging/shop' ) );
		wp_update_post( array( 'ID' => $sf_other, 'post_title' => 'Both copy' ) );
		$new = wp_insert_post( array( 'post_title' => 'News', 'post_status' => 'publish', 'post_content' => '<img src="http://box.test/staging/wp-content/uploads/2026/12/new.jpg">' ) );
		Sf_Test::ok( $new > 10000, 'new numbers start higher: ' . $new );
		update_option( 'blogname', 'Box 2' );
		update_option( 'active_plugins', array( 'fresh/fresh.php' ) ); // SiteFerry switched off there.
		$wpdb->set_prefix( $live );
		wp_cache_flush();
		sf_push_file( "$sf_copy/plugins/good/good.php", "<?php // good 2, longer\n" );
		unlink( "$sf_copy/plugins/good/lib/a.php" );
		sf_push_file( "$sf_copy/plugins/both/both.php", "<?php // both, copy\n" );
		sf_push_file( "$sf_copy/plugins/fresh/fresh.php", "<?php // fresh\n" );
		foreach ( array( 'lib/a.php', 'lib', 'old.php', '' ) as $gone ) {
			is_dir( "$sf_copy/plugins/old/$gone" ) ? rmdir( "$sf_copy/plugins/old/$gone" ) : unlink( "$sf_copy/plugins/old/$gone" );
		}
		sf_push_file( "$sf_copy/uploads/2026/12/new.jpg", 'new' );
		sf_push_file( "$sf_copy/uploads/made/page.css", 'url(http://box.test/staging/a.png)' );
		// On the live site meanwhile.
		wp_insert_comment( array( 'comment_post_ID' => $sf_page, 'comment_content' => 'Hi', 'comment_approved' => 1 ) );
		wp_update_comment_count_now( $sf_page );
		wp_insert_post( array( 'post_title' => 'Order', 'post_type' => 'shop_order', 'post_status' => 'publish' ) );
		wp_update_post( array( 'ID' => $sf_other, 'post_title' => 'Both live' ) );
		sf_push_file( "$sf_live/plugins/both/both.php", "<?php // both, live version\n" );
		sf_push_file( "$sf_live/uploads/2026/12/live.jpg", 'live' );
		$sf_before = sf_push_state();

		$found = sf_push_done( Push::start_compare() )->result()['push'];
		$files = array();
		foreach ( $found['files'] as $file ) {
			$files[ $file['item'] ] = $file['kind'] . ( $file['conflict'] ? '!' : '' );
		}
		Sf_Test::same(
			array(
				'plugins/both'            => 'changed!',
				'plugins/fresh'           => 'added',
				'plugins/good'            => 'changed',
				'plugins/old'             => 'deleted',
				'uploads/2026/12/new.jpg' => 'added',
				'uploads/made/page.css'   => 'added',
			),
			$files
		);
		$tables = array_column( $found['tables'], null, 'table' );
		Sf_Test::same( array( 1, 1, 0 ), $tables['posts']['apply'] );
		Sf_Test::same( 'Both copy', $tables['posts']['conflicts'][0]['name'] );
		Sf_Test::same( array(), $found['stop'] );
		Sf_Test::same( $sf_before, sf_push_state(), 'comparing changes nothing:' );
	}
);

Sf_Test::run(
	'a push arrives; what is new on the live site stays; SiteFerry stays on',
	static function () use ( &$sf_after, $sf_live, $sf_page, $sf_other ) {
		global $wpdb;
		$job = sf_push_done( Push::start( true, true, false ) );
		Sf_Test::same( 5, $job->result()['pushed']['files'] );
		Sf_Test::ok( '' !== $job->result()['safety']['name'], 'a backup was made' );
		$page = get_post( $sf_page );
		Sf_Test::same( array( 'Offer 2', 'See http://box.test/shop', '1' ), array( $page->post_title, $page->post_content, (string) $page->comment_count ) );
		Sf_Test::same( 'Both live', get_post( $sf_other )->post_title );
		$news = get_posts( array( 'title' => 'News' ) );
		Sf_Test::ok( 1 === count( $news ) && false !== strpos( $news[0]->post_content, 'http://box.test/wp-content/uploads/2026/12/new.jpg' ), 'the new post, with the live address' );
		Sf_Test::same( '1', (string) $wpdb->get_var( "SELECT COUNT(*) FROM sfbox_posts WHERE post_type = 'shop_order'" ) );
		Sf_Test::same( 'Box 2', get_option( 'blogname' ) );
		$active = get_option( 'active_plugins' );
		sort( $active );
		Sf_Test::same( array( 'fresh/fresh.php', 'siteferry/siteferry.php' ), $active );
		$counted = (string) $wpdb->get_var( "SELECT t.count FROM sfbox_term_taxonomy t JOIN sfbox_term_relationships r ON r.term_taxonomy_id = t.term_taxonomy_id WHERE r.object_id = {$news[0]->ID}" );
		Sf_Test::same( '2', $counted, 'the category counts Hello world and News:' );
		Sf_Test::same( "<?php // good 2, longer\n", file_get_contents( "$sf_live/plugins/good/good.php" ) );
		Sf_Test::ok( ! file_exists( "$sf_live/plugins/good/lib/a.php" ) && ! file_exists( "$sf_live/plugins/old" ), 'what the copy deleted is gone' );
		Sf_Test::same( "<?php // both, live version\n", file_get_contents( "$sf_live/plugins/both/both.php" ) );
		Sf_Test::same( 'url(http://box.test/a.png)', file_get_contents( "$sf_live/uploads/made/page.css" ) );
		Sf_Test::ok( is_file( "$sf_live/uploads/2026/12/live.jpg" ) && ! file_exists( ABSPATH . '.maintenance' ), 'live upload kept, site open' );
		$sf_after = sf_push_state();
		$again    = sf_push_done( Push::start_compare() )->result()['push'];
		Sf_Test::same( array( 'plugins/both' ), array_column( $again['files'], 'item' ), 'only the conflict is left:' );
	}
);

Sf_Test::run(
	'undo puts everything back exactly; the push can be made again',
	static function () use ( &$sf_before, &$sf_after ) {
		Sf_Test::same( array(), Undo_Copy::undo()['left'] );
		wp_cache_flush();
		foreach ( array( 'before' => $sf_before ) as $was ) {
			foreach ( $was + sf_push_state() as $key => $value ) {
				Sf_Test::same( $was[ $key ] ?? null, sf_push_state()[ $key ] ?? null, (string) $key );
			}
		}
		$job = sf_push_done( Push::start( true, true, false ) );
		Sf_Test::same( 5, $job->result()['pushed']['files'] );
		Sf_Test::same( 'Box 2', get_option( 'blogname' ) );
		Undo_Copy::undo();
		wp_cache_flush();
	}
);

Sf_Test::run(
	'a failure right after writing leaves the live site exactly as it was',
	static function () use ( &$sf_before ) {
		define( 'SITEFERRY_TEST_FAIL_AFTER_SWAP', true );
		$job = sf_push_run( Push::start( true, true, true ) );
		Sf_Test::same( Job::STATUS_FAILED, $job->status() );
		Sf_Test::ok( empty( $job->result()['rollback_errors'] ), wp_json_encode( $job->result()['rollback_errors'] ?? '' ) );
		$now = sf_push_state();
		foreach ( $sf_before + $now as $key => $value ) {
			Sf_Test::same( $sf_before[ $key ] ?? null, $now[ $key ] ?? null, (string) $key );
		}
		Sf_Test::ok( ! file_exists( ABSPATH . '.maintenance' ), 'the site is open' );
		global $wpdb;
		Sf_Test::same( array(), $wpdb->get_col( "SHOW TABLES LIKE '" . $wpdb->esc_like( Staging::record()['prefix'] . 'sfrows' ) . "%'" ) );
	}
);

Sf_Test::run(
	'deleting the copy leaves nothing of it',
	static function () use ( &$sf_stage ) {
		global $wpdb;
		$id = Staging::record()['id'];
		sf_push_done( Staging::start_delete() );
		Undo_Copy::work( 30 ); // What WP-Cron does after an undo.
		Sf_Test::same( array(), $wpdb->get_col( "SHOW TABLES LIKE 'sft%'" ), 'tables of undone pushes are gone:' );
		Sf_Test::same( array(), $wpdb->get_col( "SHOW TABLES LIKE '" . $wpdb->esc_like( $sf_stage ) . "%'" ) );
		Sf_Test::ok( ! is_dir( ABSPATH . 'staging' ) && ! is_file( Push::list_file( $id ) ) && false === get_option( Push::OPTION ), 'folder, list and facts are gone' );
	}
);

exit( Sf_Test::finish( 'wp/test-push' ) );
