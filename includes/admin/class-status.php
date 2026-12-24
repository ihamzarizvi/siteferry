<?php
/**
 * Whether this site is backed up, on the WordPress dashboard and in Site Health.
 *
 * @package SiteFerry
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

namespace SiteFerry\Admin;

use SiteFerry\Backups;
use SiteFerry\Schedule\Schedule;
use SiteFerry\Security\Caps;
use SiteFerry\Security\Storage;
use SiteFerry\Storage\Destinations;
use SiteFerry\Storage\Remote_Lists;

defined( 'ABSPATH' ) || exit;

/**
 * Reads only what is known already (file names on this server, the remembered lists of storages,
 * the schedule's state): the dashboard never waits for a storage.
 */
final class Status {

	const GOOD = 'good';
	const WARN = 'warn';
	const BAD  = 'bad';

	/**
	 * Hooks the dashboard box and the Site Health test.
	 */
	public static function register(): void {
		add_action( 'wp_dashboard_setup', array( self::class, 'add_widget' ) );
		add_filter( 'site_status_tests', array( self::class, 'add_test' ) );
	}

	/**
	 * Adds the box for those who may see backups.
	 */
	public static function add_widget(): void {
		if ( Caps::can( Caps::VIEW ) ) {
			wp_add_dashboard_widget( 'siteferry_status', __( 'Backups (SiteFerry)', 'siteferry' ), array( self::class, 'widget' ) );
		}
	}

	/**
	 * Adds the Site Health test.
	 *
	 * @param array $tests Tests.
	 */
	public static function add_test( $tests ): array {
		$tests                                = (array) $tests;
		$tests['direct']['siteferry_backups'] = array(
			'label' => __( 'Backups', 'siteferry' ),
			'test'  => array( self::class, 'site_health' ),
		);
		return $tests;
	}

	/**
	 * The newest backup of this site: time and where it is.
	 *
	 * @param string   $label  What this site's backup names start with.
	 * @param array[]  $places Place name => list of [name, time].
	 * @param string[] $skip   Names that do not count (quick backups before updates).
	 * @return array{time:int,places:string[]}|null
	 */
	public static function newest( string $label, array $places, array $skip ): ?array {
		$found = array();
		foreach ( $places as $place => $files ) {
			foreach ( $files as list( $name, $time ) ) {
				if ( in_array( $name, $skip, true ) || ! preg_match( '/^' . preg_quote( $label, '/' ) . '-\d{4}-\d\d-\d\d-/', $name ) ) {
					continue;
				}
				$found[ $name ]['time']     = min( $time, $found[ $name ]['time'] ?? $time ); // A copy is newer than its backup.
				$found[ $name ]['places'][] = (string) $place;
			}
		}
		$newest = null;
		foreach ( $found as $one ) {
			if ( null === $newest || $one['time'] > $newest['time'] ) {
				$newest = $one;
			}
		}
		return $newest;
	}

	/**
	 * What to say, from the facts.
	 *
	 * @param array|null $newest  From newest().
	 * @param bool       $enabled Whether automatic backups are on.
	 * @param array|null $last    The last automatic run (status, message, time), or null.
	 * @param int        $now     Current time.
	 * @return array{state:string,title:string,why:string}
	 */
	public static function judge( ?array $newest, bool $enabled, ?array $last, int $now ): array {
		if ( null === $newest ) {
			return array(
				'state' => self::BAD,
				'title' => __( 'This site has no backup yet', 'siteferry' ),
				'why'   => __( 'If something goes wrong, there is nothing to go back to.', 'siteferry' ),
			);
		}
		if ( $enabled && null !== $last && 'failed' === ( $last['status'] ?? '' ) && 'Cancelled.' !== ( $last['message'] ?? '' ) ) {
			return array(
				'state' => self::BAD,
				'title' => __( 'The last automatic backup failed', 'siteferry' ),
				'why'   => (string) ( $last['message'] ?? '' ),
			);
		}
		$age = $now - (int) $newest['time'];
		if ( $age > 35 * DAY_IN_SECONDS ) {
			return array(
				'state' => self::BAD,
				/* translators: %s: how long, such as 2 months */
				'title' => sprintf( __( 'The newest backup is %s old', 'siteferry' ), human_time_diff( (int) $newest['time'], $now ) ),
				'why'   => __( 'Changes made since then would be lost.', 'siteferry' ),
			);
		}
		if ( ! $enabled ) {
			return array(
				'state' => self::WARN,
				'title' => __( 'Backups are made only by hand', 'siteferry' ),
				'why'   => __( 'Turn on automatic backups, so a recent one is always there.', 'siteferry' ),
			);
		}
		if ( array( 'local' ) === $newest['places'] ) {
			return array(
				'state' => self::WARN,
				'title' => __( 'The newest backup is only on this server', 'siteferry' ),
				'why'   => __( 'If the server is lost, the backup is lost with it. Send a copy to a storage too.', 'siteferry' ),
			);
		}
		return array(
			'state' => self::GOOD,
			'title' => __( 'This site is backed up', 'siteferry' ),
			'why'   => '',
		);
	}

