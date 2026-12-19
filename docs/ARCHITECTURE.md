# Site Syncer: Architecture (Phase 2)

## 1. Goals and boundaries

- One-way only: **Source → Destination**. Code for the role a site does not have is never loaded.
  A Destination has no capture hooks, no queue and no outbound client. A Source has no write endpoints.
- Generic core built on WordPress core APIs and hooks. It works on any single-site WordPress install.
- Optional integrations activate themselves only when their plugin is active:
  Elementor (and Pro), JetEngine, WPML and ACF.
- Transport is authenticated HTTPS REST. No SSH, no shell and no direct database access to the Destination.
- The Destination stays a normal, independent WordPress site. Media is stored locally on it,
  and it never depends on the Source at render time.

## 2. Directory layout

```
site-syncer/
├── site-syncer.php          bootstrap, constants, activation hooks
├── uninstall.php                   optional data removal
├── includes/
│   ├── class-autoloader.php        SiteSyncer\Foo\BarBaz → includes/foo/class-bar-baz.php
│   ├── class-plugin.php            wiring by role
│   ├── class-installer.php         dbDelta tables, schema upgrades
│   ├── class-settings.php          options + wp-config constant overrides
│   ├── class-crypto.php            encrypts the shared secret at rest (sodium, key from WP salts)
│   ├── class-logger.php            wp_site_syncer_log writer + retention
│   ├── class-context.php           "applying incoming event" flag (loop guard)
│   ├── class-scheduler.php         Action Scheduler if present, else WP-Cron
│   ├── class-cli.php               wp site-syncer … commands
│   ├── security/                   Signer (HMAC), RequestVerifier (timestamp, nonce, rate limit)
│   ├── util/                       Tokens (URL/ID tokens), MetaFilter (exclusion rules)
│   ├── source/                     EventCapture, Queue, PayloadBuilder, RefCollector,
│   │                               ContentTokenizer, Client, Dispatcher, MediaUploader, Reconciler
│   ├── destination/                RestController, Receiver, Mapper, Resolver, PostImporter,
│   │                               TermImporter, CommentImporter, AttachmentImporter,
│   │                               MediaReceiver, SettingsImporter
│   ├── integrations/               Integration (base), Elementor, JetEngine, Wpml, Acf
│   └── admin/                      Admin pages, list tables, views
└── assets/admin.css
```

## 3. Roles and configuration

| Setting | Where | Notes |
|---|---|---|
| Role (`source`, `destination`, `none`) | option `site_syncer_settings` or constant `SITE_SYNCER_ROLE` | constant wins |
| Shared secret | option `site_syncer_secret` (encrypted, not autoloaded) or constant `SITE_SYNCER_SHARED_SECRET` | generated on the Destination and shown once; only a fingerprint is shown after that |
| Destination URL | Source settings or `SITE_SYNCER_DESTINATION_URL` | |
| Site UUID | option `site_syncer_site_uuid` | created on activation; identifies the installation |

The plugin never reads or writes `siteurl`, `home`, `wp-config.php`, SSL settings, credentials or `blog_public`.

## 4. Database tables (prefix `{$wpdb->prefix}site_syncer_`)

| Table | Role | Purpose | Key columns / indexes |
|---|---|---|---|
| `queue` | Source | persistent event queue | `event_uuid` UNIQUE; (`status`,`next_attempt_at`,`priority`); (`entity_type`,`entity_id`,`status`) |
| `map` | Destination | source ID → local ID | UNIQUE (`entity_type`,`source_site`,`source_id`); (`entity_type`,`local_id`) |
| `received` | Destination | idempotency ledger of processed events | `event_uuid` UNIQUE |
| `nonces` | Destination | replay protection | PK `nonce`; `created_at` |
| `log` | both | sync log for the admin pages | (`created_at`), (`level`), (`entity_type`) |

The Destination also writes `_site_syncer_source_id` and `_site_syncer_source_site` to post, term and comment meta.
The `map` table is the fast lookup. The meta keeps the link visible on the object itself.

## 5. Event lifecycle (Source)

1. **Capture.** Hooks enqueue `(event_type, entity_type, entity_id)`:
   - posts: `wp_after_insert_post`, `added/updated/deleted_post_meta`, `set_object_terms`, `trashed_post`, `untrashed_post`, `before_delete_post`, `delete_attachment`, `wp_update_attachment_metadata`
   - terms: `created_term`, `edited_term`, `pre_delete_term`, `edit_term_taxonomies`, term meta hooks
   - comments: `wp_insert_comment`, `edit_comment`, `wp_set_comment_status`, `trashed/untrashed/spammed/unspammed_comment`, `delete_comment`, comment meta hooks
   - structure settings: `update_option_{show_on_front,page_on_front,page_for_posts,sticky_posts}`, `update_option_theme_mods_{stylesheet}` (nav menu locations), plus integration settings
