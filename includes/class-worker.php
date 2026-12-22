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
	const TIME_BUDGET = 20; // Seconds per run.

	/** @var bool Did Altly answer normally in this run? */
	private static $answered = false;

	/** @var bool Is this run standing in for WP-Cron? */
	private static $rescuing = false;

	/**
	 * Cron entry point.
	 *
	 * Hosts that run WP-Cron from the command line, such as Pantheon, may do so only once
	 * an hour. One batch per run would then mean 20 images an hour, and their text an hour
	 * later. So there, and only there, keep going for a while and collect what was sent.
	 */
	public static function run_from_cron() {
		$summary = self::run( self::TIME_BUDGET );
		if ( ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return;
		}
		/**
		 * How long a command-line cron run may keep working, in seconds. 0 = one batch.
		 *
		 * @since 1.2.0
		 * @param int $seconds Default 120.
		 */
		$stop = time() + (int) apply_filters( 'altly/cron/seconds', 120 );
		$sent = $summary['sent'];
		while ( time() < $stop && 'done' === $summary['result'] && Settings::state()['paused_until'] <= time() ) {
			$next = Queue::next_pending_at();
			if ( ! $next || $next > time() ) {
				// Nothing to send now. Results of this run take well under a minute.
				if ( ! $sent || 'relaxed' === Settings::mode() || ! Queue::counts()['sent'] ) {
					return;
				}
				sleep( 10 );
			}
			$summary = self::run( self::TIME_BUDGET );
			$sent   += $summary['sent'];
		}
	}

	/**
	 * One run.
	 *
	 * @param int  $seconds Time budget.
	 * @param bool $force   Ignore a pause (a person asked for it).
	 * @return array Summary with a 'result' of done, busy, idle, no_key, copy, moved or paused.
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

		if ( Plugin::has_moved() ) {
			// Nothing is lost: the work stays planned, and wp-admin asks a person.
			Settings::update_state( array( 'unconfirmed' => Plugin::current_host() ) );
			Schedule::soon( 5 * MINUTE_IN_SECONDS );
			$summary['result'] = 'moved';
			return $summary;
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
		if ( '' === $state['address'] ) {
			Plugin::adopt_address();
			$state = Settings::state();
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
				// At most half the time, so that a pile of results cannot stop sending.
				$ok = self::collect( $summary, microtime( true ) + $seconds / 2 );
			}
			Queue::expire_sent( self::MAX_SENDS );
			if ( $ok ) {
				self::send( $summary, $deadline );
			}
		} finally {
			self::unlock();
		}
		if ( ( $summary['sent'] || $force ) && Settings::state()['credits_at'] < time() - HOUR_IN_SECONDS ) {
			$account = Api::validate();
			if ( isset( $account['body']['data']['credits'] ) ) {
				$summary['credits'] = (int) $account['body']['data']['credits'];
			}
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
		$mode          = Settings::mode();
		$server_errors = 0;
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
			if ( '' === $file && (int) get_post_time( 'U', true, $id ) > time() - HOUR_IN_SECONDS && ! wp_get_attachment_metadata( $id ) ) {
				// WordPress is still making the smaller sizes.
				Queue::update( $id, array( 'next_at' => time() + 120 ) );
				continue;
			}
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
				if ( ! empty( $answer['body']['cached'] ) ) {
					// Altly already had the text and offers it again under its old number.
					Settings::update_state( array( 'full_pass' => 0 ) );
				}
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
			if ( in_array( $status, array( 400, 413, 415 ), true ) && ! empty( $answer['body']['error'] ) ) {
				self::give_up( $id, 413 === $status ? 'too_large' : 'refused', $summary );
				continue;
			}
			if ( $status < 500 ) {
				// Not Altly speaking, for example a firewall in between.
				self::contact_failed( $answer );
				return;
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
			// One or two images can make Altly fail while it works for the rest. Only when
			// it keeps failing is Altly itself the problem.
			if ( ++$server_errors >= 3 || ! self::$answered ) {
				self::contact_failed( $answer );
				return;
			}
		}
		if ( $server_errors && ! $summary['sent'] ) {
			self::contact_failed( $answer ); // Nothing got through, so this is not about one image.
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
		$state = Settings::state();
		// Normally start after the results known to belong to others. Once a day, and
		// when an image was sent again, start over: old results can come back.
		$from_start = $state['full_pass'] < time() - DAY_IN_SECONDS;
		$cursor     = $from_start ? 0 : (int) $state['cursor'];
		$all_seen   = self::collect_from( Plugin::site_host(), $cursor, $summary, $deadline );
		if ( null === $all_seen ) {
			return false;
		}
		if ( '' !== $state['old_host'] ) {
			$ignored = 0;
			self::collect_from( $state['old_host'], $ignored, $summary, $deadline );
			if ( ! Queue::counts()['sent'] ) {
				Settings::update_state( array( 'old_host' => '' ) );
			}
		}
		if ( (int) $state['cursor'] !== $cursor || $from_start ) {
			Settings::update_state(
				array(
					'cursor'    => $cursor,
					'full_pass' => $from_start ? time() : $state['full_pass'],
				)
			);
		}
		return true;
	}

	/**
	 * Read results stored under one site name.
	 *
	 * @param string $host     Site name at Altly.
	 * @param int    $cursor   Start after this id. Moves past results that are not ours.
	 * @param array  $summary  Running totals.
	 * @param float  $deadline When to stop.
	 * @return bool|null True when everything was read, null when Altly did not answer.
	 */
	private static function collect_from( $host, &$cursor, array &$summary, $deadline ) {
		$after   = $cursor;
		$advance = true;
		while ( microtime( true ) < $deadline ) {
			$answer = Api::results( $host, $after );
			if ( 200 !== $answer['status'] || ! isset( $answer['body']['results'] ) || ! is_array( $answer['body']['results'] ) ) {
				self::contact_failed( $answer );
				return null;
			}
			self::contact_ok();
			$rows = array_values( array_filter( $answer['body']['results'], 'is_array' ) );
			$done = array();
			$last = $after;
			foreach ( $rows as $row ) {
				$last = max( $last, isset( $row['id'] ) ? (int) $row['id'] : 0 );
				$used = self::use_result( $row, $summary );
				if ( $used ) {
					$done[] = $row;
				} elseif ( null === $used ) {
					$advance = false; // Ours, but it could not be saved: come back to it.
				}
			}
			// Saved first, acknowledged second: a crash in between only repeats work.
			if ( $done && 200 !== Api::acknowledge( $host, $done )['status'] ) {
				$advance = false;
			}
			if ( $advance ) {
				$cursor = $last;
			}
			// An id that does not advance would mean a broken answer.
			if ( ! $rows || $last <= $after ) {
				return true;
			}
			$after = $last;
		}
		return false;
	}

	/**
	 * Apply one result.
	 *
	 * @param array $row     Result from Altly.
	 * @param array $summary Running totals.
	 * @return bool|null True: dealt with. False: not ours. Null: ours, try again later.
	 */
	public static function use_result( array $row, array &$summary ) {
		$id    = isset( $row['wp_attachment_id'] ) ? (int) $row['wp_attachment_id'] : 0;
		$entry = $id > 0 ? Queue::get( $id ) : null;
		if ( $entry && 'gone' === $entry->status ) {
			if ( ! isset( $row['file_name'] ) || md5( Images::normalise_name( (string) $row['file_name'] ) ) !== $entry->error ) {
				return false; // The same number at another site.
			}
			Queue::remove( $id );
			return true;
		}
		// Only images this site asked about, and only when the file is the same one.
		// Anything else may belong to another WordPress on the same address, so it is
		// left at Altly.
		$asked = $id > 0 && Plugin::is_supported( $id ) && ( $entry || get_post_meta( $id, '_altly_managed', true ) );
		if ( ! $asked || ! Images::file_name_matches( $id, isset( $row['file_name'] ) ? $row['file_name'] : null ) ) {
			++$summary['skipped'];
			return false;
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
				return null;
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

	/** Altly answered normally. Written once, at the end of the run. */
	private static function contact_ok() {
		self::$answered = true;
	}

	/**
	 * Altly refused us or did not answer: note why, and wait longer each time.
	 *
	 * @param array $answer Answer from Api.
	 */
	private static function contact_failed( array $answer ) {
		$state          = Settings::state();
		$failures       = min( 20, (int) $state['failures'] + 1 );
		self::$answered = false;
		$problem        = 'unreachable';
		$wait           = min( HOUR_IN_SECONDS, 60 * pow( 2, $failures - 1 ) );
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

		if ( ! in_array( $result, array( 'copy', 'no_key' ), true ) ) {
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
		$changes = array(
			'last_run'   => $now,
			'due_at'     => $next,
			'late_since' => self::$rescuing ? $state['late_since'] : 0,
			'failed'     => $counts['failed'] + $counts['no_text'],
			'legacy'     => $counts['legacy'],
		);
		if ( self::$answered ) {
			$changes       += array(
				'last_ok'      => $now,
				'problem'      => '',
				'problem_at'   => 0,
				'failures'     => 0,
				'paused_until' => 0,
			);
			self::$answered = false;
		}
		if ( isset( $summary['credits'] ) ) {
			$changes['credits']    = $summary['credits'];
			$changes['credits_at'] = $now;
			unset( $summary['credits'] );
		}
		Settings::update_state( $changes ); // One write per run: it empties the options cache.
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
		// Claim the work, so that parallel requests do not pile up. The planned event that
		// nobody ran has to go: it would stop new ones from being planned.
		wp_clear_scheduled_hook( Schedule::SOON_HOOK );
		Settings::update_state(
			array(
				'due_at'     => time(),
				'rescued_at' => time(),
			)
		);
		$finish();
		ignore_user_abort( true );
		self::$rescuing = true;
		self::run( 10 );
		self::$rescuing = false;
	}
}
