<?php
/**
 * Talks to Altly.
 *
 * @package Altly
 */

namespace Altly;

defined( 'ABSPATH' ) || exit;

/**
 * Every request leaves through request(). The key is added last and never appears
 * in a return value, a log line or an error message.
 */
final class Api {

	const MAX_FILE_BYTES = 4194304; // The API's limit.

	/**
	 * Make a request.
	 *
	 * @param string $method GET or POST.
	 * @param string $path   Path below the API base.
	 * @param array  $args   Arguments for wp_remote_request().
	 * @param string $key    Key to use; the site's own by default.
	 * @return array{status:int,body:array,retry_after:int} Status 0 = no answer.
	 */
	public static function request( $method, $path, array $args = array(), $key = null ) {
		$key = null === $key ? Credentials::get() : $key;
		$url = ALTLY_API_BASE_URL . $path;

		// Never send the key unencrypted, except to a local test server.
		if ( 0 !== strpos( $url, 'https://' ) && 'local' !== wp_get_environment_type() && ! ( defined( 'ALTLY_ALLOW_HTTP' ) && ALTLY_ALLOW_HTTP ) ) {
			return self::answer( 0 );
		}

		$args = array_merge(
			array(
				'timeout'             => 20,
				// A redirect could carry the key to another host.
				'redirection'         => 0,
				'limit_response_size' => 2 * MB_IN_BYTES,
				'user-agent'          => 'Altly-WordPress/' . ALTLY_VERSION,
			),
			$args
		);
		/**
		 * Adjust an outgoing request. The key is not included.
		 *
		 * @since 1.2.0
		 * @param array  $args   Arguments for wp_remote_request().
		 * @param string $path   Path below the API base.
		 * @param string $method GET or POST.
		 */
		$args = (array) apply_filters( 'altly/http/args', $args, $path, $method );

		$args['method']                   = $method;
		$args['headers']                  = isset( $args['headers'] ) ? (array) $args['headers'] : array();
		$args['headers']['Authorization'] = 'Bearer ' . $key;

		$response = wp_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			return self::answer( 0 );
		}
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		return self::answer(
			(int) wp_remote_retrieve_response_code( $response ),
			is_array( $body ) ? $body : array(),
			(int) wp_remote_retrieve_header( $response, 'retry-after' )
		);
	}

	/**
	 * Shape of every answer.
	 *
	 * @param int   $status      HTTP status, or 0.
	 * @param array $body        Decoded body.
	 * @param int   $retry_after Seconds, if the server asked for a pause.
	 */
	private static function answer( $status, array $body = array(), $retry_after = 0 ) {
		return array(
			'status'      => $status,
			'body'        => $body,
			'retry_after' => $retry_after,
		);
	}

	/**
	 * Check a key and read the credit balance.
	 *
	 * @param string $key Key to check; the site's own by default.
	 */
	public static function validate( $key = null ) {
		return self::request( 'POST', '/validate', array( 'timeout' => 15 ), $key );
	}

	/**
	 * Send one image.
	 *
	 * @param int    $attachment_id Attachment id.
	 * @param string $file          Path of the file to send.
	 * @param string $mode          instant or relaxed.
	 */
	public static function send_image( $attachment_id, $file, $mode ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file.
		$contents = file_get_contents( $file );
		if ( false === $contents ) {
			return self::answer( 400 );
		}
		$boundary = 'altly-' . wp_generate_password( 24, false );
		$name     = preg_replace( '/[^A-Za-z0-9._-]/', '_', wp_basename( $file ) );
		$body     = '';
		foreach (
			array(
				'platform_id' => Plugin::site_host(),
				'image_id'    => (string) $attachment_id,
				'mode'        => $mode,
			) as $field => $value
		) {
			$body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$field}\"\r\n\r\n{$value}\r\n";
		}
		$body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"file\"; filename=\"{$name}\"\r\nContent-Type: application/octet-stream\r\n\r\n{$contents}\r\n--{$boundary}--\r\n";
		unset( $contents );

		return self::request(
			'POST',
			'/queue',
			array(
				'timeout' => 30,
				'headers' => array( 'Content-Type' => 'multipart/form-data; boundary=' . $boundary ),
				'body'    => $body,
			)
		);
	}

	/**
	 * Read finished results.
	 *
	 * @param string $platform Site name at Altly.
	 * @param int    $after    Only results after this id.
	 */
	public static function results( $platform, $after = 0 ) {
		$query = array(
			'platform_id' => $platform,
			'limit'       => 100,
		);
		if ( $after ) {
			$query['after'] = $after;
		}
		return self::request( 'GET', '/results?' . http_build_query( $query, '', '&' ) );
	}

	/**
	 * Tell Altly which results were dealt with.
	 *
	 * @param string $platform Site name at Altly.
	 * @param array  $rows     Results as received.
	 */
	public static function acknowledge( $platform, array $rows ) {
		$by_row = isset( $rows[0]['id'] );
		$ids    = array_map( 'intval', wp_list_pluck( $rows, $by_row ? 'id' : 'wp_attachment_id' ) );
		return self::request(
			'POST',
			'/results/ack?' . http_build_query( array( 'platform_id' => $platform ), '', '&' ),
			array(
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode( array( $by_row ? 'result_ids' : 'wp_attachment_ids' => array_values( array_unique( $ids ) ) ) ),
			)
		);
	}
}