2. **Coalesce.** There is at most one `pending` row per entity. Further hooks in the same or later requests update that row,
   and each update gives it a new event UUID, so an older delivered UUID can never hide newer state.
   A delete supersedes a pending upsert. This removes the duplicate events caused by several hooks firing for one save.
3. **Tombstones.** For deletions, the payload is captured before the row disappears.
4. **Schedule.** `site_syncer_dispatch` runs as an async Action Scheduler action, or as a WP-Cron single event plus `spawn_cron`.
   A recurring job (configurable interval) picks up retries. Publishing never waits for the network.
5. **Dispatch.** The dispatcher holds a lock, claims a batch with an atomic `UPDATE … ORDER BY priority, id LIMIT n`,
   and builds the payloads at send time (current state, not the state at enqueue time). It sends one signed batch request.
6. **Ack.** The result for each event is handled as follows:

| Result | Action |
|---|---|
| `applied`, `duplicate`, `skipped_stale` | mark `done` with `acked_at`. The row is kept (pruned after the retention period) |
| `missing_dependencies` | enqueue the listed entities with higher priority and retry soon (bounded by `dep_waits`) |
| `stubs` | enqueue upserts for placeholders the Destination created |
| `missing_files` | upload the files in chunks, then resend |
| retryable error (network, timeout, 5xx, 429, 401/403) | exponential backoff with jitter: `base × 2^attempts`, capped |
| permanent error (`unknown_post_type`, `invalid_payload`, `file_rejected`, `file_collision`) | `failed`, can be retried manually |

Events are never deleted before the Destination acknowledges them. Failed rows stay visible and can be retried.

## 6. Payload and reference model

- Payloads are state snapshots. Applying the same snapshot twice gives the same result.
- **IDs:** local IDs in content and meta become tokens `{{sitesyncer:post:123}}`, `{{sitesyncer:term:45}}` and `{{sitesyncer:comment:9}}`.
  Inside JSON strings they become `"{{sitesyncer:post:123:n}}"`, which resolves to a bare number.
  The Destination resolves them through `map`.
  - Core handles `wp-image-N`, `[gallery ids]`, block attributes (`id`, `ids`, `mediaId`), `_thumbnail_id`, `post_parent`,
    menu item objects and parents, and the structure options.
  - The integrations handle Elementor data, JetEngine media, gallery and posts fields, and ACF relational fields.
- **URLs:** the Source home, site and uploads URLs (http and https variants, plus JSON-escaped variants) become
  `{{sitesyncer:url:*}}` tokens. The Destination replaces them with its own URLs.
  This happens on unserialized PHP values, so serialized lengths are always rebuilt correctly by WordPress.
  External URLs are not touched.
- **Dependencies:**
  - *hard*: attachments, comment post, comment parent. A missing one returns `missing_dependencies`, and the Source sends it first.
  - *soft*: post parent, related posts, menu item parent, Elementor templates. A missing one makes the Destination
    create a non-public draft placeholder (stub) mapped to the source ID and report it. The Source then sends the real entity.
    This also resolves circular references.
  - *terms*: definitions are embedded in the payload together with their ancestors, so they never block.
- **Meta:** all meta keys, except a denylist (locks, cache, oEmbed, transients, sessions, tokens, passwords, nonces,
  `_site_syncer_*`, known plugin caches such as `_elementor_css`, LiteSpeed and Rank Math analytics) plus admin-configurable patterns.
  - A value containing a PHP object is skipped and logged. It is never written.
  - Keys removed on the Source are removed on the Destination. Excluded and Destination-only keys are left alone.
- **Authors:** mapped by login, then by email, then a configured fallback user. Users are never synced.
- **Versions:** each payload carries a microsecond build version. The Destination ignores an event older than the version it already applied.

## 7. Destination apply

- Every request is verified first (see §8). Each event is checked against the `received` ledger and replayed results are returned unchanged.
- Each event is applied inside a DB transaction, with an admin import user set as the current user so content is not stripped by KSES.
- Never written: `siteurl`, `home`, theme, plugins or any non-allowlisted option.
- Local comments (with no mapping) are never touched.
  A Source post deletion becomes a trash on the Destination when Destination-local comments exist on that post.
- Pingbacks, enclosures and notification side effects are suppressed for imported posts.
- After an apply, integrations run cleanup: purge the Elementor CSS cache, rebuild theme builder conditions, link WPML translations.

