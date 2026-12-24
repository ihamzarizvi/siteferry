<?php
/**
 * Resetting a site, on a copy: this site's tables are copied to a throwaway prefix, WordPress is
 * pointed at the copy ($wpdb->set_prefix) and folders in SiteFerry's job folder stand in for
 * plugins, themes and uploads. The site's own tables are compared before and after.
 *
 *     powershell -File tests\wp-cli.ps1 siteferry-dst --skip-themes eval-file tests/wp/test-reset.php
 *
 * The site is in maintenance mode for moments. Everything made here is removed at the end.
 *
 * @package SiteFerry
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

use SiteFerry\Archive\Io;
use SiteFerry\Database\Raw_Query;
use SiteFerry\Import\Import;
use SiteFerry\Import\Undo_Copy;
use SiteFerry\Jobs\Job;
use SiteFerry\Jobs\Job_Exception;
use SiteFerry\Jobs\Runner;
use SiteFerry\Jobs\Slice_Budget;
use SiteFerry\Reset\Reset;
use SiteFerry\Security\Storage;

if ( ! defined( 'ABSPATH' ) || ! class_exists( 'SiteFerry\Reset\Reset' ) || is_multisite() ) {
	echo "Run with wp eval-file on a single site where SiteFerry is active.\n";
	exit( 1 );
}
require dirname( __DIR__ ) . '/lib/class-sf-test.php';
if ( null !== Job::active( Storage::jobs_dir() ) ) {
	echo "Another SiteFerry job is active on this site; finish or cancel it first.\n";
	exit( 1 );
}

global $wpdb, $sf_live, $sf_clone, $sf_work, $sf_jobs, $sf_made, $sf_admin, $sf_post;
$sf_live  = $wpdb->prefix;
$sf_clone = 'sfq' . Storage::random_hex( 3 ) . '_';
$sf_work  = str_replace( '\\', '/', Storage::jobs_dir() ) . '/reset-test-' . Storage::random_hex( 3 );
$sf_jobs  = array();
$sf_made  = array();
$sf_admin = (int) get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0];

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

/** Makes the copy again from the live tables. */
function sf_rt_clone(): void {
	global $wpdb, $sf_live, $sf_clone, $sf_admin;
	sf_rt_drop( $sf_clone );
	$wpdb->set_prefix( $sf_live );
	foreach ( Reset::CORE as $suffix ) {
		$wpdb->query( "CREATE TABLE `$sf_clone$suffix` LIKE `$sf_live$suffix`" );
		$wpdb->query( "INSERT INTO `$sf_clone$suffix` SELECT * FROM `$sf_live$suffix`" );
	}
	$wpdb->query( "UPDATE `{$sf_clone}options` SET option_name = '{$sf_clone}user_roles' WHERE option_name = '{$sf_live}user_roles'" );
	$wpdb->query( "DELETE FROM `{$sf_clone}options` WHERE option_name = 'siteferry_undo'" );
	$wpdb->query( "UPDATE `{$sf_clone}usermeta` SET meta_key = REPLACE( meta_key, '$sf_live', '$sf_clone' ) WHERE meta_key IN ( '{$sf_live}capabilities', '{$sf_live}user_level' )" );
	// Plugins' tables, one of them of another WordPress in the same database.
	$wpdb->query( "CREATE TABLE `{$sf_clone}shop_orders` ( id INT PRIMARY KEY, name VARCHAR(20) )" );
	$wpdb->query( "INSERT INTO `{$sf_clone}shop_orders` VALUES ( 1, 'one' ), ( 2, 'two' )" );
	foreach ( array( 'options', 'posts', 'postmeta', 'extra' ) as $suffix ) {
		$wpdb->query( "CREATE TABLE `{$sf_clone}two_$suffix` ( id INT PRIMARY KEY )" );
	}
	$wpdb->set_prefix( $sf_clone );
	wp_cache_flush();
	$GLOBALS['wp_roles'] = new WP_Roles();
	wp_set_current_user( 0 );
	wp_set_current_user( $sf_admin );

	// Content: a comment, an order note, media in a year folder and beside it, a second user.
	$post = wp_insert_post( array( 'post_title' => 'Reset test', 'post_status' => 'publish' ) );
	wp_insert_comment( array( 'comment_post_ID' => $post, 'comment_content' => 'Hi', 'comment_approved' => 1, 'comment_type' => 'comment' ) );
	wp_insert_comment( array( 'comment_post_ID' => $post, 'comment_content' => 'Paid', 'comment_approved' => 1, 'comment_type' => 'order_note' ) );
	$media = wp_insert_post( array( 'post_title' => 'Logo', 'post_type' => 'attachment', 'post_status' => 'inherit' ) );
	update_post_meta( $media, '_wp_attached_file', 'logo.png' );
	update_post_meta( $media, '_wp_attachment_metadata', array( 'sizes' => array( 'thumbnail' => array( 'file' => 'logo-150x150.png' ) ) ) );
	update_post_meta( $post, '_thumbnail_id', $media );
	update_post_meta( $post, 'keep_me', 'yes' );
	set_transient( 'reset_test', 'x', 3600 );
	update_option( 'siteferry_reset_probe', 'mine' );
	update_option( 'some_plugin_setting', 'gone' );
	$GLOBALS['sf_post'] = $post;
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

/** Stand-in folders; returns the site's facts with them. */
function sf_rt_site(): array {
	global $sf_work;
	Io::remove_tree( $sf_work );
	foreach ( array( 'plugins', 'themes', 'uploads/2024/05', 'uploads/shop_files', 'uploads/siteferry-0123456789abcdef' ) as $dir ) {
		wp_mkdir_p( "$sf_work/$dir" );
	}
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
	foreach ( array_keys( get_plugins() ) as $file ) {
		$top = explode( '/', $file )[0];
		if ( false === strpos( $file, '/' ) ) {
			file_put_contents( "$sf_work/plugins/$top", 'x' );
		} else {
			wp_mkdir_p( "$sf_work/plugins/$top" );
			file_put_contents( "$sf_work/plugins/$top/a.php", 'x' );
		}
	}
	foreach ( array_keys( wp_get_themes() ) as $theme ) {
		wp_mkdir_p( "$sf_work/themes/$theme" );
	}
	foreach ( array( '2024/05/a.jpg', 'logo.png', 'logo-150x150.png', 'other.txt', 'shop_files/file.zip', 'siteferry-0123456789abcdef/backup.tar' ) as $file ) {
		file_put_contents( "$sf_work/uploads/$file", $file );
	}
	return array(
		'plugins_dir'    => "$sf_work/plugins",
		'themes_dir'     => "$sf_work/themes",
		'uploads_dir'    => "$sf_work/uploads",
		'wp_content_dir' => $sf_work,
	) + SiteFerry\Export\Site_Info::collect();
}

/** All files under the stand-in folders. */
function sf_rt_files(): array {
	global $sf_work;
	$out = array();
	foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $sf_work, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::SELF_FIRST ) as $item ) {
		$out[] = str_replace( '\\', '/', substr( $item->getPathname(), strlen( $sf_work ) + 1 ) );
	}
	sort( $out );
	return $out;
}

