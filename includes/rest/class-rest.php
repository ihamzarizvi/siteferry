<?php
/**
 * REST API: siteferry/v1.
 *
 * @package SiteFerry
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

namespace SiteFerry\Rest;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text: they are returned as JSON (the admin page shows them with textContent), printed by WP-CLI or sent in plain-text emails, never echoed into HTML.

use SiteFerry\Archive\Archive_Exception;
use SiteFerry\Archive\Io;
use SiteFerry\Backups;
use SiteFerry\Check\Check;
use SiteFerry\Contents;
use SiteFerry\Database\Dumper;
use SiteFerry\Export\Export;
use SiteFerry\Import\Import;
use SiteFerry\Import\Upload;
use SiteFerry\Jobs\Job;
use SiteFerry\Jobs\Job_Exception;
use SiteFerry\Jobs\Runner;
use SiteFerry\Jobs\Slice_Budget;
use SiteFerry\Requirements;
use SiteFerry\Schedule\Schedule;
use SiteFerry\Security\Caps;
use SiteFerry\Security\Storage;
use SiteFerry\Storage\Destinations;
use SiteFerry\Storage\Storage_Exception;
use SiteFerry\Storage\Transfer;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Routes for the admin screen.
 *
 * Every route has a permission callback: one of SiteFerry's capabilities (Security\Caps: view,
 * backup, restore, settings; administrators hold all), with WordPress's REST nonce checked by the
 * cookie authentication. The job routes also accept the job's own token
 * in the X-SiteFerry-Job header, compared with hash_equals(): an import replaces the users table,
 * after which the admin's login no longer exists, yet the job must be able to finish. The same
 * header lets these requests through SiteFerry's maintenance mode. Confirming an import needs
 * both the restore capability and the token.
 */
final class Rest {

	const NS = 'siteferry/v1';

	/** A job token only works while the job has made progress within this many seconds. */
	const TOKEN_MAX_AGE = 86400;

	const ID   = '(?P<id>[a-f0-9]{16})';
	const UP   = '(?P<id>[a-f0-9]{24})';
	const NAME = '(?P<name>[A-Za-z0-9._-]+)';
	const DEST = '(?P<dest>[a-z0-9]{1,20})';

