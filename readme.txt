=== Altly - AI Text Generator ===
Contributors: prolificdigital
Tags: accessibility, alt text, AI, images, seo
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 8.4
Stable tag: 1.2.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html
Altly is a cutting-edge plugin that seamlessly integrates Altly’s AI-powered alt text generation into your WordPress website, transforming your media library into an accessibility and SEO asset.

== Description ==
Altly is a cutting-edge plugin that seamlessly integrates Altly’s AI-powered alt text generation into your WordPress website, transforming your media library into an accessibility and SEO asset. By automatically creating detailed, optimized alt text without overwriting your existing content—and allowing for manual adjustments when needed—Altly saves you time, ensures compliance with accessibility standards, and boosts your site’s search engine performance.

== Installation ==
1. Upload the plugin files to the `/wp-content/plugins/altly` directory, or install the plugin through
   the WordPress plugins screen directly.
2. Activate the plugin through the 'Plugins' screen in WordPress.
3. Navigate to **Media > Generate Alt Text** to enter your Altly API key.
4. Use the dashboard to view images missing alt text, bulk generate alt text, or clear alt text as needed.
5. Automatic updates come from the Prolific Digital license server and need no license key.

== Frequently Asked Questions ==
= How does this plugin generate alt text? =
Altly sends images from your media library to an external AI service which analyzes them and returns descriptive alt text. 
This text is then saved as the image's alt attribute.

= Is my API key secure? =
Yes. The plugin uses WordPress nonces and capability checks to ensure that API operations are performed only by authorized 
users. However, ensure you only use API keys that are meant for public exposure.

= Can I revert changes if needed? =
Yes, you can clear all alt text via the settings page. It is recommended to back up your site before performing bulk actions.

== Screenshots ==
1. **Dashboard View:** Displays images missing alt text along with overall stats.
2. **Settings Page:** Allows you to configure your API key and manage alt text generation.

== Changelog ==
= 1.2.0 =
* Changed: updates now come from the Prolific Digital license server instead of GitHub Releases (no license key needed).
* Changed: plugin-update-checker is installed with Composer instead of bundled in the repository.
* Changed: requires WordPress 6.5+ and PHP 8.4+.
* Added: translations load from `languages/`.
* Added: uninstalling removes the Altly settings and the sync cron event (alt text and attachment meta are kept).
* Fixed: the build reads the public API URLs from a committed `.env.example` when no local `.env` exists.
* Fixed: the "requires an API license key" admin notice is translatable and escaped.
* Removed: the `ALTLY_UPDATE_REPO_URL` constant and `altly_update_repo_url` filter.

= 1.1.1 =
* Fixed: saving a new API key now takes effect immediately — Bulk Generate and the credits check use the fresh key without needing a page reload.
* Fixed: the low-credit notice no longer shows the "credits are exhausted" message when credits remain; it now reports the actual remaining balance.

= 1.1.0 =
* Added: self-updates via GitHub Releases (vendored Plugin Update Checker) — future releases are offered as a normal WP Dashboard update.
* Changed: delivery is now pull-only. The plugin polls the Altly API for finished alt text ("Sync results" action + an hourly cron backstop) and writes it locally; the API no longer pushes results to your site.

= 1.0.0 =
* Initial release.
* Generates alt text for images using an external AI API.
* Includes bulk generation and clearing of alt text features.
* Provides an intuitive admin interface for API key configuration.

== Upgrade Notice ==
= 1.2.0 =
Requires PHP 8.4+. Updates now come from the Prolific Digital license server.

= 1.1.0 =
This release must be installed manually (upload the zip via Plugins > Add New > Upload Plugin) — it is the first version with the self-update checker, so earlier versions cannot detect or install it automatically. Every release after this one is offered automatically.

= 1.0.0 =
Initial release. Enjoy your new AI-powered alt text generator!
