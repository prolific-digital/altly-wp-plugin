<?php
/**
 * Administration: the screen, notices and Site Health.
 *
 * @package Altly
 */

namespace Altly;

defined( 'ABSPATH' ) || exit;

/**
 * Loaded on administration requests only.
 */
final class Admin {

	/** Register hooks. */
	public static function register() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
		add_filter( 'site_status_tests', array( __CLASS__, 'site_health' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( ALTLY_PLUGIN_FILE ), array( __CLASS__, 'action_link' ) );
		add_action( 'shutdown', array( __CLASS__, 'maybe_rescue' ), 1000 );
	}

	/** Address of the Altly screen. */
	public static function url() {
		return admin_url( 'upload.php?page=altly' );
	}

	/** Media > Generate Alt Text, where it has always been. */
	public static function menu() {
		add_submenu_page( 'upload.php', __( 'Generate Alt Text', 'altly' ), __( 'Generate Alt Text', 'altly' ), 'manage_options', 'altly', array( __CLASS__, 'render' ) );
	}

	/** The screen. JavaScript fills it; without it, there is a message. */
	public static function render() {
		echo '<div class="wrap"><h1>' . esc_html__( 'Alt text by Altly', 'altly' ) . '</h1><hr class="wp-header-end"><div id="altly-app"><noscript>' . esc_html__( 'This screen needs JavaScript. New images still get alt text without it.', 'altly' ) . '</noscript></div></div>';
	}

	/**
	 * Load the screen's script and styles on that screen only. The API key is never
	 * part of the page: the browser talks to this site, and this site talks to Altly.
	 *
	 * @param string $hook Current screen.
	 */
	public static function assets( $hook ) {
		if ( 'media_page_altly' !== $hook ) {
			return;
		}
		$asset = ALTLY_PLUGIN_DIR . 'build/index.asset.php';
		$asset = is_readable( $asset ) ? require $asset : array(
			'dependencies' => array( 'wp-element', 'wp-i18n', 'wp-api-fetch', 'wp-a11y' ),
			'version'      => ALTLY_VERSION,
		);
		wp_enqueue_script( 'altly-admin', ALTLY_PLUGIN_URL . 'build/index.js', $asset['dependencies'], $asset['version'], true );
		wp_enqueue_style( 'altly-admin', ALTLY_PLUGIN_URL . 'build/index.css', array(), $asset['version'] );
		wp_set_script_translations( 'altly-admin', 'altly', ALTLY_PLUGIN_DIR . 'languages' );
	}

	/** Say it in wp-admin when Altly is not working. */
	public static function notices() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$screen = get_current_screen();
		if ( $screen && 'media_page_altly' === $screen->id ) {
			return; // The screen shows them itself.
		}
		$quiet = $screen && ! in_array( $screen->base, array( 'dashboard', 'upload', 'plugins', 'media' ), true );
		foreach ( Status::notices() as $notice ) {
			// Errors appear everywhere; the rest only where it is relevant.
			if ( 'info' === $notice['level'] || ( $quiet && 'error' !== $notice['level'] ) ) {
				continue;
			}
			printf(
				'<div class="notice notice-%1$s"><p><strong>%2$s</strong> %3$s <a href="%4$s">%5$s</a></p></div>',
				esc_attr( $notice['level'] ),
				esc_html__( 'Alt text:', 'altly' ),
				esc_html( $notice['text'] ),
				esc_url( self::url() ),
				esc_html__( 'Open Altly', 'altly' )
			);
		}
	}

	/**
	 * Tools > Site Health.
	 *
	 * @param array $tests Registered tests.
	 */
	public static function site_health( $tests ) {
		$tests['direct']['altly'] = array(
			'label' => __( 'Automatic alt text', 'altly' ),
			'test'  => array( __CLASS__, 'health_test' ),
		);
		return $tests;
	}

	/** Site Health result. */
	public static function health_test() {
		$problems = array_filter(
			Status::notices(),
			static function ( $n ) {
				return 'info' !== $n['level'];
			}
		);
		$errors   = in_array( 'error', wp_list_pluck( $problems, 'level' ), true );
		$text     = $problems ? wp_list_pluck( $problems, 'text' ) : array( __( 'New images get alt text automatically.', 'altly' ) );
		return array(
			'label'       => $problems ? __( 'Automatic alt text needs attention', 'altly' ) : __( 'Automatic alt text is working', 'altly' ),
			'status'      => $errors ? 'critical' : ( $problems ? 'recommended' : 'good' ),
			'badge'       => array(
				'label' => __( 'Accessibility', 'altly' ),
				'color' => 'blue',
			),
			'description' => '<p>' . implode( '</p><p>', array_map( 'esc_html', $text ) ) . '</p>',
			'actions'     => sprintf( '<p><a href="%s">%s</a></p>', esc_url( self::url() ), esc_html__( 'Open Altly', 'altly' ) ),
			'test'        => 'altly',
		);
	}

	/**
	 * Link on the Plugins screen.
	 *
	 * @param array $links Links.
	 */
	public static function action_link( $links ) {
		array_unshift( $links, sprintf( '<a href="%s">%s</a>', esc_url( self::url() ), esc_html__( 'Settings', 'altly' ) ) );
		return $links;
	}

	/** See Worker::rescue(). Signed-in administration requests only. */
	public static function maybe_rescue() {
		if ( is_user_logged_in() && Schedule::overdue() >= 10 * MINUTE_IN_SECONDS && ! Plugin::is_copy() ) {
			Worker::rescue();
		}
	}
}
