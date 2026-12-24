<?php
/**
 * Changing the address, on a copy: this site's tables are copied to a throwaway prefix and WordPress
 * is pointed at the copy. The site's own tables are compared before and after.
 *
 *     powershell -File tests\wp-cli.ps1 siteferry-dst --skip-themes eval-file tests/wp/test-domain.php
 *
 * @package SiteFerry
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

use SiteFerry\Database\Raw_Query;
use SiteFerry\Domain\Domain;
use SiteFerry\Import\Import;
use SiteFerry\Import\Undo_Copy;
use SiteFerry\Jobs\Job;
use SiteFerry\Jobs\Job_Exception;
use SiteFerry\Jobs\Runner;
use SiteFerry\Jobs\Slice_Budget;
use SiteFerry\Reset\Reset;
use SiteFerry\Security\Storage;

if ( ! defined( 'ABSPATH' ) || ! class_exists( 'SiteFerry\Domain\Domain' ) || is_multisite() ) {
	echo "Run with wp eval-file on a single site where SiteFerry is active.\n";
	exit( 1 );
}
require dirname( __DIR__ ) . '/lib/class-sf-test.php';
if ( null !== Job::active( Storage::jobs_dir() ) || is_file( Storage::root() . '/' . SiteFerry\Checklist::MOVE_FILE ) ) {
	echo "Another SiteFerry job is active on this site, or it was moved lately (its record would be lost).\n";
	exit( 1 );
}

global $wpdb, $sf_live, $sf_clone, $sf_jobs, $sf_admin, $sf_home;
$sf_live  = $wpdb->prefix;
$sf_clone = 'sfq' . Storage::random_hex( 3 ) . '_';
$sf_jobs  = array();
$sf_admin = (int) get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0];
$sf_home  = untrailingslashit( get_option( 'home' ) );

/** Names of tables with a prefix. */
function sf_rt_tables( string $prefix ): array {
	global $wpdb;
	return Raw_Query::column( $wpdb, 'SHOW TABLES LIKE ' . Raw_Query::quote( $wpdb, addcslashes( $prefix, '_%\\' ) . '%' ) );
}

/** Checksums of tables, without the options (WP-Cron and transients change those by themselves). */
function sf_rt_sums( string $prefix ): array {
	global $wpdb;
	$out = array();
	foreach ( sf_rt_tables( $prefix ) as $table ) {
		$suffix = substr( $table, strlen( $prefix ) );
		if ( 'options' !== $suffix ) {
			$out[ $suffix ] = Raw_Query::rows( $wpdb, "CHECKSUM TABLE `$table`" )[0][1];
		}
	}
	ksort( $out );
	return $out;
}

/** One value from the copy. */
function sf_rt_one( string $sql ) {
	global $wpdb;
	return Raw_Query::column( $wpdb, $sql )[0] ?? null;
}

/** Expects a refusal. */
function sf_rt_refused( callable $callback ): void {
	try {
		$callback();
	} catch ( Job_Exception $e ) {
		return;
	}
	throw new RuntimeException( 'It was not refused.' );
}

/** Drops the copy's tables. */
function sf_rt_drop( string $prefix ): void {
	global $wpdb;
	if ( ! preg_match( '/^sfq[a-f0-9]{6}_$/', $prefix ) ) {
		throw new RuntimeException( 'Refusing to drop ' . $prefix );
	}
	foreach ( sf_rt_tables( $prefix ) as $table ) {
		$wpdb->query( "DROP TABLE `$table`" );
	}
}

