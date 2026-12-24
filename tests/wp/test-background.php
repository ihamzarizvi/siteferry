<?php
/**
 * Downloads that go on without the page, inside WordPress: every slice asks for the next one, a
 * waiting cancel stops that, WP-Cron carries on where those requests got lost, and nothing is left
 * behind at the end. Also: a download that does not fit on the disk is refused before it starts.
 *
 *     powershell -File tests\wp-cli.ps1 siteferry-dst --skip-themes eval-file tests/wp/test-background.php
 *
 * The requests to the site are caught (pre_http_request); the job folders made here are deleted.
 *
 * @package SiteFerry
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

use SiteFerry\Archive\Io;
use SiteFerry\Jobs\Background;
use SiteFerry\Jobs\Job;
use SiteFerry\Jobs\Job_Exception;
use SiteFerry\Jobs\Runner;
use SiteFerry\Jobs\Slice_Budget;
use SiteFerry\Jobs\Step;
use SiteFerry\Security\Storage;
use SiteFerry\Storage\Transfer;
use SiteFerry\Storage\Transport;

if ( ! defined( 'ABSPATH' ) || ! class_exists( 'SiteFerry\Jobs\Background' ) ) {
	echo "Run with wp eval-file on a site where SiteFerry is active.\n";
	exit( 1 );
}

require dirname( __DIR__ ) . '/lib/class-sf-test.php';

if ( null !== Job::active( Storage::jobs_dir() ) || false !== get_option( Background::OPTION ) ) {
	echo "Another SiteFerry job is active on this site; finish or cancel it first.\n";
	exit( 1 );
}

echo 'Background tests on ' . home_url() . "\n";

/** Counts to three, one per slice. */
final class Sf_Three_Slices implements Step {
	/**
	 * {@inheritDoc}
	 *
	 * @param Job          $job    Job.
	 * @param Slice_Budget $budget Budget.
	 */
	public function run( Job $job, Slice_Budget $budget ): bool {
		$n = 1 + (int) ( $job->state( 'n' )['n'] ?? 0 );
		$job->set_state( 'n', array( 'n' => $n ) );
		return $n >= 3;
	}
	/**
	 * {@inheritDoc}
	 *
	 * @param Job $job Job.
	 */
	public function cleanup( Job $job ): void {}
}
Runner::register( 'test.three', Sf_Three_Slices::class );

$GLOBALS['sf_kicks'] = array();
add_filter(
	'pre_http_request',
	static function ( $answer, $args, $url ) {
		$GLOBALS['sf_kicks'][] = array( $url, $args['headers']['X-SiteFerry-Job'] ?? '' );
		return new WP_Error( 'caught', 'caught' );
	},
	10,
	3
);

$sf_dirs = array();
$sf_new  = static function () use ( &$sf_dirs ): array {
	$made      = Job::create( Storage::jobs_dir(), 'fetch', array( 'test.three' ), array() );
	$sf_dirs[] = $made[0]->dir();
	return $made;
};

Sf_Test::run(
	'every slice asks for the next one with the job token, until the job is done',
	static function () use ( $sf_new ) {
		list( $job, $token ) = $sf_new();
		Background::adopt( $job, $token );
		Sf_Test::ok( false === strpos( (string) wp_json_encode( get_option( Background::OPTION ) ), $token ), 'the token is not stored as it is' );
		Sf_Test::ok( false !== wp_next_scheduled( Background::HOOK ), 'the cron event is there' );
		Runner::run_slice( $job, new Slice_Budget( 0 ) );
		Background::after_slice( $job );
		Sf_Test::same( array( array( rest_url( 'siteferry/v1/jobs/' . $job->id() . '/run' ), $token ) ), $GLOBALS['sf_kicks'] );

		// Someone waits to cancel: no next slice.
		touch( $job->path( Runner::STOP ) );
		Background::after_slice( $job );
		Sf_Test::same( 1, count( $GLOBALS['sf_kicks'] ), 'none while a cancel waits' );
		$job->delete_file( Runner::STOP );

		Runner::run_slice( $job, new Slice_Budget( 0 ) );
		Runner::run_slice( $job, new Slice_Budget( 0 ) );
		Sf_Test::same( Job::STATUS_DONE, $job->status() );
		Background::after_slice( $job );
		Sf_Test::same( 1, count( $GLOBALS['sf_kicks'] ), 'none after the end' );
		Sf_Test::same( false, get_option( Background::OPTION ) );
		Sf_Test::same( false, wp_next_scheduled( Background::HOOK ) );
	}
);

