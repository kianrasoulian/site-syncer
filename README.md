# Site Syncer

One-way, event-driven synchronization from a **Source** WordPress site to an independent **Destination** mirror.

- Author: Kian Rasoulian, <https://github.com/kianrasoulian>
- License: GPL-2.0-or-later
- Requires WordPress 6.0+ and PHP 7.4+. Tested on WordPress 7.1 with PHP 8.2.

`readme.txt` is the WordPress.org description. This file is the operator's guide: installation, configuration, deployment, troubleshooting and recovery.

---

## 1. How synchronization works

```
 Source                                               Destination
 ──────                                               ───────────
 edit post / term / comment / media / setting
        │  WordPress hooks
        ▼
 wp_site_syncer_queue  (1 pending row per entity)
        │  WP-Cron or Action Scheduler
        ▼
 Dispatcher ── builds payload at send time
        │      local IDs -> {{sitesyncer:post:12}} tokens
        │      source URLs -> {{sitesyncer:url:home}} tokens
        │
        │  HTTPS POST /wp-json/site-syncer/v1/events
        │  HMAC-SHA256 signed, timestamp + nonce
        ├────────────────────────────────────────────────► verify signature, pairing, nonce
        │                                                  received ledger (ignore duplicates)
        │                                                  version check (ignore stale events)
        │                                                  resolve tokens -> local IDs / URLs
        │                                                  write with WordPress APIs
        │◄──────────── signed per-event result ───────────  wp_site_syncer_map (source -> local IDs)
        ▼
 applied / duplicate / stale  -> done
 missing_dependencies         -> send the missing items first, retry
 missing_files                -> upload files in chunks (SHA-256 checked), retry
 network or server error      -> retry with exponential backoff
 permanent error              -> "failed", shown in the admin screen and the log
```

Key properties:

- **One-way only.** The Destination has no capture hooks and never sends content. Destination-local posts, terms and comments are never touched.
- **No ID assumptions.** IDs and URLs inside content, meta (including serialized and JSON values), Elementor data, ACF fields, menus and settings are translated on the Destination.
- **Serialized data is never edited with SQL.** Values are unserialized (objects refused), translated, then written with `update_post_meta()` and the other WordPress APIs.
- **Media is pushed.** Original files and generated sizes are copied into the Destination's own `uploads` folder. The Destination never loads files from the Source.
- **Idempotent.** Repeated edits are merged into one event. Re-delivered or out-of-order events are detected and ignored.
- **Reconciliation** compares content hashes of both sites and repairs missing or changed items. Use it for the first copy and after outages.

What is synchronized: posts, pages, custom post types, attachments and files, taxonomies with hierarchy and term meta, post meta, comments and their status, classic menus and menu locations, `show_on_front`, `page_on_front`, `page_for_posts`, `sticky_posts`, and with Elementor `elementor_active_kit`.

Integrations load automatically when the plugin is active:

- **Elementor:** `_elementor_data` IDs and URLs, kit, CSS cache reset.
- **WPML:** languages, translation groups (trid), per-language sticky posts.
- **ACF:** image, file, post object, relationship and taxonomy fields.
- **JetEngine:** meta box media and post fields.

---

## 2. Installation

1. Back up both sites (database and `wp-content/uploads`). See §8.
2. Upload the `site-syncer` folder to `wp-content/plugins/` on **both** sites, or install the ZIP from **Plugins > Add New > Upload**.
3. Activate the plugin on both sites. Activation creates five tables: `{prefix}site_syncer_queue`, `_map`, `_received`, `_nonces` and `_log`. Nothing else changes until a role is set.
4. Install and activate the same content plugins on the Destination as on the Source: theme, page builder, custom post types and translation plugin. Site Syncer copies content, not plugin code.

## 3. Destination configuration (do this first)

**Site Syncer > Settings** on the Destination:

1. **Role:** Destination.
2. **Generate secret.** The secret is shown once. Copy it into a password manager.
3. **Import user:** the administrator that owns imported content when the original author does not exist on the Destination. Authors are matched by login, then by email.
4. **Adopt existing content:** enable only if the Destination was created as a full copy of the Source database (same post IDs and GUIDs). This links existing posts instead of creating duplicates.
5. **Receiving:** keep enabled. Disable it temporarily for maintenance: the Source keeps events queued and retries.

The first Source that connects with the correct secret is **paired**. Requests from any other site are rejected. Generating a new secret removes the pairing.

