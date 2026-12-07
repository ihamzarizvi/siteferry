<?php
/**
 * Moving folders during a restore: a rename that waits for another process to let go of a file
 * (on Windows a folder cannot be moved while a file in it is open), putting back what went aside,
 * trying again after a rollback that could not put everything back, and the maintenance file.
 *
 * Run: php tests/test-swap-rollback.php [--keep]
 *
 * @package SiteFerry
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

require __DIR__ . '/bootstrap.php';

use SiteFerry\Import\Journal;
use SiteFerry\Import\Maintenance;
use SiteFerry\Import\Rollback;
use SiteFerry\Import\Swap_Step;
use SiteFerry\Jobs\Job;
use SiteFerry\Jobs\Job_Exception;

// The two WordPress functions the rollback calls.
if ( ! function_exists( 'wp_cache_flush' ) ) {
	/**
	 * Stub.
	 */
	function wp_cache_flush(): bool {
		return true;
	}
}
if ( ! function_exists( 'wp_mkdir_p' ) ) {
	/**
	 * Stub.
	 *
	 * @param string $dir Folder.
	 */
	function wp_mkdir_p( string $dir ): bool {
		return is_dir( $dir ) || mkdir( $dir, 0755, true );
	}
}

echo "Swap and rollback tests\n";

$base = Sf_Test::temp_dir( 'swap' );

/**
 * Runs a PowerShell snippet in another process; returns once it has written the flag file. The
 * snippet's WAIT lasts the given time, or until sf_end() stops it.
 *
 * @param string $script  PowerShell; FLAG is the flag file's path, WAIT the wait.
 * @param string $flag    File the snippet writes once it is ready.
 * @param float  $seconds Longest wait.
 * @return array{0:resource,1:string} The process and its stop file.
 */
function sf_other_process( string $script, string $flag, float $seconds ): array {
	$stop    = $flag . '.stop';
	$wait    = '$until = (Get-Date).AddMilliseconds(' . (int) ( $seconds * 1000 ) . "); while ((Get-Date) -lt \$until -and -not (Test-Path '$stop')) { Start-Sleep -Milliseconds 50 }";
	$process = proc_open(
		array( 'powershell', '-NoProfile', '-NonInteractive', '-Command', str_replace( array( 'FLAG', 'WAIT' ), array( $flag, $wait ), $script ) ),
		array(),
		$pipes
	);
	$until   = microtime( true ) + 20;
	while ( ! is_file( $flag ) && microtime( true ) < $until ) {
		usleep( 20000 );
	}
	Sf_Test::ok( is_file( $flag ), 'the other process is ready' );
	return array( $process, $stop );
}

/**
 * Ends another process started by sf_other_process() and waits for it.
 *
 * @param array{0:resource,1:string} $other The process and its stop file.
 */
function sf_end( array $other ): void {
	touch( $other[1] );
	proc_close( $other[0] );
}

/**
 * Holds a file open in another program, without sharing, for a while.
 *
 * @param string $file    File to hold.
 * @param string $flag    Flag file.
 * @param float  $seconds How long at most.
 * @return array{0:resource,1:string} The process and its stop file.
 */
function sf_hold_open( string $file, string $flag, float $seconds ): array {
	return sf_other_process( "\$f = [System.IO.File]::Open('$file', 'Open', 'Read', 'None'); New-Item 'FLAG' | Out-Null; WAIT; \$f.Close()", $flag, $seconds );
}

/**
 * Watches a folder from another program for a while, as an editor does with the folder of a
 * file it has open.
 *
 * @param string $dir     Folder.
 * @param string $flag    Flag file.
 * @param float  $seconds How long at most.
 * @return array{0:resource,1:string} The process and its stop file.
 */
function sf_watch( string $dir, string $flag, float $seconds ): array {
	return sf_other_process( "\$w = New-Object System.IO.FileSystemWatcher '$dir'; \$w.EnableRaisingEvents = \$true; New-Item 'FLAG' | Out-Null; WAIT; \$w.Dispose()", $flag, $seconds );
}

/**
 * A failed restore job with a swap journal, as the swap leaves it.
 *
 * @param string $base    Test folder.
 * @param array  $moves   Journal lines: [type, from, to].
 * @param array  $state   Swap state.
 * @param array  $result  Job result.
 * @param bool   $failed  Whether the job failed.
 */
function sf_swap_job( string $base, array $moves, array $state, array $result = array(), bool $failed = true ): Job {
	list( $job ) = Job::create( $base . '/jobs', 'import', array( 'import.swap' ), array( 'site' => array( 'wp_content_dir' => $base . '/site/wp-content' ) ) );
	$journal     = new Journal( $job->path( Swap_Step::JOURNAL ) );
	foreach ( $moves as $move ) {
		$journal->add( $move[0], $move[1], $move[2] );
	}
	$job->set_state( 'swap', $state );
	$job->set_result( $result );
	if ( $failed ) {
		$job->fail( 'Cannot move something (a file inside may be in use).' );
	}
	$job->save();
	return $job;
}

/**
 * Makes a folder with one file saying who it belongs to.
 *
 * @param string $dir   Folder.
 * @param string $whose Content.
 */
function sf_item( string $dir, string $whose ): void {
	if ( ! is_dir( $dir ) ) {
		mkdir( $dir, 0755, true );
	}
	file_put_contents( $dir . '/plugin.php', $whose );
}

