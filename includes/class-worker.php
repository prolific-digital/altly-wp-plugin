<?php
/**
 * Sends waiting images and collects finished results.
 *
 * @package Altly
 */

namespace Altly;

defined( 'ABSPATH' ) || exit;

/**
 * Runs in WP-Cron or on the command line, never while somebody waits for a page,
 * except for the "Check now" button.
 */
final class Worker {

	const MAX_SENDS   = 3;  // Times one image is sent without getting an answer.
	const MAX_ERRORS  = 12; // Server errors for one image before giving up on it.
	const BATCH       = 20; // Images per run.
	const TIME_BUDGET = 25; // Seconds per run.

	/**
	 * Cron entry point.
	 */
	public static function run_from_cron() {
		self::run( self::TIME_BUDGET );
	}

	/**
	 * One run.
	 *
	 * @param int  $seconds Time budget.
	 * @param bool $force   Ignore a pause (a person asked for it).
	 * @return array Summary with a 'result' of done, busy, idle, no_key, copy or paused.
	 */
	public static function run( $seconds, $force = false ) {
		$summary = array(
			'result'  => 'done',
			'sent'    => 0,
			'saved'   => 0,
			'skipped' => 0,
			'failed'  => 0,
		);
		if ( ! Upgrade::is_current() ) {
			Upgrade::maybe_run();
		}
		if ( Plugin::is_copy() ) {
			return self::finish( $summary, 'copy' );
		}
		if ( '' === Credentials::get() ) {
			return self::finish( $summary, 'no_key' );
		}

		$state = Settings::state();
		if ( Credentials::fingerprint() !== $state['key'] ) {
			// A new key starts with a clean slate.
			Settings::update_state(
				array(
					'key'          => Credentials::fingerprint(),
					'paused_until' => 0,
					'problem'      => '',
					'failures'     => 0,
				)
			);
		} elseif ( ! $force && $state['paused_until'] > time() ) {
			return self::finish( $summary, 'paused' );
		}
		if ( ! self::lock() ) {
			$summary['result'] = 'busy';
			return $summary;
		}

		try {
			$deadline = microtime( true ) + $seconds;
			$counts   = Queue::counts();
			$ok       = true;
			// Collect while something is outstanding, and once a day regardless.
			if ( $force || $counts['sent'] || $counts['legacy'] || $state['last_ok'] < time() - DAY_IN_SECONDS ) {
				$ok = self::collect( $summary, $deadline );
			}
			Queue::expire_sent( self::MAX_SENDS );
			if ( $ok ) {
				self::send( $summary, $deadline );
			}
		} finally {
			self::unlock();
		}
		return self::finish( $summary, 'done' );
	}

	/**
	 * Send waiting images until the batch, the time or Altly's patience runs out.
	 *
	 * @param array $summary  Running totals.
	 * @param float $deadline When to stop.
	 */
	private static function send( array &$summary, $deadline ) {
		$mode = Settings::mode();
		foreach ( Queue::due( self::BATCH ) as $row ) {
			if ( microtime( true ) > $deadline ) {
				return;
			}
			$id = (int) $row->attachment_id;
			if ( ! get_post( $id ) || ! Plugin::is_supported( $id ) || '' !== Images::alt( $id ) ) {
				Queue::remove( $id ); // Deleted, replaced, or described by a person meanwhile.
				continue;
			}
			$file = Images::file_to_send( $id );
			if ( '' === $file ) {
				self::give_up( $id, get_attached_file( $id ) && file_exists( get_attached_file( $id ) ) ? 'too_large' : 'no_file', $summary );
				continue;
			}

			$answer = Api::send_image( $id, $file, $mode );
			$status = $answer['status'];

			if ( 200 === $status && ! empty( $answer['body']['success'] ) ) {
				self::contact_ok();
				Queue::update(
					$id,
					array(
						'status'  => 'sent',
						'sends'   => (int) $row->sends + 1,
						'errors'  => 0,
						'error'   => '',
						'next_at' => time() + ( 'relaxed' === $mode ? 3 : 1.5 ) * DAY_IN_SECONDS,
					)
				);
				++$summary['sent'];
				/**
				 * An image was sent to Altly.
				 *
				 * @since 1.2.0
				 * @param int $attachment_id Attachment id.
				 */
				do_action( 'altly/image/sent', $id );
				continue;
			}
			if ( 401 === $status || 402 === $status || 429 === $status || 0 === $status ) {
				self::contact_failed( $answer );
				return; // Not about this image. Leave it exactly as it was.
			}
			if ( $status >= 400 && $status < 500 ) {
				self::give_up( $id, 413 === $status ? 'too_large' : 'refused', $summary );
				continue;
			}
			// A server error can be about this one image, so let the others go first.
			$errors = (int) $row->errors + 1;
			if ( $errors >= self::MAX_ERRORS ) {
				self::give_up( $id, 'server_error', $summary );
			} else {
				Queue::update(
					$id,
					array(
						'errors'  => $errors,
						'next_at' => time() + min( DAY_IN_SECONDS, 300 * pow( 2, $errors ) ),
					)
				);
			}
			self::contact_failed( $answer );
			return;
		}
	}