## 4. Source configuration

**Site Syncer > Settings** on the Source:

1. **Role:** Source.
2. **Destination URL:** the Destination home URL, for example `https://mirror.example.com`. It must use `https://`.
3. **Shared secret:** paste the secret. Both settings pages show the same **fingerprint** when it matches.
4. **Content types:** select the post types to synchronize. If none are selected, all listed types are synchronized, including new ones.
5. **Comments / Media / Site structure:** keep enabled unless not needed.
6. **Test connection** on the dashboard. The test reports post types or taxonomies that are missing on the Destination.
7. **Reconcile & repair** on the dashboard copies the existing content. On large sites use WP-CLI instead (see §6).

## 5. Authentication setup

- Every request carries `X-Site-Syncer-Site`, `-Timestamp`, `-Nonce` and `-Signature`. The signature is `HMAC-SHA256(secret, "SITESYNCER1\nMETHOD\nroute?query\ntimestamp\nnonce\nsha256(body)")`.
- The Destination rejects requests with a bad signature, a timestamp more than 300 seconds away from its clock, a reused nonce, or an unpaired site ID. After 30 failed attempts from one IP address within 15 minutes, that IP address is blocked for the rest of the 15-minute window.
- Responses are signed with the same secret. The Source rejects unsigned or modified answers.
- The secret is stored encrypted (libsodium, key derived from `AUTH_KEY` / `SECURE_AUTH_KEY` in `wp-config.php`). It never appears in admin pages, logs or REST responses.

To keep the secret out of the database, define it in `wp-config.php` on both sites. Constants override the admin settings:

```php
define( 'SITE_SYNCER_ROLE', 'source' );                                // 'destination' on the mirror
define( 'SITE_SYNCER_DESTINATION_URL', 'https://mirror.example.com' ); // Source only
define( 'SITE_SYNCER_SHARED_SECRET', '...' );                          // same value on both sites
```

Changing `AUTH_KEY` or `SECURE_AUTH_KEY` makes a secret stored in the database unreadable. Set the secret again after rotating salts. A secret defined as a constant is not affected.

Rotating the secret: generate a new one on the Destination, then paste it on the Source. Events queued in between stay queued and are delivered after the update.

## 6. WP-CLI

```
wp site-syncer status                          # role, fingerprint, queue counts, last error
wp site-syncer test                            # signed handshake with the Destination
wp site-syncer dispatch [--all]                # send now; --all also sends events waiting for retry
wp site-syncer queue [--status=failed]         # inspect the queue
wp site-syncer retry [--id=<id>]               # re-queue failed events
wp site-syncer enqueue <entity> <id> [--key=]  # queue one post / term / comment / setting
wp site-syncer reconcile [--repair] [--sync]   # compare both sites; --repair queues fixes
wp site-syncer log [--level=error]             # recent log entries
wp site-syncer role <source|destination|none>
wp site-syncer secret generate                 # Destination: prints the secret once
wp site-syncer secret set < secret.txt         # Source: reads the secret from STDIN
wp site-syncer config <key> <value>            # change one setting
```

Copy the secret between two sites on one server without displaying it:

```
wp --path=/path/to/destination site-syncer secret generate | head -1 | wp --path=/path/to/source site-syncer secret set
```

First full copy of a large site:

```
wp site-syncer reconcile --repair --sync
wp site-syncer dispatch --all        # repeat until "pending":0
```

## 7. Production deployment (Hostinger and cPanel)

### Before you start

1. Take full backups of both sites (§8).
2. Make sure the Destination has the same theme and content plugins, at the same or newer versions.
3. Both sites need valid HTTPS certificates. On Hostinger and cPanel, AutoSSL or Let's Encrypt is enough.
4. PHP 7.4 or newer with the `sodium`, `curl` and `json` extensions. They are enabled by default on Hostinger and most cPanel servers.
5. Check that the server clocks are correct. The signature window is 5 minutes.

### Install

1. Upload the plugin through **Plugins > Add New > Upload Plugin**, or extract the ZIP to `public_html/wp-content/plugins/site-syncer` with the hPanel or cPanel File Manager.
2. Configure the Destination (§3), then the Source (§4).
3. Optional: put the constants from §5 in `wp-config.php`.
4. Run **Test connection**, then **Reconcile & repair**.

### Use a real cron job (recommended)

WP-Cron only runs when someone visits the site. For dependable delivery, replace it with a server cron job **on the Source**:

