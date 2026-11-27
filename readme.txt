=== ForgeHub Unused Media & Orphan Image Finder ===
Contributors: wpforgehub
Tags: unused media, media cleaner, orphan images, disk space, cleanup
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Find unused media library attachments by scanning post content and featured images, then safely trash or delete orphan files one by one.

== Description ==

**ForgeHub Unused Media & Orphan Image Finder** helps site owners reclaim wasted hosting storage by finding media library attachments that are no longer referenced anywhere in posts, pages, or featured images. Review every orphan file with its thumbnail preview, disk footprint, and upload date, then safely trash, delete, or protect it with one click.

### Key Features (Free Version)
* **Post Content & Featured Image Scanner**: Cross-checks every media attachment against `post_content` (including `wp-image-*` classes, Gutenberg blocks, gallery shortcodes, and direct upload URLs) and `_thumbnail_id` featured images.
* **Automatic Site Logo & Icon Guard**: Automatically protects your active Site Icon and Custom Logo from ever appearing as unused.
* **Safe One-by-One Trash or Delete**: Remove orphan files individually with clear confirmation and respect for `MEDIA_TRASH`.
* **Protected Whitelist & Recent Upload Guard**: Whitelist important attachment IDs in one click and skip recently uploaded files (configurable in days).
* **Disk Space Reporting**: Calculates actual disk usage including all generated thumbnail sizes so you know exactly how much storage you can reclaim.
* **Zero Frontend Bloat**: Runs strictly inside wp-admin with zero frontend CSS or JavaScript.

### Pro Features (Separate Commercial Plugin)
Need deep scanning for WooCommerce, page builders, and safe bulk cleanup with ZIP backups? The separate commercial Pro edition is available at [WPForgeHub](https://wpforgehub.com/product/unused-media/) and is not bundled in this free plugin:
* **WooCommerce Product Galleries & Category Thumbnails**: Deep-scans `_product_image_gallery` and category `thumbnail_id` term meta so store images are never falsely flagged.
* **Elementor JSON & Gutenberg FSE Deep Scan**: Inspects `_elementor_data` JSON trees, reusable blocks, FSE templates, template parts, and block widgets.
* **Custom Fields & Meta Scan**: Scans ACF, Meta Box, Pods, and custom post meta references to uploads.
* **One-Click ZIP Backup Before Bulk Delete**: Automatically archives selected orphan files (original + thumbnails + `manifest.json`) into a downloadable ZIP before permanently deleting them in bulk.

== Installation ==

1. Upload the `forgehub-unused-media` folder to the `/wp-content/plugins/` directory.
2. Activate the plugin through the **Plugins** menu.
3. Navigate to **Media > Unused Media** and click **Scan Media Library**.

== Frequently Asked Questions ==

= Will this plugin delete my site logo or featured images? =
No. Featured images (`_thumbnail_id`), your Site Icon, and your Custom Logo are automatically detected and excluded from unused results. You can also click **Protect** on any attachment to add it to your permanent whitelist.

= Does it delete files automatically without asking? =
Never. Scanning is 100% read-only. Files are only trashed or deleted when you explicitly click **Delete** and confirm the prompt.

= Can I skip recently uploaded images that I have not published yet? =
Yes. Set **Skip Recently Uploaded (Days)** in Scanner & Safety Settings (for example, `7` days) to keep recent uploads untouched.

= Does it send any media or site data to external servers? =
Never. All scanning and cleanup runs 100% locally inside your installation with zero external API calls.

== Screenshots ==

1. ForgeHub Unused Media & Orphan Image Finder admin dashboard showing KPI cards, unused media table with previews and disk size, Protect/Delete actions, and Scanner & Safety Settings.

== Changelog ==

= 1.0.0 =
* Initial stable release with post_content and _thumbnail_id scanning, automatic Site Icon & Custom Logo protection, one-click whitelist, safe single-item trash/delete, disk footprint calculation, and Pro Deep Scan (WooCommerce, Elementor, Gutenberg, Custom Meta) + ZIP backup & bulk permanent delete.