Sf_Test::run(
	'a folder with a file open in another process is moved as soon as the file is let go, not before',
	static function () use ( $base ) {
		if ( PHP_OS_FAMILY !== 'Windows' ) {
			Sf_Test::skip( 'only Windows keeps a folder with an open file from moving' );
		}
		sf_item( $base . '/held/inner', 'held' );
		$process = sf_hold_open( $base . '/held/inner/plugin.php', $base . '/held.flag', 1.5 );
		try {
			$refused = null;
			try {
				Swap_Step::rename( $base . '/held', $base . '/moved' );
			} catch ( Job_Exception $e ) {
				$refused = $e->getMessage();
			}
			Sf_Test::ok( null !== $refused && false !== strpos( $refused, 'may be in use' ), 'without patience it is refused while the file is open' );
			$start = microtime( true );
			Swap_Step::rename( $base . '/held', $base . '/moved', 10.0 );
			Sf_Test::ok( is_file( $base . '/moved/inner/plugin.php' ) && ! is_dir( $base . '/held' ), 'moved once the file was let go' );
			Sf_Test::ok( microtime( true ) - $start < 8, 'it did not wait longer than needed' );
		} finally {
			sf_end( $process );
		}
	}
);

Sf_Test::run(
	'a rename that cannot work fails after its patience, and at once when the source is gone',
	static function () use ( $base ) {
		$start = microtime( true );
		try {
			Swap_Step::rename( $base . '/missing', $base . '/elsewhere', 5.0 );
			Sf_Test::ok( false, 'a missing source must fail' );
		} catch ( Job_Exception $e ) {
			Sf_Test::ok( microtime( true ) - $start < 1, 'no waiting for a source that is not there' );
		}
	}
);

Sf_Test::run(
	'putting back what went aside: every item returns, the journal and rollback folder go',
	static function () use ( $base ) {
		$dir     = $base . '/back';
		$content = $dir . '/site/wp-content';
		sf_item( $content . '/plugins/one', 'own one' );
		sf_item( $content . '/themes/two', 'own two' );
		list( $job ) = Job::create( $dir . '/jobs', 'import', array( 'import.swap' ), array( 'site' => array( 'wp_content_dir' => $content ) ) );
		$rollback    = $job->path( 'rollback' );
		mkdir( $rollback );
		$journal = new Journal( $job->path( Swap_Step::JOURNAL ) );
		foreach ( array( $content . '/plugins/one', $content . '/themes/two' ) as $i => $live ) {
			$aside = $rollback . '/0000' . $i . '-' . basename( $live );
			Swap_Step::rename( $live, $aside );
			$journal->add( 'backup', $live, $aside );
		}
		Rollback::put_back( $job );
		Sf_Test::same( array( 'own one', 'own two' ), array( file_get_contents( $content . '/plugins/one/plugin.php' ), file_get_contents( $content . '/themes/two/plugin.php' ) ), 'contents:' );
		Sf_Test::ok( ! is_file( $job->path( Swap_Step::JOURNAL ) ) && ! is_dir( $rollback ), 'journal and rollback folder removed' );
	}
);

Sf_Test::run(
	'putting back never deletes this site\'s copy when something else took its place',
	static function () use ( $base ) {
		$dir     = $base . '/taken';
		$content = $dir . '/site/wp-content';
		sf_item( $content . '/plugins/one', 'own one' );
		list( $job ) = Job::create( $dir . '/jobs', 'import', array( 'import.swap' ), array( 'site' => array( 'wp_content_dir' => $content ) ) );
		$rollback    = $job->path( 'rollback' );
		mkdir( $rollback );
		$aside = $rollback . '/00000-one';
		Swap_Step::rename( $content . '/plugins/one', $aside );
		( new Journal( $job->path( Swap_Step::JOURNAL ) ) )->add( 'backup', $content . '/plugins/one', $aside );
		sf_item( $content . '/plugins/one', 'someone else' );
		$message = '';
		try {
			Rollback::put_back( $job );
		} catch ( Job_Exception $e ) {
			$message = $e->getMessage();
		}
		Sf_Test::ok( false !== strpos( $message, 'something else is in its place' ), 'refused: ' . $message );
		Sf_Test::same( 'own one', file_get_contents( $aside . '/plugin.php' ), 'this site\'s copy is kept:' );
		Sf_Test::ok( is_file( $job->path( Swap_Step::JOURNAL ) ), 'the journal is kept for the rollback' );
	}
);

Sf_Test::run(
	'trying again after an incomplete rollback puts this site\'s copies back and removes the backup\'s',
	static function () use ( $base ) {
		$dir     = $base . '/retry';
		$content = $dir . '/site/wp-content';
		$staging = $dir . '/gone-staging/wp-content';
		$aside   = $dir . '/kept';
		// As the first rollback left it: the backup's "one" still in place (its own copy aside),
		// "two" back as it was, and "three" (only in the backup) not removed.
		sf_item( $content . '/plugins/one', 'backup one' );
		sf_item( $aside . '/00000-one', 'own one' );
		sf_item( $content . '/plugins/two', 'own two' );
		sf_item( $content . '/plugins/three', 'backup three' );
		$moves = array(
			array( 'backup', $content . '/plugins/one', $aside . '/00000-one' ),
			array( 'install', $staging . '/plugins/one', $content . '/plugins/one' ),
			array( 'backup', $content . '/plugins/two', $aside . '/00002-two' ),
			array( 'install', $staging . '/plugins/two', $content . '/plugins/two' ),
			array( 'install', $staging . '/plugins/three', $content . '/plugins/three' ),
		);
		$job   = sf_swap_job(
			$dir,
			$moves,
			array(
				'started'         => true,
				'tables_restored' => true,
			),
			array( 'rollback_errors' => array( 'Cannot move one (a file inside may be in use).' ) )
		);
		mkdir( $job->path( 'rollback' ) );
		Rollback::retry( $job );
		Sf_Test::same( 'own one', file_get_contents( $content . '/plugins/one/plugin.php' ), 'one:' );
		Sf_Test::same( 'own two', file_get_contents( $content . '/plugins/two/plugin.php' ), 'two stays:' );
		Sf_Test::ok( ! file_exists( $content . '/plugins/three' ), 'three, which this site did not have, is gone' );
		Sf_Test::ok( ! file_exists( $aside . '/00000-one' ), 'the own copy is no longer aside' );
		$result = $job->result();
		Sf_Test::ok( ! isset( $result['rollback_errors'] ) && ! isset( $result['rollback_left'] ), 'the job no longer reports a problem' );
		Sf_Test::ok( ! is_dir( $job->path( 'rollback' ) ), 'rollback folder removed' );
		Sf_Test::ok( false !== strpos( (string) file_get_contents( $job->path( 'job.log' ) ), 'Rollback complete' ), 'logged' );
		Sf_Test::ok( ! is_file( Maintenance::file() ), 'maintenance mode is off again' );
		$again = '';
		try {
			Rollback::retry( $job );
		} catch ( Job_Exception $e ) {
			$again = $e->getMessage();
		}
		Sf_Test::ok( false !== strpos( $again, 'nothing left to put back' ), 'a second try has nothing to do: ' . $again );
	}
);