/** A fresh copy of WordPress's tables with content that holds the address in several forms. */
function sf_dm_clone(): void {
	global $wpdb, $sf_live, $sf_clone, $sf_admin, $sf_home;
	sf_rt_drop( $sf_clone );
	$wpdb->set_prefix( $sf_live );
	foreach ( Reset::CORE as $suffix ) {
		$wpdb->query( "CREATE TABLE `$sf_clone$suffix` LIKE `$sf_live$suffix`" );
		$wpdb->query( "INSERT INTO `$sf_clone$suffix` SELECT * FROM `$sf_live$suffix`" );
	}
	$wpdb->query( "UPDATE `{$sf_clone}options` SET option_name = '{$sf_clone}user_roles' WHERE option_name = '{$sf_live}user_roles'" );
	$wpdb->query( "UPDATE `{$sf_clone}usermeta` SET meta_key = REPLACE( meta_key, '$sf_live', '$sf_clone' ) WHERE meta_key IN ( '{$sf_live}capabilities', '{$sf_live}user_level' )" );
	$wpdb->query( "CREATE TABLE `{$sf_clone}shop_links` ( id INT PRIMARY KEY, url TEXT )" );
	$wpdb->query( "INSERT INTO `{$sf_clone}shop_links` VALUES ( 1, '$sf_home/shop' ), ( 2, 'none' )" );
	$wpdb->query( "CREATE TABLE `{$sf_clone}shop_other` ( id INT PRIMARY KEY, url TEXT )" );
	$wpdb->set_prefix( $sf_clone );
	wp_cache_flush();
	$GLOBALS['wp_roles'] = new WP_Roles();
	wp_set_current_user( 0 );
	wp_set_current_user( $sf_admin );
	$post = wp_insert_post( array( 'post_title' => 'Address test', 'post_status' => 'publish', 'post_content' => "See $sf_home/a and //" . wp_parse_url( $sf_home, PHP_URL_HOST ) . ':' . wp_parse_url( $sf_home, PHP_URL_PORT ) . '/b' ) );
	update_post_meta( $post, 'box', wp_slash( array( 'link' => $sf_home . '/c', 'json' => wp_json_encode( $sf_home . '/d' ) ) ) );
	$GLOBALS['sf_post'] = $post;
}

/** Runs a change in short slices. */
function sf_dm_run( string $url ): Job {
	global $sf_jobs;
	list( $job ) = Domain::start( $url, true );
	$sf_jobs[]   = $job;
	for ( $i = 0; $i < 2000 && ! $job->finished(); $i++ ) {
		Runner::run_slice( $job, new Slice_Budget( 0 ) );
	}
	return $job;
}

/** Removes everything made here; also when PHP stops the script. */
function sf_dm_clean(): void {
	global $wpdb, $sf_live, $sf_clone, $sf_jobs;
	if ( '' === $sf_clone ) {
		return;
	}
	foreach ( $sf_jobs as $job ) {
		SiteFerry\Import\Database_Step::drop_prefixed( $wpdb, (string) $job->option( 'temp_prefix' ) );
		SiteFerry\Import\Database_Step::drop_prefixed( $wpdb, (string) $job->option( 'old_prefix' ) );
		$job->unlock();
		SiteFerry\Archive\Io::remove_tree( $job->dir() );
	}
	SiteFerry\Checklist::forget_move();
	sf_rt_drop( $sf_clone );
	$sf_clone = '';
	$wpdb->set_prefix( $sf_live );
	wp_cache_flush();
	$GLOBALS['wp_roles'] = new WP_Roles();
}
register_shutdown_function( 'sf_dm_clean' );

echo 'Change of address tests on a copy of ' . home_url() . "\n";
$sf_before = sf_rt_sums( $sf_live );