	/**
	 * Hooks route registration.
	 */
	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
	}

	/**
	 * Registers the routes.
	 */
	public static function routes(): void {
		// SiteFerry's capabilities (Security\Caps); administrators always hold all of them.
		$view     = static function (): bool {
			return Caps::can( Caps::VIEW );
		};
		$backup   = static function (): bool {
			return Caps::can( Caps::BACKUP );
		};
		$restore  = static function (): bool {
			return Caps::can( Caps::RESTORE );
		};
		$settings = static function (): bool {
			return Caps::can( Caps::SETTINGS );
		};
		// Google's file picker also serves to choose a backup to restore.
		$picker   = static function (): bool {
			return Caps::can( Caps::SETTINGS ) || Caps::can( Caps::RESTORE );
		};
		$job      =array( self::class, 'can_drive_job' );
		$stop     = array( self::class, 'can_stop_job' );
		$confirm  = array( self::class, 'can_confirm' );
		$key      = array( self::class, 'can_receive' );
		$fix      = array( self::class, 'can_fix_checklist' );

		$routes = array(
			array( '/status', WP_REST_Server::READABLE, 'status', $view ),
			array( '/bar', WP_REST_Server::READABLE, 'bar', $view ),
			array( '/tables', WP_REST_Server::READABLE, 'tables', $backup ),
			array( '/backups', WP_REST_Server::READABLE, 'backups', $view ),
			array( '/backups/compare', WP_REST_Server::READABLE, 'compare_backups', $view ),
			array( '/labels', WP_REST_Server::READABLE, 'labels', $view ),
			array( '/labels/' . self::NAME, WP_REST_Server::CREATABLE, 'save_label', $backup ),
			array( '/backups/' . self::NAME, WP_REST_Server::DELETABLE, 'delete_backup', $restore ),
			array( '/backups/' . self::NAME . '/download', WP_REST_Server::READABLE, 'download', $backup ),
			array( '/backups/' . self::NAME . '/contents', WP_REST_Server::READABLE, 'contents_of', $view ),
			array( '/backups/' . self::NAME . '/extract', WP_REST_Server::CREATABLE, 'extract_site', $backup ),
			array( '/checks', WP_REST_Server::READABLE, 'checks', $view ),
			array( '/space', WP_REST_Server::READABLE, 'space', $view ),
			array( '/backups/' . self::NAME . '/unlock', WP_REST_Server::CREATABLE, 'unlock_backup', $view ),
			array( '/checks', WP_REST_Server::CREATABLE, 'start_check', $backup ),
			array( '/backups/' . self::NAME . '/file', WP_REST_Server::READABLE, 'backup_file', $backup ),
			array( '/backups/' . self::NAME . '/restore-file', WP_REST_Server::CREATABLE, 'restore_file', $restore ),
			array( '/backups/' . self::NAME . '/posts', WP_REST_Server::READABLE, 'backup_posts', $restore ),
			array( '/backups/' . self::NAME . '/posts/(?P<post>[0-9]{1,20})/restore', WP_REST_Server::CREATABLE, 'restore_post', $restore ),
			array( '/undo/(?P<token>[a-f0-9]{24})', WP_REST_Server::CREATABLE, 'undo_single', $restore ),
			array( '/exports', WP_REST_Server::CREATABLE, 'start_export', $backup ),
			array( '/imports', WP_REST_Server::CREATABLE, 'start_import', $restore ),
			array( '/jobs', WP_REST_Server::READABLE, 'jobs', $view ),
			array( '/activity/csv', WP_REST_Server::READABLE, 'activity_csv', $view ),
			array( '/jobs/' . self::ID, WP_REST_Server::READABLE, 'job', $job ),
			array( '/jobs/' . self::ID . '/run', WP_REST_Server::CREATABLE, 'run', $job ),
			array( '/jobs/' . self::ID . '/read-ahead', WP_REST_Server::CREATABLE, 'read_ahead', $job ),
			array( '/jobs/' . self::ID . '/confirm', WP_REST_Server::CREATABLE, 'confirm', $confirm ),
			array( '/jobs/' . self::ID . '/cancel', WP_REST_Server::CREATABLE, 'cancel', $stop ),
			array( '/jobs/' . self::ID . '/rollback', WP_REST_Server::CREATABLE, 'retry_rollback', $restore ),
			array( '/jobs/' . self::ID . '/log', WP_REST_Server::READABLE, 'log', $view ),
			array( '/uploads', WP_REST_Server::READABLE, 'uploads', $backup ),
			array( '/uploads/new', WP_REST_Server::CREATABLE, 'start_upload', $backup ),
			array( '/uploads/' . self::UP, WP_REST_Server::READABLE, 'upload', $backup ),
			array( '/uploads/' . self::UP . '/chunk', WP_REST_Server::CREATABLE, 'chunk', $backup ),
			array( '/uploads/' . self::UP . '/finish', WP_REST_Server::CREATABLE, 'finish_upload', $backup ),
			array( '/uploads/' . self::UP . '/cancel', WP_REST_Server::CREATABLE, 'cancel_upload', $backup ),
			array( '/storage', WP_REST_Server::READABLE, 'storage', $view ),
			array( '/storage/' . self::DEST, WP_REST_Server::CREATABLE, 'save_storage', $settings ),
			array( '/storage/' . self::DEST, WP_REST_Server::DELETABLE, 'remove_storage', $settings ),
			array( '/storage/' . self::DEST . '/test', WP_REST_Server::CREATABLE, 'test_storage', $settings ),
			array( '/storage/' . self::DEST . '/test', WP_REST_Server::READABLE, 'test_progress', $settings ),
			array( '/storage/gdrive/picker', WP_REST_Server::READABLE, 'gdrive_picker', $picker ),
			array( '/storage/gdrive/find', WP_REST_Server::READABLE, 'gdrive_find', $restore ),
			array( '/storage/gdrive/fetch-file', WP_REST_Server::CREATABLE, 'start_fetch_drive_file', $restore ),
			array( '/fetch-link', WP_REST_Server::CREATABLE, 'start_fetch_link', $restore ),
			array( '/storage/' . self::DEST . '/backups', WP_REST_Server::READABLE, 'remote_backups', $view ),
			array( '/storage/' . self::DEST . '/backups/' . self::NAME, WP_REST_Server::DELETABLE, 'delete_remote', $restore ),
			array( '/storage/' . self::DEST . '/send', WP_REST_Server::CREATABLE, 'start_send', $backup ),
			array( '/storage/' . self::DEST . '/fetch', WP_REST_Server::CREATABLE, 'start_fetch', $backup ),
			array( '/storage/' . self::DEST . '/authorize', WP_REST_Server::CREATABLE, 'authorize_storage', $settings ),
			array( '/storage/' . self::DEST . '/connect', WP_REST_Server::CREATABLE, 'connect_storage', $settings ),
			array( '/storage/' . self::DEST . '/disconnect', WP_REST_Server::CREATABLE, 'disconnect_storage', $settings ),
			array( '/schedule', WP_REST_Server::READABLE, 'schedule', $view ),
			array( '/schedule', WP_REST_Server::CREATABLE, 'save_schedule', $settings ),
			array( '/schedule/run', WP_REST_Server::CREATABLE, 'run_schedule', $settings ),
			array( '/schedule/retention', WP_REST_Server::READABLE, 'schedule_retention', $settings ),
			array( '/schedule/alerts', WP_REST_Server::CREATABLE, 'save_alerts', $settings ),
			array( '/schedule/alerts', WP_REST_Server::DELETABLE, 'remove_alerts', $settings ),
			array( '/schedule/password-test', WP_REST_Server::CREATABLE, 'test_password', $settings ),
			array( '/schedule/password-advice', WP_REST_Server::DELETABLE, 'dismiss_password_advice', $settings ),
			array( '/schedule/password-reminder', WP_REST_Server::DELETABLE, 'snooze_password_reminder', $settings ),
			array( '/forecast', WP_REST_Server::READABLE, 'forecast', $backup ),
			array( '/undo/dismiss', WP_REST_Server::CREATABLE, 'dismiss_undo', $restore ),
			array( '/undo/restore', WP_REST_Server::CREATABLE, 'undo_restore', $restore ),
			array( '/review', WP_REST_Server::CREATABLE, 'answer_review', $view ),
			array( '/reset', WP_REST_Server::READABLE, 'reset', $restore ),
			array( '/reset', WP_REST_Server::CREATABLE, 'start_reset', $restore ),
			array( '/domain', WP_REST_Server::READABLE, 'domain', $restore ),
			array( '/domain', WP_REST_Server::CREATABLE, 'start_domain', $restore ),
			array( '/domain/check', WP_REST_Server::CREATABLE, 'check_domain', $restore ),
			// Asked by this site itself through a new address, with a one-time secret; says only yes or no.
			array( '/domain/hello', WP_REST_Server::READABLE, 'domain_hello', '__return_true' ),
			array( '/staging', WP_REST_Server::READABLE, 'staging', $view ),
			array( '/staging', WP_REST_Server::CREATABLE, 'start_staging', $settings ),
			array( '/staging/delete', WP_REST_Server::CREATABLE, 'delete_staging', $restore ),
			array( '/staging/compare', WP_REST_Server::CREATABLE, 'compare_staging', $restore ),
			array( '/staging/push', WP_REST_Server::CREATABLE, 'push_staging', $restore ),
			array( '/checklist', WP_REST_Server::READABLE, 'checklist', $view ),
			array( '/checklist/dismiss', WP_REST_Server::CREATABLE, 'dismiss_checklist', $view ),
			array( '/checklist/fix/(?P<item>[a-z_]{1,20})', WP_REST_Server::CREATABLE, 'fix_checklist', $fix ),
			array( '/choices', WP_REST_Server::CREATABLE, 'save_choices', $backup ),
			array( '/choices', WP_REST_Server::DELETABLE, 'reset_choices', $backup ),
			array( '/receive', WP_REST_Server::READABLE, 'receive_status', $settings ),
			array( '/receive', WP_REST_Server::CREATABLE, 'receive_key', $settings ),
			array( '/receive', WP_REST_Server::DELETABLE, 'receive_cancel', $settings ),
			array( '/move/check', WP_REST_Server::CREATABLE, 'move_check', $settings ),
			array( '/move/send', WP_REST_Server::CREATABLE, 'move_send', $settings ),
			array( '/access', WP_REST_Server::READABLE, 'access', $settings ),
			array( '/access', WP_REST_Server::CREATABLE, 'save_access', $settings ),
			// The site being moved here, with the key only (no login on this site).
			array( '/move/hello', WP_REST_Server::READABLE, 'move_hello', $key ),
			array( '/move/start', WP_REST_Server::CREATABLE, 'move_start', $key ),
			array( '/move/chunk', WP_REST_Server::CREATABLE, 'move_chunk', $key ),
			array( '/move/finish', WP_REST_Server::CREATABLE, 'move_finish', $key ),
		);

		// Several methods on one path become several endpoints of one route.
		$endpoints = array();
		foreach ( $routes as list( $path, $methods, $callback, $permission ) ) {
			$endpoints[ $path ][] = array(
				'methods'             => $methods,
				'callback'            => self::guard( $callback ),
				'permission_callback' => $permission,
			);
		}
		foreach ( $endpoints as $path => $list ) {
			register_rest_route( self::NS, $path, $list );
		}
	}

	/**
	 * Remembers the current user's choices for "Back up now" (never a password).
	 *
	 * @param WP_REST_Request $request Request with the choices as JSON.
	 */
	public static function save_choices( WP_REST_Request $request ): array {
		return \SiteFerry\Admin\Choices::save( get_current_user_id(), (array) $request->get_json_params() );
	}

	/**
	 * Back to the default choices for "Back up now" (the whole site, to this server).
	 */
	public static function reset_choices(): array {
		return \SiteFerry\Admin\Choices::save( get_current_user_id(), array() );
	}

	/**
	 * Receiving a site: whether a key waits, how far a backup has arrived, what arrived.
	 */
	public static function receive_status(): array {
		return \SiteFerry\Move\Receiver::status();
	}

	/**
	 * Makes a new key for receiving a site (any earlier one stops working).
	 *
	 * @param WP_REST_Request $request Request with "hours" (optional).
	 */
	public static function receive_key( WP_REST_Request $request ): array {
		$params = (array) $request->get_json_params();
		return \SiteFerry\Move\Receiver::create( isset( $params['hours'] ) ? (int) $params['hours'] : \SiteFerry\Move\Receiver::HOURS ) + \SiteFerry\Move\Receiver::status();
	}

	/**
	 * Drops the key and anything half-received.
	 */
	public static function receive_cancel(): array {
		\SiteFerry\Move\Receiver::cancel();
		return \SiteFerry\Move\Receiver::status();
	}

	/**
	 * Moving this site: what the key's site says about itself.
	 *
	 * @param WP_REST_Request $request Request with "key".
	 */
	public static function move_check( WP_REST_Request $request ): array {
		$params = (array) $request->get_json_params();
		return \SiteFerry\Move\Sender::hello( \SiteFerry\Move\Sender::parse( isset( $params['key'] ) ? (string) $params['key'] : '' ) );
	}

	/**
	 * Moving this site: starts the backup that is then sent to the key's site.
	 *
	 * @param WP_REST_Request $request Request with "key" and "keep_local".
	 */
	public static function move_send( WP_REST_Request $request ): array {
		self::assert_idle();
		$params = (array) $request->get_json_params();
		list( $job, $token ) = \SiteFerry\Move\Sender::start( isset( $params['key'] ) ? (string) $params['key'] : '', ! empty( $params['keep_local'] ) );
		\SiteFerry\Jobs\Background::adopt( $job, $token ); // It goes on when the page is closed.
		return array(
			'job'   => $job->summary(),
			'token' => $token,
		);
	}

	/**
	 * For the sending site (with the key): about this site.
	 */
	public static function move_hello(): array {
		return \SiteFerry\Move\Receiver::hello();
	}

	/**
	 * For the sending site: starts (or resumes) receiving its backup.
	 *
	 * @param WP_REST_Request $request Request with "name", "size" and "from".
	 */
	public static function move_start( WP_REST_Request $request ): array {
		$params = (array) $request->get_json_params();
		return \SiteFerry\Move\Receiver::start( isset( $params['name'] ) ? (string) $params['name'] : '', isset( $params['size'] ) ? (int) $params['size'] : 0, isset( $params['from'] ) ? (string) $params['from'] : '' );
	}

	/**
	 * For the sending site: one chunk (raw body; X-SiteFerry-Offset and X-SiteFerry-Sha256).
	 *
	 * @param WP_REST_Request $request Request.
	 * @throws Job_Exception On a missing offset.
	 */
	public static function move_chunk( WP_REST_Request $request ): array {
		$offset = (string) $request->get_header( 'x_siteferry_offset' );
		if ( ! preg_match( '/^[0-9]{1,18}$/', $offset ) ) {
			throw new Job_Exception( __( 'Missing or invalid chunk offset.', 'siteferry' ), Job_Exception::STEP );
		}
		return \SiteFerry\Move\Receiver::chunk( (int) $offset, $request->get_body(), (string) $request->get_header( 'x_siteferry_sha256' ) );
	}

	/**
	 * For the sending site: the backup is complete; it joins the list.
	 */
	public static function move_finish(): array {
		return \SiteFerry\Move\Receiver::finish();
	}

	/**
	 * Permission for the move routes: the key that "Receive a site" made, and nothing else.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public static function can_receive( WP_REST_Request $request ): bool {
		return \SiteFerry\Move\Receiver::accepts( (string) $request->get_header( 'x_siteferry_move' ) );
	}

	/**
	 * The password given, or the one kept for a backup that arrived with a move key.
	 *
	 * @param array  $params Request parameters.
	 * @param string $name   Backup name.
	 */
	private static function password( array $params, string $name ): string {
		if ( isset( $params['password'] ) && is_string( $params['password'] ) && '' !== $params['password'] ) {
			return $params['password'];
		}
		return (string) \SiteFerry\Move\Receiver::password_for( $name );
	}
	/**
	 * Permission: anyone who may use SiteFerry at all (seeing it is the least).
	 */
	public static function can_manage(): bool {
		// On a network: super admins, on its main site (Caps::can()).
		return Caps::can( Caps::VIEW );
	}

	/**
	 * Permission to follow and advance a job: someone who may see SiteFerry, or a request carrying
	 * this job's token (an import replaces the users table, after which the login is gone).
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public static function can_drive_job( WP_REST_Request $request ): bool {
		return Caps::can( Caps::VIEW ) || null !== self::job_from_token( $request );
	}

	/**
	 * Permission to stop a job: someone who may make backups or restore, or the job's token.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public static function can_stop_job( WP_REST_Request $request ): bool {
		return Caps::can( Caps::BACKUP ) || Caps::can( Caps::RESTORE ) || null !== self::job_from_token( $request );
	}

	/**
	 * Permission: someone who may restore and also holds this job's token.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public static function can_confirm( WP_REST_Request $request ): bool {
		return Caps::can( Caps::RESTORE ) && null !== self::job_from_token( $request );
	}

	/**
	 * Whether the typed password is the automatic backups' one (never sends the stored one back).
	 *
	 * @param WP_REST_Request $request Request with "password".
	 */
	public static function test_password( WP_REST_Request $request ): \WP_REST_Response {
		$params   = (array) $request->get_json_params();
		$password = isset( $params['password'] ) && is_string( $params['password'] ) ? $params['password'] : '';
		$response = new \WP_REST_Response( array( 'ok' => '' !== $password && \SiteFerry\Schedule\Password_Check::test( get_current_user_id(), $password ) ) );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/**
	 * "Not now" for the advice to protect copies sent to storages.
	 */
	public static function dismiss_password_advice(): array {
		\SiteFerry\Schedule\Password_Check::dismiss_advice( get_current_user_id() );
		return array( 'dismissed' => true );
	}

	/**
	 * The answer to "Rate SiteFerry": rated, never, or later.
	 *
	 * @param WP_REST_Request $request Request with answer.
	 */
	public static function answer_review( WP_REST_Request $request ) {
		$answer = (string) $request->get_param( 'answer' );
		if ( ! \SiteFerry\Review::answer( $answer ) ) {
			return new \WP_Error( 'siteferry_review', __( 'Unknown answer.', 'siteferry' ), array( 'status' => 400 ) );
		}
		return array( 'answer' => $answer );
	}

	/**
	 * "Remind me next month" for the password reminder.
	 */
	public static function snooze_password_reminder(): array {
		\SiteFerry\Schedule\Password_Check::snooze( get_current_user_id() );
		return array( 'snoozed' => true );
	}

	/**
	 * Who may use SiteFerry: roles and what each may do (administrators always may do everything).
	 */
	public static function access(): array {
		return array(
			'network' => is_multisite(),
			'roles'   => is_multisite() ? array() : Caps::roles(),
		);
	}

	/**
	 * Sets what roles may do in SiteFerry.
	 *
	 * @param WP_REST_Request $request Request with "roles": role => {view, backup, restore, settings}.
	 * @throws Job_Exception On a network, or an unknown role.
	 */
	public static function save_access( WP_REST_Request $request ): array {
		if ( is_multisite() ) {
			throw new Job_Exception( __( 'On a network only network administrators use SiteFerry; roles cannot be given access.', 'siteferry' ), Job_Exception::STEP );
		}
		$params = (array) $request->get_json_params();
		try {
			Caps::set( isset( $params['roles'] ) && is_array( $params['roles'] ) ? $params['roles'] : array() );
		} catch ( \InvalidArgumentException $e ) {
			throw new Job_Exception( __( 'Unknown role.', 'siteferry' ), Job_Exception::STEP );
		}
		return self::access();
	}

	/**
	 * Limits and the active job, for the admin screen.
	 */
	public static function status(): array {
		global $wpdb;
		$active = Job::active( Storage::jobs_dir() );
		\SiteFerry\Import\Undo_Copy::ensure();
		return array(
			'version'  => SITEFERRY_VERSION,
			'compress' => Requirements::can_compress(),
			'chunk'    => self::chunk_size(),
			'prefix'   => $wpdb->prefix,
			'home'     => home_url(),
			'active'   => null === $active ? null : $active->summary(),
			'undo'     => Import::undo_point(),
			'checklist' => \SiteFerry\Checklist::card(),
			'review'    => \SiteFerry\Review::due(),
			'uploads'  => array_map(
				static function ( Upload $upload ): array {
					return $upload->to_array();
				},
				Upload::all( self::uploads_dir() )
			),
		);
	}

	/**
	 * What the admin bar shows about the running (or just ended) job.
	 */
	public static function bar(): \WP_REST_Response {
		$response = new \WP_REST_Response( array( 'shown' => \SiteFerry\Admin\Admin_Bar::current() ) );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/**
	 * Tables an export would include.
	 */
	public static function tables(): array {
		global $wpdb;
		return ( new Dumper( $wpdb ) )->tables( $wpdb->prefix );
	}

	/**
	 * Backups, newest first.
	 */
	public static function backups(): array {
		$list    = array();
		$labels  = \SiteFerry\Labels::all();
		$backups = Backups::in( Storage::backups_dir() );
		// Changes-only backups and the full backups they are built on.
		$bases = array();
		foreach ( $backups as $backup ) {
			$base = \SiteFerry\Incremental::base_of( is_array( $backup['manifest'] ) ? $backup['manifest'] : null );
			if ( null !== $base ) {
				$bases[ $base['name'] ][] = $backup['name'];
			}
		}
		foreach ( $backups as $backup ) {
			$manifest = $backup['manifest'];
			$base     = \SiteFerry\Incremental::base_of( is_array( $manifest ) ? $manifest : null );
			// The label set on this site; otherwise the one the backup was made with.
			$given    = isset( $manifest['options'] ) && is_array( $manifest['options'] ) ? $manifest['options'] : array();
			$label    = isset( $labels[ $backup['name'] ] ) ? $labels[ $backup['name'] ] : \SiteFerry\Labels::normalize( isset( $given['title'] ) ? $given['title'] : '', isset( $given['note'] ) ? $given['note'] : '', isset( $given['tags'] ) ? $given['tags'] : array() );
			$list[]   = array(
				'title'     => $label['title'],
				'note'      => $label['note'],
				'tags'      => $label['tags'],
				'name'      => $backup['name'],
				'size'      => $backup['size'],
				'modified'  => $backup['modified'],
				'created'   => null === $manifest ? null : $manifest['created'],
				'source'    => null === $manifest ? null : $manifest['site']['home'],
				'wordpress' => null === $manifest ? null : $manifest['versions']['wordpress'],
				'format'    => \SiteFerry\Wpress\Wpress::is_name( $backup['name'] ) ? 'wpress' : 'siteferry',
				'contents'  => null === $manifest ? null : self::contents( $manifest ),
				'holds'     => null === $manifest ? null : Backups::holds( $manifest ),
				'error'     => $backup['error'],
				'encrypted' => $backup['encrypted'],
				// A backup moved here with a key opens without asking for a password.
				'unlocked'  => $backup['encrypted'] && null !== \SiteFerry\Move\Receiver::password_for( $backup['name'] ),
				// Changes only: the full backup it is built on (and whether it is here), and what it holds itself.
				'base'      => null === $base ? null : array(
					'name'    => $base['name'],
					'created' => $base['created'],
					'present' => is_file( dirname( $backup['file'] ) . '/' . $base['name'] ),
					'changes' => isset( $manifest['changes']['files'] ) ? (int) $manifest['changes']['files'] : null,
					'deleted' => isset( $manifest['deleted'] ) ? count( (array) $manifest['deleted'] ) : 0,
				),
				'dependents' => isset( $bases[ $backup['name'] ] ) ? $bases[ $backup['name'] ] : array(),
				'can_be_base' => null === $backup['error'] && is_array( $manifest ) && null === \SiteFerry\Incremental::unsuitable_base( $backup['file'], $manifest ),
			);
		}
		return $list;
	}

	/**
	 * Every backup label (file name => title, note, tags), for backups on storage too.
	 */
	public static function labels(): array {
		return \SiteFerry\Labels::all();
	}

	/**
	 * Sets a backup's name, note and tags; all empty removes the label.
	 *
	 * @param WP_REST_Request $request Request with title, note and tags.
	 */
	public static function save_label( WP_REST_Request $request ): array {
		$params = (array) $request->get_json_params();
		$label  = \SiteFerry\Labels::set(
			(string) $request['name'],
			isset( $params['title'] ) ? $params['title'] : '',
			isset( $params['note'] ) ? $params['note'] : '',
			isset( $params['tags'] ) ? $params['tags'] : array()
		);
		return array(
			'name'  => (string) $request['name'],
			'label' => $label,
		);
	}

	/**
	 * What a backup holds, in a few words ("Whole site", "Without media and plugins"), from the
	 * export options in its manifest; null when the manifest does not say (.wpress backups).
	 *
	 * @param array $manifest Manifest.
	 */
	private static function contents( array $manifest ): ?string {
		if ( ! isset( $manifest['options'] ) || ! is_array( $manifest['options'] ) || array() === $manifest['options'] ) {
			return null;
		}
		$options = $manifest['options'];
		$missing = array();
		foreach (
			array(
				'exclude_media'   => __( 'media', 'siteferry' ),
				'exclude_plugins' => __( 'plugins', 'siteferry' ),
				'exclude_themes'  => __( 'themes', 'siteferry' ),
			) as $key => $label
		) {
			if ( ! empty( $options[ $key ] ) ) {
				$missing[] = $label;
			}
		}
		if ( ! empty( $options['exclude_tables'] ) ) {
			$missing[] = __( 'some tables', 'siteferry' );
		}
		if ( array() === $missing ) {
			return __( 'Whole site', 'siteferry' );
		}
		/* translators: %s: list of left-out parts, such as "media and plugins" */
		return sprintf( __( 'Without %s', 'siteferry' ), wp_sprintf_l( '%l', $missing ) );
	}

	/**
	 * Deletes a backup.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public static function delete_backup( WP_REST_Request $request ): array {
		$path = Backups::path( Storage::backups_dir(), (string) $request['name'] );
		\SiteFerry\Incremental::guard_delete( basename( $path ) ); // Not while changes-only backups need it.
		if ( ! Io::quiet(
			static function () use ( $path ) {
				return unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			}
		) ) {
			throw new Job_Exception( __( 'The backup could not be deleted.', 'siteferry' ), Job_Exception::STEP );
		}
		Contents::forget( (string) $request['name'] );
		Check::forget( (string) $request['name'], Check::LOCAL );
		\SiteFerry\Move\Receiver::forget_backup( (string) $request['name'] );
		return array( 'deleted' => (string) $request['name'] );
	}

	/**
	 * Streams a backup (supports Range) and ends the request.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public static function download( WP_REST_Request $request ): void {
		$path = Backups::path( Storage::backups_dir(), (string) $request['name'] );
		$part = (int) $request->get_param( 'part' );
		if ( $part > 0 ) {
			// One part of the backup ("<name>.001" and so on), for disks and uploads with a size limit.
			$pieces = \SiteFerry\Storage\Parts::pieces( basename( $path ), (int) filesize( $path ), \SiteFerry\Storage\Parts::normalize_mb( $request->get_param( 'part_mb' ) ) * 1048576 );
			if ( ! isset( $pieces[ $part - 1 ] ) ) {
				throw new Job_Exception( __( 'There is no such part.', 'siteferry' ), Job_Exception::NOT_FOUND );
			}
			list( $file_name, $offset, $length ) = $pieces[ $part - 1 ];
			Backups::stream( $path, $request->get_header( 'range' ), $offset, $length, $file_name );
		}
		Backups::stream( $path, $request->get_header( 'range' ) );
	}

	/**
	 * What is inside a backup on this server: one folder of it ("dir", '' for the top), and at the
	 * top the database's tables. The first calls read the backup's headers (a .tar.gz is
	 * decompressed); until that is done, "complete" is false and the page asks again.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public static function contents_of( WP_REST_Request $request ): array {
		$path  = Backups::path( Storage::backups_dir(), (string) $request['name'] );
		$key   = self::unlocked( $request );
		$index = Contents::index( $path, min( Contents::SECONDS, self::slice_seconds() ), $key );
		$out   = array(
			'name'     => (string) $request['name'],
			'complete' => $index['complete'],
			'read'     => $index['read'],
			'size'     => $index['size'],
			'count'    => count( $index['entries'] ),
			'dir'      => '',
			'entries'  => array(),
			'tables'   => null,
		);
		if ( ! $index['complete'] ) {
			return $out;
		}
		$out['dir']     = trim( (string) $request->get_param( 'dir' ), '/' );
		$out['entries'] = Contents::listing( $index['entries'], $out['dir'] );
		if ( '' === $out['dir'] ) {
			try {
				$manifest      = Backups::manifest( $path, $key );
				$out['tables'] = array_map(
					static function ( array $table ): array {
						return array(
							'name' => (string) $table['name'],
							'rows' => (int) $table['rows'],
						);
					},
					(array) $manifest['database']['tables']
				);
				$out['prefix'] = (string) $manifest['database']['prefix'];
				$base          = \SiteFerry\Incremental::base_of( $manifest );
				$out['base']   = null === $base ? null : $base['name'];
			} catch ( \Throwable $e ) {
				$out['tables'] = null; // A .wpress backup lists its tables only once it is imported.
			}
		}
		return $out;
	}

	/**
	 * The staging copy (or null), why one cannot be made here, and sizes.
	 */
	public static function staging(): array {
		return \SiteFerry\Staging\Staging::overview();
	}

	/**
	 * Starts making a staging copy.
	 *
	 * @param WP_REST_Request $request Request with "folder" and "no_media".
	 */
	public static function start_staging( WP_REST_Request $request ): array {
		self::assert_idle();
		$params = (array) $request->get_json_params();
		list( $job, $token ) = \SiteFerry\Staging\Staging::start( isset( $params['folder'] ) ? (string) $params['folder'] : 'staging', ! empty( $params['no_media'] ) );
		return array(
			'job'   => $job->summary(),
			'token' => $token,
		);
	}

	/**
	 * The after-move checklist, compared with the address this request came in on.
	 */
	public static function checklist(): array {
		$host   = isset( $_SERVER['HTTP_HOST'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) : null;
		$report = \SiteFerry\Checklist::report( $host, is_ssl() );
		$report['card'] = \SiteFerry\Checklist::card();
		return $report;
	}

	/**
	 * Hides the "Check the moved site" card for this user until the next move.
	 */
	public static function dismiss_checklist(): array {
		\SiteFerry\Checklist::dismiss();
		return array( 'dismissed' => true );
	}

	/**
	 * Runs one checklist fix: search and replace as a job, the others at once.
	 *
	 * @param WP_REST_Request $request Request with "item".
	 */
	public static function fix_checklist( WP_REST_Request $request ): array {
		$result = \SiteFerry\Checklist::fix( (string) $request['item'] );
		if ( isset( $result['job'] ) ) {
			return array(
				'job'   => $result['job']->summary(),
				'token' => $result['token'],
			);
		}
		return array( 'done' => (string) $result['done'] );
	}

	/**
	 * Whether the user may run this checklist fix: content changes need restore, settings need
	 * settings; unknown items are refused.
	 *
	 * @param WP_REST_Request $request Request with "item".
	 */
	public static function can_fix_checklist( WP_REST_Request $request ): bool {
		$item = (string) $request['item'];
		return \SiteFerry\Checklist::fixable( $item ) && Caps::can( \SiteFerry\Checklist::FIX_CAPS[ $item ] );
	}

	/**
	 * What resetting this site would remove, and why it cannot be reset if so.
	 */
	public static function reset(): array {
		return \SiteFerry\Reset\Reset::overview();
	}

	/**
	 * Starts a reset: a backup first, then the reset.
	 *
	 * @param WP_REST_Request $request Request with "mode", "parts", "tables" and "confirm" (the site's name).
	 */
	public static function start_reset( WP_REST_Request $request ): array {
		self::assert_idle();
		$params = (array) $request->get_json_params();
		$list   = static function ( string $key ) use ( $params ): array {
			return isset( $params[ $key ] ) && is_array( $params[ $key ] ) ? array_values( array_filter( $params[ $key ], 'is_string' ) ) : array();
		};
		$text   = static function ( string $key ) use ( $params ): string {
			return isset( $params[ $key ] ) && is_string( $params[ $key ] ) ? $params[ $key ] : '';
		};
		list( $job, $token ) = \SiteFerry\Reset\Reset::start( $text( 'mode' ), $list( 'parts' ), $list( 'tables' ), $text( 'confirm' ) );
		return array(
			'job'   => $job->summary(),
			'token' => $token,
		);
	}

	/**
	 * This site's address, and why it cannot be changed here if so.
	 */
	public static function domain(): array {
		return \SiteFerry\Domain\Domain::overview();
	}

	/**
	 * What changing to another address would do, and whether it leads to this site.
	 *
	 * @param WP_REST_Request $request Request with "url".
	 */
	public static function check_domain( WP_REST_Request $request ): array {
		self::slice_seconds(); // More time, where the server allows it.
		return \SiteFerry\Domain\Domain::preview( (string) $request->get_param( 'url' ) );
	}

	/**
	 * Starts changing the address.
	 *
	 * @param WP_REST_Request $request Request with "url", and "force" when it does not lead here yet.
	 */
	public static function start_domain( WP_REST_Request $request ): array {
		self::assert_idle();
		list( $job, $token ) = \SiteFerry\Domain\Domain::start( (string) $request->get_param( 'url' ), rest_sanitize_boolean( $request->get_param( 'force' ) ) );
		return array(
			'job'   => $job->summary(),
			'token' => $token,
		);
	}

	/**
	 * Whether the request reached the site that sent it (see Domain::reach).
	 *
	 * @param WP_REST_Request $request Request with "proof".
	 */
	public static function domain_hello( WP_REST_Request $request ): array {
		$proof = $request->get_param( 'proof' );
		return array( 'here' => is_string( $proof ) && \SiteFerry\Domain\Domain::proves( $proof ) );
	}

	/**
	 * Starts looking for what changed in the staging copy (changes nothing).
	 */
	public static function compare_staging(): array {
		self::assert_idle();
		list( $job, $token ) = \SiteFerry\Staging\Push::start_compare();
		return array(
			'job'   => $job->summary(),
			'token' => $token,
		);
	}

	/**
	 * Starts bringing the staging copy's changes to the live site.
	 *
	 * @param WP_REST_Request $request Request with "database", "files" (true or false) and "conflicts"
	 *                                 (live or copy).
	 */
	public static function push_staging( WP_REST_Request $request ): array {
		self::assert_idle();
		$params = (array) $request->get_json_params();
		list( $job, $token ) = \SiteFerry\Staging\Push::start( ! empty( $params['database'] ), ! empty( $params['files'] ), 'copy' === ( $params['conflicts'] ?? '' ) );
		return array(
			'job'   => $job->summary(),
			'token' => $token,
		);
	}

	/**
	 * Starts deleting the staging copy.
	 */
	public static function delete_staging(): array {
		self::assert_idle();
		list( $job, $token ) = \SiteFerry\Staging\Staging::start_delete();
		return array(
			'job'   => $job->summary(),
			'token' => $token,
		);
	}
	/**
	 * Opens a password-protected backup on this server for "Look inside": checks the password and
	 * returns a token that stands for the key for 15 minutes (the key is kept encrypted with the
	 * site's key; the password is not kept).
	 *
	 * @param WP_REST_Request $request Request with "password".
	 */
	public static function unlock_backup( WP_REST_Request $request ): array {
		$name   = (string) $request['name'];
		$path   = Backups::path( Storage::backups_dir(), $name );
		$params = (array) $request->get_json_params();
		$key    = \SiteFerry\Archive\Crypto::unlock( $path, self::password( $params, $name ) );
		$token  = Storage::random_hex( 16 );
		set_transient( 'siteferry_unlock_' . $token, \SiteFerry\Security\Secrets::site()->encrypt( $name . "\n" . base64_encode( $key ) ), 15 * MINUTE_IN_SECONDS ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		return array(
			'unlock'  => $token,
			'minutes' => 15,
		);
	}

	/**
	 * The key an "unlock" token stands for, if it was made for the backup in the route.
	 *
	 * @param WP_REST_Request $request Request with "unlock".
	 */
	private static function unlocked( WP_REST_Request $request ): ?string {
		return self::key_for( (string) $request->get_param( 'unlock' ), (string) $request['name'] );
	}

	/**
	 * What differs between two backups on this server (?a=&b=, names; unlock_a/unlock_b for
	 * password-protected ones), from the older to the newer. Read only.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public static function compare_backups( WP_REST_Request $request ): WP_REST_Response {
		$a = (string) $request->get_param( 'a' );
		$b = (string) $request->get_param( 'b' );
		foreach ( array( $a, $b ) as $name ) {
			if ( ! preg_match( Backups::SAFE_NAME, $name ) ) {
				throw new Job_Exception( __( 'Choose two backups on this server to compare.', 'siteferry' ), Job_Exception::STEP );
			}
		}
		$out = new WP_REST_Response(
			\SiteFerry\Backup_Compare::files(
				$a,
				$b,
				self::key_for( (string) $request->get_param( 'unlock_a' ), $a ),
				self::key_for( (string) $request->get_param( 'unlock_b' ), $b )
			)
		);
		$out->header( 'Cache-Control', 'no-store' );
		return $out;
	}

	/**
	 * The key an "unlock" token stands for, if it was made for the named backup.
	 *
	 * @param string $token Token.
	 * @param string $for   Backup file name.
	 */
	private static function key_for( string $token, string $for ): ?string {
		if ( ! preg_match( '/^[a-f0-9]{32}$/', $token ) ) {
			return null;
		}
		$sealed = get_transient( 'siteferry_unlock_' . $token );
		if ( ! is_string( $sealed ) ) {
			return null;
		}
		try {
			list( $name, $key ) = array_pad( explode( "\n", \SiteFerry\Security\Secrets::site()->decrypt( $sealed ), 2 ), 2, '' );
		} catch ( \Throwable $e ) {
			return null;
		}
		$key = base64_decode( $key, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		return $name === $for && false !== $key ? $key : null;
	}

	/**
	 * The space report ("fresh" measures again). Until the site is measured, "complete" is false
	 * and the page asks again.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public static function space( WP_REST_Request $request ): array {
		return \SiteFerry\Space::report( min( 15.0, self::slice_seconds() ), (bool) $request->get_param( 'fresh' ) );
	}

	/**
	 * Outcomes of the checks of backup copies: name => place => { time, ok, size, summary }.
	 *
	 * @param WP_REST_Request $request Request (unused).
	 */
	public static function checks( WP_REST_Request $request ): array {
		unset( $request );
		return Check::all();
	}

	/**
	 * Starts checking one copy of a backup: "name", and "place" ("local" or a storage id).
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public static function start_check( WP_REST_Request $request ): array {
		self::assert_idle();
		$params = (array) $request->get_json_params();
		list( $job, $token ) = Check::start(
			isset( $params['name'] ) ? (string) $params['name'] : '',
			isset( $params['place'] ) ? (string) $params['place'] : Check::LOCAL,
			self::password( $params, isset( $params['name'] ) ? (string) $params['name'] : '' )
		);
		return array(
			'job'   => $job->summary(),
			'token' => $token,
		);
	}

	/**
	 * Sends one file from inside a backup on this server ("path" as listed) and ends the request.
	 *
	 * @param WP_REST_Request $request Request.
	 * @throws Job_Exception If there is no such file.
	 */
	public static function backup_file( WP_REST_Request $request ): void {
		$path  = Backups::path( Storage::backups_dir(), (string) $request['name'] );
		$inner = trim( (string) $request->get_param( 'path' ), '/' );
		if ( '' === $inner || strlen( $inner ) > 4096 ) {
			throw new Job_Exception( __( 'That file is not in the backup.', 'siteferry' ), Job_Exception::NOT_FOUND );
		}
		Contents::stream( $path, $inner, self::unlocked( $request ) );
	}

	/**
	 * Restores one file of wp-content from a backup on this server ("path": its path in the
	 * backup); the file there now is kept for undoing.
	 *
	 * @param WP_REST_Request $request Request with "path" (and "unlock" for an encrypted backup).
	 */
	public static function restore_file( WP_REST_Request $request ): array {
		self::assert_idle();
		$path  = Backups::path( Storage::backups_dir(), (string) $request['name'] );
		$inner = (string) $request->get_param( 'path' );
		if ( '' === trim( $inner, '/' ) || strlen( $inner ) > 4096 ) {
			throw new Job_Exception( __( 'That file is not in the backup.', 'siteferry' ), Job_Exception::NOT_FOUND );
		}
		return \SiteFerry\Single_Restore::restore_file( $path, $inner, self::unlocked( $request ) );
	}

	/**
	 * The posts and pages in a backup of this site, with how each is here now.
	 *
	 * @param WP_REST_Request $request Request with "search" (and "unlock").
	 */
	public static function backup_posts( WP_REST_Request $request ): WP_REST_Response {
		$path   = Backups::path( Storage::backups_dir(), (string) $request['name'] );
		$search = substr( trim( (string) $request->get_param( 'search' ) ), 0, 200 );
		$out    = new WP_REST_Response( \SiteFerry\Single_Restore::posts( $path, self::unlocked( $request ), $search ) );
		$out->header( 'Cache-Control', 'no-store' );
		return $out;
	}

	/**
	 * Restores one post (its custom fields and terms too) from a backup of this site.
	 *
	 * @param WP_REST_Request $request Request (and "unlock").
	 */
	public static function restore_post( WP_REST_Request $request ): array {
		self::assert_idle();
		$path = Backups::path( Storage::backups_dir(), (string) $request['name'] );
		return \SiteFerry\Single_Restore::restore_post( $path, (int) $request['post'], self::unlocked( $request ) );
	}

	/**
	 * Undoes the restore of one file or one post.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public static function undo_single( WP_REST_Request $request ): array {
		self::assert_idle();
		return \SiteFerry\Single_Restore::undo( (string) $request['token'] );
	}

	/**
	 * Starts an export.
	 *
	 * @param WP_REST_Request $request Request with export options as JSON.
	 */
	public static function start_export( WP_REST_Request $request ): array {
		self::assert_idle();
		$params  = (array) $request->get_json_params();
		$options = array_intersect_key( $params, array_flip( array( 'title', 'note', 'tags', 'format', 'compress', 'exclude_media', 'exclude_plugins', 'exclude_themes', 'exclude_inactive_plugins', 'exclude_inactive_themes', 'exclude_cache', 'exclude_spam_comments', 'exclude_revisions', 'exclude_tables', 'send_to', 'delete_after_send', 'password', 'changes_since' ) ) );
		list( $job, $token ) = Export::start( $options );
		\SiteFerry\Jobs\Background::adopt( $job, $token ); // It goes on when the page is closed.
		return array(
			'job'   => $job->summary(),
			'token' => $token,
		);
	}

	/**
	 * Starts an import of a stored backup.
	 *
	 * @param WP_REST_Request $request Request with "backup" and import options as JSON.
	 */
	public static function start_import( WP_REST_Request $request ): array {
		self::assert_idle();
		$params  = (array) $request->get_json_params();
		$path    = Backups::path( Storage::backups_dir(), isset( $params['backup'] ) ? (string) $params['backup'] : '' );
		$options = array_intersect_key( $params, array_flip( array( 'replace_url', 'include_mu_plugins', 'include_drop_ins', 'force', 'safety', 'restore_database', 'restore_tables', 'restore_files', 'restore_paths', 'password', 'new_site' ) ) );
		$options['password'] = self::password( $params, basename( $path ) );
		list( $job, $token ) = Import::start( $path, $options );
		return array(
			'job'   => $job->summary(),
			'token' => $token,
		);
	}

	/**
	 * Takes one site out of a network backup on this server, as a new single-site backup. Runs in
	 * this request.
	 *
	 * @param WP_REST_Request $request Request with "site" (its id in the backup's network).
	 */
	public static function extract_site( WP_REST_Request $request ): array {
		self::assert_idle();
		$path   = Backups::path( Storage::backups_dir(), (string) $request['name'] );
		$params = (array) $request->get_json_params();
		$site   = isset( $params['site'] ) ? (int) $params['site'] : 0;
		if ( $site < 1 ) {
			// No site chosen yet: the sites of the backup's network, to choose from.
			$manifest = Backups::manifest( $path, null );
			$network  = isset( $manifest['site']['network'] ) && is_array( $manifest['site']['network'] ) ? $manifest['site']['network'] : null;
			if ( null === $network ) {
				throw new Job_Exception( __( 'This backup is of a single site, not of a network; there is no site to take out of it.', 'siteferry' ), Job_Exception::STEP );
			}
			$scheme = (string) wp_parse_url( (string) $manifest['site']['home'], PHP_URL_SCHEME );
			return array(
				'sites' => array_map(
					static function ( array $blog ) use ( $scheme ): array {
						return array(
							'id'  => (int) $blog['id'],
							'url' => ( '' === $scheme ? 'http' : $scheme ) . '://' . $blog['domain'] . untrailingslashit( (string) $blog['path'] ),
						);
					},
					array_values( (array) $network['blogs'] )
				),
			);
		}
		return array( 'extracted' => \SiteFerry\Network\Extract::run( $path, $site ) );
	}

	/**
	 * Recent jobs.
	 */
	public static function jobs(): array {
		return array_map(
			static function ( Job $job ): array {
				return $job->summary();
			},
			array_slice( Job::all( Storage::jobs_dir() ), 0, 30 )
		);
	}

	/**
	 * The Activity list as a CSV file (a link with the REST nonce in _wpnonce), and ends the request.
	 *
	 * @param WP_REST_Request $request Request with optional "since" (YYYY-MM-DD) and "type".
	 * @throws Job_Exception On a malformed date or type.
	 */
	public static function activity_csv( WP_REST_Request $request ): void {
		$type = (string) $request->get_param( 'type' );
		if ( '' !== $type && ! preg_match( '/^[a-z-]{1,20}$/', $type ) ) {
			throw new Job_Exception( __( 'Unknown kind of activity.', 'siteferry' ), Job_Exception::STEP );
		}
		try {
			$rows = \SiteFerry\Activity::all( (string) $request->get_param( 'since' ), $type );
		} catch ( \InvalidArgumentException $e ) {
			throw new Job_Exception( __( 'Use a date such as 2026-11-01.', 'siteferry' ), Job_Exception::STEP );
		}
		$csv = \SiteFerry\Activity::csv( $rows );
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		status_header( 200 );
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="siteferry-activity-' . gmdate( 'Y-m-d' ) . '.csv"' );
		header( 'Content-Length: ' . strlen( $csv ) );
		header( 'Cache-Control: no-store' );
		header( 'X-Content-Type-Options: nosniff' );
		echo $csv; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a CSV file download, not HTML; cells are quoted and formula-safe.
		exit;
	}

	/**
	 * One job.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public static function job( WP_REST_Request $request ): array {
		return self::load_job( $request )->summary();
	}

	/**
	 * Runs one slice of a job (up to 15 seconds of work) and reports progress.
	 *
	 * An optional "seconds" parameter asks for a shorter slice (for proxies with short timeouts);
	 * it can never raise the server's own limit.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public static function run( WP_REST_Request $request ): array {
		$job     = self::load_job( $request );
		$seconds = self::slice_seconds();
		$asked   = $request->get_param( 'seconds' );
		if ( is_numeric( $asked ) ) {
			$seconds = max( 0.0, min( $seconds, (float) $asked ) );
		}
		ignore_user_abort( true );
		Runner::run_slice( $job, new Slice_Budget( $seconds ) );
		Schedule::after_slice( $job ); // A scheduled backup asks for its next slice itself.
		\SiteFerry\Jobs\Background::after_slice( $job ); // So do a backup, a copy and a download someone started.
		return $job->summary();
	}

	/**
	 * Reads files a backup is about to pack, so they come from the server's memory then. Changes
	 * nothing and returns nothing of them.
	 *
	 * @param WP_REST_Request $request Request with "offset", "part", "parts" and "seconds".
	 */
	public static function read_ahead( WP_REST_Request $request ): array {
		ignore_user_abort( true );
		return array(
			'read' => \SiteFerry\Export\Pack_Step::read_ahead(
				self::load_job( $request ),
				max( 0, (int) $request->get_param( 'offset' ) ),
				max( 0, (int) $request->get_param( 'part' ) ),
				max( 1, (int) $request->get_param( 'parts' ) ),
				new Slice_Budget( min( self::slice_seconds(), max( 1.0, (float) $request->get_param( 'seconds' ) ) ) )
			),
		);
	}

	/**
	 * The backup schedule: settings, next and last run, the running scheduled backup.
	 */
	public static function schedule(): array {
		return Schedule::overview();
	}

	/**
	 * Saves the backup schedule and plans its next run.
	 *
	 * @param WP_REST_Request $request Request with the settings as JSON.
	 */
	public static function save_schedule( WP_REST_Request $request ): array {
		$params = (array) $request->get_json_params();
		Schedule::save( array_intersect_key( $params, Schedule::DEFAULTS ), isset( $params['password'] ) && is_string( $params['password'] ) ? $params['password'] : null );
		return Schedule::overview();
	}

	/**
	 * Saves a Slack or Discord webhook (when one is given) and sends a test message to the channel.
	 *
	 * @param WP_REST_Request $request Request with "url" as JSON.
	 */
	public static function save_alerts( WP_REST_Request $request ): array {
		$params = (array) $request->get_json_params();
		if ( isset( $params['url'] ) && is_string( $params['url'] ) && '' !== trim( $params['url'] ) ) {
			\SiteFerry\Schedule\Alerts::save( $params['url'] );
		}
		\SiteFerry\Schedule\Alerts::test();
		return array( 'alerts' => \SiteFerry\Schedule\Alerts::active() );
	}

	/**
	 * Forgets the channel.
	 */
	public static function remove_alerts(): array {
		\SiteFerry\Schedule\Alerts::save( '' );
		return array( 'alerts' => null );
	}

	/**
	 * What keeping scheduled backups would do after the next run, for the keep values in the
	 * request (not saved). Changes nothing.
	 *
	 * @param WP_REST_Request $request Request with retain_mode, retain, frequency, keep_hourly, keep_daily, keep_weekly, keep_monthly.
	 */
	public static function schedule_retention( WP_REST_Request $request ): array {
		$input = array();
		foreach ( array( 'retain_mode', 'retain', 'frequency', 'keep_hourly', 'keep_daily', 'keep_weekly', 'keep_monthly' ) as $key ) {
			$value = $request->get_param( $key );
			if ( null !== $value && is_scalar( $value ) ) {
				$input[ $key ] = in_array( $key, array( 'retain_mode', 'frequency' ), true ) ? (string) $value : $value;
			}
		}
		return Schedule::retention_preview( $input );
	}

	/**
	 * About how big a backup will be and how long making and sending it will take, from the
	 * uncompressed size the page works out (bytes) and the choices (compress, send_to).
	 *
	 * @param WP_REST_Request $request Request with bytes, compress, send_to.
	 */
	public static function forecast( WP_REST_Request $request ): array {
		$bytes   = $request->get_param( 'bytes' );
		$send_to = $request->get_param( 'send_to' );
		return \SiteFerry\Forecast::estimate(
			is_numeric( $bytes ) ? (int) min( (float) $bytes, (float) PHP_INT_MAX ) : 0,
			array(
				'compress' => filter_var( $request->get_param( 'compress' ), FILTER_VALIDATE_BOOLEAN ),
				'send_to'  => is_string( $send_to ) && preg_match( '/^[a-z0-9_-]{1,40}$/', $send_to ) ? $send_to : '',
			),
			\SiteFerry\Forecast::speeds()
		);
	}

	/**
	 * Starts the scheduled backup now, in the background (the page only watches it).
	 */
	public static function run_schedule(): array {
		$job = Schedule::start_job();
		Schedule::after_slice( $job ); // Hands it to the site's own next request.
		return Schedule::overview() + array( 'job' => $job->summary() );
	}

	/**
	 * Confirms an import that is waiting after its inspection; "safety" (JSON, optional) says
	 * whether to make a safety backup of the site first.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public static function confirm( WP_REST_Request $request ): array {
		$job    = self::load_job( $request );
		$params = (array) $request->get_json_params();
		Import::confirm( $job, array_key_exists( 'safety', $params ) ? (bool) $params['safety'] : null );
		return $job->summary();
	}

	/**
	 * Forgets the offer to undo the last restore: the site as it was before it is removed (after,
	 * by WP-Cron); a safety backup stays in the list.
	 */
	public static function dismiss_undo(): array {
		\SiteFerry\Import\Undo_Copy::dismiss();
		return array( 'undo' => null );
	}

	/**
	 * Undoes the last restore from the site as it was before it, kept on this server. Says what
	 * did not come back (normally nothing).
	 */
	public static function undo_restore(): array {
		$done = \SiteFerry\Import\Undo_Copy::undo();
		return array(
			'undone' => true,
			'left'   => array_slice( $done['left'], 0, 10 ),
			'more'   => max( 0, count( $done['left'] ) - 10 ),
		);
	}

	/**
	 * Cancels an unfinished job (its work is undone).
	 *
	 * With "discard", a restore that was only checked (closed before "Restore now", so nothing on
	 * the site changed) leaves no entry in the History list: its job folder is removed.
	 *
	 * @param WP_REST_Request $request Request, with optional "discard".
	 */
	public static function cancel( WP_REST_Request $request ): array {
		$job     = self::load_job( $request );
		$checked = rest_sanitize_boolean( $request->get_param( 'discard' ) ) && self::only_checked( $job );
		// A slice that is running ends early for it; not a restore's, which may be changing the site.
		Runner::cancel( $job, 'Cancelled.', 'import' === $job->type() ? 0.0 : 8.0 );
		\SiteFerry\Jobs\Background::forget( $job->id() );
		$summary = $job->summary();
		if ( $checked ) {
			Io::remove_tree( $job->dir() );
			$summary['discarded'] = true;
		}
		return $summary;
	}

	/**
	 * Tries again to put back what a failed restore could not put back (a program kept a file
	 * open), and says what is still not back.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public static function retry_rollback( WP_REST_Request $request ): array {
		$job = self::load_job( $request );
		\SiteFerry\Import\Rollback::retry( $job );
		return $job->summary();
	}

	/**
	 * Whether a job is a restore that has not got past its confirmation step (nothing changed yet).
	 *
	 * @param Job $job The job.
	 */
	private static function only_checked( Job $job ): bool {
		if ( 'import' !== $job->type() || $job->finished() || '' !== (string) $job->option( 'parent', '' ) ) {
			return false;
		}
		$confirm = array_search( 'import.confirm', $job->steps(), true );
		return false !== $confirm && $job->step_index() <= $confirm;
	}

	/**
	 * The end of a job's log.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public static function log( WP_REST_Request $request ): array {
		$job  = self::load_job( $request );
		$file = $job->path( 'job.log' );
		$size = is_file( $file ) ? (int) filesize( $file ) : 0;
		$text = '';
		if ( $size > 0 ) {
			$handle = fopen( $file, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			fseek( $handle, max( 0, $size - 262144 ) );
			$text = (string) stream_get_contents( $handle );
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
		return array(
			'id'        => $job->id(),
			'log'       => $text,
			'truncated' => $size > 262144,
		);
	}

	/**
	 * Unfinished uploads (to resume after a page reload).
	 */
	public static function uploads(): array {
		return array_map(
			static function ( Upload $upload ): array {
				return $upload->to_array();
			},
			Upload::all( self::uploads_dir() )
		);
	}

	/**
	 * Starts an upload.
	 *
	 * @param WP_REST_Request $request Request with "name" and "size".
	 */
	public static function start_upload( WP_REST_Request $request ): array {
		$params = (array) $request->get_json_params();
		return Upload::create( self::uploads_dir(), isset( $params['name'] ) ? (string) $params['name'] : '', isset( $params['size'] ) ? (int) $params['size'] : 0 )->to_array();
	}

	/**
	 * One upload.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public static function upload( WP_REST_Request $request ): array {
		return Upload::load( self::uploads_dir(), (string) $request['id'] )->to_array();
	}

	/**
	 * Receives one chunk as the raw request body.
	 *
	 * Headers: X-SiteFerry-Offset (byte offset), X-SiteFerry-Sha256 (hex SHA-256 of the chunk as it
	 * is in the file) and X-SiteFerry-Masked: 1 when the body is XORed with the session's mask.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public static function chunk( WP_REST_Request $request ): array {
		$upload = Upload::load( self::uploads_dir(), (string) $request['id'] );
		$offset = (string) $request->get_header( 'x_siteferry_offset' );
		if ( ! preg_match( '/^[0-9]{1,18}$/', $offset ) ) {
			throw new Job_Exception( __( 'Missing or invalid chunk offset.', 'siteferry' ), Job_Exception::STEP );
		}
		ignore_user_abort( true );
		$body = $request->get_body();
		if ( '1' === (string) $request->get_header( 'x_siteferry_masked' ) ) {
			$body = $upload->unmask( (int) $offset, $body );
		}
		$upload->append( (int) $offset, $body, (string) $request->get_header( 'x_siteferry_sha256' ) );
		return $upload->to_array();
	}

	/**
	 * Checks a complete upload and turns it into a backup.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public static function finish_upload( WP_REST_Request $request ): array {
		$upload = Upload::load( self::uploads_dir(), (string) $request['id'] );
		return array( 'backup' => $upload->finish( Storage::backups_dir() ) );
	}

	/**
	 * Abandons an upload.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public static function cancel_upload( WP_REST_Request $request ): array {
		Upload::load( self::uploads_dir(), (string) $request['id'] )->delete();
		return array( 'cancelled' => (string) $request['id'] );
	}

	/**
	 * Storage destinations: settings without secrets, and which secrets are saved.
	 */
	public static function storage(): array {
		return Destinations::overview();
	}

	/**
	 * Saves a destination's settings (JSON body). Empty secrets keep the saved ones.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public static function save_storage( WP_REST_Request $request ): array {
		Destinations::save( (string) $request['dest'], (array) $request->get_json_params() );
		return self::destination( (string) $request['dest'] );
	}

	/**
	 * Removes a destination's settings and secrets.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public static function remove_storage( WP_REST_Request $request ): array {
		Destinations::remove( (string) $request['dest'] );
		return self::destination( (string) $request['dest'] );
	}

	/**
	 * Tests the saved settings of a destination.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public static function test_storage( WP_REST_Request $request ): array {
		$key = self::test_key( (string) $request['dest'] );
		delete_transient( $key );
		// Each check is kept for a few minutes, for the admin page to show while the test runs.
		\SiteFerry\Storage\Test_Progress::listen(
			static function ( array $progress ) use ( $key ): void {
				set_transient( $key, $progress, 5 * MINUTE_IN_SECONDS );
			}
		);
		// A storage library or server that makes PHP print a notice must not corrupt the answer.
		ob_start();
		$dest = (string) $request['dest'];
		try {
			$lines = Destinations::driver( $dest )->test();
			Destinations::record_test( $dest, true ); // The Storage tab says "Working" from now on.
			return array( 'lines' => $lines );
		} catch ( \Throwable $e ) {
			Destinations::record_test( $dest, false, $e->getMessage() );
			throw $e;
		} finally {
			ob_end_clean();
			\SiteFerry\Storage\Test_Progress::listen( null );
		}
	}

	/**
	 * What the admin page needs to open Google's folder picker: a short-lived Drive access token
	 * (drive.file only), the Picker's API key and the project number. Never cached.
	 */
	public static function gdrive_picker(): WP_REST_Response {
		$driver = Destinations::driver( 'gdrive' );
		if ( ! $driver instanceof \SiteFerry\Storage\Gdrive_Driver ) {
			throw new Job_Exception( __( 'Google Drive is not set up.', 'siteferry' ), Job_Exception::NOT_FOUND );
		}
		$response = new WP_REST_Response( $driver->picker() );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/**
	 * Backups anywhere in the connected Google Drive that SiteFerry may read, to import one here.
	 */
	public static function gdrive_find(): array {
		Destinations::require_ready( 'gdrive' );
		$driver = Destinations::driver( 'gdrive' );
		return array( 'files' => $driver instanceof \SiteFerry\Storage\Gdrive_Driver ? $driver->find() : array() );
	}

	/**
	 * What the admin page shows first, sent along with it so it needs no requests of its own to
	 * appear. A part that cannot be read is left out; the page then asks for it and shows why.
	 *
	 * @return array<string,mixed>
	 */
	public static function first_view(): array {
		$parts = array(
			'status'   => array( self::class, 'status' ),
			'storage'  => array( self::class, 'storage' ),
			'schedule' => array( self::class, 'schedule' ),
			'backups'  => array( self::class, 'backups' ),
			'labels'   => array( self::class, 'labels' ),
			'checks'   => static function () {
				return self::checks( new WP_REST_Request( 'GET', '/' . self::NS . '/checks' ) );
			},
		);
		$out   = array();
		foreach ( $parts as $key => $read ) {
			try {
				$out[ $key ] = $read();
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		}
		$out['now']    = time();
		$out['remote'] = isset( $out['storage'] ) && is_array( $out['storage'] ) ? \SiteFerry\Storage\Remote_Lists::all( $out['storage'] ) : array();
		return $out;
	}

	/**
	 * How far the running connection test of a storage has got: the checks so far.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public static function test_progress( WP_REST_Request $request ): array {
		$progress = get_transient( self::test_key( (string) $request['dest'] ) );
		return is_array( $progress ) ? $progress : array(
			'total' => 0,
			'steps' => array(),
		);
	}

	/**
	 * Transient name of a storage's test progress, per user.
	 *
	 * @param string $dest Destination id.
	 */
	private static function test_key( string $dest ): string {
		return 'siteferry_test_' . get_current_user_id() . '_' . $dest;
	}

	/**
	 * Backups stored at a destination.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public static function remote_backups( WP_REST_Request $request ): array {
		$driver  = Destinations::driver( (string) $request['dest'] );
		$backups = \SiteFerry\Storage\Parts::group( $driver->list() ); // A set of parts is one backup.
		\SiteFerry\Storage\Remote_Lists::remember( (string) $request['dest'], $backups );
		return array(
			'where'   => $driver->describe(),
			'backups' => $backups,
		);
	}

	/**
	 * Deletes a backup at a destination.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public static function delete_remote( WP_REST_Request $request ): array {
		$name = (string) $request['name'];
		if ( ! preg_match( Backups::SAFE_NAME, $name ) ) {
			throw new Job_Exception( __( 'Unknown backup.', 'siteferry' ), Job_Exception::NOT_FOUND );
		}
		$driver = Destinations::driver( (string) $request['dest'] );
		\SiteFerry\Incremental::guard_remote_delete( $driver, $name ); // Not while changes-only backups there need it.
		\SiteFerry\Storage\Parts::delete( $driver, $name );
		Check::forget( $name, (string) $request['dest'] );
		\SiteFerry\Storage\Remote_Lists::forget( (string) $request['dest'], $name );
		return array( 'deleted' => $name );
	}

	/**
	 * Starts sending a stored backup to a destination.
	 *
	 * @param WP_REST_Request $request Request with "backup".
	 */
	public static function start_send( WP_REST_Request $request ): array {
		self::assert_idle();
		$params = (array) $request->get_json_params();
		$path   = Backups::path( Storage::backups_dir(), isset( $params['backup'] ) ? (string) $params['backup'] : '' );
		list( $job, $token ) = Transfer::send( (string) $request['dest'], $path );
		\SiteFerry\Jobs\Background::adopt( $job, $token ); // It goes on when the page is closed.
		return array(
			'job'   => $job->summary(),
			'token' => $token,
		);
	}

	/**
	 * Starts downloading a backup from a destination.
	 *
	 * @param WP_REST_Request $request Request with "name".
	 */
	public static function start_fetch( WP_REST_Request $request ): array {
		self::assert_idle();
		$params = (array) $request->get_json_params();
		list( $job, $token ) = Transfer::fetch( (string) $request['dest'], isset( $params['name'] ) ? (string) $params['name'] : '' );
		\SiteFerry\Jobs\Background::adopt( $job, $token ); // It goes on when the page is closed.
		return array(
			'job'   => $job->summary(),
			'token' => $token,
		);
	}

	/**
	 * Starts downloading a backup from a link (a Google Drive or Dropbox share link, or a direct
	 * link to the file) into the backups folder.
	 *
	 * @param WP_REST_Request $request Request with "url" as JSON.
	 */
	public static function start_fetch_link( WP_REST_Request $request ): array {
		self::assert_idle();
		$params = (array) $request->get_json_params();
		list( $job, $token ) = Transfer::fetch_link( isset( $params['url'] ) ? (string) $params['url'] : '' );
		\SiteFerry\Jobs\Background::adopt( $job, $token ); // It goes on when the page is closed.
		return array(
			'job'   => $job->summary(),
			'token' => $token,
		);
	}

	/**
	 * Starts downloading a file chosen in Google's file picker into the backups folder.
	 *
	 * @param WP_REST_Request $request Request with "id" (the Drive file id) as JSON.
	 */
	public static function start_fetch_drive_file( WP_REST_Request $request ): array {
		self::assert_idle();
		$params = (array) $request->get_json_params();
		list( $job, $token ) = Transfer::fetch_drive_file( isset( $params['id'] ) ? (string) $params['id'] : '' );
		\SiteFerry\Jobs\Background::adopt( $job, $token ); // It goes on when the page is closed.
		return array(
			'job'   => $job->summary(),
			'token' => $token,
		);
	}

	/**
	 * Starts connecting an OAuth storage; the browser then goes to the returned consent URL.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public static function authorize_storage( WP_REST_Request $request ): array {
		return Destinations::authorize( (string) $request['dest'] );
	}

	/**
	 * Finishes connecting an OAuth storage with the code and state the provider sent back to the
	 * SiteFerry page. Only this authenticated POST (administrator, REST nonce, matching one-time
	 * state) saves tokens; the provider's GET redirect itself changes nothing.
	 *
	 * @param WP_REST_Request $request Request with "code" and "state".
	 */
	public static function connect_storage( WP_REST_Request $request ): array {
		$params = (array) $request->get_json_params();
		Destinations::connect(
			(string) $request['dest'],
			isset( $params['code'] ) && is_string( $params['code'] ) ? $params['code'] : '',
			isset( $params['state'] ) && is_string( $params['state'] ) ? $params['state'] : ''
		);
		return self::destination( (string) $request['dest'] );
	}

	/**
	 * Revokes an OAuth connection; the settings stay.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public static function disconnect_storage( WP_REST_Request $request ): array {
		Destinations::disconnect( (string) $request['dest'] );
		return self::destination( (string) $request['dest'] );
	}

	/**
	 * Chunk size for uploads: about 5 MB, but always below post_max_size.
	 */
	public static function chunk_size(): int {
		$post  = wp_convert_hr_to_bytes( (string) ini_get( 'post_max_size' ) );
		$chunk = 5242880;
		if ( $post > 0 ) {
			$chunk = min( $chunk, $post - 262144 );
		}
		return max( 262144, min( $chunk, Upload::MAX_CHUNK ) );
	}

	/**
	 * Wraps a handler: maps SiteFerry exceptions to REST errors with fitting status codes.
	 *
	 * @param string $method Handler name.
	 * @return callable
	 */
	private static function guard( string $method ): callable {
		return static function ( WP_REST_Request $request ) use ( $method ) {
			try {
				$result = call_user_func( array( self::class, $method ), $request );
				return $result instanceof WP_REST_Response ? $result : new WP_REST_Response( $result );
			} catch ( Job_Exception $e ) {
				$status = array(
					Job_Exception::NOT_FOUND => 404,
					Job_Exception::BUSY      => 409,
				);
				return new WP_Error( 'siteferry_error', $e->getMessage(), array( 'status' => isset( $status[ $e->getCode() ] ) ? $status[ $e->getCode() ] : 400 ) );
			} catch ( Archive_Exception $e ) {
				// A password is needed (or was wrong): the admin screen asks for it.
				return new WP_Error( Archive_Exception::LOCKED === $e->getCode() ? 'siteferry_locked' : 'siteferry_error', $e->getMessage(), array( 'status' => 400 ) );
			} catch ( Storage_Exception $e ) {
				// Never 401/403 here: those would read as "your login expired" to the admin screen.
				$status = Storage_Exception::NOT_FOUND === $e->getCode() ? 404 : ( Storage_Exception::TRANSIENT === $e->getCode() ? 502 : 400 );
				return new WP_Error( 'siteferry_storage_error', $e->getMessage(), array( 'status' => $status ) );
			} catch ( \Throwable $e ) {
				return new WP_Error( 'siteferry_error', $e->getMessage(), array( 'status' => 500 ) );
			}
		};
	}

	/**
	 * One destination's overview entry.
	 *
	 * @param string $id Destination id.
	 */
	private static function destination( string $id ): array {
		foreach ( Destinations::overview() as $entry ) {
			if ( $entry['id'] === $id ) {
				return $entry;
			}
		}
		throw new Job_Exception( __( 'Unknown storage.', 'siteferry' ), Job_Exception::NOT_FOUND );
	}

	/**
	 * The job named in the route.
	 *
	 * @param WP_REST_Request $request Request.
	 * @throws Job_Exception If it does not exist.
	 */
	private static function load_job( WP_REST_Request $request ): Job {
		return Job::load( Storage::jobs_dir(), (string) $request['id'] );
	}

	/**
	 * The job named in the route if the request carries its valid, recently used token.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	private static function job_from_token( WP_REST_Request $request ): ?Job {
		$token = (string) $request->get_header( 'x_siteferry_job' );
		if ( ! preg_match( '/^[a-f0-9]{64}$/', $token ) ) {
			return null;
		}
		try {
			$job = self::load_job( $request );
		} catch ( Job_Exception $e ) {
			return null;
		}
		if ( ! $job->check_token( $token ) || time() - $job->updated() > self::TOKEN_MAX_AGE ) {
			return null;
		}
		return $job;
	}

	/**
	 * Refuses to start a job while another one is active.
	 *
	 * @throws Job_Exception If a job is active.
	 */
	private static function assert_idle(): void {
		$active = Job::active( Storage::jobs_dir() );
		if ( null !== $active ) {
			throw new Job_Exception( sprintf( /* translators: 1: a kind of job, such as "export" or "import", 2: the job's ID */ __( 'Another %1$s is still in progress (job %2$s). Finish or cancel it first.', 'siteferry' ), $active->type(), $active->id() ), Job_Exception::BUSY );
		}
	}

	/**
	 * Seconds of work per slice: 15, or half of a short max_execution_time.
	 */
	private static function slice_seconds(): float {
		Io::quiet(
			static function () {
				return set_time_limit( 120 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- a backup or restore slice may need longer than the default limit.
			}
		);
		$limit = (int) ini_get( 'max_execution_time' );
		if ( $limit <= 0 ) {
			return 15.0;
		}
		return (float) max( 3, min( 15, intdiv( $limit, 2 ) ) );
	}

	/**
	 * Folder for upload sessions.
	 */
	private static function uploads_dir(): string {
		return Storage::ensure( Storage::root() . '/uploads' );
	}
}