Sf_Test::run(
	'trying again is refused for a restore that finished or is still running',
	static function () use ( $base ) {
		$job     = sf_swap_job( $base . '/running', array(), array( 'started' => true ), array( 'rollback_errors' => array( 'x' ) ), false );
		$refused = '';
		try {
			Rollback::retry( $job );
		} catch ( Job_Exception $e ) {
			$refused = $e->getMessage();
		}
		Sf_Test::ok( false !== strpos( $refused, 'nothing left to put back' ), 'refused: ' . $refused );
	}
);

Sf_Test::run(
	'maintenance mode lets only the job\'s own POST requests through, not its progress reads',
	static function () {
		Maintenance::enable();
		try {
			$file  = Maintenance::file();
			$check = static function ( array $server ) use ( $file ) {
				$saved   = $_SERVER;
				$_SERVER = $server + array_diff_key( $saved, array_flip( array( 'HTTP_X_SITEFERRY_JOB', 'REQUEST_METHOD' ) ) );
				try {
					$upgrading = null;
					include $file;
					return $upgrading;
				} finally {
					$_SERVER = $saved;
				}
			};
			Sf_Test::same(
				0,
				$check(
					array(
						'HTTP_X_SITEFERRY_JOB' => 'token',
						'REQUEST_METHOD'       => 'POST',
					)
				),
				'running the job:'
			);
			Sf_Test::ok(
				$check(
					array(
						'HTTP_X_SITEFERRY_JOB' => 'token',
						'REQUEST_METHOD'       => 'GET',
					)
				) > 0,
				'a progress read waits'
			);
			Sf_Test::ok( $check( array( 'REQUEST_METHOD' => 'POST' ) ) > 0, 'other requests wait' );
		} finally {
			Maintenance::disable();
		}
		Sf_Test::ok( ! is_file( Maintenance::file() ), 'the file is removed' );
	}
);

// ---------------------------------------------------------------- the whole swap step

if ( ! defined( 'ARRAY_N' ) ) {
	define( 'ARRAY_N', 'ARRAY_N' );
}
if ( ! defined( 'SITEFERRY_DIR' ) ) {
	define( 'SITEFERRY_DIR', dirname( __DIR__ ) );
}
if ( ! function_exists( 'esc_sql' ) ) {
	/**
	 * Stub: the fake database below needs no escaping.
	 *
	 * @param string $text Text.
	 */
	function esc_sql( $text ) {
		return $text;
	}
}
if ( ! function_exists( 'untrailingslashit' ) ) {
	/**
	 * Stub.
	 *
	 * @param string $text Text.
	 */
	function untrailingslashit( $text ) {
		return rtrim( $text, '/\\' );
	}
}

/**
 * Just enough of wpdb for the swap: a list of table names that RENAME TABLE changes, and the
 * site address.
 */
final class Sf_Fake_Wpdb {
	/**
	 * As wpdb.
	 *
	 * @var string
	 */
	public $last_error = '';
	/**
	 * As wpdb.
	 *
	 * @var int
	 */
	public $rows_affected = 0;
	/**
	 * As wpdb.
	 *
	 * @var array
	 */
	public $queries = array();
	/**
	 * Table names.
	 *
	 * @var string[]
	 */
	public $tables = array();
	/**
	 * The "home" option.
	 *
	 * @var string
	 */
	public $home = '';

	/**
	 * As wpdb.
	 *
	 * @param bool $suppress Whether to.
	 */
	public function suppress_errors( $suppress = true ): bool {
		return false;
	}

	/**
	 * Runs RENAME TABLE on the list of names; other statements do nothing.
	 *
	 * @param string $sql Statement.
	 */
	public function query( $sql ): bool {
		$this->queries[] = $sql;
		if ( 0 === strpos( $sql, 'DROP TABLE IF EXISTS ' ) ) {
			$gone         = array_map(
				static function ( string $name ): string {
					return trim( $name, '` ' );
				},
				explode( ',', substr( $sql, 21 ) )
			);
			$this->tables = array_values( array_diff( $this->tables, $gone ) );
		}
		if ( 0 === strpos( $sql, 'RENAME TABLE ' ) ) {
			foreach ( explode( ', ', substr( $sql, 13 ) ) as $pair ) {
				list( $from, $to ) = array_map(
					static function ( string $name ): string {
						return trim( $name, '`' );
					},
					explode( ' TO ', $pair )
				);
				$this->tables      = array_values( array_diff( $this->tables, array( $from ) ) );
				$this->tables[]    = $to;
			}
		}
		return true;
	}

