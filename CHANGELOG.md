# Changelog

All notable changes to **Inklura Mail** are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/), and the project adheres to
[Semantic Versioning](https://semver.org/).

## [0.2.0] - 2026-06-13

### Added

- **Multipart email.** When a message is HTML, Inklura Mail now derives a
  readable plain-text alternative and sends both parts, so clients that can't
  render HTML still get a usable body. The `wp_mail_content_type` filter is now
  honored (in addition to an explicit `Content-Type` header), so plugins that
  force HTML globally are respected. New filter
  `inklura/inklura-mail/text_alternative` to customize or suppress the derived
  text.
- **Retry on transient failure.** A transient bext failure (transport error,
  timeout, HTTP 429, or any 5xx) now schedules a background re-attempt — via the
  bext queue when reachable, otherwise a wp-cron single event — up to a
  configurable max-attempts cap with growing backoff. WordPress still delivers
  the message immediately as a fallback, so retries only give bext another
  chance; nothing is ever delayed for the user. Permanent failures (4xx, or a
  `200`/`ok:false` rejection such as "no SMTP configured") are not retried.
- **Mail log moved to a custom table.** The log is now a per-blog table created
  via `dbDelta` (replacing the 50-row option ring buffer), with **search**
  (recipient or subject), **filter** (by status and transport), **pagination**,
  and a **per-entry detail view** (subject, to, via, status, error, time,
  attempts). The legacy option is migrated into the table on upgrade, then
  removed. The table is capped and pruned automatically.
- **Send stats.** The Mail Log page shows sent / fallback / failed / total
  counts over the last 7 days.
- **New settings:** a **default Reply-To** address (applied when a message sets
  no Reply-To header), a **max log rows** cap, and **max send attempts**. All
  three are also available as multisite **network defaults**.
- A new `fallback` status distinct from `fail`: "fallback" means bext declined
  and WordPress took over (expected, healthy); "fail" is a hard error.
- Activation + new-site hooks create the log table for each blog; uninstall now
  drops the table, the DB-version marker, and any scheduled retry cron.

### Changed

- The mail log default cap is now **500** rows (was a fixed ~50), configurable.
- `pre_wp_mail` logging records the precise status (`ok` / `fallback` / `fail`)
  instead of a bare boolean.

### Filters

New: `inklura/inklura-mail/text_alternative`,
`inklura/inklura-mail/max_attempts`, `inklura/inklura-mail/retry_backoff`,
`inklura/inklura-mail/use_bext_queue`. The existing
`inklura/inklura-mail/log_max_entries` filter still overrides the configured cap.

### Notes

- PHP 7.4+ only, multisite-capable, every bext call still fails open to native
  `wp_mail`. The self-hosted updater is unchanged.

## [0.1.0] - 2026-06-12

### Added

- Initial release: route `wp_mail` through bext managed email send via
  `pre_wp_mail`, with From overrides, a capped option-backed mail log, a
  settings page, a "Send test email" button, multisite support (per-blog
  settings/log + network defaults), an attachment-size guard, and a self-hosted
  auto-updater. Fails open to native `wp_mail`.