	/**
	 * Collect finished results for this site.
	 *
	 * @param array $summary  Running totals.
	 * @param float $deadline When to stop.
	 * @return bool False when Altly could not be reached.
	 */
	private static function collect( array &$summary, $deadline ) {
		$host = Plugin::site_host();
		for ( $page = 0; $page < 20; $page++ ) {
			if ( microtime( true ) > $deadline ) {
				return true;
			}
			$answer = Api::results( $host );
			if ( 200 !== $answer['status'] || ! isset( $answer['body']['results'] ) || ! is_array( $answer['body']['results'] ) ) {
				self::contact_failed( $answer );
				return false;
			}
			self::contact_ok();
			$rows = array_values( array_filter( $answer['body']['results'], 'is_array' ) );
			if ( ! $rows ) {
				return true;
			}
			$done = array();
			foreach ( $rows as $row ) {
				if ( self::use_result( $row, $summary ) ) {
					$done[] = $row;
				}
			}
			// Saved first, acknowledged second: a crash in between only repeats work.
			if ( ! $done || 200 !== Api::acknowledge( $host, $done )['status'] ) {
				return true;
			}
		}
		return true;
	}

	/**
	 * Apply one result.
	 *
	 * @param array $row     Result from Altly.
	 * @param array $summary Running totals.
	 * @return bool True when Altly does not need to offer it again.
	 */
	public static function use_result( array $row, array &$summary ) {
		$id = isset( $row['wp_attachment_id'] ) ? (int) $row['wp_attachment_id'] : 0;
		// Only images this site asked about, and only when the file is the same one.
		$asked = $id > 0 && Plugin::is_supported( $id ) && ( Queue::get( $id ) || get_post_meta( $id, '_altly_managed', true ) );
		if ( ! $asked || ( isset( $row['file_name'] ) && ! Images::file_name_matches( $id, $row['file_name'] ) ) ) {
			++$summary['skipped'];
			return true;
		}
		switch ( Images::save_alt( $id, isset( $row['alt_text'] ) ? $row['alt_text'] : '' ) ) {
			case 'saved':
				++$summary['saved'];
				Queue::remove( $id );
				return true;
			case 'has_text':
				++$summary['skipped'];
				Queue::remove( $id );
				return true;
			case 'empty':
				Queue::update(
					$id,
					array(
						'status' => 'no_text',
						'error'  => 'no_text',
					)
				);
				return true;
			default:
				return false; // Could not write; try again next time.
		}
	}

	/**
	 * Stop trying one image.
	 *
	 * @param int    $attachment_id Attachment id.
	 * @param string $reason        Error code.
	 * @param array  $summary       Running totals.
	 */
	private static function give_up( $attachment_id, $reason, array &$summary ) {
		Queue::update(
			$attachment_id,
			array(
				'status' => 'failed',
				'error'  => $reason,
			)
		);
		++$summary['failed'];
		/**
		 * Altly gave up on an image.
		 *
		 * @since 1.2.0
		 * @param int    $attachment_id Attachment id.
		 * @param string $reason        no_file, too_large, refused, server_error or no_answer.
		 */
		do_action( 'altly/image/failed', $attachment_id, $reason );
	}

	/** Altly answered normally. */
	private static function contact_ok() {
		$state = Settings::state();
		// Avoid a write for every image.
		if ( $state['problem'] || $state['failures'] || $state['paused_until'] || $state['last_ok'] < time() - 300 ) {
			Settings::update_state(
				array(
					'last_ok'      => time(),
					'problem'      => '',
					'problem_at'   => 0,
					'failures'     => 0,
					'paused_until' => 0,
				)
			);
		}
	}

