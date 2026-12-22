=== Altly - AI Text Generator ===
Contributors: prolificdigital
Tags: accessibility, alt text, images, media library
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.2.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Writes alt text for new images in your media library automatically, using the Altly service.

== Description ==

Upload an image and Altly describes it a few minutes later. You do not need to click anything.

* New JPG and PNG uploads get alt text automatically.
* Alt text that is already there is never changed.
* Existing images can be described in one go, after you confirm the cost in credits.
* If Altly cannot be reached, images wait in line and nothing is lost.
* If something needs your attention, WordPress tells you: in wp-admin and under Tools > Site Health.

You need an Altly account and an API key from https://app.altly.io.

= What is sent to Altly =

For each JPG or PNG without alt text: the image file, its number in your media library, your site's address, and the chosen speed. Altly sends the image to an AI provider to write the text. See https://altly.ai for the terms of service.

== Installation ==

1. Upload the plugin and activate it.
2. Go to Media > Generate Alt Text and enter your API key.
3. New images now get alt text by themselves. To describe the images you already have, choose "Describe existing images".

== Frequently Asked Questions ==

= Will it change alt text I wrote? =

No. It only fills in alt text that is missing.

= Where can I keep the API key? =

On the settings screen, in wp-config.php, in Pantheon Secrets or in the server environment. See the README in the source repository.

= It does not seem to work on my staging site =

That is intended. A copy of your site would use your credits and collect the live site's results, so Altly stays idle on staging and development copies.

= My site has almost no visitors =

WordPress runs scheduled tasks when somebody visits. On a very quiet site, ask your host to run WordPress cron from the server, or run "wp altly run" on a schedule.

== Changelog ==

= 1.2.0 =
* New uploads get alt text automatically again.
* Images left over from older versions can be recovered.
* Clear messages in wp-admin when something is wrong.
* The API key no longer appears in any page.

The full list is in CHANGELOG.md.

== Upgrade Notice ==

= 1.2.0 =
Brings back automatic alt text for new uploads. Settings and alt text are kept.
