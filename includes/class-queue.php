<?php
/**
 * The work list.
 *
 * @package Altly
 */

namespace Altly;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table; its name comes from $wpdb->prefix, and every value is prepared.

/**
 * One row per image Altly is working on. A table of its own, because counting and
 * picking work through postmeta means scanning the whole media library each time.
 *
 * Statuses:
 *   pending  waiting to be sent (at next_at)
 *   sent     at Altly, waiting for the result
 *   failed   given up; see error
 *   legacy   sent by an older plugin version that never got an answer
 *   no_text  Altly answered without a description; a person should look
 *   gone     deleted while at Altly; kept a week to clear the result there
 */
final class Queue {

	/** Table name. */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'altly_queue';
	}

	/** Create or update the table. */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$table} (
			attachment_id bigint(20) unsigned NOT NULL,
			status varchar(10) NOT NULL DEFAULT 'pending',
			sends tinyint(3) unsigned NOT NULL DEFAULT 0,
			errors tinyint(3) unsigned NOT NULL DEFAULT 0,
			next_at int(10) unsigned NOT NULL DEFAULT 0,
			error varchar(32) NOT NULL DEFAULT '',
			PRIMARY KEY  (attachment_id),
			KEY status_next (status,next_at)
			) {$charset};"
		);
		return self::exists();
	}

	/** Does the table exist? */
	public static function exists() {
		global $wpdb;
		return self::table() === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( self::table() ) ) );
	}

	/**
	 * Add one image. An image already in the list is left as it is.
	 *
	 * @param int $attachment_id Attachment id.
	 * @param int $delay         Seconds before it may be sent.
	 * @return bool True when it was added.
	 */
	public static function add( $attachment_id, $delay = 0 ) {
		global $wpdb;
		$table = self::table();
		$query = $wpdb->prepare( "INSERT IGNORE INTO {$table} (attachment_id, status, next_at) VALUES (%d, 'pending', %d)", $attachment_id, time() + $delay );
		$added = $wpdb->query( $query ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above.
		if ( false === $added ) {
			// The table is gone, for example after a partial restore. Create it again; if
			// that fails, the data version stays at 0 and wp-admin shows an error.
			delete_option( Upgrade::OPTION );
			Upgrade::maybe_run();
			$added = $wpdb->query( $query ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above.
		}
		$added = (bool) $added;
		if ( $added ) {
			/**
			 * An image was added to the work list.
			 *
			 * @since 1.2.0
			 * @param int $attachment_id Attachment id.
			 */
			do_action( 'altly/image/queued', (int) $attachment_id );
		}
		return $added;
	}

	/**
	 * The part of a query that finds supported images without alt text.
	 *
	 * NOT IN, not a LEFT JOIN: while the database's statistics are out of date, for
	 * example just after an import, MariaDB picks a join plan here that compares every
	 * image with every meta row. With 20,000 images that took 10 seconds instead of 0.05.
	 *
	 * @param string $join Extra join, if any.
	 */
	private static function missing_sql( $join = '' ) {
		global $wpdb;
		return "FROM {$wpdb->posts} p {$join}
			WHERE p.post_type = 'attachment' AND p.post_status <> 'trash'
			AND p.post_mime_type IN ('image/jpeg','image/png') AND p.ID NOT IN (" . self::described_sql() . ')';
	}

	/** Ids of everything that has alt text, as a subquery. */
	public static function described_sql() {
		global $wpdb;
		return "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attachment_image_alt' AND TRIM(meta_value) <> ''";
	}

	/** Add every image without alt text, in one statement. Returns how many. */
	public static function add_all_missing() {
		global $wpdb;
		$missing = self::missing_sql();
		$table   = self::table();
		return (int) $wpdb->query(
			$wpdb->prepare( "INSERT IGNORE INTO {$table} (attachment_id, status, next_at) SELECT p.ID, 'pending', %d {$missing}", time() )
		);
	}

	/** How many images have no alt text. */
	public static function count_missing() {
		global $wpdb;
		$missing = self::missing_sql();
		return (int) $wpdb->get_var( "SELECT COUNT(*) {$missing}" );
	}

	/** How many images in other formats have no alt text. */
	public static function count_unsupported_missing() {
		global $wpdb;
		$missing = str_replace( "p.post_mime_type IN ('image/jpeg','image/png')", "p.post_mime_type LIKE 'image/%' AND p.post_mime_type NOT IN ('image/jpeg','image/png','image/svg+xml')", self::missing_sql() );
		return (int) $wpdb->get_var( "SELECT COUNT(*) {$missing}" );
	}

	/** How many supported images there are. */
	public static function count_images() {
		global $wpdb;
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_status <> 'trash' AND post_mime_type IN ('image/jpeg','image/png')" );
	}

	/**
	 * A page of images without alt text, newest first, with their queue status.
	 *
	 * @param int $page     Page, from 1.
	 * @param int $per_page Page size.
	 * @return array
	 */
	public static function missing_page( $page, $per_page ) {
		global $wpdb;
		$sql = self::missing_sql( 'LEFT JOIN ' . self::table() . ' q ON q.attachment_id = p.ID' );
		return $wpdb->get_results(
			$wpdb->prepare( "SELECT p.ID, q.status, q.error {$sql} ORDER BY p.ID DESC LIMIT %d OFFSET %d", $per_page, ( $page - 1 ) * $per_page )
		);
	}

	/**
	 * Rows that are ready to be sent.
	 *
	 * @param int $limit Maximum.
	 * @return array
	 */
	public static function due( $limit ) {
		global $wpdb;
		$table = self::table();
		return $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE status = 'pending' AND next_at <= %d ORDER BY next_at, attachment_id LIMIT %d", time(), $limit )
		);
	}

	/**
	 * One row, or null.
	 *
	 * @param int $attachment_id Attachment id.
	 */
	public static function get( $attachment_id ) {
		global $wpdb;
		$table = self::table();
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE attachment_id = %d", $attachment_id ) );
	}

	/**
	 * Change a row.
	 *
	 * @param int   $attachment_id Attachment id.
	 * @param array $data          Columns.
	 */
	public static function update( $attachment_id, array $data ) {
		global $wpdb;
		$wpdb->update( self::table(), $data, array( 'attachment_id' => (int) $attachment_id ) );
	}

	/**
	 * Remove a row.
	 *
	 * @param int $attachment_id Attachment id.
	 */
	public static function remove( $attachment_id ) {
		global $wpdb;
		$wpdb->delete( self::table(), array( 'attachment_id' => (int) $attachment_id ) );
	}

	/**
	 * Move every row from one status to waiting.
	 *
	 * @param string $status Status to restart.
	 * @return int Rows changed.
	 */
	public static function restart( $status ) {
		global $wpdb;
		$table = self::table();
		return (int) $wpdb->query(
			$wpdb->prepare( "UPDATE {$table} SET status = 'pending', sends = 0, errors = 0, error = '', next_at = %d WHERE status = %s", time(), $status )
		);
	}

	/** Drop everything that has not been sent yet. Returns how many. */
	public static function clear_waiting() {
		global $wpdb;
		$table = self::table();
		return (int) $wpdb->query( "DELETE FROM {$table} WHERE status IN ('pending','failed','no_text')" );
	}

	/**
	 * Images sent long ago without a result: send again, or give up after
	 * $max_sends. Altly does not charge twice for the same file.
	 *
	 * @param int $max_sends Maximum number of sends.
	 */
	public static function expire_sent( $max_sends ) {
		global $wpdb;
		$table = self::table();
		$now   = time();
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'failed', error = 'no_answer' WHERE status = 'sent' AND next_at <= %d AND sends >= %d", $now, $max_sends ) );
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'pending' WHERE status = 'sent' AND next_at <= %d", $now ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE status = 'gone' AND next_at <= %d", $now ) );
	}

	/**
	 * Number of rows per status.
	 *
	 * @return array<string,int>
	 */
	public static function counts() {
		global $wpdb;
		$table  = self::table();
		$counts = array(
			'pending' => 0,
			'sent'    => 0,
			'failed'  => 0,
			'legacy'  => 0,
			'no_text' => 0,
			'gone'    => 0,
		);
		foreach ( (array) $wpdb->get_results( "SELECT status, COUNT(*) n FROM {$table} GROUP BY status" ) as $row ) {
			$counts[ $row->status ] = (int) $row->n;
		}
		return $counts;
	}

	/** When the earliest waiting row may be sent, or 0. */
	public static function next_pending_at() {
		global $wpdb;
		$table = self::table();
		return (int) $wpdb->get_var( "SELECT MIN(next_at) FROM {$table} WHERE status = 'pending'" );
	}
}