Sf_Test::run(
	'cron leaves a job alone that moves, carries on one that stands still, and forgets one that is gone',
	static function () use ( $sf_new ) {
		$GLOBALS['sf_kicks'] = array();
		list( $job, $token ) = $sf_new();
		Background::adopt( $job, $token );
		Background::on_watchdog();
		Sf_Test::same( array(), Job::load( Storage::jobs_dir(), $job->id() )->state( 'n' ), 'just started: left alone' );

		$data            = json_decode( file_get_contents( $job->path( 'job.json' ) ), true );
		$data['updated'] = time() - 200;
		file_put_contents( $job->path( 'job.json' ), wp_json_encode( $data ) );
		Background::on_watchdog();
		Sf_Test::ok( ! empty( Job::load( Storage::jobs_dir(), $job->id() )->state( 'n' ) ), 'carried on' );
		Sf_Test::same( 1, count( $GLOBALS['sf_kicks'] ), 'and handed to the next request' );

		Io::remove_tree( $job->dir() );
		Background::on_watchdog();
		Sf_Test::same( false, get_option( Background::OPTION ) );
		Sf_Test::same( false, wp_next_scheduled( Background::HOOK ) );
	}
);

Sf_Test::run(
	'a backup started on the page goes on by itself',
	static function () use ( &$sf_dirs ) {
		wp_set_current_user( (int) get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0] );
		$request = new WP_REST_Request( 'POST', '/siteferry/v1/exports' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( array( 'exclude_media' => true ) ) );
		$answer    = rest_do_request( $request )->get_data();
		$job       = Job::load( Storage::jobs_dir(), $answer['job']['id'] );
		$sf_dirs[] = $job->dir();
		$record    = get_option( Background::OPTION );
		Sf_Test::same( $job->id(), $record['job'] );
		Runner::cancel( $job );
		Background::forget( $job->id() );
		Sf_Test::same( false, get_option( Background::OPTION ) );
	}
);

Sf_Test::run(
	'on a slow disk, other requests read the next files ahead; together they read each small file once',
	static function () use ( &$sf_dirs ) {
		$GLOBALS['sf_kicks'] = array();
		list( $job, $token ) = SiteFerry\Export\Export::start( array( 'exclude_media' => true, 'exclude_plugins' => true ) );
		$sf_dirs[]           = $job->dir();
		Background::adopt( $job, $token );
		for ( $i = 0; $i < 200 && 'files' !== ( $job->state( 'pack' )['phase'] ?? '' ); $i++ ) {
			Runner::run_slice( $job, new Slice_Budget( 0.2 ) );
		}
		$pack  = $job->state( 'pack' );
		$small = count( preg_grep( '/^f\t\d{1,5}\t/', file( $job->path( 'files.list' ) ) ) );
		$read  = array();
		foreach ( array( 0, 1 ) as $part ) {
			$read[] = SiteFerry\Export\Pack_Step::read_ahead( $job, 0, $part, 2, new Slice_Budget( 20 ) );
		}
		Sf_Test::ok( array_sum( $read ) >= $small && $small > 10 && abs( $read[0] - $read[1] ) <= 1, "read $read[0] and $read[1] of $small" );
		Sf_Test::ok( SiteFerry\Export\Pack_Step::read_ahead( $job, (int) $pack['list_offset'] + 50, 0, 1, new Slice_Budget( 20 ) ) < array_sum( $read ), 'only from the offset on' );
		Sf_Test::same( array(), $GLOBALS['sf_kicks'], 'none on a fast disk:' );
		$job->set_state( 'pack', array( 'slow' => true ) + $pack );
		Runner::run_slice( $job, new Slice_Budget( 0.01 ) );
		Sf_Test::same( array_fill( 0, 2, array( rest_url( 'siteferry/v1/jobs/' . $job->id() . '/read-ahead' ), $token ) ), $GLOBALS['sf_kicks'] );
		Runner::cancel( $job );
		Background::forget( $job->id() );
		Sf_Test::same( 0, SiteFerry\Export\Pack_Step::read_ahead( $job, 0, 0, 1, new Slice_Budget( 5 ) ), 'none after the end:' );
	}
);

Sf_Test::run(
	'a download that does not fit on the disk is refused before it starts',
	static function () {
		$huge = new class() implements Transport {
			/**
			 * {@inheritDoc}
			 *
			 * @param string $method  Method.
			 * @param string $url     URL.
			 * @param array  $headers Headers.
			 * @param string $body    Body.
			 * @param int    $timeout Seconds.
			 */
			public function request( string $method, string $url, array $headers, string $body = '', int $timeout = 60 ): array {
				return array(
					'status'  => 206,
					'headers' => array(
						'content-range'  => 'bytes 0-0/900000000000000',
						'content-length' => '1',
						'content-type'   => 'application/x-tar',
					),
					'body'    => 'x',
				);
			}
		};
		$before = count( glob( Storage::jobs_dir() . '/*' ) );
		try {
			Transfer::fetch_link( 'https://example.com/site.tar', $huge );
			throw new RuntimeException( 'expected a refusal' );
		} catch ( Job_Exception $e ) {
			Sf_Test::ok( false !== strpos( $e->getMessage(), 'Not enough disk space' ), $e->getMessage() );
		}
		Sf_Test::same( $before, count( glob( Storage::jobs_dir() . '/*' ) ), 'no job was made' );
	}
);

foreach ( $sf_dirs as $sf_dir ) {
	if ( is_dir( $sf_dir ) ) {
		Io::remove_tree( $sf_dir );
	}
}
delete_option( Background::OPTION );
wp_unschedule_hook( Background::HOOK );
exit( Sf_Test::finish( 'wp/test-background' ) );
