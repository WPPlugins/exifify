=== EXIFify ===
Contributors: Kasuga16
Donate link: https://www.paypal.me/kasuga16
Tags: exif, metadata, privacy, image, upload
Requires at least: 6.3
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 2.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

One-click image metadata stripping for JPEG, PNG, and WebP, with automatic removal on every upload.

== Description ==

EXIFify scans your media library and removes image metadata from JPEG, PNG, and WebP images. It also strips metadata on uploads that go through WordPress's standard image handling.

**Key features:**

* **Pure binary parsing -- no external tools or PHP extensions required**
* **No re-encoding** -- image data and quality are preserved
* Bulk scan and clean your entire media library in one click
* Auto-remove on upload (toggle on/off)
* Color profiles, Orientation and the JPEG HDR gain map are preserved
* C2PA Content Credentials are always removed
* Supports JPEG, PNG, WebP

== Frequently Asked Questions ==

= Does it work with front-end uploads (for example User Submitted Posts)? =

EXIFify runs on WordPress's `wp_generate_attachment_metadata` filter, so it processes any upload that goes through WordPress's standard image handling, not only uploads made in the Media Library. Plugins that save files without creating a normal attachment are not covered.

= What is removed? =

The plugin removes JPEG metadata segments (including EXIF, MakerNotes, XMP, IPTC) and comments, PNG ancillary metadata chunks, and WebP metadata or unknown chunks, including C2PA Content Credentials. Removing C2PA credentials prevents their verification. Data appended after the image, such as motion photo video, is removed too.

EXIF that holds only technical values (orientation, resolution, color space and pixel size) is left as it is.

Kept for correct display: Orientation (in minimal EXIF form), color profiles and color-rendering information, resolution stored in JFIF or PNG (resolution stored only in EXIF is removed with it), transparency, animation, and the HDR gain map of JPEG images. For the gain map, only the HDR parameters needed to show it are kept. HDR gain maps in PNG or WebP files are not preserved.

= Is anything left behind? =

* WordPress stores some fields it read from the original upload (camera model, exposure, creation date, credit, copyright, caption, keywords) in its own database. EXIFify does not clear them, and they can be shown by themes or the REST API.
* Formats other than JPEG, PNG and WebP (for example GIF, AVIF, HEIC, TIFF) are not processed.
* Copies made by other plugins (backups of originals, converted images) are not processed.

= Does it re-encode images? =

No. The native parsers modify metadata segments/chunks without re-encoding. Damaged or unreadable files are reported as failed. Files are loaded into memory while they are processed, so files larger than 50 MB are not processed and are reported as failed; their metadata stays in place. Developers can change the limit with the `exifify_max_file_size` filter.

= Compatibility with watermark and image optimisation plugins =

EXIFify runs late (priority 99) so that other plugins that modify uploaded files run first. It never changes pixels in the normal case. Plugins that keep backups of the original upload, or that regenerate files from a backup, can reintroduce metadata; check their settings.

== Installation ==

1. Go to Plugins > Add New in your WordPress admin
2. Search for "EXIFify" and click Install Now
3. Activate the plugin, then go to Tools > EXIFify to configure
4. Run a one-click scan to clean metadata from existing supported images.

== Screenshots ==

1. Plugin tools screen
2. Media library screen

== Changelog ==

= 2.0.0 =
* Change: all privacy-related metadata is now always removed, including XMP, IPTC, comments and C2PA Content Credentials. The IPTC/XMP setting has been removed.
* Change: files are no longer re-encoded with exiftool, Imagick or GD when processing fails.
* New: the HDR gain map of JPEG images is preserved.
* New: the Metadata column is sortable: failed and unprocessed files first, newest first within each status.
* New: the Tools screen explains what is removed and what is kept.
* New: files over 50 MB are reported as failed (filter: exifify_max_file_size).
* Fix: PNG and WebP images keep their Orientation.
* Fix: an upload processed twice by WordPress is counted once.
* Fix: generated sizes are checked even when the main file is already clean.
* Fix: an attachment is shown as Stripped when metadata was removed only from its original or a generated size.
* Fix: damaged or missing files are reported as failed instead of clean.
* Fix: the thumbnail in a JFIF header is removed while its resolution is kept, and PNG background, histogram, offset and stereo chunks are no longer removed.
* Fix: technical-only EXIF, plain JFIF headers and PNG resolution are no longer counted as metadata.
* Fix: data appended after an image, such as motion photo video, is removed.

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

== Upgrade Notice ==

= 2.0.0 =
EXIFify now always removes XMP, IPTC (including copyright notices), comments and C2PA. Removal cannot be undone.
