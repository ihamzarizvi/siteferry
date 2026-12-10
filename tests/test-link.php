<?php
/**
 * Backups from a link: share links turned into download addresses, the first answer (size,
 * name, refusals), redirects, ranges, and the download job end to end against a fake server.
 *
 * Run: php tests/test-link.php [--keep]
 *
 * @package SiteFerry
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

require __DIR__ . '/bootstrap.php';

use SiteFerry\Archive\Tar_Writer;
use SiteFerry\Jobs\Job;
use SiteFerry\Jobs\Runner;
use SiteFerry\Jobs\Slice_Budget;
use SiteFerry\Storage\Link;
use SiteFerry\Storage\Link_Step;
use SiteFerry\Storage\Storage_Exception;
use SiteFerry\Storage\Transport;

echo "Link tests\n";

if ( ! function_exists( 'size_format' ) ) {
	/**
	 * Stub of WordPress's size_format().
	 *
	 * @param int $bytes Bytes.
	 */
	function size_format( $bytes ) {
		return $bytes . ' B';
	}
}

/**
 * A web server in a closure: function( string $url, array $headers ): array (status, headers, body).
 */
final class Sf_Fake_Http implements Transport {

	/** @var callable */
	private $handler;

	/** @var array Requests seen: [url, headers]. */
	public $seen = array();

	/**
	 * Constructor.
	 *
	 * @param callable $handler Handler.
	 */
	public function __construct( callable $handler ) {
		$this->handler = $handler;
	}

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
		$this->seen[] = array( $url, $headers );
		return call_user_func( $this->handler, $url, $headers ) + array(
			'headers' => array(),
			'body'    => '',
		);
	}
}

/**
 * Serves $data like a file server that answers ranges.
 *
 * @param string $data        File bytes.
 * @param array  $headers     More response headers.
 * @param bool   $ranges      Whether Range is honoured.
 */
function sf_serve( string $data, array $headers = array(), bool $ranges = true ): array {
	return array( 'status' => 200 ) + sf_ranged( $data, '', $headers, $ranges );
}

/**
 * The answer of a file server to a request with an optional Range header.
 *
 * @param string $data    File bytes.
 * @param string $range   Range header.
 * @param array  $headers More response headers.
 * @param bool   $ranges  Whether Range is honoured.
 */
function sf_ranged( string $data, string $range, array $headers = array(), bool $ranges = true ): array {
	$headers += array( 'content-type' => 'application/octet-stream' );
	if ( $ranges && preg_match( '/^bytes=(\d+)-(\d+)$/', $range, $m ) ) {
		$end = min( (int) $m[2], strlen( $data ) - 1 );
		return array(
			'status'  => 206,
			'headers' => $headers + array( 'content-range' => sprintf( 'bytes %d-%d/%d', (int) $m[1], $end, strlen( $data ) ) ),
			'body'    => (string) substr( $data, (int) $m[1], $end - (int) $m[1] + 1 ),
		);
	}
	return array(
		'status'  => 200,
		'headers' => $headers + array( 'content-length' => (string) strlen( $data ) ),
		'body'    => $data,
	);
}

/**
 * Asserts a Storage_Exception with a code and a message containing $text.
 *
 * @param int      $code     Code.
 * @param string   $text     Part of the message.
 * @param callable $callback Code that must throw.
 */
function sf_expect_link_error( int $code, string $text, callable $callback ): void {
	try {
		$callback();
	} catch ( Storage_Exception $e ) {
		Sf_Test::same( $code, $e->getCode(), 'code for "' . $e->getMessage() . '":' );
		Sf_Test::ok( false !== strpos( $e->getMessage(), $text ), 'message mentions "' . $text . '": ' . $e->getMessage() );
		return;
	}
	throw new RuntimeException( 'expected a Storage_Exception mentioning ' . $text );
}

/**
 * A SiteFerry backup (manifest and padding) of about $mb megabytes, as bytes.
 *
 * @param string $dir Work folder.
 * @param int    $mb  Padding in MB.
 */
