<?php
/**
 * Slack and Discord addresses and messages, and the verdict of the dashboard box.
 *
 * Run: php tests/test-alerts.php
 *
 * @package SiteFerry
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

require __DIR__ . '/bootstrap.php';

use SiteFerry\Admin\Status;
use SiteFerry\Schedule\Alerts;

foreach ( array( 'DAY_IN_SECONDS' => 86400 ) as $sf_name => $sf_value ) {
	defined( $sf_name ) || define( $sf_name, $sf_value );
}
if ( ! function_exists( 'human_time_diff' ) ) {
	/** Days are enough here. */
	function human_time_diff( int $from, int $to ): string {
		return round( ( $to - $from ) / 86400 ) . ' days';
	}
}

echo "Alerts tests\n";

Sf_Test::run(
	'only webhooks of Slack and Discord are accepted',
	static function () {
		Sf_Test::same( 'slack', Alerts::service( 'https://hooks.slack.com/services/T1/B2/abcdefgh123' ) );
		Sf_Test::same( 'discord', Alerts::service( 'https://discord.com/api/webhooks/123456789/ab_CD-efghijkl' ) );
		Sf_Test::same( 'discord', Alerts::service( 'https://ptb.discord.com/api/v10/webhooks/123456789/ab_CD-efghijkl' ) );
		foreach ( array( '', 'http://hooks.slack.com/services/T1/B2/abcdefgh123', 'https://hooks.slack.com.evil.example/services/T1/B2/abcdefgh', 'https://evil.example/?https://hooks.slack.com/services/T1/B2/abcdefgh', 'https://hooks.slack.com@127.0.0.1/services/T1/B2/abcdef', 'https://discord.com/api/users/1', "https://hooks.slack.com/services/T1/B2/abcdefgh\r\nX: y" ) as $bad ) {
			Sf_Test::same( null, Alerts::service( $bad ), $bad );
		}
	}
);

Sf_Test::run(
	'an error text cannot format, ping or grow without end',
	static function () {
		Sf_Test::same( array( 'text' => "*T &amp; T*\n&lt;!channel&gt;" ), Alerts::payload( 'slack', 'T & T', '<!channel>' ) );
		$discord = Alerts::payload( 'discord', 'T', str_repeat( 'x', 5000 ) . '@everyone' );
		Sf_Test::same( array(), $discord['allowed_mentions']['parse'] );
		Sf_Test::ok( strlen( $discord['content'] ) < 2000, 'short enough for Discord' );
	}
);

Sf_Test::run(
	'the newest backup: only this site\'s, not the quick ones; copies are merged',
	static function () {
		$places = array(
			'local'   => array( array( 'a-example-2026-12-01-aaaaaa.tar', 100 ), array( 'other-2026-12-09-bbbbbb.tar', 900 ), array( 'a-example-2026-12-05-cccccc.tar', 500 ) ),
			'dropbox' => array( array( 'a-example-2026-12-01-aaaaaa.tar', 150 ), array( 'a-example-2026-12-02-dddddd.tar.gz', 200 ) ),
		);
		Sf_Test::same( array( 'time' => 200, 'places' => array( 'dropbox' ) ), Status::newest( 'a-example', $places, array( 'a-example-2026-12-05-cccccc.tar' ) ) );
		Sf_Test::same( array( 'time' => 100, 'places' => array( 'local', 'dropbox' ) ), Status::newest( 'a-example', array( 'local' => array( $places['local'][0] ), 'dropbox' => array( $places['dropbox'][0] ) ), array() ) );
		Sf_Test::same( null, Status::newest( 'a', $places, array() ) );
	}
);

Sf_Test::run(
	'the verdict',
	static function () {
		$now   = 100 * 86400;
		$fresh = array( 'time' => $now - 3600, 'places' => array( 'local', 'dropbox' ) );
		$state = static function ( ...$facts ): string {
			return Status::judge( ...$facts )['state'];
		};
		Sf_Test::same( 'bad', $state( null, true, null, $now ), 'none:' );
		Sf_Test::same( 'good', $state( $fresh, true, array( 'status' => 'done' ), $now ) );
		Sf_Test::same( 'bad', $state( $fresh, true, array( 'status' => 'failed', 'message' => 'x' ), $now ) );
		Sf_Test::same( 'good', $state( $fresh, true, array( 'status' => 'failed', 'message' => 'Cancelled.' ), $now ), 'stopped by someone:' );
		Sf_Test::same( 'warn', $state( $fresh, false, null, $now ), 'by hand only:' );
		Sf_Test::same( 'warn', $state( array( 'places' => array( 'local' ) ) + $fresh, true, null, $now ), 'one place:' );
		Sf_Test::same( 'bad', $state( array( 'time' => $now - 40 * 86400 ) + $fresh, true, null, $now ), 'old:' );
	}
);

exit( Sf_Test::finish( 'test-alerts' ) );
