=== Site Syncer ===
Contributors: kianrasoulian
Tags: sync, mirror, staging, replication, migration
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

One-way, real-time content sync from a Source WordPress site to an independent Destination mirror. Signed requests, media push, no shared database.

== Description ==

Site Syncer keeps a second WordPress site (the **Destination**) up to date with a main site (the **Source**). You edit content only on the Source. Every change is sent to the Destination a few moments later.

The sync is strictly one-way. Nothing written on the Destination is ever sent back to the Source.

The Destination stays a complete, independent WordPress site. It keeps its own database, its own users, its own uploads folder and its own theme and plugin settings. If the Source goes offline, the Destination keeps working.

Typical uses:

* A mirror of a website on a second domain or a second host.
* A read-only copy for a region, a network or a backup server.
* A public copy of a site that is edited somewhere else.

= What is synchronized =

* Posts, pages and public custom post types, with their status, dates, author, parent, menu order, slug, excerpt and password.
* Custom fields (post meta), including serialized arrays and JSON values.
* Categories, tags and custom taxonomies, including term hierarchy and term meta.
* Featured images, image attachments and their files. The Source uploads the original file and the generated image sizes to the Destination.
* Comments and replies, with their approval status.
* Classic navigation menus and menu locations.
* Front page settings: "Your homepage displays", the front page, the posts page and sticky posts.
* Deletions. Trashing, restoring or deleting on the Source is reflected on the Destination.

You choose which post types are synchronized in the settings.

= Built-in support for popular plugins =

These integrations load only when the plugin is active on the site:

* **Elementor:** page data, templates and the active Kit. CSS is regenerated on the Destination. Elementor Pro theme builder conditions are rebuilt too (experimental).
* **JetEngine (experimental):** meta box media and post fields. Not yet tested on a live JetEngine site.
* **WPML:** language and translation links of posts and terms.
* **Advanced Custom Fields (ACF):** field references to posts, terms and images.

= How it works =

1. When content changes on the Source, Site Syncer records a small event in a queue table. Saving a page does not wait for the network.
2. A background job (Action Scheduler if available, WP-Cron otherwise) sends the queued events in batches to the Destination's REST API.
3. Before sending, the Source replaces its own IDs and URLs with neutral references. The Destination translates them back to its own IDs and URLs. The two sites never need matching post IDs or matching domains.
4. If an event needs something the Destination does not have yet, for example an image or a parent page, the Destination asks for it. The Source sends the missing item first, then retries.
5. Media files are uploaded in chunks and checked with a SHA-256 hash. Files are stored in the Destination's own uploads folder, so the Destination never loads images from the Source.
6. The Destination confirms every event. Failed events are retried with increasing delays. Nothing is dropped silently: events that keep failing are shown as "failed" in the admin screens and the log.

Repeated edits to the same item are merged into one event. Events that arrive late or twice are detected and ignored. A reconciliation tool compares both sites and finds items that are missing or different.

= Security =

* Every request is signed with HMAC-SHA256 using a shared secret. Requests also carry a timestamp and a one-time nonce, so a captured request cannot be replayed.
* The Destination signs its responses too. The Source rejects answers that are not signed correctly.
* The Destination accepts requests from one paired Source site only, and limits failed authentication attempts per IP address.
* The shared secret is stored encrypted, using keys from your `wp-config.php`. It is never shown in admin pages, logs, REST responses or error messages after it is saved.
* Uploaded files are checked for path traversal and blocked file types before they are written.
* Serialized values are never unserialized into PHP objects.

= Data and external services =

Site Syncer does not contact any third-party service. It sends data only to the Destination URL that you enter. That site must be one you control.

