<?php
/**
 * One description of how things are going, for screens, REST, CLI and Site Health.
 *
 * @package Altly
 */

namespace Altly;

defined( 'ABSPATH' ) || exit;

/**
 * Status and the messages people see.
 */
final class Status {

	/** Full status. Runs a few indexed queries; not for every admin page. */
	public static function full() {
		$state  = Settings::state();
		$counts = Queue::counts();
		return array(
			'version'      => ALTLY_VERSION,
			'data_version' => (int) get_option( Upgrade::OPTION, 0 ),
			'site'         => Plugin::address_to_confirm() ? Plugin::address_to_confirm() : Plugin::stored_address(),
			'is_copy'      => Plugin::is_copy(),
			'moved_from'   => Plugin::address_to_confirm() ? $state['address'] : '',
			'key'          => Credentials::describe(),
			'auto'         => Settings::auto_generate(),
			'mode'         => Settings::mode(),
			'cost'         => Settings::cost(),
			'credits'      => null === $state['credits'] ? null : (int) $state['credits'],
			'images'       => Queue::count_images(),
			'missing'      => Queue::count_missing(),
			'unsupported'  => Queue::count_unsupported_missing(),
			'queue'        => $counts,
			'last_run'     => (int) $state['last_run'],
			'last_ok'      => (int) $state['last_ok'],
			'notices'      => self::notices(),
		);
	}

	/**
	 * What needs a person's attention, most important first. Reads two options and
	 * runs no query on Altly's table, so it can run on any admin page.
	 *
	 * @return array[] Each with code, level (error, warning, info) and text.
	 */
	public static function notices() {
		$state   = Settings::state();
		$notices = array();
		$add     = static function ( $code, $level, $text ) use ( &$notices ) {
			$notices[] = array(
				'code'  => $code,
				'level' => $level,
				'text'  => $text,
			);
		};

		if ( ! Upgrade::is_current() ) {
			$add( 'no_table', 'error', __( 'Altly could not create its database table, so no alt text is being generated. Please ask your host to check the database permissions.', 'altly' ) );
			return $notices;
		}
		if ( Plugin::is_copy() ) {
			$add( 'copy', 'info', __( 'This is a staging or development copy, so Altly stays idle here. It works on the live site.', 'altly' ) );
			return $notices;
		}
		if ( '' === Credentials::get() ) {
			$add( 'no_key', 'warning', __( 'Altly has no API key, so new images are not getting alt text.', 'altly' ) );
			return $notices;
		}

		$unconfirmed = Plugin::address_to_confirm();
		if ( '' !== $unconfirmed ) {
			$add(
				'moved',
				'error',
				/* translators: 1: address Altly knows, 2: new address. */
				sprintf( __( 'Altly was set up for %1$s, but this site now also uses %2$s. It is paused there in case that is a copy. If it is your live site, open Altly and confirm the address.', 'altly' ), $state['address'], $unconfirmed )
			);
			if ( Plugin::has_moved() ) {
				return $notices;
			}
		}

		$since = $state['problem_at'] ? human_time_diff( (int) $state['problem_at'] ) : '';
		if ( 'bad_key' === $state['problem'] ) {
			$add( 'bad_key', 'error', __( 'Altly no longer accepts this site\'s API key, so new images are not getting alt text. Please enter a new key.', 'altly' ) );
		} elseif ( 'no_credits' === $state['problem'] ) {
			$add( 'no_credits', 'error', __( 'Your Altly account is out of credits. New images are kept in line and get alt text once credits are added.', 'altly' ) );
		} elseif ( 'unreachable' === $state['problem'] && $state['problem_at'] < time() - 2 * HOUR_IN_SECONDS ) {
			/* translators: %s: a length of time, for example "3 hours". */
			$add( 'unreachable', 'error', sprintf( __( 'Altly has not been reachable for %s. New images are kept in line and will be retried.', 'altly' ), $since ) );
		}

		if ( Schedule::is_stalled() ) {
			$add( 'cron', 'warning', __( 'Scheduled tasks are not running on this site, so alt text arrives late. Please ask your host to check WordPress cron.', 'altly' ) );
		}
		if ( $state['legacy'] ) {
			$add(
				'legacy',
				'warning',
				/* translators: %s: number of images. */
				sprintf( _n( '%s image was sent by an older version of Altly and never got alt text.', '%s images were sent by an older version of Altly and never got alt text.', (int) $state['legacy'], 'altly' ), number_format_i18n( (int) $state['legacy'] ) )
			);
		}
		if ( $state['failed'] ) {
			$add(
				'failed',
				'warning',
				/* translators: %s: number of images. */
				sprintf( _n( '%s image could not be described. Please review it.', '%s images could not be described. Please review them.', (int) $state['failed'], 'altly' ), number_format_i18n( (int) $state['failed'] ) )
			);
		}
		if ( $state['unsupported_at'] > time() - 30 * DAY_IN_SECONDS ) {
			$add( 'unsupported', 'warning', __( 'Images in formats other than JPG and PNG, such as WebP or GIF, do not get alt text from Altly. Please describe those yourself.', 'altly' ) );
		}
		return $notices;
	}

	/**
	 * Plain-language reason for a failed image.
	 *
	 * @param string $code Error code.
	 */
	public static function reason( $code ) {
		$reasons = array(
			'no_file'      => __( 'The image file is missing.', 'altly' ),
			'too_large'    => __( 'Every version of this image is larger than 4 MB.', 'altly' ),
			'refused'      => __( 'Altly could not accept this file.', 'altly' ),
			'server_error' => __( 'Altly could not process this image.', 'altly' ),
			'no_answer'    => __( 'Altly never returned a result.', 'altly' ),
			'no_text'      => __( 'Altly found nothing to describe.', 'altly' ),
		);
		return isset( $reasons[ $code ] ) ? $reasons[ $code ] : '';
	}
}