function sf_link_backup( string $dir, int $mb ): string {
	$file   = $dir . '/b-' . bin2hex( random_bytes( 3 ) ) . '.tar';
	$writer = Tar_Writer::create( $file );
	$writer->add_string( 'siteferry.json', json_encode( array( 'format' => 'siteferry-backup', 'format_version' => 1 ) ) );
	$writer->add_string( 'padding.bin', random_bytes( $mb * 1048576 ) );
	$writer->finish();
	$bytes = (string) file_get_contents( $file );
	unlink( $file );
	return $bytes;
}

Sf_Test::run(
	'share links become download addresses; folders, documents and other schemes are refused',
	static function () {
		$id    = '1AbCdEfGhIjKlMnOpQrStUvWxYz012345';
		$drive = 'https://drive.usercontent.google.com/download?id=' . $id . '&export=download&confirm=t';
		foreach ( array(
			'https://drive.google.com/file/d/' . $id . '/view?usp=sharing',
			'  https://drive.google.com/file/d/' . $id . '/view?usp=drive_link ',
			'https://drive.google.com/file/u/1/d/' . $id . '/view',
			'https://drive.google.com/open?id=' . $id,
			'https://drive.google.com/uc?id=' . $id . '&export=download',
			'https://docs.google.com/uc?export=download&id=' . $id,
			'https://drive.usercontent.google.com/download?id=' . $id,
		) as $link ) {
			Sf_Test::same( array( 'url' => $drive, 'from' => 'Google Drive' ), Link::parse( $link ), trim( $link ) . ':' );
		}
		Sf_Test::same(
			array( 'url' => 'https://www.dropbox.com/scl/fi/a1b2c3/site.tar.gz?rlkey=xyz&st=q&dl=1', 'from' => 'Dropbox' ),
			Link::parse( 'https://www.dropbox.com/scl/fi/a1b2c3/site.tar.gz?rlkey=xyz&st=q&dl=0' ),
			'Dropbox dl=0 becomes dl=1, rlkey kept:'
		);
		Sf_Test::same( 'https://www.dropbox.com/s/abc/site.wpress?dl=1', Link::parse( 'https://dropbox.com/s/abc/site.wpress' )['url'], 'old Dropbox link:' );
		Sf_Test::same( array( 'url' => 'https://example.com/b/site.tar?x=1', 'from' => 'example.com' ), Link::parse( 'https://example.com/b/site.tar?x=1' ), 'other links stay as they are:' );

		sf_expect_link_error( Storage_Exception::CONFIG, 'folder', static function () { Link::parse( 'https://drive.google.com/drive/folders/1AbCdEfGhIjKlMnOp?usp=sharing' ); } );
		sf_expect_link_error( Storage_Exception::CONFIG, 'Google document', static function () { Link::parse( 'https://docs.google.com/document/d/1AbCdEfGhIjKlMnOp/edit' ); } );
		sf_expect_link_error( Storage_Exception::CONFIG, 'Copy link', static function () { Link::parse( 'https://drive.google.com/' ); } );
		sf_expect_link_error( Storage_Exception::CONFIG, 'folder', static function () { Link::parse( 'https://www.dropbox.com/home/Backups' ); } );
		foreach ( array( 'ftp://example.com/site.tar', 'file:///etc/passwd', 'example.com/site.tar', 'javascript:alert(1)', '' ) as $bad ) {
			sf_expect_link_error( Storage_Exception::CONFIG, 'https://', static function () use ( $bad ) { Link::parse( $bad ); } );
		}
	}
);