	/**
	 * Altly refused us or did not answer: note why, and wait longer each time.
	 *
	 * @param array $answer Answer from Api.
	 */
	private static function contact_failed( array $answer ) {
		$state    = Settings::state();
		$failures = min( 20, (int) $state['failures'] + 1 );
		$problem  = 'unreachable';
		$wait     = min( HOUR_IN_SECONDS, 60 * pow( 2, $failures - 1 ) );
		if ( 401 === $answer['status'] ) {
			$problem = 'bad_key';
			$wait    = 6 * HOUR_IN_SECONDS;
		} elseif ( 402 === $answer['status'] ) {
			$problem = 'no_credits';
			$wait    = 6 * HOUR_IN_SECONDS;
		}
		$wait    = max( $wait, min( HOUR_IN_SECONDS, $answer['retry_after'] ) );
		$changes = array(
			'failures'     => $failures,
			'problem'      => $problem,
			'problem_at'   => $state['problem'] === $problem ? $state['problem_at'] : time(),
			'paused_until' => time() + $wait,
		);
		if ( isset( $answer['body']['credits'] ) ) {
			$changes['credits'] = (int) $answer['body']['credits'];
		}
		Settings::update_state( $changes );
		/**
		 * Contact with Altly failed.
		 *
		 * @since 1.2.0
		 * @param string $problem unreachable, bad_key or no_credits.
		 * @param int    $status  HTTP status, 0 for no answer.
		 */
		do_action( 'altly/contact/failed', $problem, $answer['status'] );
	}

	/**
	 * Record the run and plan the next one.
	 *
	 * @param array  $summary Totals.
	 * @param string $result  Result code.
	 */
	private static function finish( array $summary, $result ) {
		$summary['result'] = $result;
		$counts            = Queue::counts();
		$state             = Settings::state();
		$now               = time();
		$next              = 0;

		if ( 'copy' !== $result && 'no_key' !== $result ) {
			if ( $counts['pending'] ) {
				$next = max( $now + 15, Queue::next_pending_at() );
			}
			if ( $counts['sent'] ) {
				// Instant results take a minute or two; after that, look less often.
				$wait = $summary['sent'] || $summary['saved'] ? 90 : ( 'relaxed' === Settings::mode() ? 900 : 300 );
				$next = $next ? min( $next, $now + $wait ) : $now + $wait;
			}
			if ( $next && $state['paused_until'] > $next ) {
				$next = (int) $state['paused_until'];
			}
		}
		Settings::update_state(
			array(
				'last_run' => $now,
				'due_at'   => 0,
				'failed'   => $counts['failed'] + $counts['no_text'],
				'legacy'   => $counts['legacy'],
			)
		);
		if ( $next ) {
			Schedule::soon( $next - $now );
		}
		if ( $summary['sent'] || $summary['saved'] || $summary['failed'] ) {
			/**
			 * A run that did something has finished.
			 *
			 * @since 1.2.0
			 * @param array $summary Totals: result, sent, saved, skipped, failed.
			 */
			do_action( 'altly/run/finished', $summary );
		}
		return $summary;
	}

	/** Only one run at a time. MySQL frees the lock itself if PHP dies. */
	private static function lock() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a lock, not data.
		return '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', self::lock_name() ) );
	}

	/** Free the lock. */
	private static function unlock() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a lock, not data.
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::lock_name() ) );
	}

	/** Lock names are shared by the whole database server. */
	private static function lock_name() {
		global $wpdb;
		return 'altly_' . md5( DB_NAME . $wpdb->prefix );
	}

	/**
	 * Safety net for sites where scheduled tasks do not run: when work is ten
	 * minutes late, do a small run after an administration page has been delivered.
	 * The visitor's connection is already closed, so nobody waits for it.
	 */
	public static function rescue() {
		if ( Schedule::overdue() < 10 * MINUTE_IN_SECONDS || wp_doing_cron() ) {
			return;
		}
		$finish = function_exists( 'fastcgi_finish_request' ) ? 'fastcgi_finish_request' : ( function_exists( 'litespeed_finish_request' ) ? 'litespeed_finish_request' : '' );
		if ( ! $finish ) {
			return;
		}
		$late = Schedule::overdue();
		Settings::update_state( array( 'due_at' => time() ) ); // Claim it, so parallel requests do not pile up.
		$finish();
		ignore_user_abort( true );
		self::run( 10 );
		update_option( 'altly_cron_late', array( time(), $late ), false );
	}
}