	/**
	 * SHOW TABLES LIKE and the site address.
	 *
	 * @param string $sql    Query.
	 * @param mixed  $output Ignored.
	 */
	public function get_results( $sql, $output = null ): array {
		if ( preg_match( "/^SHOW TABLES LIKE '(.*)%'$/", $sql, $match ) ) {
			$prefix = stripslashes( $match[1] );
			$rows   = array();
			foreach ( $this->tables as $table ) {
				if ( 0 === strpos( $table, $prefix ) ) {
					$rows[] = array( $table );
				}
			}
			return $rows;
		}
		return false !== strpos( $sql, "option_name = 'home'" ) ? array( array( $this->home ) ) : array();
	}
}

/**
 * A restore ready to swap: this site with a plugin, a theme, media and SiteFerry's storage
 * folder (holding the job), and the backup's versions in the job's staging folder.
 *
 * @param string $dir Test folder.
 * @return array{0:Job,1:string,2:Sf_Fake_Wpdb} The job, the live wp-content and the database.
 */
function sf_ready_restore( string $dir ): array {
	global $wpdb;
	$content = $dir . '/wp-content';
	sf_item( $content . '/plugins/one', 'own one' );
	sf_item( $content . '/themes/mytheme', 'own theme' );
	sf_item( $content . '/themes/mytheme/inc', 'own helper' );
	sf_item( $content . '/uploads/2024', 'own media' );
	$jobs        = $content . '/uploads/siteferry-0123456789ab/jobs';
	$site        = array(
		'prefix'         => 'wp_',
		'wp_content_dir' => $content,
		'plugins_dir'    => $content . '/plugins',
		'themes_dir'     => $content . '/themes',
		'uploads_dir'    => $content . '/uploads',
	);
	list( $job ) = Job::create(
		$jobs,
		'import',
		array( 'import.swap' ),
		array(
			'site'        => $site,
			'temp_prefix' => 'sft0000a1_',
			'old_prefix'  => 'sfo0000a1_',
		)
	);
	$staged      = $job->path( 'staging' ) . '/wp-content';
	sf_item( $staged . '/plugins/one', 'backup one' );
	sf_item( $staged . '/plugins/newone', 'backup newone' );
	sf_item( $staged . '/themes/mytheme', 'backup theme' );
	sf_item( $staged . '/themes/mytheme/inc', 'backup helper' );
	sf_item( $staged . '/uploads/2024', 'backup media' );
	$job->set_state(
		'inspect',
		array(
			'plugins' => '/old/wp-content/plugins',
			'themes'  => '/old/wp-content/themes',
			'source'  => array(
				'wp_content_dir' => '/old/wp-content',
				'uploads_dir'    => '/old/wp-content/uploads',
			),
			'target'  => array( 'home' => 'https://example.test' ),
		)
	);
	$job->set_state( 'database', array( 'tables' => array( 'sft0000a1_posts' ) ) );
	$job->save();
	$wpdb         = new Sf_Fake_Wpdb();
	$wpdb->tables = array( 'wp_posts', 'wp_options', 'sft0000a1_posts' );
	$wpdb->home   = 'https://example.test';
	return array( $job, $content, $wpdb );
}

/**
 * What the item's file says, or '' when it is not there.
 *
 * @param string $dir Item folder.
 */
function sf_whose( string $dir ): string {
	return is_file( $dir . '/plugin.php' ) ? (string) file_get_contents( $dir . '/plugin.php' ) : '';
}

Sf_Test::run(
	'the swap waits while a program keeps a file open, with the site unchanged, and then goes on',
	static function () use ( $base ) {
		if ( PHP_OS_FAMILY !== 'Windows' ) {
			Sf_Test::skip( 'only Windows keeps a folder with an open file from moving' );
		}
		list( $job, $content, $db ) = sf_ready_restore( $base . '/wait' );
		file_put_contents( $content . '/themes/mytheme/logo.psd', 'image' );
		$step    = new Swap_Step();
		$process = sf_hold_open( $content . '/themes/mytheme/logo.psd', $base . '/wait.flag', 20.0 );
		try {
			Sf_Test::same( false, $step->run( $job, \SiteFerry\Jobs\Slice_Budget::unlimited() ), 'waits:' );
			Sf_Test::same( array( 'own one', 'own theme', 'own media', '' ), array( sf_whose( $content . '/plugins/one' ), sf_whose( $content . '/themes/mytheme' ), sf_whose( $content . '/uploads/2024' ), sf_whose( $content . '/plugins/newone' ) ), 'the site is unchanged:' );
			Sf_Test::ok( ! is_file( Maintenance::file() ), 'maintenance mode is off while it waits' );
			Sf_Test::ok( ! is_file( $job->path( Swap_Step::JOURNAL ) ) && ! is_dir( $job->path( 'rollback' ) ), 'nothing is left aside' );
			Sf_Test::ok( in_array( 'wp_posts', $db->tables, true ) && in_array( 'sft0000a1_posts', $db->tables, true ), 'the tables are not swapped' );
			Sf_Test::ok( false !== strpos( (string) $job->progress()['message'], 'Waiting for wp-content/themes/mytheme/logo.psd' ), 'names the file it waits for: ' . $job->progress()['message'] );
			Sf_Test::same( 'own helper', sf_whose( $content . '/themes/mytheme/inc' ), 'what went aside item by item is back:' );
			Sf_Test::ok( is_dir( $content . '/uploads/siteferry-0123456789ab' ), 'the storage folder stays' );
		} finally {
			sf_end( $process );
		}
		Sf_Test::same( true, $step->run( $job, \SiteFerry\Jobs\Slice_Budget::unlimited() ), 'goes on:' );
		Sf_Test::same( array( 'backup one', 'backup theme', 'backup media', 'backup newone' ), array( sf_whose( $content . '/plugins/one' ), sf_whose( $content . '/themes/mytheme' ), sf_whose( $content . '/uploads/2024' ), sf_whose( $content . '/plugins/newone' ) ), 'swapped:' );
		Sf_Test::ok( in_array( 'sfo0000a1_posts', $db->tables, true ) && in_array( 'wp_posts', $db->tables, true ) && ! in_array( 'sft0000a1_posts', $db->tables, true ), 'tables swapped: ' . implode( ',', $db->tables ) );
		Sf_Test::ok( ! is_file( Maintenance::file() ), 'maintenance mode off' );
		Sf_Test::ok( is_dir( $content . '/uploads/siteferry-0123456789ab' ), 'the storage folder stays' );
		$log = (string) file_get_contents( $job->path( 'job.log' ) );
		Sf_Test::ok( false !== strpos( $log, 'is open in another program' ) && false !== strpos( $log, 'free again' ), 'logged' );
	}
);

