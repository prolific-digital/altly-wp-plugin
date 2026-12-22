<?php
/**
 * Moves data from older versions, by itself, on the first request after an update.
 *
 * @package Altly
 */

namespace Altly;

defined( 'ABSPATH' ) || exit;

/**
 * Versioned, idempotent steps. Nothing here contacts Altly or spends credits.
 */
final class Upgrade {

	const OPTION  = 'altly_data_version';
	const CURRENT = 2;

	/** Is the data in its current shape? One autoloaded option, no query. */
	public static function is_current() {
		return self::CURRENT <= (int) get_option( self::OPTION, 0 );
	}

	/**
	 * Bring the data up to date if needed.
	 *
	 * @param bool $force Check the table and schedule even when current.
	 */
	public static function maybe_run( $force = false ) {
		if ( ! $force && self::is_current() ) {
			if ( is_admin() ) {
				Schedule::ensure_hourly();
			}
			return;
		}
		if ( ! Queue::install() ) {
			return; // No table: stay on the old version and try again next time.
		}
		if ( $force || ! self::is_current() ) {
			// Also when current: a site that went back to 1.1.x and returned has new markers.
			self::adopt_old_markers( false );
		}
		if ( ! self::is_current() ) {
			if ( false !== get_option( Credentials::OPTION ) ) {
				self::stop_autoloading( Credentials::OPTION );
			}
			update_option( self::OPTION, self::CURRENT, true );
			/**
			 * Data from an older version was moved.
			 *
			 * @since 1.2.0
			 * @param int $version New data version.
			 */
			do_action( 'altly/upgrade/finished', self::CURRENT );
		}
		Schedule::ensure_hourly();
	}

	/**
	 * Versions 0.0.1 and 1.1.x marked images as queued in postmeta, and skipped them
	 * for ever if no answer came. Move those markers to the work list as "legacy".
	 * They are not sent again until somebody runs the recovery.
	 *
	 * @param bool $dry_run Only count.
	 * @return array{markers:int,without_text:int}
	 */
	public static function adopt_old_markers( $dry_run ) {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- one-off, set-based migration on our own table and meta key.
		$from   = "FROM {$wpdb->postmeta} q JOIN {$wpdb->posts} p ON p.ID = q.post_id AND p.post_type = 'attachment'
			LEFT JOIN {$wpdb->postmeta} a ON a.post_id = q.post_id AND a.meta_key = '_wp_attachment_image_alt' AND TRIM(a.meta_value) <> ''
			WHERE q.meta_key = '_altly_queued' AND a.post_id IS NULL";
		$counts = array(
			'markers'      => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_altly_queued'" ),
			'without_text' => (int) $wpdb->get_var( "SELECT COUNT(DISTINCT q.post_id) {$from}" ),
		);
		if ( ! $dry_run && $counts['markers'] ) {
			$table = Queue::table();
			$moved = $wpdb->query( "INSERT IGNORE INTO {$table} (attachment_id, status) SELECT DISTINCT q.post_id, 'legacy' {$from}" );
			if ( false !== $moved ) {
				$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key = '_altly_queued'" );
				self::flush_meta_cache();
			}
			Settings::update_state( array( 'legacy' => Queue::counts()['legacy'] ) );
		}
		// phpcs:enable
		return $counts;
	}

	/** Direct deletes bypass the object cache (Redis and others). */
	private static function flush_meta_cache() {
		if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_group' ) ) {
			wp_cache_flush_group( 'post_meta' );
		} elseif ( wp_using_ext_object_cache() ) {
			wp_cache_flush();
		}
	}

	/**
	 * The API key was autoloaded into every page view before 1.2.0.
	 *
	 * @param string $option Option name.
	 */
	private static function stop_autoloading( $option ) {
		if ( function_exists( 'wp_set_option_autoload' ) ) {
			wp_set_option_autoload( $option, false );
			return;
		}
		$value = get_option( $option );
		delete_option( $option );
		add_option( $option, $value, '', false );
	}
}