Sf_Test::run(
	'the first answer gives size and name; redirects are followed; web pages and refusals are reported',
	static function () {
		$data = str_repeat( 'x', 5000 );
		$http = new Sf_Fake_Http(
			static function ( string $url, array $headers ) use ( $data ) {
				$range = isset( $headers['Range'] ) ? $headers['Range'] : '';
				switch ( $url ) {
					case 'https://www.dropbox.com/s/abc/site.tar?dl=1':
						return array( 'status' => 302, 'headers' => array( 'location' => 'https://uc1.dl.dropboxusercontent.com/s/abc/site.tar?dl=1' ) );
					case 'https://uc1.dl.dropboxusercontent.com/s/abc/site.tar?dl=1':
						return array( 'status' => 301, 'headers' => array( 'location' => '/cd/0/get/file' ) );
					case 'https://uc1.dl.dropboxusercontent.com/cd/0/get/file':
						return sf_ranged( $data, $range, array( 'content-disposition' => "attachment; filename=\"site.tar\"; filename*=UTF-8''My%20Site%20%C3%A9.tar" ) );
					case 'https://example.com/dir/plain':
						return sf_ranged( $data, $range, array( 'content-disposition' => 'attachment; filename="plain backup.tar.gz"' ) );
					case 'https://example.com/dir/sub/site.wpress':
						return sf_ranged( $data, $range );
					case 'https://example.com/page':
						return array( 'status' => 200, 'headers' => array( 'content-type' => 'text/html; charset=utf-8' ), 'body' => '<html>' );
					case 'https://example.com/whole.tar':
						return sf_ranged( $data, $range, array(), false );
					case 'https://example.com/private.tar':
						return array( 'status' => 403 );
					case 'https://example.com/gone.tar':
						return array( 'status' => 404 );
					case 'https://example.com/busy.tar':
						return array( 'status' => 503 );
					case 'https://example.com/loop':
						return array( 'status' => 302, 'headers' => array( 'location' => 'loop' ) );
					case 'https://example.com/elsewhere':
						return array( 'status' => 302, 'headers' => array( 'location' => 'ftp://example.com/x.tar' ) );
				}
				return array( 'status' => 404 );
			}
		);
		Sf_Test::same( array( 'size' => 5000, 'name' => 'My Site é.tar' ), Link::probe( $http, 'https://www.dropbox.com/s/abc/site.tar?dl=1', 'Dropbox' ), 'two redirects, then filename*:' );
		Sf_Test::same( 'bytes=0-0', end( $http->seen )[1]['Range'], 'asked for one byte:' );
		Sf_Test::same( array( 'size' => 5000, 'name' => 'plain backup.tar.gz' ), Link::probe( $http, 'https://example.com/dir/plain', 'example.com' ), 'plain filename:' );
		Sf_Test::same( array( 'size' => 5000, 'name' => 'site.wpress' ), Link::probe( $http, 'https://example.com/dir/sub/site.wpress', 'example.com' ), 'name from the address:' );
		Sf_Test::same( substr( $data, 4096, 904 ), Link::range( $http, 'https://www.dropbox.com/s/abc/site.tar?dl=1', 'Dropbox', 4096, 904 ), 'a range through the redirects:' );

		sf_expect_link_error( Storage_Exception::REMOTE, 'web page', static function () use ( $http ) { Link::probe( $http, 'https://example.com/page', 'example.com' ); } );
		sf_expect_link_error( Storage_Exception::REMOTE, 'Anyone with the link', static function () use ( $http ) { Link::probe( $http, 'https://example.com/page', 'Google Drive' ); } );
		sf_expect_link_error( Storage_Exception::REMOTE, 'in pieces', static function () use ( $http ) { Link::probe( $http, 'https://example.com/whole.tar', 'example.com' ); } );
		sf_expect_link_error( Storage_Exception::AUTH, 'Anyone with the link', static function () use ( $http ) { Link::probe( $http, 'https://example.com/private.tar', 'example.com' ); } );
		sf_expect_link_error( Storage_Exception::NOT_FOUND, 'no file', static function () use ( $http ) { Link::probe( $http, 'https://example.com/gone.tar', 'example.com' ); } );
		sf_expect_link_error( Storage_Exception::TRANSIENT, 'HTTP 503', static function () use ( $http ) { Link::probe( $http, 'https://example.com/busy.tar', 'example.com' ); } );
		sf_expect_link_error( Storage_Exception::REMOTE, 'circles', static function () use ( $http ) { Link::probe( $http, 'https://example.com/loop', 'example.com' ); } );
		sf_expect_link_error( Storage_Exception::REMOTE, 'cannot download', static function () use ( $http ) { Link::probe( $http, 'https://example.com/elsewhere', 'example.com' ); } );
		sf_expect_link_error( Storage_Exception::TRANSIENT, 'different part', static function () use ( $http ) { Link::range( $http, 'https://example.com/whole.tar', 'example.com', 10, 10 ); } );
	}
);

