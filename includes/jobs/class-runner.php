<?php
/**
 * Runs jobs one slice at a time.
 *
 * @package SiteFerry
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

namespace SiteFerry\Jobs;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text: they are returned as JSON (the admin page shows them with textContent), printed by WP-CLI or sent in plain-text emails, never echoed into HTML.

defined( 'ABSPATH' ) || exit;

/**
 * Executes the steps of a job within a slice budget.
 *
 * The browser calls "run next slice" repeatedly; WP-CLI calls run_slice() in a loop in one
 * process. Both use the same steps, so they behave the same.
 */
final class Runner {

	/**
	 * Step name => class.
	 *
	 * @var array<string,string>
	 */
	const STEPS = array(
		'export.scan'     => \SiteFerry\Export\Scan_Step::class,
		'export.base'     => \SiteFerry\Export\Base_Step::class,
		'export.database' => \SiteFerry\Export\Database_Step::class,
		'export.pack'     => \SiteFerry\Export\Pack_Step::class,
		'export.finish'   => \SiteFerry\Export\Finish_Step::class,
		'export.wpress'   => \SiteFerry\Wpress\Export_Step::class,
		'export.send'     => \SiteFerry\Storage\Send_Step::class,
		'send.upload'     => \SiteFerry\Storage\Send_Step::class,
		'fetch.download'  => \SiteFerry\Storage\Fetch_Step::class,
		'fetch.link'      => \SiteFerry\Storage\Link_Step::class,
		'import.wpress'   => \SiteFerry\Wpress\Import_Step::class,
		'import.inspect'  => \SiteFerry\Import\Inspect_Step::class,
		'import.confirm'  => \SiteFerry\Import\Confirm_Step::class,
		'import.safety'   => \SiteFerry\Import\Safety_Step::class,
		'import.extract'  => \SiteFerry\Import\Extract_Step::class,
		'import.verify'   => \SiteFerry\Import\Verify_Step::class,
		'import.database' => \SiteFerry\Import\Database_Step::class,
		'import.replace'  => \SiteFerry\Import\Replace_Step::class,
		'import.swap'     => \SiteFerry\Import\Swap_Step::class,
		'import.merge'    => \SiteFerry\Network\Merge_Step::class,
		'import.finish'   => \SiteFerry\Import\Finish_Step::class,
		'schedule.finish' => \SiteFerry\Schedule\Finish_Step::class,
		'check.download'  => \SiteFerry\Storage\Fetch_Step::class,
		'check.verify'    => \SiteFerry\Check\Verify_Step::class,
		'move.send'       => \SiteFerry\Move\Send_Step::class,
		'staging.files'   => \SiteFerry\Staging\Files_Step::class,
		'staging.tables'  => \SiteFerry\Staging\Tables_Step::class,
		'staging.fix'     => \SiteFerry\Staging\Fix_Step::class,
		'staging.finish'  => \SiteFerry\Staging\Finish_Step::class,
		'staging.delete'  => \SiteFerry\Staging\Delete_Step::class,
		'staging.base'    => \SiteFerry\Staging\Base_Step::class,
		'staging.seal'    => \SiteFerry\Staging\Base_Step::class,
		'push.compare'    => \SiteFerry\Staging\Compare_Step::class,
		'push.backup'     => \SiteFerry\Staging\Push_Backup_Step::class,
		'push.files'      => \SiteFerry\Staging\Push_Files_Step::class,
		'push.apply'      => \SiteFerry\Staging\Push_Step::class,
		'checklist.replace' => \SiteFerry\Checklist_Step::class,
		'reset.backup'    => \SiteFerry\Reset\Backup_Step::class,
		'reset.apply'     => \SiteFerry\Reset\Reset_Step::class,
		'domain.copy'     => \SiteFerry\Domain\Copy_Step::class,
		'domain.replace'  => \SiteFerry\Domain\Replace_Step::class,
	);

	/** File in the job folder that asks the running slice to end early, so the job can be cancelled. */
	const STOP = 'stop';

	/**
	 * Steps registered at run time (tests).
	 *
	 * @var array<string,string>
	 */
	private static $extra = array();

	/**
	 * Registers an additional step class.
	 *
	 * @param string $name  Step name.
	 * @param string $class Class implementing Step.
	 */
	public static function register( string $name, string $class ): void {
		self::$extra[ $name ] = $class;
	}