1. In `wp-config.php` of the Source add: `define( 'DISABLE_WP_CRON', true );`
2. Add the cron job:
   - **Hostinger:** hPanel > Advanced > Cron Jobs > Custom, every 5 minutes (`*/5 * * * *`).
   - **cPanel:** Cron Jobs > Common settings "Once per five minutes".

   Command:

   ```
   wget -q -O - "https://source.example.com/wp-cron.php?doing_wp_cron" >/dev/null 2>&1
   ```

   With SSH and WP-CLI you can instead use: `cd ~/public_html && wp cron event run --due-now >/dev/null 2>&1`
3. If a plugin providing Action Scheduler is active (for example WooCommerce), Site Syncer uses it automatically. The cron job still drives it.

Changes are still sent within seconds of saving when visitors or editors use the site. The cron job guarantees retries and catch-up.

### Firewalls, caches and CDNs

- **LiteSpeed Cache / Hostinger cache:** imported posts are written with `wp_update_post()`, so LiteSpeed purges those pages automatically. After changing structure settings (menus, front page), purge all once on the Destination.
- **Cloudflare / CDN:** do not cache `/wp-json/site-syncer/*`. Bot-fight or WAF rules must allow `POST` from the Source server's IP address to that path.
- **Imunify360 / ModSecurity / security plugins:** if requests are blocked (HTTP 403 or 406 in the log), whitelist the Source IP address for `/wp-json/site-syncer/v1/*`. Keep the REST API enabled on the Destination.
- If the REST API is not reachable through pretty permalinks, the Source automatically falls back to `?rest_route=`.

### Uploads and PHP limits

Media is sent in chunks of 2 MB by default (setting "Media chunk size"), automatically reduced to the Destination's `upload_max_filesize` / `post_max_size`. Individual files up to 2 GB are supported. For a first copy of a large media library (for example 1.4 GB), run the reconcile over WP-CLI or let the cron job work through it in batches. You can also copy `wp-content/uploads` once by SFTP before the first reconcile: files that already exist with the same SHA-256 are not uploaded again.

### Search engines

Decide whether the Destination should be indexed. To keep it out of search results, enable **Settings > Reading > Discourage search engines** on the Destination. That setting is not synchronized.

## 8. Backup and recovery

### Backups

- Back up **both** databases and both `wp-content/uploads` folders before installing, before the first reconcile, and before plugin updates. On Hostinger use hPanel > Backups. On cPanel use Backup / JetBackup. With SSH: `wp db export`.
- The plugin's own state is in the five `{prefix}site_syncer_*` tables and the `site_syncer_*` options. Synchronized content is ordinary WordPress content with `_site_syncer_source_id` / `_site_syncer_source_site` meta.

### Recovery scenarios

| Situation | What to do |
|---|---|
| Destination was down | Events are retried with backoff 5 times, then marked "failed". On **Outgoing events** select them and choose **Retry selected** (or **Retry all failed**), then run **Reconcile & repair**. |
| Events marked "failed" | After 5 automatic attempts (setting "Attempts before failed") an event stops and is not retried automatically. Read the message on **Outgoing events** or `wp site-syncer queue --status=failed`, fix the cause (firewall, missing post type, blocked file type), then select the events and choose **Retry selected**, use the row's **Retry** link, or **Retry all failed**. A manual retry sends at once, even while sending is paused. A new edit of the same item also queues it again. |
| Destination restored from an older backup | Run **Reconcile & repair** on the Source. Missing and outdated items are re-sent. |
| Destination rebuilt from scratch | Install the plugin, set the role, generate a new secret, set it on the Source, then **Reconcile & repair**. |
| Source restored from a backup | Run **Reconcile & repair**. Items that exist only on the Destination are not deleted automatically. Delete them manually if needed. |
| Wrong content applied to the Destination | Restore the Destination database from backup, then reconcile. |
| Secret leaked | Generate a new secret on the Destination and set it on the Source. The old secret stops working immediately. |
| Stop synchronizing | Set the Source role to "none", or disable **Receiving** on the Destination. Content stays on both sites. |

Uninstalling the plugin keeps its tables and all content, unless **Uninstall** is enabled in the settings. Synchronized content is never deleted by uninstalling.

## 9. Troubleshooting