try {
	Sf_Test::run(
		'What may be typed: a scheme is added, only the domain can change',
		static function () {
			Sf_Test::same( 'https://new.example', Domain::normalize( ' New.Example/ ', 'https://old.example' ) );
			Sf_Test::same( 'http://new.example:81/blog', Domain::normalize( 'http://new.example:81', 'https://old.example/blog' ) );
			Sf_Test::same( 'https://old.example', Domain::normalize( 'https://old.example', 'http://old.example' ) );
			foreach ( array( '', 'https://', 'ftp://x.example', 'https://a b', 'https://u:p@x.example', 'https://x.example/?a=1', 'https://x.example/other', 'https://old.example', 'javascript:alert(1)', 'https://-x.example' ) as $bad ) {
				sf_rt_refused(
					static function () use ( $bad ) {
						Domain::normalize( $bad, 'https://old.example' );
					}
				);
			}
		}
	);

	Sf_Test::run(
		'A new address that starts with the old one is not changed twice',
		static function () {
			$pairs    = Domain::pairs( array( 'home' => 'http://shop.example' ), array( 'home' => 'http://shop.example.au' ) );
			$replacer = new SiteFerry\Database\Replacer( $pairs );
			$text     = serialize( array( 'http://shop.example/a', 'http:\\/\\/shop.example\\/b', '//shop.example/c' ) );
			$once     = $replacer->replace( $text );
			Sf_Test::same( array( 'http://shop.example.au/a', 'http:\\/\\/shop.example.au\\/b', '//shop.example.au/c' ), unserialize( $once ) );
			Sf_Test::same( $once, $replacer->replace( $once ) );
		}
	);

	Sf_Test::run(
		'The address is asked whether it leads here',
		static function () use ( $sf_home ) {
			Sf_Test::same( '', Domain::reach( $sf_home ), 'this site\'s own address:' );
			Sf_Test::ok( '' !== Domain::reach( 'http://127.0.0.1:9' ), 'nothing there' );
			Sf_Test::ok( ! Domain::proves( '' ) && ! Domain::proves( 'x' ), 'no secret, no proof' );
			sf_dm_clone();
			Sf_Test::ok( '' !== Domain::reach( $sf_home ), 'another database behind that address' );
			sf_rt_refused(
				static function () {
					Domain::start( 'http://127.0.0.1:9', false );
				}
			);
		}
	);

	Sf_Test::run(
		'The address changes everywhere, GUIDs stay; undo brings every table back',
		static function () use ( $sf_home ) {
			global $sf_clone;
			sf_dm_clone();
			$sums = sf_rt_sums( $sf_clone );
			$guid = get_post( $GLOBALS['sf_post'] )->guid;
			$new  = 'https://new.example';
			$view = Domain::preview( 'new.example' );
			Sf_Test::ok( $view['rows'] >= 5 && $view['tables'] >= 5 && ! $view['reaches'] && $view['whole'], (string) wp_json_encode( $view ) );
			$job = sf_dm_run( $new );
			Sf_Test::same( null, $job->error() );
			$post = get_post( $GLOBALS['sf_post'] );
			Sf_Test::same( array( $new, $new, "See $new/a and //new.example/b", $guid ), array( get_option( 'home' ), get_option( 'siteurl' ), $post->post_content, $post->guid ) );
			Sf_Test::same( array( 'link' => "$new/c", 'json' => wp_json_encode( "$new/d" ) ), get_post_meta( $post->ID, 'box', true ) );
			Sf_Test::same( "$new/shop", sf_rt_one( "SELECT url FROM {$sf_clone}shop_links WHERE id = 1" ) );
			Sf_Test::ok( ! in_array( $job->option( 'old_prefix' ) . 'shop_other', sf_rt_tables( (string) $job->option( 'old_prefix' ) ), true ), 'a table without the address is not copied' );
			Sf_Test::same( array( 'domain', $sf_home, $new ), array_values( array_intersect_key( Import::undo_point(), array_flip( array( 'kind', 'from', 'to' ) ) ) ) );
			Sf_Test::same( $sf_home, SiteFerry\Checklist::last_move()['from']['home'] );
			Sf_Test::same( array(), Undo_Copy::undo()['left'] );
			Sf_Test::same( $sums, sf_rt_sums( $sf_clone ), 'every table as before:' );
			Sf_Test::same( array( $sf_home, null, null ), array( get_option( 'home' ), Import::undo_point(), SiteFerry\Checklist::last_move() ) );
		}
	);

	Sf_Test::run(
		'Cancelled between the tables, or failed at the end: the old address is back, nothing is left',
		static function () use ( $sf_home ) {
			global $sf_clone, $sf_jobs;
			sf_dm_clone();
			$sums        = sf_rt_sums( $sf_clone );
			list( $job ) = Domain::start( 'new.example', true );
			$sf_jobs[]   = $job;
			while ( 1 > ( $job->state( 'replace' )['index'] ?? 0 ) ) {
				Runner::run_slice( $job, new Slice_Budget( 0 ) );
			}
			Runner::cancel( $job );
			Sf_Test::same( $sums, sf_rt_sums( $sf_clone ), 'after cancelling:' );
			Sf_Test::same( array(), array_merge( sf_rt_tables( (string) $job->option( 'temp_prefix' ) ), sf_rt_tables( (string) $job->option( 'old_prefix' ) ) ) );
			define( 'SITEFERRY_TEST_FAIL_AFTER_SWAP', true );
			$job = sf_dm_run( 'new.example' );
			Sf_Test::ok( false !== strpos( (string) $job->error(), 'Simulated' ), (string) $job->error() );
			Sf_Test::same( $sums, sf_rt_sums( $sf_clone ), 'after a failure:' );
			Sf_Test::same( $sf_home, get_option( 'home' ) );
			Sf_Test::same( array(), array_merge( sf_rt_tables( (string) $job->option( 'temp_prefix' ) ), sf_rt_tables( (string) $job->option( 'old_prefix' ) ) ) );
			Sf_Test::ok( ! file_exists( ABSPATH . '.maintenance' ), 'not in maintenance mode' );
		}
	);
} finally {
	sf_dm_clean();
}

Sf_Test::run(
	'The site itself was not touched',
	static function () use ( $sf_before, $sf_live ) {
		Sf_Test::same( $sf_before, sf_rt_sums( $sf_live ) );
	}
);
exit( Sf_Test::finish( 'wp/test-domain' ) );