	/**
	 * Runs steps until the job ends or the budget is used up, then saves the job.
	 *
	 * Errors end the job: it is marked failed and every step undoes its work, last step first
	 * (an import puts the old tables and files back before the temporary ones are removed).
	 *
	 * A step may set the job to STATUS_WAITING (an import waiting for confirmation); the slice then
	 * ends and later slices do nothing until the job is set back to pending.
	 *
	 * @param Job          $job    The job.
	 * @param Slice_Budget $budget Work limit.
	 * @throws Job_Exception If another request is running a slice of the same job.
	 */
	public static function run_slice( Job $job, Slice_Budget $budget ): void {
		if ( $job->finished() || Job::STATUS_WAITING === $job->status() ) {
			return;
		}
		if ( ! $job->lock() ) {
			throw new Job_Exception( __( 'This job is already running in another request.', 'siteferry' ), Job_Exception::BUSY );
		}

		$budget->stop_on( $job->path( self::STOP ) );

		try {
			$job->set_status( Job::STATUS_RUNNING );
			while ( null !== ( $name = $job->current_step() ) ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition
				$done = self::make( $name )->run( $job, $budget );
				if ( $done ) {
					$job->advance();
				}
				$job->save();
				if ( ! $done || $budget->exhausted() || Job::STATUS_WAITING === $job->status() ) {
					break;
				}
			}
			if ( null === $job->current_step() ) {
				$job->set_status( Job::STATUS_DONE );
				$job->log( 'info', 'Job finished.' );
			}
		} catch ( \Throwable $e ) {
			$job->fail( $e->getMessage() );
			self::cleanup( $job );
			\SiteFerry\Hooks::action( 'siteferry_job_failed', $job, (string) $job->error() );
		} finally {
			if ( $job->finished() ) {
				\SiteFerry\Security\Archive_Keys::forget( $job ); // A finished job keeps no key.
			}
			$job->save();
			$job->unlock();
		}
	}

	/**
	 * Stops an unfinished job and undoes its work, as a failure would.
	 *
	 * @param Job    $job    The job.
	 * @param string $reason Recorded as the job's error ("Cancelled." when a person cancels it).
	 * @param float  $wait   Seconds to wait for a running slice, which is asked to end early.
	 * @throws Job_Exception If a slice of the job is running right now.
	 */
	public static function cancel( Job $job, string $reason = 'Cancelled.', float $wait = 0.0 ): void {
		if ( $job->finished() ) {
			return;
		}
		$locked = $job->lock();
		if ( ! $locked && $wait > 0 ) {
			$until = microtime( true ) + $wait;
			$stop  = $job->path( self::STOP );
			\SiteFerry\Archive\Io::quiet(
				static function () use ( $stop ) {
					return touch( $stop ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch
				}
			);
			while ( ! $locked && microtime( true ) < $until ) {
				usleep( 100000 );
				$locked = $job->lock();
			}
			$job->delete_file( self::STOP );
		}
		if ( ! $locked ) {
			throw new Job_Exception( __( 'This job is running right now; try again in a moment.', 'siteferry' ), Job_Exception::BUSY );
		}
		try {
			$job->reload(); // The slice that just ended may have got further, or finished.
			if ( $job->finished() ) {
				$job->unlock();
				return;
			}
		} catch ( Job_Exception $e ) {
			$job->unlock();
			throw $e;
		}
		try {
			$job->fail( $reason );
			self::cleanup( $job );
			\SiteFerry\Hooks::action( 'siteferry_job_failed', $job, (string) $job->error() );
		} finally {
			\SiteFerry\Security\Archive_Keys::forget( $job );
			$job->save();
			$job->unlock();
		}
	}

	/**
	 * Whether a request is waiting to cancel this job.
	 *
	 * @param Job $job The job.
	 */
	public static function stopping( Job $job ): bool {
		clearstatcache( true, $job->path( self::STOP ) );
		return is_file( $job->path( self::STOP ) );
	}

	/**
	 * Runs every step's cleanup, last step first.
	 *
	 * @param Job $job The job.
	 */
	private static function cleanup( Job $job ): void {
		foreach ( array_reverse( $job->steps() ) as $name ) {
			try {
				self::make( $name )->cleanup( $job );
			} catch ( \Throwable $e ) {
				$job->log( 'warning', 'Cleanup of ' . $name . ' failed: ' . $e->getMessage() );
			}
		}
	}

	/**
	 * Instantiates a step by name.
	 *
	 * @param string $name Step name.
	 * @throws Job_Exception For unknown names.
	 */
	private static function make( string $name ): Step {
		$steps = self::STEPS + self::$extra;
		if ( ! isset( $steps[ $name ] ) ) {
			throw new Job_Exception( sprintf( /* translators: %s: a file or backup name */ __( 'Unknown job step: %s', 'siteferry' ), $name ), Job_Exception::INVALID );
		}
		$class = $steps[ $name ];
		return new $class();
	}
}
