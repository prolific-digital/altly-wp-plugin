<?php
/**
 * Plugin Name:       Altly - AI Text Generator
 * Plugin URI:        https://altly.ai
 * Description:       Writes alt text for new images in your media library automatically, using the Altly service.
 * Version:           1.2.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            Prolific Digital
 * Author URI:        https://prolificdigital.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       altly
 * Domain Path:       /languages
 * Update URI:        https://github.com/prolific-digital/altly-wp-plugin
 *
 * @package Altly
 */

defined( 'ABSPATH' ) || exit;

// Two copies (for example "altly" and "altly-wp-plugin") must not both load.
if ( defined( 'ALTLY_VERSION' ) ) {
	return;
}

define( 'ALTLY_VERSION', '1.2.0' );
define( 'ALTLY_PLUGIN_FILE', __FILE__ );
define( 'ALTLY_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'ALTLY_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

// Overridable in wp-config.php for local testing.
if ( ! defined( 'ALTLY_API_BASE_URL' ) ) {
	define( 'ALTLY_API_BASE_URL', 'https://api.altly.io/v2' );
}

spl_autoload_register(
	static function ( $class_name ) {
		if ( 0 !== strpos( $class_name, 'Altly\\' ) ) {
			return;
		}
		$file = ALTLY_PLUGIN_DIR . 'includes/class-' . strtolower( str_replace( array( 'Altly\\', '_' ), array( '', '-' ), $class_name ) ) . '.php';
		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
);

register_activation_hook( __FILE__, array( 'Altly\Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Altly\Plugin', 'deactivate' ) );

Altly\Plugin::boot();
