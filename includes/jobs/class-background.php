<?php
/**
 * Downloads that go on without the page.
 *
 * @package SiteFerry
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

namespace SiteFerry\Jobs;

use SiteFerry\Schedule\Schedule;
use SiteFerry\Security\Secret_Exception;
use SiteFerry\Security\Secrets;
use SiteFerry\Security\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps a job going when nobody has the page open: every slice, whoever ran it, ends with a
 * non-blocking request from the site to itself for the next one. An open page still asks for slices
 * too (the job's lock lets one through), so nothing is lost where a site cannot reach itself; there,
 * WP-Cron looks every five minutes and carries on.
 *
 * One job at a time, as everywhere in SiteFerry. Its token is kept encrypted until it ends.
 */
final class Background {

	const OPTION = 'siteferry_background_job';
	const HOOK   = 'siteferry_background_watchdog';

	/** Seconds of work a cron request does itself. */
	const SLICE_SECONDS = 20.0;

	/**
	 * Seconds of work per request to the site itself. Short: a server with few PHP workers makes other
	 * visitors (and the page that shows the progress) wait for the end of one.
	 */
	const REQUEST_SECONDS = 6;

	/** Cron leaves a job alone that made progress this recently: requests keep it going. */
	const QUIET_AFTER = 60;

	/** After this long without progress a job no longer counts as active, and is left alone. */
	const GIVE_UP_AFTER = 3600;

	/**
	 * Hooks the cron event.
	 */
	public static function register(): void {
		add_action( self::HOOK, array( self::class, 'on_watchdog' ) );
	}

	/**
	 * From now on this job goes on by itself.
	 *
	 * @param Job    $job   The job.
	 * @param string $token Its token.
	 */
	public static function adopt( Job $job, string $token ): void {
		try {
			$secret = Secrets::site()->encrypt( $token );
		} catch ( Secret_Exception $e ) {
			return; // The page drives it, as long as it is open.
		}
		update_option(
			self::OPTION,
			array(
				'job'   => $job->id(),
				'token' => $secret,
			),
			false
		);
		if ( false === wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + 300, Schedule::WATCH_INTERVAL, self::HOOK );
		}
	}

	/**
	 * After a slice of any job: one that goes on by itself asks for its next slice.
	 *
	 * @param Job $job The job.
	 */
	public static function after_slice( Job $job ): void {
		$record = self::record();
		if ( null === $record || $record['job'] !== $job->id() ) {
			return;
		}
		if ( $job->finished() ) {
			self::forget( $job->id() );
			return;
		}
		if ( Runner::stopping( $job ) ) {
			return; // Someone is waiting to cancel it: the next slice would take the lock first.
		}
		self::kick( $job->id(), $record['token'], self::REQUEST_SECONDS );
	}

	/**
	 * Asks this site for the next slice of a job, without waiting for the answer.
	 *
	 * @param string $id      Job id.
	 * @param string $token   The job token, encrypted.
	 * @param int    $seconds Seconds of work to ask for (0: as long as the server allows).
	 */
	public static function kick( string $id, string $token, int $seconds = 0 ): void {
		try {
			$token = Secrets::site()->decrypt( $token );
		} catch ( Secret_Exception $e ) {
			return; // The watchdog carries on.
		}
		self::post( 'siteferry/v1/jobs/' . $id . '/run', $token, $seconds > 0 ? array( 'seconds' => $seconds ) : array() );
	}

	/**
	 * Asks this site to read a packing job's next files ahead, in parallel (see Pack_Step::read_ahead).
	 * Only a job whose requests come from the site itself has its token here; others go without.
	 *
	 * @param Job $job     The job.
	 * @param int $offset  Where the packing is in files.list.
	 * @param int $helpers How many requests.
	 * @param int $seconds How long each may read.
	 */
	public static function read_ahead( Job $job, int $offset, int $helpers, int $seconds ): void {
		$record = self::record();
		if ( null === $record || $record['job'] !== $job->id() ) {
			$record = Schedule::state()['current'];
		}
		if ( ! is_array( $record ) || $record['job'] !== $job->id() ) {
			return;
		}
		try {
			$token = Secrets::site()->decrypt( (string) $record['token'] );
		} catch ( Secret_Exception $e ) {
			return;
		}
		for ( $part = 0; $part < $helpers; $part++ ) {
			self::post(
				'siteferry/v1/jobs/' . $job->id() . '/read-ahead',
				$token,
				array(
					'offset'  => $offset,
					'part'    => $part,
					'parts'   => $helpers,
					'seconds' => $seconds,
				)
			);
		}
	}

	/**
	 * Sends a request from this site to itself, without waiting for the answer.
	 *
	 * @param string $route REST route.
	 * @param string $token The job token.
	 * @param array  $body  Fields.
	 */
	private static function post( string $route, string $token, array $body ): void {
		wp_remote_post(
			rest_url( $route ),
			array(
				'blocking'  => false,
				'timeout'   => 1,
				'headers'   => array( 'X-SiteFerry-Job' => $token ),
				'body'      => $body,
				'cookies'   => array(),
				// As WordPress does for its own cron requests to the site.
				'sslverify' => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
			)
		);
	}

	/**
	 * Cron, every five minutes while such a job runs: carries it on when its requests have stopped.
	 */
	public static function on_watchdog(): void {
		$record = self::record();
		if ( null === $record ) {
			wp_unschedule_hook( self::HOOK );
			return;
		}
		try {
			$job = Job::load( Storage::jobs_dir(), $record['job'] );
		} catch ( Job_Exception $e ) {
			self::forget( $record['job'] );
			return;
		}
		$quiet = time() - $job->updated();
		if ( $job->finished() || $quiet > self::GIVE_UP_AFTER ) {
			self::forget( $job->id() );
			return;
		}
		if ( $quiet < self::QUIET_AFTER ) {
			return;
		}
		ignore_user_abort( true );
		try {
			Runner::run_slice( $job, new Slice_Budget( self::SLICE_SECONDS ) );
		} catch ( Job_Exception $e ) {
			return; // Busy: another request is running it, and will hand it on.
		}
		self::after_slice( $job );
	}

	/**
	 * Forgets the job (it ended, or was cancelled) and stops the cron event.
	 *
	 * @param string $id Job id.
	 */
	public static function forget( string $id ): void {
		$record = self::record();
		if ( null !== $record && $record['job'] === $id ) {
			delete_option( self::OPTION );
			wp_unschedule_hook( self::HOOK );
		}
	}

	/**
	 * The job that goes on by itself: job (id) and token (encrypted), or null.
	 */
	private static function record(): ?array {
		$record = get_option( self::OPTION, null );
		return is_array( $record ) && isset( $record['job'], $record['token'] ) && is_string( $record['job'] ) && is_string( $record['token'] ) ? $record : null;
	}
}
