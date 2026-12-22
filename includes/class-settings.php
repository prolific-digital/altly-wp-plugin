<?php
/**
 * Small, autoloaded settings and the worker's state.
 *
 * @package Altly
 */

namespace Altly;

defined( 'ABSPATH' ) || exit;

/**
 * Options. Everything autoloaded here is a few bytes; the API key is not autoloaded.
 */
final class Settings {

	const MODE  = 'altly_default_mode';
	const AUTO  = 'altly_auto_generate';
	const STATE = 'altly_state';

	/** Speed: instant (3 credits) or relaxed (1 credit). */
	public static function mode() {
		return 'relaxed' === get_option( self::MODE, 'instant' ) ? 'relaxed' : 'instant';
	}

	/** Credits one image costs at the current speed. */
	public static function cost() {
		return 'relaxed' === self::mode() ? 1 : 3;
	}

	/**
	 * Save the speed.
	 *
	 * @param string $mode instant or relaxed.
	 */
	public static function set_mode( $mode ) {
		update_option( self::MODE, 'relaxed' === $mode ? 'relaxed' : 'instant', true );
	}

	/** Generate alt text for new uploads? On unless switched off. */
	public static function auto_generate() {
		return 'no' !== get_option( self::AUTO, 'yes' );
	}

	/**
	 * Switch automatic generation on or off.
	 *
	 * @param bool $on New value.
	 */
	public static function set_auto_generate( $on ) {
		update_option( self::AUTO, $on ? 'yes' : 'no', true );
	}

	/**
	 * What the worker remembers between runs.
	 *
	 * @return array
	 */
	public static function state() {
		$state = get_option( self::STATE, array() );
		return array_merge(
			array(
				'due_at'         => 0,  // When the next run was meant to happen.
				'last_run'       => 0,
				'last_ok'        => 0,  // Last time Altly answered normally.
				'paused_until'   => 0,
				'problem'        => '', // bad_key, no_credits, unreachable.
				'problem_at'     => 0,  // When it started.
				'failures'       => 0,  // Consecutive failed contacts.
				'credits'        => null,
				'key'            => '', // Fingerprint of the key the state belongs to.
				'failed'         => 0,
				'legacy'         => 0,
				'host'           => '', // This site's name at Altly; see Plugin::site_host().
				'hosts'          => array(), // Hosts a person or the first run settled on.
				'late_since'     => 0,  // When scheduled tasks were first seen to be late.
				'unconfirmed'    => '', // Host a scheduled run used that nobody confirmed.
				'old_host'       => '',
				'address'        => '', // Stored address when Altly last worked; see Plugin::has_moved().
				'cursor'         => 0,  // Results up to here are not ours.
				'full_pass'      => 0,  // When results were last read from the start.
				'rescued_at'     => 0,  // Last run that stood in for WP-Cron.
				'credits_at'     => 0,
				'unsupported_at' => 0, // Last upload in a format Altly cannot read.
			),
			is_array( $state ) ? $state : array()
		);
	}

	/**
	 * Change part of the state. Reads the stored value first, because an upload, the
	 * worker and the settings screen can all write at about the same time, and the
	 * worker's cached copy may be many seconds old. Writes only real differences.
	 *
	 * @param array $changes Keys to change.
	 */
	public static function update_state( array $changes ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the cached copy may be stale.
		$raw    = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::STATE ) );
		$stored = null === $raw ? array() : maybe_unserialize( $raw );
		$stored = is_array( $stored ) ? $stored : array();
		$merged = array_merge( $stored, $changes );
		if ( $merged === $stored ) {
			return;
		}
		if ( get_option( self::STATE, array() ) !== $stored ) {
			wp_cache_delete( 'alloptions', 'options' ); // Otherwise WordPress compares with the stale copy.
			wp_cache_delete( 'notoptions', 'options' );
		}
		update_option( self::STATE, $merged, true );
	}
}
