<?php
/**
 * The Altly API key: where it comes from, and never what it is.
 *
 * @package Altly
 */

namespace Altly;

defined( 'ABSPATH' ) || exit;

/**
 * Resolution order: constant, Pantheon secret, environment, database, filter.
 */
final class Credentials {

	const OPTION = 'altly_license_key';

	/**
	 * Resolve the key and its source.
	 *
	 * @return array{0:string,1:string}
	 */
	private static function resolve() {
		$value  = '';
		$source = 'none';

		if ( defined( 'ALTLY_LICENSE_KEY' ) && '' !== (string) constant( 'ALTLY_LICENSE_KEY' ) ) {
			$value  = (string) constant( 'ALTLY_LICENSE_KEY' );
			$source = 'constant';
		}
		if ( '' === $value ) {
			$value  = self::pantheon_secret();
			$source = '' !== $value ? 'pantheon' : $source;
		}
		if ( '' === $value ) {
			$value  = (string) getenv( 'ALTLY_LICENSE_KEY' );
			$source = '' !== $value ? 'environment' : $source;
		}
		if ( '' === $value ) {
			$value  = (string) get_option( self::OPTION, '' );
			$source = '' !== $value ? 'database' : $source;
		}

		/**
		 * Supply the API key from somewhere else.
		 *
		 * @since 1.2.0
		 * @param string $value  The key found so far.
		 * @param string $name   Always 'license_key'.
		 * @param string $source Where it was found.
		 */
		$filtered = (string) apply_filters( 'altly/credential', $value, 'license_key', $source );
		if ( $filtered !== $value ) {
			$source = '' !== $filtered ? 'filter' : 'none';
		}
		return array( trim( $filtered ), $source );
	}

	/**
	 * The key in Pantheon Secrets, or an empty string. Looked up once per request: each
	 * lookup takes a few milliseconds, and without the empty default a missing secret
	 * adds a line to the site's error log every time.
	 */
	private static function pantheon_secret() {
		static $secret = null;
		if ( null === $secret ) {
			$secret = '';
			if ( function_exists( 'pantheon_get_secret' ) ) {
				try {
					$secret = trim( (string) pantheon_get_secret( 'altly_license_key', '' ) );
				} catch ( \Throwable $e ) {
					$secret = '';
				}
			}
		}
		return $secret;
	}

	/** The key, or an empty string. */
	public static function get() {
		return self::resolve()[0];
	}

	/** One of constant, pantheon, environment, database, filter, none. */
	public static function source() {
		return self::resolve()[1];
	}

	/** Is the key managed in code, so the settings screen must not change it? */
	public static function is_locked() {
		return ! in_array( self::source(), array( 'database', 'none' ), true );
	}

	/**
	 * What screens, REST responses and the command line may show.
	 *
	 * @return array{set:bool,source:string,last4:string,locked:bool}
	 */
	public static function describe() {
		list( $key, $source ) = self::resolve();
		return array(
			'set'    => '' !== $key,
			'source' => $source,
			'last4'  => strlen( $key ) >= 12 ? substr( $key, -4 ) : '',
			'locked' => ! in_array( $source, array( 'database', 'none' ), true ),
		);
	}

	/**
	 * Store or (with an empty string) remove the key.
	 *
	 * @param string $key New key.
	 */
	public static function store( $key ) {
		// Not autoloaded: the front end never needs it.
		update_option( self::OPTION, trim( $key ), false );
	}

	/**
	 * Tells two keys apart without storing either in readable form.
	 */
	public static function fingerprint() {
		$key = self::get();
		return '' === $key ? '' : substr( wp_hash( 'altly' . $key ), 0, 12 );
	}
}
