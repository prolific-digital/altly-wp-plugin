# Changelog

## [1.2.0] - 2026-12-21

### Added
- New JPG and PNG uploads get alt text automatically, without anyone opening the Altly screen. Uploading does not wait for Altly.
- Images wait in line while Altly is unreachable, busy or out of credits, and are retried with growing pauses.
- Messages in wp-admin and Site Health when the key is refused, credits run out, Altly is unreachable, scheduled tasks do not run, or images could not be described.
- Recovery for images sent by versions 0.0.1 and 1.1.x that never got alt text, with a preview of what it does and costs.
- The API key can be set in wp-config.php, Pantheon Secrets or the environment.
- WP-CLI commands (`wp altly`), abilities for the WordPress Abilities API, and documented hooks.
- Altly stays idle on staging and development copies. If the site's address changes, it pauses until somebody confirms the new address.
- On hosts that run WordPress cron from the command line once an hour, such as Pantheon, one run keeps working for up to about two minutes and collects the text it asked for.
- A message when somebody uploads a format Altly cannot read, such as WebP.

### Changed
- "Clear alt text" removes only text that Altly wrote and nobody has edited since. It used to remove all alt text on the site.
- Results are used only when both the image number and the file name match.
- The work list has its own database table. The Altly screen no longer loads the whole media library.
- The smallest suitable version of an image is sent instead of the original.
- Requires WordPress 6.2 and PHP 7.4 (was 5.6 and 7.2).
- Updates still come from this repository's public releases. A release without its packaged zip is ignored.

### Security
- The API key is no longer part of the Altly screen's page source; the browser no longer contacts Altly.
- The key is not sent after a redirect or over an unencrypted connection.
- The bundled React and icon libraries are gone; WordPress's own are used.

### Data
- The first request after the update moves the old "queued" markers into the new table and stops loading the API key on every page. No credits are used. Preview: `wp altly upgrade --dry-run`.

## [1.1.1] - 2026-07-05
- Collects finished alt text from Altly instead of waiting for Altly to send it. Updates through GitHub releases.
