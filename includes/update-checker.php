<?php
/**
 * Automatic updates from this plugin's public GitHub releases.
 *
 * Loaded on administration, cron and command-line requests only.
 *
 * @package Altly
 */

defined( 'ABSPATH' ) || exit;

( static function () {
	$loader = ALTLY_PLUGIN_DIR . 'vendor/yahnis-elsts/plugin-update-checker/plugin-update-checker.php';
	if ( ! is_readable( $loader ) ) {
		return; // A source checkout without "composer install". Release zips include it.
	}
	require_once $loader;

	/**
	 * GitHub repository to read releases from. The constant exists for testing.
	 *
	 * @since 1.1.0
	 * @param string $url Repository address.
	 */
	$repository = apply_filters( 'altly_update_repo_url', defined( 'ALTLY_UPDATE_REPO_URL' ) ? ALTLY_UPDATE_REPO_URL : 'https://github.com/prolific-digital/altly-wp-plugin/' );
	$checker    = \YahnisElsts\PluginUpdateChecker\v5\PucFactory::buildUpdateChecker( $repository, ALTLY_PLUGIN_FILE, 'altly' );
	$api        = $checker->getVcsApi();
	if ( $api ) {
		// Only the packaged altly.zip. GitHub's own source archive has no built files,
		// so an incomplete release must offer nothing rather than that.
		$api->enableReleaseAssets( '/^altly\.zip$/i', $api::REQUIRE_RELEASE_ASSETS );
	}
} )();
