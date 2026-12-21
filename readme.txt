=== EXIFify ===
Contributors: Kasuga16
Donate link: https://www.paypal.me/kasuga16
Tags: exif, metadata, privacy, image, upload
Requires at least: 6.3
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

One-click EXIF metadata stripping for your media library, with automatic removal on every upload.

== Description ==

EXIFify quickly scans your entire media library in one click, verifying that no EXIF metadata (GPS location, date/time, camera model, etc.) slips through and removing any it finds from JPEG, PNG, and WebP images. It also automatically strips metadata on every upload, including uploads made through front-end forms, as long as the upload goes through WordPress's standard image handling.

**Key features:**

* **Pure binary parsing -- no external tools or PHP extensions required, and fast**
* **Zero quality loss** -- only the metadata is removed; the image data itself is left untouched, so pixels, dimensions and quality are unchanged
* Bulk scan and clean your entire media library in one click
* Auto-remove on upload (toggle on/off)
* Optional IPTC and XMP removal (toggle off by default)
* EXIF status visible at a glance in the media library
* Supports JPEG, PNG, WebP

== Frequently Asked Questions ==

= Does it work with front-end uploads (for example User Submitted Posts)? =

EXIFify runs on WordPress's `wp_generate_attachment_metadata` filter, so it processes any upload that goes through WordPress's standard image handling, not only uploads made in the Media Library. Plugins that save files without creating a normal attachment are not covered.

= What is removed? =

EXIF (GPS location, camera, date/time and so on) is always removed. IPTC (caption, creator, copyright notice) and XMP (editing history, copies of camera and location data) are removed only if you turn on "Also strip IPTC / XMP". PNG text chunks that carry EXIF are removed as well.

= Is anything left behind? =

* IPTC and XMP, unless the option above is on.
* WordPress stores some fields it read from the original upload (camera model, exposure, creation date, credit, copyright, caption, keywords) in its own database. EXIFify does not clear them, and they can be shown by themes or the REST API.
* Formats other than JPEG, PNG and WebP (for example GIF, AVIF, HEIC, TIFF) are not processed.
* Copies made by other plugins (backups of originals, converted images) are not processed.

= Does it re-encode images? =

Not normally. Only the metadata is removed. Only if that fails does EXIFify fall back to exiftool, Imagick or GD. Imagick and GD re-encode the image and remove all metadata, so quality can change, and the Orientation tag is not preserved.

= Compatibility with watermark and image optimisation plugins =

EXIFify runs late (priority 99) so that other plugins that modify uploaded files run first. It never changes pixels in the normal case. Plugins that keep backups of the original upload, or that regenerate files from a backup, can reintroduce metadata; check their settings.

== Installation ==

1. Go to Plugins > Add New in your WordPress admin
2. Search for "EXIFify" and click Install Now
3. Activate the plugin, then go to Tools > EXIFify to configure
4. Run a one-click scan to clean EXIF metadata from your existing media library.

== Screenshots ==

1. Plugin tools screen
2. Media library screen

== Changelog ==

= 1.1.0 =
* New: optional IPTC and XMP removal (off by default) for JPEG, PNG and WebP.
* Fix: the unscaled original kept by WordPress for "-scaled" and "-rotated" images is now cleaned too. It could previously keep all EXIF data.
* Fix: generated sizes that contain no metadata are no longer re-encoded by the Imagick/GD fallback.
* Fix: WebP VP8X feature flags are updated when metadata chunks are removed.
* Fix: PNG "Raw profile type exif" text chunks stored as zTXt are now detected.
* Change: the Orientation tag is kept in JPEG files so images are not shown sideways.
* Change: the upload hook now runs at priority 99, after other plugins that process uploads.
* Change: files are rewritten with streaming I/O and keep their original permissions.

= 1.0.0 =
* Initial public release