/** Runs a reset without the backup (that has its own test). */
function sf_rt_run( string $mode, array $parts, array $tables ): Job {
	global $sf_jobs, $sf_admin;
	$tag         = Storage::random_hex( 3 );
	list( $job ) = Job::create(
		Storage::jobs_dir(),
		'reset',
		array( 'reset.apply' ),
		array(
			'mode'        => $mode,
			'parts'       => $parts,
			'tables'      => $tables,
			'user'        => $sf_admin,
			'site'        => sf_rt_site(),
			'temp_prefix' => 'sft' . $tag . '_',
			'old_prefix'  => 'sfo' . $tag . '_',
			'own_plugin'  => SiteFerry\Plugin::basename(),
			'own_folder'  => SiteFerry\Plugin::folder(),
		)
	);
	$sf_jobs[]   = $job;
	for ( $i = 0; $i < 3 && ! $job->finished(); $i++ ) {
		Runner::run_slice( $job, new Slice_Budget( 60.0 ) ); // A full wipe takes two.
	}
	return $job;
}

/** Removes everything made here; also when PHP stops the script (time limit). */
function sf_rt_clean(): void {
	global $wpdb, $sf_live, $sf_clone, $sf_work, $sf_jobs, $sf_made;
	if ( '' === $sf_clone ) {
		return;
	}
	set_time_limit( 120 );
	foreach ( $sf_jobs as $job ) {
		foreach ( array( 'temp_prefix', 'old_prefix' ) as $key ) {
			if ( '' !== (string) $job->option( $key, '' ) ) {
				SiteFerry\Import\Database_Step::drop_prefixed( $wpdb, (string) $job->option( $key ) );
			}
		}
		$job->unlock();
		Io::remove_tree( $job->dir() );
	}
	foreach ( $sf_made as $name ) {
		wp_delete_file( Storage::backups_dir() . '/' . $name );
	}
	Io::remove_tree( $sf_work );
	sf_rt_drop( $sf_clone );
	$sf_clone = '';
	$wpdb->set_prefix( $sf_live );
	wp_cache_flush();
	$GLOBALS['wp_roles'] = new WP_Roles();
}
register_shutdown_function( 'sf_rt_clean' );