| Symptom | Cause and fix |
|---|---|
| Test connection: `https_required` | The Destination URL must use `https://`. |
| `bad_signature` / 401 | Secrets differ: compare fingerprints. Also check the server clocks (`clock_skew`). |
| `unknown_source` / 403 | The Destination is paired with another Source. Generate a new secret on the Destination, then set it on the Source. |
| 404 on `/wp-json/...` | Plugin inactive or role not "destination" on the Destination, or REST API disabled by a security plugin. |
| 403 / 406 | Firewall or ModSecurity. Whitelist the Source IP address for `/wp-json/site-syncer/`. |
| `bad_response_signature` | A proxy or cache changed the response. Exclude `/wp-json/site-syncer/*` from caching. |
| `unknown_post_type` / `unknown_taxonomy` | The plugin that registers it is not active on the Destination. Activate it and retry. |
| `file_rejected` | The file type is not allowed on the Destination (for example SVG without SVG support), or is on the blocked list (executables and scripts). |
| `blocked_by_firewall` (HTTP 403/406/429, HTML response) | A firewall in front of the Destination (ModSecurity, Imunify360, LiteSpeed, Cloudflare) refused the request. For 403/406 on media, Site Syncer resends the chunk as base64 automatically. Whitelist the Source IP address for `/wp-json/site-syncer/` on the Destination. |
| `unreachable` (cURL error 7 or 28, "Connection timed out") | The Destination dropped the connection. If earlier requests worked, its firewall has blocked the Source IP address (common after a burst of 403s). Ask the host to unblock and whitelist it. |
| "Sending paused until …" | After a refused or dropped request, automatic sending pauses (1 minute, doubling up to the maximum retry delay) so the firewall block is not extended. Nothing is lost. **Synchronize now** overrides the pause; the first successful delivery clears it. |
| Events stay "pending" | WP-Cron is not running. Set up the cron job (§7) or run `wp site-syncer dispatch --all`. |
| Page looks unstyled on the Destination | Elementor CSS is regenerated on the first visit. Use Elementor > Tools > Regenerate CSS once if needed. |
| A change is not sent | Check that the post type is selected in **Content types** and the meta key is not excluded. Run `wp site-syncer enqueue post <id>`. |

Logs are under **Site Syncer > Logs** on both sites, or `wp site-syncer log`. Logs are kept for 30 days by default. Secrets, email addresses and long hex tokens are masked in log messages.

## 10. Known limitations

- **Not synchronized:** user accounts, plugin and theme files, widgets, Customizer settings other than menu locations, plugin settings (for example Rank Math general settings), and data in custom tables (for example Gravity Forms forms and entries, or WooCommerce orders). Rank Math SEO fields stored as post meta are synchronized.
- **Elementor Pro and JetEngine** integration code exists but was **not tested**. The production copies of both plugins are reseller builds (wpnovin.com) that need the ionCube loader and could not run locally. Test with official copies before relying on them.
- Edits made on the Destination to synchronized items are overwritten by the next change on the Source or by reconciliation.
- Deleting a post on the Source moves it to the trash on the Destination instead of deleting it permanently, if the Destination copy has comments that were made on the Destination.
- WP-Cron needs traffic or a cron job (§7). Without either, events wait in the queue.
- WPML: languages and translation links are synchronized. WPML settings and string translations are not.
- Block themes: menus stored as `wp_navigation` posts are synchronized as posts. Template and template-part customizations stored in the database are synchronized only if their post types are selected.
- Classic menu locations are applied only when both sites use the same theme (stylesheet).
- Content stored in custom database tables by other plugins is never synchronized.
- The admin interface is in English and not yet translatable.

## 11. Developer hooks

Filters: `site_syncer_syncable_post_types`, `site_syncer_syncable_taxonomies`, `site_syncer_post_payload`, `site_syncer_term_payload`, `site_syncer_comment_payload`, `site_syncer_post_meta`, `site_syncer_excluded_meta_patterns`, `site_syncer_meta_ref_handlers`, `site_syncer_structure_options`, `site_syncer_destination_allowed_options`, `site_syncer_setting_value`, `site_syncer_comment_types`, `site_syncer_pre_insert_post`, `site_syncer_use_action_scheduler`, `site_syncer_use_transactions`.

Actions: `site_syncer_register_integrations`, `site_syncer_before_build`, `site_syncer_after_build`, `site_syncer_before_apply`, `site_syncer_after_apply`, `site_syncer_after_apply_post`, `site_syncer_after_apply_term`, `site_syncer_after_apply_comment`, `site_syncer_after_apply_setting`.

The architecture is described in `docs/ARCHITECTURE.md`.