Sf_Test::run(
	'after waiting too long the swap gives up, with nothing changed',
	static function () use ( $base ) {
		if ( PHP_OS_FAMILY !== 'Windows' ) {
			Sf_Test::skip( 'only Windows keeps a folder with an open file from moving' );
		}
		list( $job, $content, $db ) = sf_ready_restore( $base . '/giveup' );
		$job->set_state(
			'swap',
			array(
				'waiting' => array(
					'since' => time() - Swap_Step::WAIT_LIMIT - 1,
					'item'  => $content . '/themes/mytheme',
				),
			)
		);
		$process = sf_hold_open( $content . '/themes/mytheme/plugin.php', $base . '/giveup.flag', 6.0 );
		$message = '';
		try {
			( new Swap_Step() )->run( $job, \SiteFerry\Jobs\Slice_Budget::unlimited() );
		} catch ( Job_Exception $e ) {
			$message = $e->getMessage();
		} finally {
			sf_end( $process );
		}
		Sf_Test::ok( false !== strpos( $message, 'wp-content/themes/mytheme/plugin.php stayed open in another program' ) && false !== strpos( $message, 'nothing on this site was changed' ), 'message: ' . $message );
		Sf_Test::same( array( 'own one', 'own theme', '' ), array( sf_whose( $content . '/plugins/one' ), sf_whose( $content . '/themes/mytheme' ), sf_whose( $content . '/plugins/newone' ) ), 'unchanged:' );
		Sf_Test::ok( empty( $job->state( 'swap' )['started'] ), 'nothing for the rollback to undo' );
		Sf_Test::ok( ! is_file( Maintenance::file() ), 'maintenance mode off' );
	}
);

Sf_Test::run(
	'a failure after the tables and files were swapped is rolled back completely',
	static function () use ( $base ) {
		list( $job, $content, $db ) = sf_ready_restore( $base . '/late' );
		$db->home                   = 'https://somewhere-else.test'; // The check after the swap fails.
		$message                    = '';
		try {
			( new Swap_Step() )->run( $job, \SiteFerry\Jobs\Slice_Budget::unlimited() );
		} catch ( Job_Exception $e ) {
			$message = $e->getMessage();
		}
		Sf_Test::ok( false !== strpos( $message, 'not the expected one' ), 'failed after the swap: ' . $message );
		Sf_Test::same( 'backup theme', sf_whose( $content . '/themes/mytheme' ), 'the files were swapped:' );
		Rollback::run( $job ); // As the runner does when a step fails.
		Sf_Test::same( array( 'own one', 'own theme', 'own media', '' ), array( sf_whose( $content . '/plugins/one' ), sf_whose( $content . '/themes/mytheme' ), sf_whose( $content . '/uploads/2024' ), sf_whose( $content . '/plugins/newone' ) ), 'back as it was:' );
		Sf_Test::ok( in_array( 'wp_posts', $db->tables, true ) && in_array( 'sft0000a1_posts', $db->tables, true ) && ! in_array( 'sfo0000a1_posts', $db->tables, true ), 'tables back: ' . implode( ',', $db->tables ) );
		Sf_Test::ok( ! isset( $job->result()['rollback_errors'] ), 'no problems reported' );
		Sf_Test::ok( ! is_dir( $job->path( 'rollback' ) ), 'rollback folder removed' );
		Sf_Test::ok( ! empty( $job->state( 'swap' )['tables_restored'] ), 'the tables are marked as put back' );
		Sf_Test::ok( ! is_file( Maintenance::file() ), 'maintenance mode off' );
	}
);

Sf_Test::run(
	'the rollback waits for a program that briefly holds a plugin the restore had put in place',
	static function () use ( $base ) {
		if ( PHP_OS_FAMILY !== 'Windows' ) {
			Sf_Test::skip( 'only Windows keeps a folder with an open file from moving' );
		}
		list( $job, $content, $db ) = sf_ready_restore( $base . '/held-back' );
		$db->home                   = 'https://somewhere-else.test';
		try {
			( new Swap_Step() )->run( $job, \SiteFerry\Jobs\Slice_Budget::unlimited() );
		} catch ( Job_Exception $e ) {
			unset( $e ); // Fails after the swap, as intended.
		}
		$process = sf_hold_open( $content . '/plugins/one/plugin.php', $base . '/held-back.flag', 2.0 );
		try {
			Rollback::run( $job );
		} finally {
			sf_end( $process );
		}
		Sf_Test::same( array( 'own one', 'own theme', '' ), array( sf_whose( $content . '/plugins/one' ), sf_whose( $content . '/themes/mytheme' ), sf_whose( $content . '/plugins/newone' ) ), 'back as it was:' );
		Sf_Test::ok( ! isset( $job->result()['rollback_errors'] ), 'no problems reported' );
	}
);