// The backup in these tests holds the database only: this is about the reset.
add_filter(
	'siteferry_export_exclusions',
	static function () {
		return array_values( array_diff( scandir( WP_CONTENT_DIR ), array( '.', '..' ) ) );
	}
);

echo 'Reset tests on a copy of ' . home_url() . "\n";
$sf_before = sf_rt_sums( $sf_live );

try {
	Sf_Test::run(
		'Plugin tables: not WordPress\'s own, not those of another WordPress in the same database',
		static function () {
			$have = array( 'wp_posts', 'wp_options', 'wp_shop_orders', 'wp_2_posts', 'wp_2_options', 'wp_2_postmeta', 'wp_2_x', 'wp_foo_options', 'other' );
			Sf_Test::same( array( 'wp_shop_orders', 'wp_foo_options' ), Reset::plugin_tables( $have, 'wp_' ) );
			Sf_Test::ok( Reset::matches( ' tom &amp;  JERRY ', 'Tom & Jerry' ), 'case, spaces and entities' );
			Sf_Test::ok( ! Reset::matches( '', '' ), 'an empty name never matches' );
			Sf_Test::same( array( 'a/b.jpg', 'a/b-1.jpg' ), SiteFerry\Reset\Reset_Step::attachment_files( 'a/b.jpg', serialize( array( 'sizes' => array( array( 'file' => '../b-1.jpg' ) ) ) ), '' ) );
			Sf_Test::same( array(), SiteFerry\Reset\Reset_Step::attachment_files( '../../wp-config.php', '', '' ), 'paths out of the uploads folder' );
			Sf_Test::same( array(), SiteFerry\Reset\Reset_Step::attachment_files( 'siteferry-ab/backups/x.tar', '', '' ), 'the backups' );
		}
	);

	Sf_Test::run(
		'Start fresh: new content, the login, address and SiteFerry\'s settings stay; undo brings all of it back',
		static function () {
			global $wpdb, $sf_clone, $sf_admin;
			sf_rt_clone();
			update_user_meta( $sf_admin, 'session_tokens', array( 'abc' => array( 'expiration' => time() + 999 ) ) );
			$sums    = sf_rt_sums( $sf_clone );
			$login   = sf_rt_one( "SELECT CONCAT(user_login, user_pass) FROM {$sf_clone}users WHERE ID = $sf_admin" );
			$home    = get_option( 'home' );
			$name    = get_option( 'blogname' );
			$active  = get_option( 'active_plugins' );
			$options = (int) sf_rt_one( "SELECT COUNT(*) FROM {$sf_clone}options" );
			$job     = sf_rt_run( Reset::FRESH, array(), array() );
			Sf_Test::same( null, $job->error() );
			Sf_Test::same( $sf_clone, $wpdb->prefix, 'the prefix is back:' );
			Sf_Test::same( array( 'Hello world!', 'Sample Page', 'Privacy Policy' ), Raw_Query::column( $wpdb, "SELECT post_title FROM {$sf_clone}posts WHERE post_type IN ('post','page') ORDER BY ID" ) );
			Sf_Test::same( $login, sf_rt_one( "SELECT CONCAT(user_login, user_pass) FROM {$sf_clone}users" ) );
			Sf_Test::same( '1', sf_rt_one( "SELECT COUNT(*) FROM {$sf_clone}users" ) );
			Sf_Test::same( array( $home, $name, array( SiteFerry\Plugin::basename() ), 'mine', false ), array( get_option( 'home' ), get_option( 'blogname' ), get_option( 'active_plugins' ), get_option( 'siteferry_reset_probe' ), get_option( 'some_plugin_setting' ) ) );
			$GLOBALS['wp_roles'] = new WP_Roles();
			$user                = new WP_User( $sf_admin );
			Sf_Test::ok( $user->has_cap( 'manage_options' ), 'still an administrator' );
			Sf_Test::ok( isset( get_user_meta( $sf_admin, 'session_tokens', true )['abc'] ), 'still signed in' );
			Sf_Test::ok( wp_get_theme()->exists(), 'the theme exists' );
			Sf_Test::same( '0', sf_rt_one( "SELECT COUNT(*) FROM {$sf_clone}options WHERE option_name LIKE 'sft%' OR option_name LIKE 'sfo%'" ), 'no name with a temporary prefix:' );
			$left = sf_rt_tables( $sf_clone );
			Sf_Test::ok( ! in_array( $sf_clone . 'shop_orders', $left, true ), 'the plugin\'s table went' );
			Sf_Test::ok( in_array( $sf_clone . 'two_extra', $left, true ) && in_array( $sf_clone . 'two_options', $left, true ), 'the other WordPress\'s tables stay' );
			Sf_Test::ok( in_array( 'uploads/2024/05/a.jpg', sf_rt_files(), true ), 'files stay' );
			Sf_Test::same( 'fresh', Import::undo_point()['kind'] );
			Sf_Test::same( array(), Undo_Copy::undo()['left'] );
			Sf_Test::same( $sums, sf_rt_sums( $sf_clone ), 'every table as before:' );
			Sf_Test::same( array( $active, 'gone' ), array( get_option( 'active_plugins' ), get_option( 'some_plugin_setting' ) ) );
			Sf_Test::ok( abs( $options - (int) sf_rt_one( "SELECT COUNT(*) FROM {$sf_clone}options" ) ) <= 6, 'the settings are back' );
			Sf_Test::same( null, Import::undo_point() );
		}
	);

	Sf_Test::run(
		'Full wipe: files go too, the backups, SiteFerry and the new theme stay; undo brings all back',
		static function () {
			global $sf_clone, $sf_work;
			sf_rt_clone();
			$sums = sf_rt_sums( $sf_clone );
			$job  = sf_rt_run( Reset::WIPE, array(), array() );
			Sf_Test::same( null, $job->error() );
			$theme = array_unique( array( get_option( 'template' ), get_option( 'stylesheet' ) ) );
			$files = sf_rt_files();
			Sf_Test::same( array_map( static function ( $t ) { return 'themes/' . $t; }, $theme ), array_values( preg_grep( '#^themes/[^/]+$#', $files ) ) );
			Sf_Test::same( array( 'plugins/' . SiteFerry\Plugin::folder() ), array_values( preg_grep( '#^plugins/[^/]+$#', $files ) ) );
			Sf_Test::same( array( 'uploads', 'uploads/siteferry-0123456789abcdef', 'uploads/siteferry-0123456789abcdef/backup.tar' ), array_values( preg_grep( '#^uploads#', $files ) ) );
			Sf_Test::same( '1', sf_rt_one( "SELECT COUNT(*) FROM {$sf_clone}users" ) );
			Sf_Test::same( 'wipe', Import::undo_point()['kind'] );
			// WordPress makes this month's folder again; undo puts the old one in its place.
			wp_mkdir_p( "$sf_work/uploads/2024/06" );
			Sf_Test::same( array(), Undo_Copy::undo()['left'] );
			Sf_Test::same( $sums, sf_rt_sums( $sf_clone ), 'every table as before:' );
			$files = sf_rt_files();
			foreach ( array( 'uploads/2024/05/a.jpg', 'uploads/logo.png', 'uploads/other.txt', 'uploads/shop_files/file.zip' ) as $file ) {
				Sf_Test::ok( in_array( $file, $files, true ), $file . ' is back' );
			}
			Sf_Test::ok( ! in_array( 'uploads/2024/06', $files, true ), 'the new folder went' );
			foreach ( array_keys( get_plugins() ) as $file ) {
				Sf_Test::ok( in_array( 'plugins/' . explode( '/', $file )[0], $files, true ), $file . ' is back' );
			}
		}
	);

	Sf_Test::run(
		'Full wipe that fails at its files: files and tables are put back',
		static function () {
			global $sf_clone;
			sf_rt_clone();
			$sums = sf_rt_sums( $sf_clone );
			define( 'SITEFERRY_TEST_FAIL_AFTER_WIPE', true );
			$job = sf_rt_run( Reset::WIPE, array(), array() );
			Sf_Test::ok( false !== strpos( (string) $job->error(), 'Simulated failure' ), (string) $job->error() );
			Sf_Test::ok( empty( $job->result()['rollback_errors'] ), implode( ' ', (array) ( $job->result()['rollback_errors'] ?? array() ) ) );
			Sf_Test::same( $sums, sf_rt_sums( $sf_clone ), 'every table as before:' );
			Sf_Test::same( 'gone', get_option( 'some_plugin_setting' ) );
			$files = sf_rt_files();
			foreach ( array_merge( array( 'uploads/logo.png' ), array_map( static function ( $f ) { return 'plugins/' . explode( '/', $f )[0]; }, array_keys( get_plugins() ) ) ) as $file ) {
				Sf_Test::ok( in_array( $file, $files, true ), $file . ' is back' );
			}
			Sf_Test::ok( ! file_exists( ABSPATH . '.maintenance' ), 'not in maintenance mode' );
		}
	);

	Sf_Test::run(
		'Clean up: only what was chosen goes; undo brings it back',
		static function () {
			global $wpdb, $sf_clone;
			sf_rt_clone();
			$sums  = sf_rt_sums( $sf_clone );
			$posts = (int) sf_rt_one( "SELECT COUNT(*) FROM {$sf_clone}posts WHERE post_type <> 'attachment'" );
			$job   = sf_rt_run( Reset::CLEAN, array( 'comments', 'media', 'plugins', 'themes', 'temporary' ), array( $sf_clone . 'shop_orders', $sf_clone . 'two_extra', $sf_clone . 'posts' ) );
			Sf_Test::same( null, $job->error() );
			$post = $GLOBALS['sf_post'];
			Sf_Test::same( array( 'order_note' ), Raw_Query::column( $wpdb, "SELECT comment_type FROM {$sf_clone}comments WHERE comment_post_ID = $post" ) );
			Sf_Test::same( '0', sf_rt_one( "SELECT COUNT(*) FROM {$sf_clone}posts WHERE post_type = 'attachment'" ) );
			Sf_Test::same( $posts, (int) sf_rt_one( "SELECT COUNT(*) FROM {$sf_clone}posts" ), 'other content stays:' );
			Sf_Test::same( array( 'yes', '' ), array( get_post_meta( $post, 'keep_me', true ), get_post_meta( $post, '_thumbnail_id', true ) ) );
			Sf_Test::same( '1', get_post( $post )->comment_count );
			Sf_Test::same( false, get_transient( 'reset_test' ) );
			Sf_Test::same( 'gone', get_option( 'some_plugin_setting' ), 'settings stay:' );
			$left = sf_rt_tables( $sf_clone );
			Sf_Test::ok( ! in_array( $sf_clone . 'shop_orders', $left, true ) && in_array( $sf_clone . 'two_extra', $left, true ) && in_array( $sf_clone . 'posts', $left, true ), 'only the plugin table' );
			$files = sf_rt_files();
			Sf_Test::same( array( 'uploads', 'uploads/other.txt', 'uploads/shop_files', 'uploads/shop_files/file.zip', 'uploads/siteferry-0123456789abcdef', 'uploads/siteferry-0123456789abcdef/backup.tar' ), array_values( preg_grep( '#^uploads#', $files ) ) );
			$site = SiteFerry\Export\Site_Info::collect();
			Sf_Test::ok( in_array( 'plugins/' . SiteFerry\Plugin::folder(), $files, true ), 'SiteFerry stays' );
			foreach ( $site['active_plugins'] as $file ) {
				Sf_Test::ok( in_array( 'plugins/' . explode( '/', $file )[0], $files, true ), $file . ' stays' );
			}
			Sf_Test::ok( in_array( 'themes/' . $site['stylesheet'], $files, true ) && in_array( 'themes/' . $site['template'], $files, true ), 'the active theme stays' );
			$gone = count( Reset::unused_themes( array( 'themes_dir' => $site['themes_dir'] ) + $site ) );
			Sf_Test::same( count( array_filter( array_keys( wp_get_themes() ), static function ( $t ) { return false === strpos( $t, '/' ); } ) ) - $gone, count( preg_grep( '#^themes/[^/]+$#', $files ) ), 'themes left:' );
			Undo_Copy::undo();
			Sf_Test::same( $sums, sf_rt_sums( $sf_clone ), 'every table as before:' );
			$files = sf_rt_files();
			foreach ( array( 'uploads/2024/05/a.jpg', 'uploads/logo.png', 'uploads/logo-150x150.png' ) as $file ) {
				Sf_Test::ok( in_array( $file, $files, true ), $file . ' is back' );
			}
			foreach ( array_keys( get_plugins() ) as $file ) {
				Sf_Test::ok( in_array( 'plugins/' . explode( '/', $file )[0], $files, true ), $file . ' is back' );
			}
		}
	);

	Sf_Test::run(
		'Only plugin tables: they go aside and come back',
		static function () {
			global $sf_clone;
			sf_rt_clone();
			$sums = sf_rt_sums( $sf_clone );
			Sf_Test::same( null, sf_rt_run( Reset::CLEAN, array(), array( $sf_clone . 'shop_orders' ) )->error() );
			Sf_Test::ok( ! in_array( $sf_clone . 'shop_orders', sf_rt_tables( $sf_clone ), true ), 'gone' );
			Undo_Copy::undo();
			Sf_Test::same( $sums, sf_rt_sums( $sf_clone ) );
		}
	);

	Sf_Test::run(
		'Starting: a wrong name, nothing chosen, an unknown table and a user who is not an administrator are refused',
		static function () {
			global $sf_clone;
			sf_rt_clone();
			$jobs = count( Job::all( Storage::jobs_dir() ) );
			$name = Reset::site_name();
			$list = array(
				array( Reset::FRESH, array(), array(), $name . 'x' ),
				array( Reset::FRESH, array(), array(), '' ),
				array( 'all', array(), array(), $name ),
				array( Reset::CLEAN, array( 'posts' ), array(), $name ),
				array( Reset::CLEAN, array(), array( $sf_clone . 'posts' ), $name ),
				array( Reset::CLEAN, array(), array( $sf_clone . 'two_extra' ), $name ),
			);
			foreach ( $list as $args ) {
				sf_rt_refused(
					static function () use ( $args ) {
						Reset::start( ...$args );
					}
				);
			}
			$view = Reset::overview();
			Sf_Test::same( array( $sf_clone . 'shop_orders' ), array_column( $view['tables'], 'name' ) );
			Sf_Test::ok( $view['counts']['comments'] >= 1 && $view['counts']['media'] >= 1 && $view['temporary'] >= 1, 'counts' );
			wp_set_current_user( 0 );
			sf_rt_refused(
				static function () use ( $name ) {
					Reset::start( Reset::FRESH, array(), array(), $name );
				}
			);
			Sf_Test::same( $jobs, count( Job::all( Storage::jobs_dir() ) ), 'no job was made:' );
		}
	);

	Sf_Test::run(
		'The whole job: a backup first, then the reset; both are named in the undo point',
		static function () {
			global $sf_clone, $sf_jobs, $sf_made;
			sf_rt_clone();
			list( $job ) = Reset::start( Reset::CLEAN, array( 'comments' ), array(), Reset::site_name() );
			$sf_jobs[]   = $job;
			$comments    = (int) sf_rt_one( "SELECT COUNT(*) FROM {$sf_clone}comments" );
			Runner::run_slice( $job, new Slice_Budget( 0.05 ) );
			Sf_Test::same( $comments, (int) sf_rt_one( "SELECT COUNT(*) FROM {$sf_clone}comments" ), 'nothing goes before the backup is done:' );
			for ( $i = 0; $i < 200 && ! $job->finished(); $i++ ) {
				Runner::run_slice( $job, new Slice_Budget( 15.0 ) );
			}
			$sf_jobs[] = Job::load( Storage::jobs_dir(), (string) $job->state( 'safety' )['export'] );
			Sf_Test::same( null, $job->error() );
			$name      = $job->result()['safety']['name'];
			$sf_made[] = $name;
			Sf_Test::ok( is_file( Storage::backups_dir() . '/' . $name ), 'the backup is there' );
			Sf_Test::same( array( SiteFerry\Reset\Backup_Step::TAG ), SiteFerry\Labels::get( $name )['tags'] );
			Sf_Test::same( $name, Import::undo_point()['safety'] );
			Undo_Copy::undo();
			Sf_Test::same( $comments, (int) sf_rt_one( "SELECT COUNT(*) FROM {$sf_clone}comments" ) );
		}
	);

	Sf_Test::run(
		'A failure after the swap: the site is put back as it was',
		static function () {
			global $sf_clone;
			define( 'SITEFERRY_TEST_FAIL_AFTER_SWAP', true );
			foreach ( array( array( Reset::FRESH, array(), array() ), array( Reset::CLEAN, array( 'media', 'comments', 'plugins' ), array( $sf_clone . 'shop_orders' ) ), array( Reset::CLEAN, array( 'temporary' ), array() ) ) as $args ) {
				sf_rt_clone();
				$sums = sf_rt_sums( $sf_clone );
				$job  = sf_rt_run( ...$args );
				Sf_Test::ok( false !== strpos( (string) $job->error(), 'Simulated failure' ), (string) $job->error() );
				Sf_Test::ok( empty( $job->result()['rollback_errors'] ), implode( ' ', (array) ( $job->result()['rollback_errors'] ?? array() ) ) );
				Sf_Test::same( $sums, sf_rt_sums( $sf_clone ), 'every table as before:' );
				Sf_Test::same( 'gone', get_option( 'some_plugin_setting' ) );
				Sf_Test::ok( in_array( 'uploads/logo.png', sf_rt_files(), true ), 'files are back' );
				Sf_Test::same( array(), array_merge( sf_rt_tables( (string) $job->option( 'temp_prefix' ) ), sf_rt_tables( (string) $job->option( 'old_prefix' ) ) ), 'no table left:' );
				Sf_Test::same( null, Import::undo_point() );
			}
		}
	);
} finally {
	sf_rt_clean();
}

Sf_Test::run(
	'The site itself was not touched',
	static function () use ( $sf_before, $sf_live ) {
		Sf_Test::same( $sf_before, sf_rt_sums( $sf_live ) );
		Sf_Test::ok( ! file_exists( ABSPATH . '.maintenance' ), 'not in maintenance mode' );
	}
);
exit( Sf_Test::finish( 'wp/test-reset' ) );
