<?php
/**
 * The REST routes behind the Altly screen.
 *
 * @package Altly
 */

namespace Altly;

defined( 'ABSPATH' ) || exit;

/**
 * All routes need manage_options. For browser sessions WordPress itself checks the
 * REST nonce before treating anybody as signed in. There is no public route: the
 * inbound /receive-alt route of version 0.0.1 is gone for good.
 */
final class Rest {

	const NS = 'altly/v1';

	/** Register the routes. */
	public static function register() {
		$dry_run = array(
			'dry_run' => array(
				'type'    => 'boolean',
				'default' => true,
			),
		);
		self::route( '/status', 'GET', 'status' );
		self::route(
			'/images',
			'GET',
			'images',
			array(
				'page'     => array(
					'type'    => 'integer',
					'minimum' => 1,
					'default' => 1,
				),
				'per_page' => array(
					'type'    => 'integer',
					'minimum' => 1,
					'maximum' => 48,
					'default' => 12,
				),
			)
		);
		self::route(
			'/queue',
			'POST',
			'queue',
			array(
				'ids' => array(
					'type'     => 'array',
					'items'    => array( 'type' => 'integer' ),
					'maxItems' => 100,
				),
				'all' => array(
					'type'    => 'boolean',
					'default' => false,
				),
			)
		);
		self::route( '/run', 'POST', 'run' );
		self::route( '/retry', 'POST', 'retry' );
		self::route( '/clear-queue', 'POST', 'clear_queue' );
		self::route(
			'/recover',
			'POST',
			'recover',
			$dry_run + array(
				'old_host' => array(
					'type'    => 'string',
					'default' => '',
					'pattern' => '^[A-Za-z0-9.:-]{0,253}$',
				),
			)
		);
		self::route( '/clear-generated', 'POST', 'clear_generated', $dry_run );
		self::route(
			'/settings',
			'POST',
			'settings',
			array(
				'key'             => array(
					'type'      => 'string',
					'maxLength' => 200,
				),
				'remove_key'      => array(
					'type'    => 'boolean',
					'default' => false,
				),
				'mode'            => array(
					'type' => 'string',
					'enum' => array( 'instant', 'relaxed' ),
				),
				'auto'            => array( 'type' => 'boolean' ),
				'confirm_address' => array(
					'type'    => 'boolean',
					'default' => false,
				),
			)
		);
	}

	/**
	 * Register one route.
	 *
	 * @param string $path     Path.
	 * @param string $method   HTTP method.
	 * @param string $callback Method of this class.
	 * @param array  $args     Argument schema.
	 */
	private static function route( $path, $method, $callback, array $args = array() ) {
		register_rest_route(
			self::NS,
			$path,
			array(
				'methods'             => $method,
				'callback'            => array( __CLASS__, $callback ),
				'permission_callback' => static function () {
					return current_user_can( 'manage_options' );
				},
				'args'                => $args,
			)
		);
	}

	/** Current status. */
	public static function status() {
		return Status::full();
	}

	/**
	 * Images without alt text.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public static function images( $request ) {
		$rows = Queue::missing_page( $request['page'], $request['per_page'] );
		_prime_post_caches( array_map( 'intval', wp_list_pluck( $rows, 'ID' ) ), false, true );
		$items = array();
		foreach ( $rows as $row ) {
			$id      = (int) $row->ID;
			$items[] = array(
				'id'     => $id,
				'title'  => get_the_title( $id ),
				'file'   => wp_basename( (string) get_attached_file( $id ) ),
				'thumb'  => (string) wp_get_attachment_image_url( $id, 'thumbnail' ),
				'edit'   => (string) get_edit_post_link( $id, 'raw' ),
				'status' => (string) $row->status,
				'reason' => Status::reason( (string) $row->error ),
			);
		}
		return array(
			'items' => $items,
			'total' => Queue::count_missing(),
		);
	}

	/**
	 * Add images to the work list.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public static function queue( $request ) {
		$added = 0;
		if ( $request['all'] ) {
			$added = Queue::add_all_missing();
		} else {
			foreach ( (array) $request['ids'] as $id ) {
				if ( Plugin::is_supported( $id ) && current_user_can( 'edit_post', $id ) && '' === Images::alt( $id ) ) {
					$added += (int) Queue::add( $id );
				}
			}
		}
		if ( $added ) {
			Schedule::soon( 0 );
		}
		return array( 'added' => $added );
	}

	/** Check now: a short run while the person waits. */
	public static function run() {
		return Worker::run( 15, true );
	}