	/**
	 * The facts and the verdict.
	 */
	public static function current(): array {
		$places = array( 'local' => array() );
		$dir    = Storage::existing_backups_dir();
		$names  = null === $dir ? array() : scandir( $dir );
		foreach ( is_array( $names ) ? $names : array() as $name ) {
			if ( preg_match( Backups::FILE_PATTERN, $name ) ) {
				$places['local'][] = array( $name, (int) filemtime( $dir . '/' . $name ) );
			}
		}
		foreach ( Remote_Lists::all( Destinations::overview() ) as $id => $list ) {
			foreach ( $list['backups'] as $backup ) {
				$places[ $id ][] = array( (string) ( $backup['name'] ?? '' ), (int) ( $backup['modified'] ?? 0 ) );
			}
		}
		$state = Schedule::state();
		foreach ( $state['runs'] as $run ) {
			foreach ( Schedule::places_of( $run ) as $id ) {
				$places[ $id ][] = array( (string) $run['name'], (int) $run['time'] );
			}
		}
		$label    = (string) preg_replace( '/-\d{4}-\d\d-\d\d-[^-]+$/', '', \SiteFerry\Export\Export::archive_name( home_url(), false ) );
		$newest   = self::newest( $label, $places, array_column( $state['update_runs'], 'name' ) );
		$settings = Schedule::settings();
		$next     = $settings['enabled'] ? wp_next_scheduled( Schedule::HOOK_START ) : false;
		return self::judge( $newest, (bool) $settings['enabled'], is_array( $state['last'] ) ? $state['last'] : null, time() ) + array(
			'newest' => $newest,
			'next'   => false === $next ? null : (int) $next,
		);
	}

	/**
	 * Place names in words.
	 *
	 * @param string[] $places Storage ids, or "local".
	 */
	private static function where( array $places ): string {
		return implode(
			', ',
			array_map(
				static function ( string $place ): string {
					return 'local' === $place ? __( 'this server', 'siteferry' ) : Destinations::short_label( $place );
				},
				array_unique( $places )
			)
		);
	}

	/**
	 * The dashboard box.
	 */
	public static function widget(): void {
		$now  = self::current();
		$icon = array(
			self::GOOD => array( 'yes-alt', '#1a7f37' ),
			self::WARN => array( 'info', '#996800' ),
			self::BAD  => array( 'warning', '#b32d2e' ),
		)[ $now['state'] ];
		$url  = admin_url( 'admin.php?page=siteferry' );
		?>
		<p style="display:flex;gap:8px;align-items:flex-start;margin:4px 0 12px;font-size:14px">
			<span class="dashicons dashicons-<?php echo esc_attr( $icon[0] ); ?>" style="color:<?php echo esc_attr( $icon[1] ); ?>" aria-hidden="true"></span>
			<span><strong><?php echo esc_html( $now['title'] ); ?></strong>
			<?php if ( '' !== $now['why'] ) : ?>
				<br><span style="font-size:13px"><?php echo esc_html( $now['why'] ); ?></span>
			<?php endif; ?>
			</span>
		</p>
		<ul>
			<?php if ( null !== $now['newest'] ) : ?>
				<li>
				<?php
				/* translators: 1: how long ago, such as 5 hours, 2: where it is, such as Dropbox */
				echo esc_html( sprintf( __( 'Newest backup: %1$s ago, on %2$s', 'siteferry' ), human_time_diff( $now['newest']['time'] ), self::where( $now['newest']['places'] ) ) );
				?>
				</li>
			<?php endif; ?>
			<?php if ( null !== $now['next'] ) : ?>
				<li>
				<?php
				/* translators: %s: date and time */
				echo esc_html( sprintf( __( 'Next automatic backup: %s', 'siteferry' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $now['next'] ) ) );
				?>
				</li>
			<?php endif; ?>
		</ul>
		<p>
			<a class="button button-primary" href="<?php echo esc_url( $url ); ?>"><?php esc_html_e( 'Open backups', 'siteferry' ); ?></a>
			<?php if ( null === $now['next'] && Caps::can( Caps::SETTINGS ) ) : ?>
				<a class="button" href="<?php echo esc_url( $url . '#schedule' ); ?>"><?php esc_html_e( 'Turn on automatic backups', 'siteferry' ); ?></a>
			<?php endif; ?>
		</p>
		<?php
	}

	/**
	 * The Site Health result.
	 */
	public static function site_health(): array {
		$now  = self::current();
		$text = '' === $now['why'] ? '' : '<p>' . esc_html( $now['why'] ) . '</p>';
		if ( null !== $now['newest'] ) {
			/* translators: 1: how long ago, such as 5 hours, 2: where it is, such as Dropbox */
			$text .= '<p>' . esc_html( sprintf( __( 'Newest backup: %1$s ago, on %2$s', 'siteferry' ), human_time_diff( $now['newest']['time'] ), self::where( $now['newest']['places'] ) ) ) . '</p>';
		}
		return array(
			'label'       => $now['title'],
			'status'      => self::GOOD === $now['state'] ? 'good' : ( self::BAD === $now['state'] ? 'critical' : 'recommended' ),
			'badge'       => array(
				'label' => __( 'Backups', 'siteferry' ),
				'color' => 'blue',
			),
			'description' => $text,
			'actions'     => '<p><a href="' . esc_url( admin_url( 'admin.php?page=siteferry' ) ) . '">' . esc_html__( 'Open SiteFerry', 'siteferry' ) . '</a></p>',
			'test'        => 'siteferry_backups',
		);
	}
}
