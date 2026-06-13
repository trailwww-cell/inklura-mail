# Inklura Mail

[![CI](https://github.com/webdesign29/inklura-mail/actions/workflows/ci.yml/badge.svg)](https://github.com/webdesign29/inklura-mail/actions/workflows/ci.yml)
![License: GPL-2.0-or-later](https://img.shields.io/badge/license-GPL--2.0--or--later-blue.svg)
![PHP 7.4+](https://img.shields.io/badge/php-7.4%2B-8892bf.svg)
![WordPress 5.8+](https://img.shields.io/badge/wordpress-5.8%2B-21759b.svg)

> Route WordPress transactional email through the [bext](https://bext.dev) managed
> email send service — reliable delivery without configuring SMTP, and a fallback to
> native `wp_mail` whenever bext can't take the message.

`inklura-mail` is a small, dependency-free WordPress plugin (part of the **Inklura**
suite) for sites served behind **bext**. It hooks `wp_mail`, maps the message to
bext's `email/send` API over loopback, and short-circuits delivery on success. If
anything goes wrong — bext unreachable, no SMTP configured, attachment too large —
it **fails open** and lets WordPress send the message the normal way, so nothing is
ever silently dropped.

Safe by default: routing is **off** until you enable it, every bext call fails open,
and the plugin never edits `wp-config.php`.

## Features

| Feature | What it does |
|---|---|
| **bext routing** | Hooks `pre_wp_mail`, builds a `{to,cc,bcc,subject,html\|text,reply_to,from,attachments}` payload from the `wp_mail` `$atts`, and POSTs it to `http://127.0.0.1/__bext/sdk/email/send` with `X-Bext-App-Id`. On HTTP 200 + `{ok:true}` it short-circuits; otherwise WordPress sends it. |
| **From overrides** | Optional From name / From email applied via the `wp_mail_from` / `wp_mail_from_name` filters (works for native sends too). |
| **Mail log** | A capped (~50) ring buffer of recent sends — recipient, subject, time, via (bext\|wp), OK/fail, and a failure note — viewable and clearable in wp-admin. Toggleable. |
| **Send test email** | A one-click button on the settings page (admin-post + nonce) that emails the site admin and reports the result. |
| **Attachment guard** | Bounds total attachment size (base64 inflates ~33% and is held in memory); oversized batches fall back to native `wp_mail`, which streams from disk. |
| **Multisite** | Per-blog settings and log; the `X-Bext-App-Id` disambiguates subdirectory-multisite blogs (host or host-path). Optional network-defaults page (with **Enforce**). |
| **Auto-update** | Self-hosted updates for normal-plugin installs — "update available" + one-click update from a manifest, like a wordpress.org plugin. |

## Install

Put the repository in `wp-content/plugins/inklura-mail/` and activate **Inklura Mail**,
or upload the built ZIP (`bin/build-zip.sh`) via **Plugins → Add New → Upload**.

## Configure

Open **Inklura Mail** in wp-admin:

1. Tick **Route email through bext**.
2. (Optional) Set a **From name** / **From email** override.
3. (Optional) Toggle the **mail log**.
4. Use **Send test email** to verify delivery end-to-end.

Power users can lock config in `wp-config.php`:

```php
define( 'INKLURA_MAIL_ENABLE', true );           // master kill switch (false to fully disable)
define( 'INKLURA_MAIL_DISABLE', false );         // force routing off, keep the rest
define( 'INKLURA_MAIL_APP_ID', 'my-app' );       // override X-Bext-App-Id
define( 'INKLURA_MAIL_ENDPOINT', 'http://127.0.0.1' ); // override loopback base
```

### Filters

| Filter | Purpose |
|---|---|
| `inklura/inklura-mail/routing_enabled` | Force routing on/off in code. |
| `inklura/inklura-mail/endpoint_base` | Change the bext base origin. |
| `inklura/inklura-mail/request_timeout` | Send request timeout (seconds, default 8). |
| `inklura/inklura-mail/max_attachment_bytes` | Attachment size cap (default 15 MiB). |
| `inklura/inklura-mail/log_max_entries` | Mail-log cap (default 50). |
| `inklura/inklura-mail/update_manifest_url` | Update manifest URL. |
| `inklura/inklura-mail/fallback` | Action fired when a bext send is skipped/failed. |

## Testing

```bash
for t in tests/unit/*.php; do php "$t"; done   # WP-free unit tests
```

CI lints on PHP 7.4 / 8.1 / 8.3 and runs the unit tests.

## Sponsors

Inklura Mail is built and maintained with the support of:

- **[webdesign29](https://webdesign29.net)** — web agency (Brest, France).
- **[Inklura](https://inklura.fr)** — WordPress-compatible CMS & hosting.

Interested in sponsoring? Use the **Sponsor** button or open an issue.

## License

GPL-2.0-or-later — see [LICENSE](LICENSE).
