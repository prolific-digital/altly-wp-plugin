<?php
/**
 * Wires the plugin into WordPress.
 *
 * @package Altly
 */

namespace Altly;

defined( 'ABSPATH' ) || exit;

/**
 * Bootstrap. A front-end page view loads this class only: it registers callbacks,
 * runs no query and makes no request.
 */
final class Plugin {

	const IMAGE_TYPES = array( 'image/jpeg', 'image/png' );

	/**
	 * Register hooks.
	 */
	public static function boot() {
		add_action( 'add_attachment', array( __CLASS__, 'on_new_attachment' ) );
		add_action( 'delete_attachment', array( __CLASS__, 'on_deleted_attachment' ) );

		// The hourly hook keeps its name from 1.1.x, so existing schedules carry over.
		add_action( Schedule::HOURLY_HOOK, array( 'Altly\Worker', 'run_from_cron' ) );
		add_action( Schedule::SOON_HOOK, array( 'Altly\Worker', 'run_from_cron' ) );

		add_action( 'rest_api_init', array( 'Altly\Rest', 'register' ) );
		add_action( 'wp_abilities_api_categories_init', array( 'Altly\Abilities', 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( 'Altly\Abilities', 'register' ) );

		$is_cron = wp_doing_cron();
		$is_cli  = defined( 'WP_CLI' ) && WP_CLI;

		if ( is_admin() || $is_cron || $is_cli ) {
			add_action( 'init', array( 'Altly\Upgrade', 'maybe_run' ), 5 );
			require_once ALTLY_PLUGIN_DIR . 'includes/update-checker.php';
		}
		if ( is_admin() ) {
			Admin::register();
		}
		if ( $is_cli ) {
			\WP_CLI::add_command( 'altly', 'Altly\Cli' );
		}
	}

	/**
	 * Activation: tables, settings and schedule. Multisite sites that are not the
	 * current one set themselves up on their first admin or cron request.
	 */
	public static function activate() {
		Upgrade::maybe_run( true );
	}

	/**
	 * Deactivation: stop the schedule, keep all data.
	 */
	public static function deactivate() {
		Schedule::clear();
	}

	/**
	 * A new file reached the media library. One small insert and, at most, one
	 * schedule write. Nothing here contacts Altly, so uploads are not slowed down.
	 *
	 * @param int $attachment_id Attachment id.
	 */
	public static function on_new_attachment( $attachment_id ) {
		if ( ! Settings::auto_generate() ) {
			return;
		}
		if ( ! self::is_supported( $attachment_id ) ) {
			// Say so in wp-admin, but write at most once a day.
			if ( 0 === strpos( (string) get_post_mime_type( $attachment_id ), 'image/' ) && Settings::state()['unsupported_at'] < time() - DAY_IN_SECONDS ) {
				Settings::update_state( array( 'unsupported_at' => time() ) );
			}
			return;
		}
		/**
		 * Whether a newly uploaded image should get alt text automatically.
		 *
		 * @since 1.2.0
		 * @param bool $generate      Default true.
		 * @param int  $attachment_id Attachment id.
		 */
		if ( ! apply_filters( 'altly/upload/generate', true, $attachment_id ) ) {
			return;
		}
		Upgrade::maybe_run();
		if ( Queue::add( $attachment_id, 30 ) ) {
			// Leave time for WordPress to finish the image's smaller sizes.
			Schedule::soon( 30 );
		}
	}

	/**
	 * Forget a deleted image.
	 *
	 * @param int $attachment_id Attachment id.
	 */
	public static function on_deleted_attachment( $attachment_id ) {
		if ( ! Upgrade::is_current() ) {
			return;
		}
		$row = Queue::get( $attachment_id );
		if ( $row && 'sent' === $row->status ) {
			// Remember it, so that its result can be cleared at Altly when it comes.
			Queue::update(
				$attachment_id,
				array(
					'status'  => 'gone',
					'next_at' => time() + WEEK_IN_SECONDS,
					'error'   => md5( Images::normalise_name( wp_basename( (string) get_attached_file( $attachment_id ) ) ) ),
				)
			);
		} elseif ( $row ) {
			Queue::remove( $attachment_id );
		}
	}

	/**
	 * Is this an image type Altly can describe?
	 *
	 * @param int $attachment_id Attachment id.
	 */
	public static function is_supported( $attachment_id ) {
		return in_array( get_post_mime_type( $attachment_id ), self::IMAGE_TYPES, true );
	}

	/**
	 * The name this site is known by at Altly. Once set it stays the same in every
	 * request: home_url() can differ between a browser and cron on sites with several
	 * domains, and results are only found under the name they were sent with.
	 *
	 * WordPress sites that share an address need an Altly key each.
	 */
	public static function site_host() {
		$known = Settings::state()['host'];
		return '' !== $known ? $known : self::current_host();
	}

	/** Host of the site's address as configured now, without "www". */
	public static function current_host() {
		$host = (string) wp_parse_url( (string) get_option( 'home' ), PHP_URL_HOST );
		// A WP_HOME built from the request is empty on the command line.
		$host = '' !== $host ? $host : (string) strtok( self::stored_address(), '/:' );
		return preg_replace( '/^www\\./', '', strtolower( $host ) );
	}

	/**
	 * The address stored in the database, without protocol and "www". Unlike home_url()
	 * it does not depend on the request, plugins or constants, but it does change when a
	 * copy is made with the usual tools.
	 */
	public static function stored_address() {
		$options = wp_load_alloptions();
		$home    = isset( $options['home'] ) ? (string) $options['home'] : '';
		return strtolower( preg_replace( '#^(https?:)?//(www\\.)?|/+$#i', '', $home ) );
	}

	/**
	 * Has the site's address changed since Altly last worked here? That is how a copy
	 * looks when nothing else marks it as one. Two signs count: the address in the
	 * database, and a WP_HOME that names a host nobody confirmed. A person confirms a
	 * real move, or an extra domain, once.
	 */
	public static function has_moved() {
		$state = Settings::state();
		if ( '' === $state['address'] ) {
			return false;
		}
		return self::stored_address() !== $state['address'] || ! in_array( self::current_host(), (array) $state['hosts'], true );
	}

	/** Settle on the current address: the first time, or after a person confirmed it. */
	public static function adopt_address() {
		$state = Settings::state();
		$host  = self::current_host();
		if ( '' === $host ) {
			return;
		}
		$changes = array( 'hosts' => array_values( array_unique( array_merge( (array) $state['hosts'], array_filter( array( $host, $state['unconfirmed'] ) ) ) ) ) );
		if ( self::stored_address() !== $state['address'] ) {
			$changes = array(
				'hosts'    => array( $host ),
				'host'     => $host,
				'address'  => self::stored_address(),
				// Images on their way when the site moved come back under the old name.
				'old_host' => '' !== $state['host'] && $state['host'] !== $host ? $state['host'] : $state['old_host'],
			);
		}
		$changes['unconfirmed'] = '';
		Settings::update_state( $changes );
	}

	/** Must a person confirm an address, here or for scheduled tasks? The address, or ''. */
	public static function address_to_confirm() {
		$state = Settings::state();
		if ( self::has_moved() ) {
			return self::stored_address() !== $state['address'] ? self::stored_address() : self::current_host();
		}
		return in_array( $state['unconfirmed'], (array) $state['hosts'], true ) ? '' : $state['unconfirmed'];
	}

	/**
	 * Is this a staging or development copy? A copy of a live database carries the
	 * live key and queue: it would spend credits and collect the live site's results.
	 */
	public static function is_copy() {
		$pantheon = getenv( 'PANTHEON_ENVIRONMENT' );
		$is_copy  = 'production' !== wp_get_environment_type() || ( $pantheon && 'live' !== $pantheon );
		if ( defined( 'ALTLY_RUN_ON_COPY' ) && ALTLY_RUN_ON_COPY ) {
			$is_copy = false;
		}
		/**
		 * Whether this site is a copy on which Altly should stay idle.
		 *
		 * @since 1.2.0
		 * @param bool $is_copy Detected value.
		 */
		return (bool) apply_filters( 'altly/site/is_copy', $is_copy );
	}
}
