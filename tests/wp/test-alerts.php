<?php
/**
 * Messages to Slack or Discord, and the backup status on the dashboard. Requests are answered here:
 * nothing leaves this computer, and no email is sent. The options are put back at the end.
 *
 *     powershell -File tests\wp-cli.ps1 siteferry-dst --skip-themes eval-file tests/wp/test-alerts.php
 *
 * @package SiteFerry
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

use SiteFerry\Admin\Status;
use SiteFerry\Schedule\Alerts;
use SiteFerry\Schedule\Schedule;

if ( ! defined( 'ABSPATH' ) || ! class_exists( 'SiteFerry\Schedule\Alerts' ) ) {
	echo "Run with wp eval-file where SiteFerry is active.\n";
	exit( 1 );
}
require dirname( __DIR__ ) . '/lib/class-sf-test.php';

global $sf_kept, $sf_posts, $sf_mails, $sf_code;
$sf_kept = array();
foreach ( array( Alerts::OPTION, Schedule::OPTION, Schedule::STATE ) as $sf_name ) {
	$sf_kept[ $sf_name ] = get_option( $sf_name );
}
/** Puts the options back; also when PHP stops the script. */
function sf_al_restore(): void {
	global $sf_kept;
	foreach ( $sf_kept as $name => $value ) {
		if ( false === $value ) {
			delete_option( $name );
		} else {
			update_option( $name, $value, false );
		}
	}
}
register_shutdown_function( 'sf_al_restore' );

$sf_posts = array();
$sf_mails = array();
$sf_code  = 200;
add_filter(
	'pre_http_request',
	static function ( $reply, $args, $url ) {
		global $sf_posts, $sf_code;
		$sf_posts[] = array( $url, json_decode( (string) $args['body'], true ) );
		return array(
			'headers'  => array(),
			'body'     => '',
			'cookies'  => array(),
			'response' => array(
				'code'    => $sf_code,
				'message' => '',
			),
		);
	},
	10,
	3
);
add_filter(
	'pre_wp_mail',
	static function ( $reply, $mail ) {
		global $sf_mails;
		$sf_mails[] = $mail;
		return true;
	},
	10,
	2
);
/** Settings and state for one case; returns what notify() sent: [emails, posts]. */
function sf_al_notify( array $settings, string $outcome, array $state = array() ): array {
	global $sf_posts, $sf_mails;
	$sf_posts = array();
	$sf_mails = array();
	if ( array() !== $settings ) {
		update_option( Schedule::OPTION, $settings + Schedule::DEFAULTS, false );
		update_option( Schedule::STATE, $state, false );
	}
	Schedule::notify( $outcome, array( 'name' => 'x.tar', 'where' => 'Dropbox', 'error' => 'disk <full>' ) );
	return array( count( $sf_mails ), count( $sf_posts ) );
}

echo "Alerts and status tests\n";
$sf_hook = 'https://hooks.slack.com/services/T000/B000/abcdefghijkl';

Sf_Test::run(
	'The address is stored encrypted and never shown',
	static function () use ( $sf_hook ) {
		Alerts::save( $sf_hook );
		Sf_Test::ok( false === strpos( (string) get_option( Alerts::OPTION ), 'slack' ), 'encrypted' );
		Sf_Test::same( 'slack', Alerts::active() );
		Sf_Test::ok( false === strpos( (string) wp_json_encode( Schedule::overview() ), 'hooks.slack' ), 'not in the overview' );
	}
);

Sf_Test::run(
	'Emails and channel messages follow their own settings',
	static function () use ( $sf_hook ) {
		global $sf_posts;
		Sf_Test::same( array( 1, 1 ), sf_al_notify( array( 'notify' => 'failure' ), 'failed' ) );
		Sf_Test::same( $sf_hook, $sf_posts[0][0] );
		Sf_Test::ok( false !== strpos( $sf_posts[0][1]['text'], 'disk &lt;full&gt;' ), $sf_posts[0][1]['text'] );
		Sf_Test::same( array( 0, 1 ), sf_al_notify( array( 'notify' => 'never' ), 'failed' ) );
		Sf_Test::same( array( 0, 0 ), sf_al_notify( array( 'notify' => 'failure' ), 'done' ) );
		Sf_Test::same( array( 0, 1 ), sf_al_notify( array( 'notify' => 'failure', 'alert_on' => 'always' ), 'done' ) );
		Alerts::save( '' );
		Sf_Test::same( array( 1, 0 ), sf_al_notify( array( 'notify' => 'always', 'alert_on' => 'always' ), 'done' ) );
		Alerts::save( $sf_hook );
	}
);

Sf_Test::run(
	'With backups every hour, a failure that goes on is told once a day, and again after a success',
	static function () {
		Sf_Test::same( array( 1, 1 ), sf_al_notify( array( 'frequency' => 'hourly' ), 'failed' ) );
		Sf_Test::same( array( 0, 0 ), sf_al_notify( array(), 'failed' ) );
		sf_al_notify( array(), 'done' );
		Sf_Test::same( array( 1, 1 ), sf_al_notify( array(), 'failed' ) );
	}
);

Sf_Test::run(
	'A webhook that is gone is said so; the message never holds the address',
	static function () {
		global $sf_code;
		$sf_code = 404;
		try {
			Alerts::test();
			Sf_Test::ok( false, 'should fail' );
		} catch ( SiteFerry\Jobs\Job_Exception $e ) {
			Sf_Test::ok( false !== strpos( $e->getMessage(), 'does not exist' ) && false === strpos( $e->getMessage(), 'hooks.' ), $e->getMessage() );
		}
		$sf_code = 200;
	}
);

sf_al_restore();
Sf_Test::run(
	'The dashboard box and Site Health say something about this site',
	static function () {
		$now = Status::current();
		ob_start();
		Status::widget();
		$box = ob_get_clean();
		Sf_Test::ok( false !== strpos( $box, esc_html( $now['title'] ) ), $box );
		$health = Status::site_health();
		Sf_Test::ok( in_array( $health['status'], array( 'good', 'recommended', 'critical' ), true ), $health['status'] );
		Sf_Test::ok( isset( apply_filters( 'site_status_tests', array( 'direct' => array() ) )['direct'] ), 'filter' );
		echo '        ' . $now['title'] . ' | ' . trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( $box ) ) ) . "\n";
	}
);
exit( Sf_Test::finish( 'wp/test-alerts' ) );
