# Altly WordPress plugin: guide for AI assistants

Read `README.md` first (how it works, commands, development), then this.

## Rules that must not break
- **Never replace alt text that exists.** `Images::save_alt()` is the only place that writes it.
- **No request to Altly while a person waits,** except "Check now", saving a key, and recovery. Uploads add one row and return.
- **Nothing on front-end page views:** no queries, no assets, no update checker.
- **The API key never leaves PHP:** not in page source, REST, CLI output, logs, errors or the `altly/http/args` filter.
- **An error that is not about one image must not count against that image** (no answer, 401, 402, 429). See `Worker::send()`.
- **Spending credits on existing images needs a person's decision:** generating for the library, and recovery.
- **Sending and collecting use the same site name:** `Plugin::site_host()`.
- Data changes go through `Upgrade`: versioned, idempotent, with a dry run.
- Keep PHP 7.4 compatible: old sites are the ones that need this update most.

## API contract (altly-api)
- `POST /v2/queue`: 200 accepted; 401 bad key; 402 out of credits; 415 file refused; 429 slow down. The same file for the same attachment is never charged twice.
- `GET /v2/results?platform_id&limit&after`: `{results:[{id, wp_attachment_id, alt_text, file_name, created_at}], next_cursor}`.
- `POST /v2/results/ack?platform_id`: `{result_ids:[...]}` or `{wp_attachment_ids:[...]}`. Save first, acknowledge second.
- Version 0.0.1 stored every site's results under `sandbox`, so recovery matches the image number, the file name and the date.

## Testing
Use the shared `wp-sandbox` site. `tests/run.php` runs inside WordPress with a fake API. Never test against the production API.

## Releases
See `RELEASING.md`. Client sites install published releases by themselves: never publish without Chris's explicit go-ahead.