## 8. Security

- Request headers: `X-Site-Syncer-Site`, `X-Site-Syncer-Timestamp`, `X-Site-Syncer-Nonce`, `X-Site-Syncer-Signature`.
- Signature: `HMAC-SHA256(secret, "SITESYNCER1\nMETHOD\nROUTE?sorted_query\nTIMESTAMP\nNONCE\nsha256(body)")`, compared in constant time.
- The timestamp must be within ±300 s. The nonce is inserted into `site_syncer_nonces` with a UNIQUE key only after the signature is verified,
  so a replayed nonce is rejected. Nonces are pruned after 1 h.
- Failed authentications are rate-limited per IP (429).
- Responses are signed too: `HMAC(secret, "SITESYNCER1-RESP\nNONCE\nsha256(body)")`. The Source rejects unsigned or forged acknowledgements.
- Payloads are strictly validated: UUID format, allowed entity and event types, integer IDs, size limits.
- Uploads:
  - files are only written below the uploads directory; `..`, absolute paths and NUL are rejected
  - the extension must be allowed by `get_allowed_mime_types()` on the Destination; executable types are always rejected
  - SHA-256 and size are verified before the file is moved into place
  - an existing file that belongs to a different (local) attachment is never overwritten
  - temporary chunks live in `uploads/site-syncer-tmp/` (deny-all) and are cleaned up after 24 h
- The secret is encrypted at rest with libsodium, using a key derived from the `wp-config.php` salts.
  It is never shown after generation and never logged. Only a fingerprint is displayed.
- The admin pages require `manage_options` and nonces on every action.
- HTTPS certificate verification is always on, except through an explicit setting that is available only when
  `wp_get_environment_type() === 'local'` (needed for Local's self-signed certificates).

## 9. REST contract (Destination, namespace `site-syncer/v1`)

| Route | Body | Response `data` |
|---|---|---|
| `POST /status` | `{ "site": uuid, "post_types": [...], "taxonomies": [...] }` | `{ "ok", "receiving", "version", "server_time", "max_chunk", "missing_post_types", "missing_taxonomies", "reconcile_requested" }` |
| `POST /events` | `{ "events": [ { "id", "type": "upsert\|delete", "entity": "post\|term\|comment\|setting", "source_id", "key", "version", "hash", "payload" } ] }` (≤ 25) | `{ "results": [ { "id", "status", "local_id", "missing", "stubs", "missing_files", "code", "message" } ] }` |
| `POST /media/chunk?upload=…&path=…&index=…&total=…&sha256=…&size=…` | raw bytes | `{ "status": "partial\|complete" }` |
| `POST /manifest` | `{ "entity", "items": [ { "id", "hash" } ] }` | `{ "missing": [...], "outdated": [...], "stub": [...] }` |

Every response has the form `{ "data": …, "error": null | { "code", "message" } }`, with an HTTP status of
400, 401, 403, 404, 409, 413, 422, 429 or 503 where relevant.

## 10. Reconciliation

- Can be started manually, runs daily (optional), or runs when the Destination requests it.
  The request is only a flag returned by `/status`, so no data ever flows Destination → Source.
- It works in chunked steps (≈100 entities per step, time-boxed) through scheduled actions, with progress kept in an option.
- For each syncable entity the Source computes the payload hash and posts it to `/manifest`.
  The Destination reports what is missing, what is outdated (hash differs, or the local `post_modified_gmt` changed since the apply),
  and what is still a stub.
- Report mode only counts. Repair mode enqueues upserts. Destination-only records are never deleted.

## 11. Extension points

| Filters | Actions |
|---|---|
| `site_syncer_syncable_post_types`, `site_syncer_syncable_taxonomies`, `site_syncer_excluded_meta_patterns`, `site_syncer_meta_ref_handlers`, `site_syncer_post_payload`, `site_syncer_term_payload`, `site_syncer_comment_payload`, `site_syncer_structure_options`, `site_syncer_destination_allowed_options` | `site_syncer_before_apply`, `site_syncer_after_apply_post`, `site_syncer_after_apply_term`, `site_syncer_after_apply_comment`, `site_syncer_register_integrations` |

## 12. Hosting assumptions

- PHP 7.4+ (developed on 8.2), WordPress 6.0+, MySQL 5.7+ or MariaDB.
- No Composer runtime dependencies, no Node build, no Redis or external services.
- Works on shared cPanel: REST only, chunked uploads (default 2 MB, reduced to the Destination's `post_max_size`),
  time-boxed jobs, and either WP-Cron or a real cron calling `wp-cron.php`.
