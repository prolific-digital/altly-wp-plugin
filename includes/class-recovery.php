<?php
/**
 * Gets alt text for images an older version sent but never finished.
 *
 * @package Altly
 */

namespace Altly;

defined( 'ABSPATH' ) || exit;

/**
 * Two steps. First, collect text that was written but never delivered (free).
 * Then queue the images that are left (costs credits). Safe to repeat: images with
 * text are never touched, and each result is used once.
 */
final class Recovery {

	/** The name version 0.0.1 used for every site. */
	const OLD_SITE_NAME = 'sandbox';

	/**
	 * Run or preview the recovery.
	 *
	 * @param bool   $dry_run  Change nothing, neither here nor at Altly.
	 * @param string $old_host A former address of this site to collect for as well.
	 * @return array|\WP_Error
	 */
	public static function run( $dry_run, $old_host = '' ) {
		Upgrade::maybe_run( ! $dry_run );
		if ( '' === Credentials::get() ) {
			return new \WP_Error( 'altly_no_key', __( 'Add an Altly API key first.', 'altly' ) );
		}
		if ( Plugin::is_copy() && ! $dry_run ) {
			return new \WP_Error( 'altly_copy', __( 'This is a copy of a site, so Altly stays idle here.', 'altly' ) );
		}

		if ( Plugin::has_moved() && ! $dry_run ) {
			return new \WP_Error( 'altly_moved', __( 'Confirm the new address of this site first.', 'altly' ) );
		}

		$report  = array(
			'dry_run'        => (bool) $dry_run,
			'collected'      => 0, // Text that exists at Altly and fits an image here.
			'other_sites'    => 0, // Results that belong to another site on the same key.
			'already_filled' => 0,
			'to_send'        => 0, // Images that must be sent again.
			'credits_needed' => 0,
			'credits'        => null,
		);
		$filled  = array();
		$sources = array_unique( array_filter( array( Plugin::site_host(), Settings::state()['old_host'], self::OLD_SITE_NAME, strtolower( trim( $old_host ) ) ) ) );

		foreach ( $sources as $source ) {
			$after = 0;
			$pages = 0;
			do {
				$answer = Api::results( $source, $after );
				if ( 200 !== $answer['status'] || ! isset( $answer['body']['results'] ) ) {
					return new \WP_Error(
						'altly_unavailable',
						401 === $answer['status'] ? __( 'Altly does not accept this API key.', 'altly' ) : __( 'Altly could not be reached. Nothing was lost; please try again later.', 'altly' )
					);
				}
				$done = array();
				foreach ( (array) $answer['body']['results'] as $row ) {
					$id = is_array( $row ) && isset( $row['wp_attachment_id'] ) ? (int) $row['wp_attachment_id'] : 0;
					// Several sites share the old name, so both the id and the file must fit.
					if ( ! $id || ! isset( $row['id'], $row['file_name'] ) || ! Plugin::is_supported( $id ) || ! Images::file_name_matches( $id, $row['file_name'] ) || ! self::uploaded_before( $id, $row ) ) {
						++$report['other_sites'];
						continue;
					}
					if ( '' !== Images::alt( $id ) || isset( $filled[ $id ] ) ) {
						// Not used up: a sister site on the same key may need it.
						++$report['already_filled'];
						continue;
					}
					if ( ! $dry_run && 'saved' !== Images::save_alt( $id, $row['alt_text'] ) ) {
						continue;
					}
					++$report['collected'];
					$filled[ $id ] = true;
					$done[]        = $row;
					if ( ! $dry_run ) {
						Queue::remove( $id );
					}
				}
				if ( ! $dry_run && $done ) {
					Api::acknowledge( $source, $done );
				}
				$next  = isset( $answer['body']['next_cursor'] ) ? (int) $answer['body']['next_cursor'] : 0;
				$after = $next > $after ? $next : 0;
			} while ( $after && ++$pages < 200 );
		}

		$waiting                  = array_diff( self::legacy_ids(), array_keys( $filled ) );
		$report['to_send']        = count( $waiting );
		$report['credits_needed'] = $report['to_send'] * Settings::cost();
		$account                  = Api::validate();
		if ( isset( $account['body']['data']['credits'] ) ) {
			$report['credits'] = (int) $account['body']['data']['credits'];
		}
		if ( ! $dry_run ) {
			Queue::restart( 'legacy' );
			Settings::update_state( array( 'legacy' => 0 ) );
			if ( $report['to_send'] ) {
				Schedule::soon( 5 );
			}
			/**
			 * A recovery has run.
			 *
			 * @since 1.2.0
			 * @param array $report What was done.
			 */
			do_action( 'altly/recovery/finished', $report );
		}
		return $report;
	}

	/**
	 * A result cannot be older than the image it describes.
	 *
	 * @param int   $attachment_id Attachment id.
	 * @param array $row           Result.
	 */
	private static function uploaded_before( $attachment_id, array $row ) {
		$made = isset( $row['created_at'] ) ? strtotime( (string) $row['created_at'] ) : false;
		return ! $made || $made + DAY_IN_SECONDS >= (int) get_post_time( 'U', true, $attachment_id );
	}

	/** Images an older version left behind. */
	private static function legacy_ids() {
		global $wpdb;
		$table = Queue::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table.
		return array_map( 'intval', $wpdb->get_col( "SELECT attachment_id FROM {$table} WHERE status = 'legacy'" ) );
	}
}
