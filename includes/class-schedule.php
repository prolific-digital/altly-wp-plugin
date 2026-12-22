<?php
/**
 * When the worker runs.
 *
 * @package Altly
 */

namespace Altly;

defined( 'ABSPATH' ) || exit;

/**
 * An hourly event as the safety net, plus one single event while there is work.
 */
final class Schedule {

	const HOURLY_HOOK = 'altly_sync_results_cron';
	const SOON_HOOK   = 'altly_run_queue';

	/** Make sure the hourly event exists. */
	public static function ensure_hourly() {
		if ( ! wp_next_scheduled( self::HOURLY_HOOK ) ) {
			wp_schedule_event( time() + 300, 'hourly', self::HOURLY_HOOK );
		}
	}

	/**
	 * Run within $delay seconds, unless a run is already due by then. A bulk upload
	 * of any size therefore writes the schedule once.
	 *
	 * @param int $delay Seconds from now.
	 */
	public static function soon( $delay ) {
		$at   = time() + max( 0, (int) $delay );
		$next = wp_next_scheduled( self::SOON_HOOK );
		if ( $next && $next <= $at ) {
			// Already planned. If it is overdue, cron is not running: keep saying so,
			// because the lateness is what makes Worker::rescue() step in.
			Settings::update_state( array( 'due_at' => $next ) );
			return;
		}
		if ( $next ) {
			wp_unschedule_event( $next, self::SOON_HOOK );
		}
		wp_schedule_single_event( $at, self::SOON_HOOK );
		Settings::update_state( array( 'due_at' => $at ) );
	}

	/** Remove both events. */
	public static function clear() {
		wp_clear_scheduled_hook( self::HOURLY_HOOK );
		wp_clear_scheduled_hook( self::SOON_HOOK );
	}

	/**
	 * Has WordPress stopped running scheduled tasks? The hourly event only stays in the
	 * past when nothing runs it. Reads the autoloaded schedule; no query.
	 */
	public static function is_stalled() {
		$state  = Settings::state();
		$hourly = wp_next_scheduled( self::HOURLY_HOOK );
		// Runs from a system cron job ("wp altly run") are fine; runs that had to stand
		// in for WP-Cron are not.
		$working = $state['last_run'] > time() - 3 * HOUR_IN_SECONDS && $state['rescued_at'] < time() - DAY_IN_SECONDS;
		if ( ! ( $hourly && $hourly < time() - 3 * HOUR_IN_SECONDS && ! $working ) && self::overdue() <= HOUR_IN_SECONDS ) {
			return false;
		}
		// On a quiet site everything is late until the first visitor, and this visit may
		// be putting it right. Only a lateness that stays is a problem.
		if ( ! $state['late_since'] ) {
			Settings::update_state( array( 'late_since' => time() ) );
			return false;
		}
		return $state['late_since'] < time() - 30 * MINUTE_IN_SECONDS;
	}

	/**
	 * How late the next run is, in seconds. 0 = on time or nothing planned.
	 */
	public static function overdue() {
		$due = (int) Settings::state()['due_at'];
		return $due ? max( 0, time() - $due ) : 0;
	}
}
