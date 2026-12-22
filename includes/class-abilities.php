<?php
/**
 * WordPress Abilities API, for assistants and automation.
 *
 * @package Altly
 */

namespace Altly;

defined( 'ABSPATH' ) || exit;

/**
 * Only called when WordPress has the Abilities API.
 */
final class Abilities {

	/** Register the category. */
	public static function register_category() {
		wp_register_ability_category(
			'altly',
			array(
				'label'       => __( 'Altly alt text', 'altly' ),
				'description' => __( 'Alt text for images in the media library.', 'altly' ),
			)
		);
	}

	/** Register the abilities. */
	public static function register() {
		$allowed = static function () {
			return current_user_can( 'manage_options' );
		};
		$integer = array( 'type' => 'integer' );

		wp_register_ability(
			'altly/get-status',
			array(
				'label'               => __( 'Get alt text status', 'altly' ),
				'description'         => __( 'How many images have no alt text, what is waiting, and whether anything needs attention.', 'altly' ),
				'category'            => 'altly',
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'missing' => $integer,
						'images'  => $integer,
						'queue'   => array( 'type' => 'object' ),
						'notices' => array( 'type' => 'array' ),
					),
				),
				'execute_callback'    => static function () {
					return array_intersect_key( Status::full(), array_flip( array( 'missing', 'images', 'queue', 'notices' ) ) );
				},
				'permission_callback' => $allowed,
				'meta'                => self::meta( true, true ),
			)
		);
		wp_register_ability(
			'altly/list-missing',
			array(
				'label'               => __( 'List images without alt text', 'altly' ),
				'description'         => __( 'Images that have no alt text, newest first.', 'altly' ),
				'category'            => 'altly',
				'input_schema'        => array(
					'type'       => 'object',
					'default'    => array(),
					'properties' => array(
						'page'     => $integer + array(
							'minimum' => 1,
							'default' => 1,
						),
						'per_page' => $integer + array(
							'minimum' => 1,
							'maximum' => 48,
							'default' => 12,
						),
					),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'items' => array( 'type' => 'array' ),
						'total' => $integer,
					),
				),
				'execute_callback'    => static function ( $input ) {
					return Rest::images(
						wp_parse_args(
							(array) $input,
							array(
								'page'     => 1,
								'per_page' => 12,
							)
						)
					);
				},
				'permission_callback' => $allowed,
				'meta'                => self::meta( true, true ),
			)
		);
		wp_register_ability(
			'altly/queue-images',
			array(
				'label'               => __( 'Generate alt text for images', 'altly' ),
				'description'         => __( 'Queues up to 100 images that have no alt text. Uses credits. Existing alt text is never replaced.', 'altly' ),
				'category'            => 'altly',
				'input_schema'        => array(
					'type'       => 'object',
					'required'   => array( 'ids' ),
					'properties' => array(
						'ids' => array(
							'type'     => 'array',
							'items'    => $integer,
							'maxItems' => 100,
						),
					),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array( 'added' => $integer ),
				),
				'execute_callback'    => static function ( $input ) {
					return Rest::queue(
						array(
							'all' => false,
							'ids' => $input['ids'],
						)
					);
				},
				'permission_callback' => $allowed,
				'meta'                => self::meta( false, true ),
			)
		);
		wp_register_ability(
			'altly/preview-recovery',
			array(
				'label'               => __( 'Preview recovery', 'altly' ),
				'description'         => __( 'Shows what recovering images from an older Altly version would do and cost. Changes nothing.', 'altly' ),
				'category'            => 'altly',
				'output_schema'       => array( 'type' => 'object' ),
				'execute_callback'    => static function () {
					return Recovery::run( true );
				},
				'permission_callback' => $allowed,
				'meta'                => self::meta( true, true ),
			)
		);
	}

	/**
	 * Annotations.
	 *
	 * @param bool $is_readonly Changes nothing.
	 * @param bool $idempotent  Repeating it has no further effect.
	 */
	private static function meta( $is_readonly, $idempotent ) {
		return array(
			'show_in_rest' => true,
			'annotations'  => array(
				'readonly'    => $is_readonly,
				'destructive' => false,
				'idempotent'  => $idempotent,
			),
		);
	}
}