The Source sends the content you choose to synchronize: posts, custom fields, terms, comments (including the commenter's name, email address and website, but not their IP address), media files and the settings listed above. Make sure your privacy policy covers this copy of the data.

Site Syncer does not send user passwords or user accounts. Authors are matched by login or email address on the Destination. If no match exists, the "Import user" that you choose on the Destination becomes the author.

= For developers =

Site Syncer has actions and filters to change what is sent and how it is applied, for example:

* `site_syncer_syncable_post_types`, `site_syncer_syncable_taxonomies`
* `site_syncer_post_payload`, `site_syncer_term_payload`, `site_syncer_comment_payload`
* `site_syncer_excluded_meta_patterns`, `site_syncer_meta_ref_handlers`
* `site_syncer_destination_allowed_options`
* `site_syncer_before_apply`, `site_syncer_after_apply_post`, `site_syncer_after_apply_term`
* `site_syncer_register_integrations`, to add support for another plugin.

WP-CLI commands are included. Run `wp site-syncer` to list them.

== Installation ==

Install and activate Site Syncer on **both** sites.

= 1. Set up the Destination =

1. Go to **Site Syncer > Settings** and set the role to **Destination**.
2. Click **Generate secret**. Copy the secret now: it is shown only once.
3. Choose the **Import user**. It owns content whose author does not exist on the Destination.
4. If the Destination was created as a full copy of the Source, enable **Adopt existing content**. Existing posts with the same ID and GUID are then linked instead of duplicated.

= 2. Set up the Source =

1. Go to **Site Syncer > Settings** and set the role to **Source**.
2. Enter the Destination URL, for example `https://mirror.example.com`.
3. Paste the shared secret.
4. Choose the post types to synchronize.
5. Click **Test connection** on the dashboard.

= 3. Copy existing content =

New changes are synchronized automatically. To copy content that existed before you installed the plugin, open **Site Syncer > Dashboard** on the Source and click **Reconcile & repair**. Use **Compare (report only)** first to see the differences without changing anything. On large sites you can use WP-CLI instead:

`wp site-syncer reconcile --repair --sync`

= Configuration in wp-config.php (optional) =

You can keep the settings out of the database. Constants take priority over the admin settings:

`define( 'SITE_SYNCER_ROLE', 'source' ); // or 'destination'`
`define( 'SITE_SYNCER_DESTINATION_URL', 'https://mirror.example.com' );`
`define( 'SITE_SYNCER_SHARED_SECRET', 'paste-the-secret-here' );`

== Frequently Asked Questions ==

= Can I edit content on the Destination? =

You can, but changes to synchronized items are overwritten the next time the Source sends them. Content created only on the Destination is never sent to the Source and is not removed by Site Syncer.

= Is the sync two-way? =

No. Site Syncer is one-way by design: from the Source to the Destination.

= Do both sites need the same theme and plugins? =

The Destination should have the same theme and the same content plugins (page builder, custom post types, translation plugin) installed and active. Site Syncer copies content and its settings, not plugin or theme files. The connection test warns when the Destination is missing a post type or taxonomy that the Source sends.

= Do the sites need the same domain or the same post IDs? =

No. IDs and URLs are translated on the Destination.

= Does it copy users? =

No. User accounts and passwords are never synchronized.

= Does it copy plugin settings, widgets or theme options? =

Only the settings listed in the description: front page settings, menu locations and, with Elementor, the active Kit. Other options stay independent on each site. Developers can add more options with the `site_syncer_destination_allowed_options` filter.

= What happens if the Destination is offline? =

Events stay in the Source's queue and are retried with increasing delays. When the Destination is back, the queue continues where it stopped.

= My host disables WP-Cron. =

Add a real cron job that calls `wp-cron.php` every few minutes, or install a plugin that provides Action Scheduler (for example WooCommerce). Site Syncer uses Action Scheduler automatically when it is available.

= The Destination uses a self-signed certificate. =

This is common in local development. Set `WP_ENVIRONMENT_TYPE` to `local` on the Source, then enable **Local TLS** in its settings. The option is ignored on any other environment type, so certificates are always verified on live sites.

= Should the Destination be indexed by search engines? =

That is your decision. Duplicate content on two public domains can affect search rankings. You can set **Settings > Reading > Discourage search engines** on the Destination, or use canonical URLs pointing to the Source.

= What is removed when I delete the plugin? =

Nothing, by default. Enable the **Uninstall** option in the settings to remove Site Syncer's tables and options. Synchronized content always stays.

== Changelog ==

= 1.0.2 =
* Tested up to WordPress 7.2.
* File operations on the Destination use the WordPress filesystem API (WP_Filesystem, wp_delete_file()) instead of direct PHP calls. Temporary upload folders are deleted only inside the plugin's own temp directory.
* Escaping and database query fixes reported by the WordPress.org plugin check.

= 1.0.1 =
* Media chunks rejected by a web application firewall (HTTP 403/406) are resent as base64 text. Media keeps using base64 for a week after that.
* When the Destination refuses or drops requests (firewall block, rate limit, connection timeout), automatic sending pauses with a growing delay instead of retrying every event. "Synchronize now" overrides the pause.
* Clearer error messages for firewall blocks and unreachable destinations.
* Events are retried automatically 5 times (was 20). After that they are marked "failed" and are sent again only when you retry them: select events on the Outgoing events page and choose "Retry selected", or use the Retry link of a row.
* Fixed: retries now run when their delay expires, not only on the 5-minute check.
* Fixed: WPML term translations could be applied in the wrong language when sent by WP-Cron.
* Fixed: WPML sticky posts per language.
* Fixed: a source URL at the end of a sentence was not rewritten.
* Fixed: the Elementor active kit is activated on the Destination.

= 1.0.0 =
* First release.

== Upgrade Notice ==

= 1.0.2 =
Code quality and compatibility update for WordPress 7.2. No change in behavior.

= 1.0.1 =
Update both sites. Fixes media uploads behind firewalls and several WPML issues.

= 1.0.0 =
First release.
