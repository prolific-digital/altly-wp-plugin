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
	 * How late the next run is, in seconds. 0 = on time or nothing planned.
	 */
	public static function overdue() {
		$due = (int) Settings::state()['due_at'];
		return $due ? max( 0, time() - $due ) : 0;
	}
}