Sf_Test::run(
	'a theme an editor is watching (one of its files open) is swapped item by item, without waiting',
	static function () use ( $base ) {
		if ( PHP_OS_FAMILY !== 'Windows' ) {
			Sf_Test::skip( 'only Windows keeps a watched folder\'s parent from moving' );
		}
		list( $job, $content, $db ) = sf_ready_restore( $base . '/watched' );
		$watch                      = sf_watch( $content . '/themes/mytheme/inc', $base . '/watched.flag', 10.0 );
		try {
			$start = microtime( true );
			Sf_Test::same( true, ( new Swap_Step() )->run( $job, \SiteFerry\Jobs\Slice_Budget::unlimited() ), 'done:' );
			Sf_Test::ok( microtime( true ) - $start < 15, 'no waiting for the editor' );
		} finally {
			sf_end( $watch );
		}
		Sf_Test::same( array( 'backup one', 'backup theme', 'backup helper', 'backup newone' ), array( sf_whose( $content . '/plugins/one' ), sf_whose( $content . '/themes/mytheme' ), sf_whose( $content . '/themes/mytheme/inc' ), sf_whose( $content . '/plugins/newone' ) ), 'swapped:' );
		$kept = glob( $job->path( 'rollback' ) . '/*-mytheme' );
		Sf_Test::ok( 1 === count( $kept ) && 'own theme' === sf_whose( $kept[0] ) && 'own helper' === sf_whose( $kept[0] . '/inc' ), 'the old theme is kept aside for the end of the restore' );
		Sf_Test::ok( in_array( 'sfo0000a1_posts', $db->tables, true ), 'tables swapped' );
		Sf_Test::ok( false !== strpos( (string) file_get_contents( $job->path( 'job.log' ) ), 'moved aside item by item' ), 'logged' );
		Sf_Test::same( 0, $job->warning_count(), 'no warnings:' );
	}
);

Sf_Test::run(
	'a failure after an item-by-item swap is rolled back completely, while the editor still watches',
	static function () use ( $base ) {
		if ( PHP_OS_FAMILY !== 'Windows' ) {
			Sf_Test::skip( 'only Windows keeps a watched folder\'s parent from moving' );
		}
		list( $job, $content, $db ) = sf_ready_restore( $base . '/watched-late' );
		$db->home                   = 'https://somewhere-else.test';
		$watch                      = sf_watch( $content . '/themes/mytheme/inc', $base . '/watched-late.flag', 15.0 );
		try {
			$message = '';
			try {
				( new Swap_Step() )->run( $job, \SiteFerry\Jobs\Slice_Budget::unlimited() );
			} catch ( Job_Exception $e ) {
				$message = $e->getMessage();
			}
			Sf_Test::ok( false !== strpos( $message, 'not the expected one' ), 'failed after the swap: ' . $message );
			Sf_Test::same( 'backup helper', sf_whose( $content . '/themes/mytheme/inc' ), 'the theme was swapped:' );
			Rollback::run( $job );
		} finally {
			sf_end( $watch );
		}
		Sf_Test::same( array( 'own one', 'own theme', 'own helper', 'own media', '' ), array( sf_whose( $content . '/plugins/one' ), sf_whose( $content . '/themes/mytheme' ), sf_whose( $content . '/themes/mytheme/inc' ), sf_whose( $content . '/uploads/2024' ), sf_whose( $content . '/plugins/newone' ) ), 'back as it was:' );
		Sf_Test::ok( ! isset( $job->result()['rollback_errors'] ), 'no problems reported' );
		Sf_Test::ok( ! is_dir( $job->path( 'rollback' ) ), 'rollback folder removed' );
		Sf_Test::ok( in_array( 'wp_posts', $db->tables, true ) && ! in_array( 'sfo0000a1_posts', $db->tables, true ), 'tables back' );
	}
);

Sf_Test::run(
	'a watched folder the backup does not have stays, empty, and the restore says so',
	static function () use ( $base ) {
		if ( PHP_OS_FAMILY !== 'Windows' ) {
			Sf_Test::skip( 'only Windows keeps a watched folder\'s parent from moving' );
		}
		list( $job, $content ) = sf_ready_restore( $base . '/leftover' );
		sf_item( $content . '/themes/mytheme/legacy/sub', 'old code' );
		$watch = sf_watch( $content . '/themes/mytheme/legacy/sub', $base . '/leftover.flag', 10.0 );
		try {
			Sf_Test::same( true, ( new Swap_Step() )->run( $job, \SiteFerry\Jobs\Slice_Budget::unlimited() ), 'done:' );
		} finally {
			sf_end( $watch );
		}
		Sf_Test::same( 'backup theme', sf_whose( $content . '/themes/mytheme' ), 'swapped:' );
		Sf_Test::ok( is_dir( $content . '/themes/mytheme/legacy' ) && array( '.', '..' ) === scandir( $content . '/themes/mytheme/legacy' ), 'legacy stayed, empty' );
		$warnings = implode( ' ', $job->warnings() );
		Sf_Test::ok( false !== strpos( $warnings, 'wp-content/themes/mytheme/legacy' ) && false === strpos( $warnings, 'mytheme,' ), 'the warning names it: ' . $warnings );
	}
);

// ---------------------------------------------------------------- undo from the kept copy