	/** Try failed images again. */
	public static function retry() {
		$count = Queue::restart( 'failed' ) + Queue::restart( 'no_text' );
		Settings::update_state( array( 'failed' => 0 ) );
		if ( $count ) {
			Schedule::soon( 0 );
		}
		return array( 'restarted' => $count );
	}

	/** Forget images that have not been sent. */
	public static function clear_queue() {
		$count = Queue::clear_waiting();
		Settings::update_state( array( 'failed' => 0 ) );
		return array( 'removed' => $count );
	}

	/**
	 * Recover images from older versions.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public static function recover( $request ) {
		return Recovery::run( $request['dry_run'], $request['old_host'] );
	}

	/**
	 * Remove unedited text written by Altly.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public static function clear_generated( $request ) {
		return Images::clear_generated( $request['dry_run'] );
	}

	/**
	 * Save settings. A new key is checked with Altly first.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public static function settings( $request ) {
		if ( null !== $request['mode'] ) {
			Settings::set_mode( $request['mode'] );
		}
		if ( null !== $request['auto'] ) {
			Settings::set_auto_generate( $request['auto'] );
		}
		if ( $request['confirm_address'] ) {
			Plugin::adopt_address();
			Schedule::soon( 5 );
		}
		$new_key = trim( (string) $request['key'] );
		if ( '' !== $new_key || $request['remove_key'] ) {
			if ( Credentials::is_locked() ) {
				return new \WP_Error( 'altly_locked', __( 'The API key is managed in code and cannot be changed here.', 'altly' ), array( 'status' => 409 ) );
			}
			$saved = '' !== $new_key ? self::save_key( $new_key ) : Credentials::store( '' );
			if ( is_wp_error( $saved ) ) {
				return $saved;
			}
		}
		/**
		 * Settings were saved. The key is not passed on.
		 *
		 * @since 1.2.0
		 */
		do_action( 'altly/settings/saved' );
		return Status::full();
	}

	/**
	 * Check and store a key. Shared with the command line.
	 *
	 * @param string $key New key.
	 * @return true|\WP_Error
	 */
	public static function save_key( $key ) {
		if ( ! preg_match( '/^[A-Za-z0-9_-]{8,200}$/', $key ) ) {
			return new \WP_Error( 'altly_bad_key', __( 'This does not look like an Altly API key.', 'altly' ), array( 'status' => 400 ) );
		}
		$answer = Api::validate( $key );
		if ( 401 === $answer['status'] ) {
			return new \WP_Error( 'altly_bad_key', __( 'Altly does not accept this API key.', 'altly' ), array( 'status' => 400 ) );
		}
		if ( 200 !== $answer['status'] ) {
			return new \WP_Error( 'altly_unavailable', __( 'Altly could not be reached to check the key. It was not saved; please try again.', 'altly' ), array( 'status' => 502 ) );
		}
		Credentials::store( $key );
		Settings::update_state(
			array(
				'key'          => Credentials::fingerprint(),
				'problem'      => '',
				'problem_at'   => 0,
				'paused_until' => 0,
				'failures'     => 0,
				'last_ok'      => time(),
				'credits_at'   => time(),
				'credits'      => isset( $answer['body']['data']['credits'] ) ? (int) $answer['body']['data']['credits'] : null,
			)
		);
		if ( ! Plugin::has_moved() ) {
			Plugin::adopt_address(); // On a paused site, confirming the address is a separate decision.
		}
		Schedule::soon( 5 );
		return true;
	}
}
