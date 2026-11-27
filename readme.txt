=== ForgeHub Unused Media Finder ===
Contributors: wpforgehub
Tags: unused media, orphan images, media cleaner, disk space, cleanup
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Find unused and orphan media library images by scanning post content and featured images, then safely trash or delete them to reclaim disk space.

== Description ==

**ForgeHub Unused Media Finder** scans your WordPress Media Library locally to identify orphan and unreferenced image attachments—comparing every image against `post_content`, `_thumbnail_id` featured images, your site icon, and active theme logo so you can reclaim storage safely without external APIs.

### Key Features (Free Version)
* **Local Media Library Scanner**: Compares image attachments against `post_content` (`wp-image-{ID}` and filenames) and `_thumbnail_id` featured image meta.
* **Site Branding Safeguards**: Automatically protects your active `site_icon` and theme `custom_logo`.
* **Safety Grace Period & Batch Control**: Exclude images uploaded within the last N days and choose scan batch size (50–1,000).
* **Reclaimable Space Dashboard**: Shows scanned images, active images, unused count, and exact reclaimable disk size.
* **Safe One-by-One Deletion**: Review thumbnails, dimensions, and file sizes before deleting individual unused images.
* **100% Local & Zero Frontend Bloat**: Runs exclusively in `wp-admin` with zero storefront CSS or JS.

### Pro Features (Separate Commercial Plugin)
Need deep WooCommerce/page-builder scanning and safe ZIP-backed bulk cleanup? The separate commercial Pro edition is available at [WPForgeHub](https://wpforgehub.com/product/unused-media/) and is not bundled in this free plugin:
* **WooCommerce Product Gallery Deep Scan**: Protects all images referenced in `_product_image_gallery`.
* **Elementor & Gutenberg JSON Deep Scan**: Parses `_elementor_data` and Gutenberg block JSON (`id`, `mediaId`, `ids`) to prevent false positives.
* **Custom Meta Key Scanning**: Add comma-separated custom field / ACF meta keys to protect custom theme and plugin images.
* **One-Click ZIP Backup & Bulk Delete**: Download a single ZIP archive of selected unused images, or automatically back up to ZIP before bulk permanent deletion.

== Installation ==

1. Upload the `forgehub-unused-media` folder to the `/wp-content/plugins/` directory.
2. Activate the plugin through the **Plugins** menu.
3. Navigate to **Settings > Unused Media** and click **Scan Media Library Now**.

== Frequently Asked Questions ==

= Does this plugin delete images automatically? =
No. It only scans and lists candidate unused images. Nothing is ever deleted until you explicitly click Delete (or run a Pro ZIP-backed bulk cleanup).

= Will it accidentally flag my site logo or featured images? =
No. Featured images (`_thumbnail_id`), `site_icon`, and `custom_logo` are always excluded from unused results.

= How does the Pro ZIP backup work? =
Before deleting selected images in bulk, Pro packages the original attachment files into a timestamped ZIP archive inside `wp-content/uploads/wpfh-unused-media-backups/` or lets you download the ZIP directly.

= Does it send any data to external servers? =
Never. All database queries and file operations happen 100% locally on your WordPress server.

== Screenshots ==

1. ForgeHub Unused Media Finder admin dashboard showing scan controls, reclaimable space metrics, and unused image results table.

== Changelog ==

= 1.0.0 =
* Initial stable release with local post_content and _thumbnail_id media scanning, site icon/logo protection, grace-period filtering, single-item safe delete, and Pro deep scanning (WooCommerce galleries, Elementor, Gutenberg JSON, custom meta) with ZIP backup and bulk permanent delete.