if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'DAY_IN_SECONDS', 86400 );
}
$GLOBALS['sf_options'] = array();
$GLOBALS['sf_events']  = array();
if ( ! function_exists( 'get_option' ) ) {
	/**
	 * Stub.
	 *
	 * @param string $name    Option.
	 * @param mixed  $default Default.
	 */
	function get_option( $name, $default = false ) {
		return array_key_exists( $name, $GLOBALS['sf_options'] ) ? $GLOBALS['sf_options'][ $name ] : $default;
	}
	/**
	 * Stub.
	 *
	 * @param string $name  Option.
	 * @param mixed  $value Value.
	 */
	function update_option( $name, $value ): bool {
		$GLOBALS['sf_options'][ $name ] = $value;
		return true;
	}
	/**
	 * Stub.
	 *
	 * @param string $name Option.
	 */
	function delete_option( $name ): bool {
		unset( $GLOBALS['sf_options'][ $name ] );
		return true;
	}
}
if ( ! function_exists( 'wp_next_scheduled' ) ) {
	/**
	 * Stub.
	 *
	 * @param string $hook Hook.
	 */
	function wp_next_scheduled( $hook ) {
		return isset( $GLOBALS['sf_events'][ $hook ] ) ? $GLOBALS['sf_events'][ $hook ] : false;
	}
	/**
	 * Stub.
	 *
	 * @param int    $when When.
	 * @param string $hook Hook.
	 */
	function wp_schedule_single_event( $when, $hook ): bool {
		$GLOBALS['sf_events'][ $hook ] = $when;
		return true;
	}
	/**
	 * Stub.
	 *
	 * @param int    $when When.
	 * @param string $hook Hook.
	 */
	function wp_unschedule_event( $when, $hook ): bool {
		unset( $GLOBALS['sf_events'][ $hook ] );
		return true;
	}
}
if ( ! function_exists( 'wp_cache_delete' ) ) {
	/**
	 * Stub.
	 *
	 * @param string $key   Key.
	 * @param string $group Group.
	 */
	function wp_cache_delete( $key, $group = '' ): bool {
		return true;
	}
}
if ( ! function_exists( 'is_multisite' ) ) {
	/**
	 * Stub.
	 */
	function is_multisite(): bool {
		return false;
	}
}
if ( ! function_exists( 'wp_upload_dir' ) ) {
	/**
	 * Stub: the media folder of the test site in use.
	 */
	function wp_upload_dir(): array {
		return array( 'basedir' => $GLOBALS['sf_uploads'] );
	}
}

/**
 * A restore swapped and finished on a test site, with its kept copy recorded for undoing.
 *
 * @param string $dir Test folder.
 * @return array{0:Job,1:string,2:Sf_Fake_Wpdb}
 */
function sf_restored( string $dir ): array {
	list( $job, $content, $db ) = sf_ready_restore( $dir );
	$GLOBALS['sf_uploads']      = $content . '/uploads';
	$GLOBALS['sf_options']      = array( 'siteferry_storage' => 'siteferry-0123456789ab' );
	$GLOBALS['sf_events']       = array();
	Sf_Test::same( true, ( new Swap_Step() )->run( $job, \SiteFerry\Jobs\Slice_Budget::unlimited() ), 'swapped:' );
	$job->set_status( Job::STATUS_DONE );
	$job->save();
	\SiteFerry\Import\Undo_Copy::keep(
		$job,
		array(
			'safety' => '',
			'backup' => 'site.tar',
			'time'   => time(),
			'from'   => 'https://example.test',
			'to'     => 'https://example.test',
		)
	);
	return array( $job, $content, $db );
}

/**
 * Whose plugin, theme, media and new plugin are there.
 *
 * @param string $content wp-content.
 */
function sf_site( string $content ): array {
	return array( sf_whose( $content . '/plugins/one' ), sf_whose( $content . '/themes/mytheme' ), sf_whose( $content . '/themes/mytheme/inc' ), sf_whose( $content . '/uploads/2024' ), sf_whose( $content . '/plugins/newone' ) );
}

Sf_Test::run(
	'a finished restore keeps what it replaced, and undoing it puts that back in place',
	static function () use ( $base ) {
		list( $job, $content, $db ) = sf_restored( $base . '/undo' );
		Sf_Test::same( array( 'backup one', 'backup theme', 'backup helper', 'backup media', 'backup newone' ), sf_site( $content ), 'restored:' );
		$point = \SiteFerry\Import\Import::undo_point();
		Sf_Test::ok( is_array( $point ) && $point['kept'] && $job->id() === $point['job'] && $point['expires'] > time() + 6 * DAY_IN_SECONDS, 'an undo point with the kept copy' );
		Sf_Test::ok( is_dir( $job->path( 'rollback' ) ) && in_array( 'sfo0000a1_posts', $db->tables, true ), 'the replaced files and tables are kept' );

		$done = \SiteFerry\Import\Undo_Copy::undo();
		Sf_Test::same( array(), $done['left'], 'nothing left out:' );
		Sf_Test::same( array( 'own one', 'own theme', 'own helper', 'own media', '' ), sf_site( $content ), 'the site is as it was:' );
		Sf_Test::ok( in_array( 'wp_posts', $db->tables, true ) && in_array( 'sft0000a1_posts', $db->tables, true ) && ! in_array( 'sfo0000a1_posts', $db->tables, true ), 'the tables are back: ' . implode( ',', $db->tables ) );
		Sf_Test::ok( false !== strpos( implode( "\n", $db->queries ), 'RENAME TABLE `wp_posts` TO `sft0000a1_posts`, `sfo0000a1_posts` TO `wp_posts`' ), 'one RENAME swaps them back' );
		Sf_Test::same( null, \SiteFerry\Import\Import::undo_point(), 'no undo point after:' );
		Sf_Test::ok( ! empty( Job::load( dirname( $job->dir() ), $job->id() )->result()['undone'] ), 'the job says it was undone' );
		Sf_Test::ok( ! is_file( Maintenance::file() ), 'maintenance mode is off' );
		Sf_Test::ok( isset( $GLOBALS['sf_events'][ \SiteFerry\Import\Undo_Copy::HOOK ] ), 'the cleanup is planned' );

		Sf_Test::same( true, \SiteFerry\Import\Undo_Copy::work( 30.0 ), 'cleanup done:' );
		Sf_Test::ok( ! is_dir( $job->path( 'rollback' ) ) && ! is_dir( $job->path( 'staging' ) ), 'the restore\'s files and the staging folder are gone' );
		Sf_Test::ok( ! in_array( 'sft0000a1_posts', $db->tables, true ), 'the restore\'s tables are dropped: ' . implode( ',', $db->tables ) );
		Sf_Test::same( array( 'own one', 'own theme', 'own helper', 'own media', '' ), sf_site( $content ), 'the site is untouched by the cleanup:' );
		Sf_Test::ok( is_dir( $content . '/uploads/siteferry-0123456789ab/jobs' ), 'the storage folder stays' );
	}
);

