# Hooks

All hooks are available since 1.2.0 unless noted.

## Filters

| Hook | Arguments | Use |
| --- | --- | --- |
| `altly/upload/generate` | `bool $generate, int $attachment_id` | Skip automatic alt text for some uploads |
| `altly/alt_text/before_save` | `string $text, int $attachment_id` | Change the text before it is saved; an empty string saves nothing |
| `altly/site/is_copy` | `bool $is_copy` | Correct the staging-copy detection |
| `altly/credential` | `string $value, string $name, string $source` | Supply the API key from elsewhere |
| `altly/http/args` | `array $args, string $path, string $method` | Adjust an outgoing request; the key is not included |
| `altly/cron/seconds` | `int $seconds` | How long a cron run from the command line may keep working (default 120; 0 = one batch) |
| `altly_update_repo_url` | `string $url` | Read releases from another repository (since 1.1.0) |

## Actions

| Hook | Arguments | When |
| --- | --- | --- |
| `altly/image/queued` | `int $attachment_id` | An image was added to the work list |
| `altly/image/sent` | `int $attachment_id` | An image was sent |
| `altly/image/failed` | `int $attachment_id, string $reason` | Altly gave up on an image |
| `altly/alt_text/saved` | `int $attachment_id, string $text` | Alt text was saved |
| `altly/alt_text/skipped` | `int $attachment_id` | A result was not used: the image already has text |
| `altly/alt_text/cleared` | `int $count` | Unedited text by Altly was removed |
| `altly/contact/failed` | `string $problem, int $status` | Altly refused or did not answer |
| `altly/run/finished` | `array $summary` | A run that did something ended |
| `altly/recovery/finished` | `array $report` | A recovery ended |
| `altly/settings/saved` | none | Settings were saved |
| `altly/upgrade/finished` | `int $version` | Data from an older version was moved |
