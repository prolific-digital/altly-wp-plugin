# Upgrading Altly - AI Text Generator to 1.2.0

| | |
|---|---|
| Previous version | 1.1.1 (tag `v1.1.1`) |
| New version | 1.2.0 |
| Slug | `altly` (unchanged; text domain `altly`) |
| Main file | `altly.php` (unchanged) |
| GitHub repo | `prolific-digital/altly-wp-plugin` → `prolific-digital/altly` after the planned rename |
| Requires | WordPress 6.5+, PHP 8.4+. No other plugins. An Altly account API key for the plugin to do anything. |
| License | Free (no key needed) |
| Update source | https://api.prolificdigital.io/api/update?plugin=altly |

## Before you update
- Check that PHP is 8.4+ (`wp eval 'echo PHP_VERSION;'`). On older PHP the site will NOT be offered this update. If it's installed manually anyway, the plugin will fatal (Composer platform check). 1.1.1 ran on PHP 7.2+, so check this on every site.
- Take a backup (files + DB).
- Note the installed folder name (`wp plugin list --fields=name,version | grep -i altly`). Release zips of 1.1.x unpacked to `altly/`; a git checkout is `altly-wp-plugin/`.
- Note whether the site has an Altly API key saved (**Media → Generate Alt Text**). It is stored in the `altly_license_key` option and must survive the update.

## How to update
1. Automatic (preferred): Dashboard → Updates, or `wp plugin update <installed-folder>`. Sites on 1.1.x still check **GitHub Releases** of `prolific-digital/altly-wp-plugin`, so the `v1.2.0` GitHub Release must have `altly.zip` attached (the release workflow does this). From 1.2.0 on, the site checks the Prolific license server instead. No license key is needed. The site keeps its current folder name; that's expected.
2. Manual: download `altly.zip` from the `v1.2.0` GitHub Release, then replace the contents of the EXISTING plugin folder over SFTP/SSH, keeping the folder name. **Do NOT delete the plugin in wp-admin to reinstall it.** Deleting runs uninstall.php, which deletes the saved Altly API key (`altly_license_key`), the default mode (`altly_default_mode`) and the hourly sync cron event. Alt text and attachment meta are kept. **Do NOT upload the zip through Plugins → Add New when the folder name differs:** that installs a second copy.

## After updating
- Nothing to reactivate: the main file is still `altly.php`.
- If wp-config.php defines `ALTLY_UPDATE_REPO_URL`, remove it. It no longer does anything.
- The hourly `altly_sync_results_cron` event re-registers itself on the next page load if it's missing. No action needed.
- No data migrations.
- Verify:
  1. `wp plugin list --name=<installed-folder> --fields=name,status,version` shows `active` and `1.2.0`.
  2. **Media → Generate Alt Text** (`/wp-admin/upload.php?page=altly`) loads the image grid, and the API key field still holds the saved key.
  3. `wp cron event list --fields=hook,next_run_relative | grep altly_sync_results_cron` shows the hourly event.
  4. Click **Sync results** on that screen; it completes without an error notice.
  5. Dashboard → Updates → **Check again** shows no update error for Altly.

## What changed
- Updates come from the Prolific Digital license server instead of GitHub Releases. Altly is free on that server, so no key is needed.
- Requires PHP 8.4+ and WordPress 6.5+ (was PHP 7.2+ / WordPress 5.6+).
- The "requires an API license key" admin notice is now translatable and escaped.
- Uninstalling now removes the plugin's two options and its cron event (it previously left them behind). Alt text is kept.
- Translations load from `languages/`.
- The `ALTLY_UPDATE_REPO_URL` constant and `altly_update_repo_url` filter were removed.
- Build-only: the public API URLs moved from a committed `.env` to `.env.example`. The shipped JavaScript still calls `https://api.altly.io/v2`.

Full list: [CHANGELOG.md](CHANGELOG.md).

## Known issues
- Sites still on 1.1.x find 1.2.0 through the public GitHub repo. GitHub redirects the old repo URL after the planned rename, but if the repo is ever made private, 1.1.x sites stop seeing updates and must be updated manually.
- On a subdirectory multisite, subsites that share one Altly API key collide on the Altly side. Use a separate Altly key per subsite (unchanged from 1.1.x).

## Rolling back
Download `altly.zip` from the `v1.1.1` GitHub Release and copy its contents over the existing folder (same method as the manual update). Settings are compatible in both directions: 1.2.0 did not rename or reformat any option or meta. Rolling back to 1.1.1 requires nothing beyond PHP 7.2+, and 1.1.1 will offer 1.2.0 again from GitHub.