Sf_Test::run(
	'the download job reads 8 MB ranges across slices, survives a busy server and keeps the backup under a safe name',
	static function () {
		$jobs    = Sf_Test::temp_dir( 'link-jobs' );
		$backups = Sf_Test::temp_dir( 'link-backups' );
		$data    = sf_link_backup( $jobs, 9 );
		$busy    = 1;
		$http    = new Sf_Fake_Http(
			static function ( string $url, array $headers ) use ( $data, &$busy ) {
				$range = isset( $headers['Range'] ) ? $headers['Range'] : '';
				if ( 'bytes=0-0' !== $range && 0 !== strpos( $range, 'bytes=0-' ) && $busy > 0 ) {
					--$busy;
					return array( 'status' => 503 ); // Once, on the second range: retried.
				}
				return sf_ranged( $data, $range, array( 'content-disposition' => 'attachment; filename="My Old Site (1).tar"' ) );
			}
		);
		$first = Link::probe( $http, 'https://example.com/get', 'example.com' );
		Sf_Test::same( strlen( $data ), $first['size'], 'size:' );

		Link_Step::$transport = $http;
		list( $job ) = Job::create(
			$jobs,
			'fetch',
			array( 'fetch.link' ),
			array(
				'via'        => 'link',
				'url'        => 'https://example.com/get',
				'from'       => 'example.com',
				'name'       => $first['name'],
				'size'       => $first['size'],
				'output_dir' => $backups,
			)
		);
		Runner::run_slice( $job, new Slice_Budget( 0.0 ) );
		Sf_Test::same( 'running', $job->status(), 'after one slice:' );
		Sf_Test::same( 8388608, $job->state( 'fetch' )['offset'], 'one range so far:' );
		Runner::run_slice( $job, Slice_Budget::unlimited() );
		Sf_Test::same( 'done', $job->status(), 'status (' . (string) $job->error() . '):' );
		Sf_Test::same( 0, $busy, 'the busy answer came and was retried:' );
		$name = $job->result()['fetched']['name'];
		Sf_Test::ok( (bool) preg_match( '/^my-old-site-1-\d{4}-\d{2}-\d{2}-[a-f0-9]{12}\.tar$/', $name ), 'safe name: ' . $name );
		Sf_Test::same( hash( 'sha256', $data ), hash_file( 'sha256', $backups . '/' . $name ), 'bytes:' );
		Sf_Test::ok( ! file_exists( $job->path( 'download.part' ) ), 'no download left in the job folder' );
		Link_Step::$transport = null;
	}
);

Sf_Test::run(
	'a file that is not a backup is not kept',
	static function () {
		$jobs    = Sf_Test::temp_dir( 'link-jobs2' );
		$backups = Sf_Test::temp_dir( 'link-backups2' );
		$data    = random_bytes( 20000 );
		Link_Step::$transport = new Sf_Fake_Http(
			static function ( string $url, array $headers ) use ( $data ) {
				return sf_ranged( $data, isset( $headers['Range'] ) ? $headers['Range'] : '' );
			}
		);
		list( $job ) = Job::create(
			$jobs,
			'fetch',
			array( 'fetch.link' ),
			array(
				'via'        => 'link',
				'url'        => 'https://example.com/x.tar',
				'from'       => 'example.com',
				'name'       => 'x.tar',
				'size'       => strlen( $data ),
				'output_dir' => $backups,
			)
		);
		Runner::run_slice( $job, Slice_Budget::unlimited() );
		Sf_Test::same( 'failed', $job->status(), 'status:' );
		Sf_Test::ok( false !== strpos( (string) $job->error(), 'not a backup' ), 'error: ' . $job->error() );
		Sf_Test::same( array(), array_values( array_diff( scandir( $backups ), array( '.', '..' ) ) ), 'nothing in the backups folder:' );
		Link_Step::$transport = null;
	}
);

exit( Sf_Test::finish( 'test-link' ) );