Sf_Test::run(
	'an undo stops with nothing changed when a file of the restore is in use',
	static function () use ( $base ) {
		if ( PHP_OS_FAMILY !== 'Windows' ) {
			Sf_Test::skip( 'only Windows keeps a folder with an open file from moving' );
		}
		list( , $content, $db ) = sf_restored( $base . '/undobusy' );
		$tables                 = $db->tables;
		file_put_contents( $content . '/plugins/newone/data.bin', 'x' );
		$process = sf_hold_open( $content . '/plugins/newone/data.bin', $base . '/undobusy.flag', 30.0 );
		try {
			$error = '';
			try {
				\SiteFerry\Import\Undo_Copy::undo();
			} catch ( Job_Exception $e ) {
				$error = $e->getMessage();
			}
			Sf_Test::ok( false !== strpos( $error, 'wp-content/plugins/newone is in use' ), 'says which item: ' . $error );
			Sf_Test::same( array( 'backup one', 'backup theme', 'backup helper', 'backup media', 'backup newone' ), sf_site( $content ), 'the site is unchanged:' );
			Sf_Test::same( $tables, $db->tables, 'the tables are unchanged:' );
			Sf_Test::ok( ! is_file( Maintenance::file() ), 'maintenance mode is off' );
			Sf_Test::ok( is_array( \SiteFerry\Import\Import::undo_point() ), 'it can still be undone' );
		} finally {
			sf_end( $process );
		}
		Sf_Test::same( array(), \SiteFerry\Import\Undo_Copy::undo()['left'], 'once closed, it undoes:' );
		Sf_Test::same( array( 'own one', 'own theme', 'own helper', 'own media', '' ), sf_site( $content ), 'the site is as it was:' );
	}
);

Sf_Test::run(
	'keeping the restore, or the days running out, removes the kept copy after',
	static function () use ( $base ) {
		list( $job, $content, $db ) = sf_restored( $base . '/keep' );
		\SiteFerry\Import\Undo_Copy::dismiss();
		Sf_Test::same( null, \SiteFerry\Import\Import::undo_point(), 'no undo point:' );
		Sf_Test::same( true, \SiteFerry\Import\Undo_Copy::work( 30.0 ), 'cleanup done:' );
		Sf_Test::ok( ! is_dir( $job->path( 'rollback' ) ) && ! in_array( 'sfo0000a1_posts', $db->tables, true ), 'the kept files and tables are gone: ' . implode( ',', $db->tables ) );
		Sf_Test::same( array( 'backup one', 'backup theme', 'backup helper', 'backup media', 'backup newone' ), sf_site( $content ), 'the restore stays:' );

		list( $job, , $db ) = sf_restored( $base . '/expire' );
		$GLOBALS['sf_options'][ \SiteFerry\Import\Import::UNDO_OPTION ]['time'] = time() - 8 * DAY_IN_SECONDS;
		Sf_Test::same( null, \SiteFerry\Import\Import::undo_point(), 'no undo point once the days are up:' );
		\SiteFerry\Import\Undo_Copy::work( 30.0 );
		Sf_Test::ok( ! isset( $GLOBALS['sf_options'][ \SiteFerry\Import\Import::UNDO_OPTION ] ), 'the cleanup drops it' );
		Sf_Test::ok( ! is_dir( $job->path( 'rollback' ) ) && ! in_array( 'sfo0000a1_posts', $db->tables, true ), 'and removes the kept copy' );
	}
);

Sf_Test::run(
	'the cleanup removes only what is inside SiteFerry\'s job folder, a slice at a time',
	static function () use ( $base ) {
		list( $job, $content ) = sf_restored( $base . '/outside' );
		$GLOBALS['sf_options'][ \SiteFerry\Import\Undo_Copy::QUEUE ] = array();
		\SiteFerry\Import\Undo_Copy::queue( $content . '/plugins/one' );
		\SiteFerry\Import\Undo_Copy::queue( $content . '/uploads/siteferry-0123456789ab/jobs/../../2024' );
		\SiteFerry\Import\Undo_Copy::queue( '', 'wp_' );
		Sf_Test::same( array(), \SiteFerry\Import\Undo_Copy::queued(), 'nothing outside is queued:' );
		for ( $i = 0; $i < 300; $i++ ) {
			sf_item( $job->path( 'rollback' ) . '/many/' . $i, 'x' );
		}
		\SiteFerry\Import\Undo_Copy::queue( $job->path( 'rollback' ) );
		$slices = 0;
		while ( ! \SiteFerry\Import\Undo_Copy::work( 0.0 ) && $slices < 5000 ) {
			++$slices;
		}
		Sf_Test::ok( ! is_dir( $job->path( 'rollback' ) ), 'removed in ' . ( $slices + 1 ) . ' slices' );
		Sf_Test::same( 'backup one', sf_whose( $content . '/plugins/one' ), 'what was outside stays:' );
	}
);

exit( Sf_Test::finish( 'test-swap-rollback' ) );
