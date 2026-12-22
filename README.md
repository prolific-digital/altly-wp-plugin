# Altly for WordPress

Writes alt text for new images automatically, using [Altly](https://altly.ai). Requires WordPress 6.2 and PHP 7.4.

**Install:** download [altly.zip](https://github.com/prolific-digital/altly-wp-plugin/releases/latest/download/altly.zip), then Plugins > Add New > Upload. Later versions arrive as normal WordPress updates, from this repository's releases.

## The API key

The first place that has a value wins. When the key is set in code, the settings screen shows it as managed and cannot change it.

| Place | Name |
| --- | --- |
| `wp-config.php` | `ALTLY_LICENSE_KEY` |
| Pantheon Secrets | `altly_license_key` (runtime, web scope) |
| Environment | `ALTLY_LICENSE_KEY` |
| Database | the settings screen, or `wp altly settings set key < file` |

The key is never shown in full, logged or sent to the browser.

## Command line

| Command | What it does |
| --- | --- |
| `wp altly status` | How things are going |
| `wp altly run [--until-done]` | Send and collect now |
| `wp altly generate [--dry-run]` | Queue every image without alt text |
| `wp altly recover [--dry-run] [--old-host=<host>]` | Recover images from older versions |
| `wp altly upgrade [--dry-run]` | Move data from older versions (also happens by itself) |
| `wp altly confirm-address` | After a move: this is the live site |
| `wp altly settings list\|get\|set` | Settings |

On a site without visitors, run `wp altly run` from a system cron job every five minutes.

## How it works

1. An upload adds one row to the `altly_queue` table and plans a WP-Cron run. No request leaves the site during the upload.
2. The run sends waiting images to Altly and collects finished text. An hourly run is the safety net.
3. If scheduled tasks do not run, an administration request does a small run after its page has been delivered (PHP-FPM and LiteSpeed only), and wp-admin shows a warning.

Two WordPress sites on one address (for example a subdirectory network) need a separate Altly key each.

Staging and development copies stay idle, and so does a site whose address changed until somebody confirms it. To test on one, define `ALTLY_RUN_ON_COPY` as `true`.

[Hooks](docs/hooks.md) · [Changes](CHANGELOG.md) · [Updating and rolling back](UPGRADING.md) · [Releasing](RELEASING.md)

## Development

```
npm ci && npm run build      # the admin screen
composer install             # the update checker and the coding standard
composer phpcs
ALTLY_TESTING=1 wp eval-file wp-content/plugins/altly/tests/run.php   # development site only
scripts/package.sh           # dist/altly.zip, exactly as a release builds it
```
