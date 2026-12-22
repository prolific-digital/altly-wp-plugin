<?php
/**
 * Reading and writing individual images.
 *
 * @package Altly
 */

namespace Altly;

defined( 'ABSPATH' ) || exit;

/**
 * The only place that writes alt text.
 */
final class Images {

	const ALT_META       = '_wp_attachment_image_alt';
	const GENERATED_META = '_altly_generated'; // Hash of the text Altly wrote.
	const MAX_LENGTH     = 500;

	/**
	 * Current alt text, read past any stale cache entry.
	 *
	 * @param int $attachment_id Attachment id.
	 */
	public static function alt( $attachment_id ) {
		wp_cache_delete( $attachment_id, 'post_meta' );
		return trim( (string) get_post_meta( $attachment_id, self::ALT_META, true ) );
	}

	/**
	 * Store alt text for an image that has none. Text that is already there is
	 * never replaced, whoever wrote it.
	 *
	 * @param int    $attachment_id Attachment id.
	 * @param string $text          Text from Altly. Treated as untrusted plain text.
	 * @return string saved, has_text, empty, or failed.
	 */
	public static function save_alt( $attachment_id, $text ) {
		$text = is_string( $text ) ? sanitize_text_field( $text ) : '';
		$text = function_exists( 'mb_substr' ) ? mb_substr( $text, 0, self::MAX_LENGTH ) : substr( $text, 0, self::MAX_LENGTH );

		/**
		 * Change the alt text before it is saved. Return an empty string to save nothing.
		 *
		 * @since 1.2.0
		 * @param string $text          Text from Altly.
		 * @param int    $attachment_id Attachment id.
		 */
		$text = trim( sanitize_text_field( (string) apply_filters( 'altly/alt_text/before_save', $text, $attachment_id ) ) );
		if ( '' === $text ) {
			return 'empty';
		}
		if ( '' !== self::alt( $attachment_id ) ) {
			/**
			 * A result was not used because the image already has alt text.
			 *
			 * @since 1.2.0
			 * @param int $attachment_id Attachment id.
			 */
			do_action( 'altly/alt_text/skipped', $attachment_id );
			return 'has_text';
		}

		// update_post_meta() expects slashed data. The row may exist but be blank.
		if ( ! update_post_meta( $attachment_id, self::ALT_META, wp_slash( $text ) ) ) {
			return 'failed';
		}
		update_post_meta( $attachment_id, self::GENERATED_META, md5( $text ) );
		/**
		 * Altly wrote alt text for an image.
		 *
		 * @since 1.2.0
		 * @param int    $attachment_id Attachment id.
		 * @param string $text          The saved text.
		 */
		do_action( 'altly/alt_text/saved', $attachment_id, $text );
		return 'saved';
	}

	/**
	 * The file to send: the smallest JPG or PNG that is still at least 1024 pixels
	 * on its long side. Altly works at that size, so anything larger only makes the
	 * request slower.
	 *
	 * @param int $attachment_id Attachment id.
	 * @return string Path, or an empty string when there is no usable file.
	 */
	public static function file_to_send( $attachment_id ) {
		$original      = get_attached_file( $attachment_id );
		$usable        = static function ( $path ) {
			return $path && is_readable( $path ) && preg_match( '/\.(jpe?g|png)$/i', $path ) && filesize( $path ) > 0 && filesize( $path ) <= Api::MAX_FILE_BYTES;
		};
		$best          = '';
		$fallback      = '';
		$best_edge     = PHP_INT_MAX;
		$fallback_edge = 0;
		$meta          = wp_get_attachment_metadata( $attachment_id );
		foreach ( isset( $meta['sizes'] ) ? (array) $meta['sizes'] : array() as $size ) {
			if ( empty( $size['file'] ) || ! $original ) {
				continue;
			}
			// Cropped versions can lose what the picture is about.
			if ( ! empty( $meta['width'] ) && ! empty( $meta['height'] ) && ! empty( $size['width'] ) && ! empty( $size['height'] )
				&& abs( $meta['width'] / $meta['height'] - $size['width'] / $size['height'] ) > 0.03 ) {
				continue;
			}
			$edge = max( (int) $size['width'], (int) $size['height'] );
			$path = path_join( dirname( $original ), wp_basename( $size['file'] ) );
			if ( ! $usable( $path ) ) {
				continue;
			}
			if ( $edge >= 1024 && $edge < $best_edge ) {
				$best      = $path;
				$best_edge = $edge;
			} elseif ( $edge > $fallback_edge ) {
				$fallback      = $path;
				$fallback_edge = $edge;
			}
		}
		if ( $best ) {
			return $best;
		}
		if ( $usable( $original ) ) {
			return $original;
		}
		return $fallback;
	}

	/**
	 * Does a result's file name belong to this attachment? Attachment ids repeat
	 * from site to site, so the id alone is not proof.
	 *
	 * @param int         $attachment_id Attachment id.
	 * @param string|null $file_name     Name Altly received, or null from an older API.
	 */
	public static function file_name_matches( $attachment_id, $file_name ) {
		if ( ! is_string( $file_name ) || '' === $file_name ) {
			return false;
		}
		$given = self::normalise_name( $file_name );
		$files = array( get_attached_file( $attachment_id ), wp_get_original_image_path( $attachment_id ) );
		foreach ( array_filter( $files ) as $file ) {
			if ( self::normalise_name( wp_basename( $file ) ) === $given ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * File name without extension, WordPress size suffixes, and characters the API replaces.
	 *
	 * @param string $name File name.
	 */
	public static function normalise_name( $name ) {
		$name = strtolower( preg_replace( '/[^A-Za-z0-9._-]/', '_', $name ) );
		$name = preg_replace( '/\.[a-z0-9]+$/', '', $name );
		do {
			$before = $name;
			$name   = preg_replace( '/-(\d+x\d+|scaled|rotated|e\d{13})$/', '', $name );
		} while ( $before !== $name );
		return substr( $name, -90 );
	}

	/**
	 * Alt text Altly wrote that nobody has changed since.
	 *
	 * @param bool $dry_run Only count.
	 * @param int  $seconds Stop after this long; the caller asks again.
	 * @return array{count:int,remaining:int}
	 */
	public static function clear_generated( $dry_run, $seconds = 15 ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a one-off administrative action.
		$rows      = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT g.post_id, g.meta_value hash, a.meta_value alt FROM {$wpdb->postmeta} g JOIN {$wpdb->postmeta} a ON a.post_id = g.post_id AND a.meta_key = %s WHERE g.meta_key = %s",
				self::ALT_META,
				self::GENERATED_META
			)
		);
		$count     = 0;
		$remaining = 0;
		$deadline  = microtime( true ) + $seconds;
		foreach ( $rows as $row ) {
			if ( md5( $row->alt ) !== $row->hash ) {
				continue; // Edited by a person.
			}
			if ( ! $dry_run && microtime( true ) > $deadline ) {
				++$remaining;
				continue;
			}
			++$count;
			if ( ! $dry_run ) {
				// Only this exact text: somebody may be editing it right now.
				delete_post_meta( $row->post_id, self::ALT_META, wp_slash( $row->alt ) );
				delete_post_meta( $row->post_id, self::GENERATED_META );
			}
		}
		if ( ! $dry_run && $count ) {
			/**
			 * Unedited alt text written by Altly was removed.
			 *
			 * @since 1.2.0
			 * @param int $count Number of images.
			 */
			do_action( 'altly/alt_text/cleared', $count );
		}
		return compact( 'count', 'remaining' );
	}
}
