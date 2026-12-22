# Updating to 1.2.0

Settings, the API key and all alt text are kept. The first request after the update moves older data by itself.

## From 1.1.0 or 1.1.1
Update from the Plugins screen, or let WordPress do it.

## From 0.0.1
Version 0.0.1 looks for updates in a retired repository and will never see this one. Install the zip by hand: Plugins > Add New > Upload, then "Replace current with uploaded". With WP-CLI: `wp plugin install altly.zip --force`.

**Do not delete the old plugin first.** On some versions that removes the API key.

## Afterwards
1. `wp altly status`, or Media > Generate Alt Text: the key is accepted and there are no messages.
2. If it mentions images from an older version, check what recovery would do, then run it: `wp altly recover --dry-run`, then `wp altly recover`.
3. Upload a test image and wait a few minutes: it has alt text.

## Rolling back
Install the previous zip the same way. The API key, settings and alt text still work there. Versions before 1.2.0 ignore the new table, and see images that were waiting as not sent yet.
