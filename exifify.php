<?php
/**
 * Plugin Name: EXIFify
 * Description: One-click image metadata stripping for your media library.
 * Version: 2.0.0
 * Author: Kasuga
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: exifify
 * Domain Path: /languages
 *
 * @package EXIFify
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'EXIFIFY_VERSION', '2.0.0' );
define( 'EXIFIFY_DIR', plugin_dir_path( __FILE__ ) );
define( 'EXIFIFY_URL', plugin_dir_url( __FILE__ ) );
define( 'EXIFIFY_META_KEY', '_exifify_removed' );
define( 'EXIFIFY_COUNTED_KEY', '_exifify_counted' );
define( 'EXIFIFY_FAIL_COUNTED_KEY', '_exifify_fail_counted' );

/**
 * Main EXIFify plugin class.
 *
 * Handles image metadata detection and removal, media library integration, admin UI, and AJAX processing.
 */
class EXIFify {
	/**
	 * Set by the parsers when they remove something from the current file.
	 *
	 * @var bool
	 */
	private $dropped = false;

	/**
	 * Native strip results.
	 */
	private const STRIP_DONE   = 'removed';
	private const STRIP_NONE   = 'none';
	private const STRIP_FAILED = 'failed';

	/**
	 * Supported MIME types.
	 *
	 * @var string[]
	 */
	private static $supported_types = array(
		'image/jpeg',
		'image/jpg',
		'image/webp',
		'image/png',
	);

	/**
	 * Cached translations.
	 *
	 * @var array|null
	 */
	private $i18n_cache = null;

	/**
	 * Cached options.
	 *
	 * @var array|null
	 */
	private $opts_cache = null;

	/**
	 * Constructor. Registers all hooks.
	 */
	public function __construct() {
		$this->register_hooks();
	}

	/**
	 * Register WordPress action and filter hooks.
	 */
	private function register_hooks() {
		if ( $this->get_option( 'auto_remove', true ) ) {
			// Late priority so other plugins that touch uploaded files (watermark, optimisation) run first.
			add_filter( 'wp_generate_attachment_metadata', array( $this, 'after_generate_metadata' ), 99, 2 );
		}
		add_filter( 'manage_media_columns', array( $this, 'add_media_column' ) );
		add_action( 'manage_media_custom_column', array( $this, 'render_media_column' ), 10, 2 );
		add_filter( 'manage_upload_sortable_columns', array( $this, 'sortable_media_column' ) );
		add_filter( 'posts_clauses', array( $this, 'sort_media_by_exifify_status' ), 10, 2 );
		add_action( 'wp_ajax_exifify_bulk', array( $this, 'ajax_bulk_process' ) );
		add_action( 'wp_ajax_exifify_toggle_option', array( $this, 'ajax_toggle_option' ) );
		add_action( 'admin_menu', array( $this, 'add_admin_menu' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_scripts' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), array( $this, 'plugin_action_links' ) );
	}

	/**
	 * All UI strings in one place.
	 * Called by enqueue_admin_scripts() and render_page().
	 *
	 * @return array
	 */
	private function get_i18n() {
		if ( null !== $this->i18n_cache ) {
			return $this->i18n_cache;
		}
		$this->i18n_cache = array(
			// Section titles.
			'sectionTitle'     => __( 'EXIFify (Strip Image Metadata)', 'exifify' ),
			'sectionTotal'     => __( 'Images cleaned', 'exifify' ),
			// Button / dialog.
			'btnScan'          => __( 'Scan & Strip', 'exifify' ),
			'btnRun'           => __( 'Run', 'exifify' ),
			'btnCancel'        => __( 'Cancel', 'exifify' ),
			'confirmMsg'       => __( 'Scan all images in the media library and strip metadata? This cannot be undone.', 'exifify' ),
			// Processing.
			'scanning'         => __( 'Scanning…', 'exifify' ),
			// Card labels.
			'cardStripped'     => __( 'Stripped', 'exifify' ),
			'cardClean'        => __( 'Clean', 'exifify' ),
			'cardFailed'       => __( 'Failed', 'exifify' ),
			'cardAutoStripped' => __( 'Auto-stripped', 'exifify' ),
			'cardAutoFailed'   => __( 'Auto-strip failed', 'exifify' ),
			// Media library column.
			'colPending'       => __( 'Pending', 'exifify' ),
			'colByAuto'        => __( 'by auto', 'exifify' ),
			'colByManual'      => __( 'by manual', 'exifify' ),
			'colUnsupported'   => __( 'Unsupported file type', 'exifify' ),
			'colHeader'        => __( 'Image metadata status', 'exifify' ),
			// Toggle.
			'toggleOn'         => __( 'Auto-strip on upload', 'exifify' ),
			'toggleOff'        => __( 'Do not auto-strip', 'exifify' ),
			'toggleSaving'     => __( 'Saving…', 'exifify' ),
			'toggleSaved'      => __( 'Saved. Takes effect on next upload.', 'exifify' ),
			'toggleSaveFailed' => __( 'Save failed.', 'exifify' ),
			'howTitle' => __( 'How EXIFify removes metadata', 'exifify' ),
			'howIntro' => __( 'EXIFify removes privacy-related metadata from JPEG, PNG and WebP images without re-encoding them, so image quality does not change. It processes the main file, the original upload and the generated sizes.', 'exifify' ),
			'howRemoved' => __( 'Removed', 'exifify' ),
			'howRemoved1' => __( 'EXIF data that can identify you, your device, or where and when a photo was taken, including embedded thumbnails', 'exifify' ),
			'howRemoved2' => __( 'XMP, IPTC, comments and other text information', 'exifify' ),
			'howRemoved3' => __( 'C2PA Content Credentials (the image can no longer be verified)', 'exifify' ),
			'howRemoved4' => __( 'Data appended to an image, such as motion photo video', 'exifify' ),
			'howKept' => __( 'Kept so that images display correctly', 'exifify' ),
			'howKept1' => __( 'Orientation, color profiles, resolution (JFIF and PNG), transparency and animation', 'exifify' ),
			'howKept2' => __( 'The HDR gain map in JPEG images (not preserved in PNG or WebP)', 'exifify' ),
			'howStatus' => __( 'Status', 'exifify' ),
			'howStripped' => __( 'Metadata was removed.', 'exifify' ),
			'howClean' => __( 'The latest scan found nothing to remove. A date shows that metadata was removed earlier.', 'exifify' ),
			'howFailed' => __( 'The file could not be processed, so its metadata may still be there. This can happen with damaged files, files that are not writable, or files over 50 MB.', 'exifify' ),
			'howNote' => __( 'Please note', 'exifify' ),
			'howNote1' => __( 'Removal cannot be undone. Keep your own copy of the originals.', 'exifify' ),
			'howNote2' => __( 'Information saved in the WordPress database (such as captions or camera details) are not removed.', 'exifify' ),
			'howNote3' => __( 'Other formats, such as GIF, AVIF and HEIC, are not processed.', 'exifify' ),
			'howNote4' => __( 'Cached or CDN copies may still contain the old data.', 'exifify' ),
			// Description.
			// Misc.
			'networkError'     => __( 'Network error.', 'exifify' ),
			'ajaxError'        => __( 'Error', 'exifify' ),
			// Scan progress / result.
			// translators: %d is the number of images checked.
			'scanDone'         => __( '✅ Done! (%d checked)', 'exifify' ),
			// translators: %d is the number of images checked.
			'scanProgress'     => __( '%d checked', 'exifify' ),
		);
		return $this->i18n_cache;
	}

	/**
	 * Hook: strip image metadata after WordPress generates attachment metadata on upload.
	 *
	 * @param array $metadata      Attachment metadata.
	 * @param int   $attachment_id Attachment post ID.
	 * @return array
	 */
	public function after_generate_metadata( $metadata, $attachment_id ) {
		$this->process_attachment( $attachment_id, true, true, $metadata );
		return $metadata;
	}

	/**
	 * Strip metadata with the native binary parsers (no re-encoding).
	 *
	 * @param string $file Full path to the image file.
	 * @param string $mime MIME type.
	 * @return string One of the STRIP_* constants.
	 */
	private function strip_with_native( $file, $mime ) {
		$data = $this->read_file( $file );
		if ( false === $data ) {
			return self::STRIP_FAILED;
		}
		$clean = $this->clean_data( $data, $mime );
		if ( false === $clean ) {
			return self::STRIP_FAILED;
		}
		if ( $clean === $data ) {
			return self::STRIP_NONE;
		}
		if ( ! wp_is_writable( $file ) ) {
			return self::STRIP_FAILED;
		}
		$tmp = $file . '.exifify_tmp';
		$out = $this->safe_fopen( $tmp, 'wb' );
		if ( ! $out ) {
			return self::STRIP_FAILED;
		}
		$written = fwrite( $out, $clean ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		if ( strlen( $clean ) !== $written ) {
			wp_delete_file( $tmp );
			return self::STRIP_FAILED;
		}
		return $this->replace_file( $tmp, $file ) ? self::STRIP_DONE : self::STRIP_FAILED;
	}

	/**
	 * Read a whole image file.
	 *
	 * @param string $file Full path.
	 * @return string|false
	 */
	private function read_file( $file ) {
		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'image' );
		}
		if ( ! is_readable( $file ) ) {
			return false;
		}

		/**
		 * Largest file, in bytes, that EXIFify loads for processing. Larger files are reported as failed.
		 *
		 * @param int    $max  Size limit in bytes. Default 50 MB.
		 * @param string $file Full path of the file.
		 */
		$max = (int) apply_filters( 'exifify_max_file_size', 50 * MB_IN_BYTES, $file );
		if ( filesize( $file ) > $max ) {
			return false;
		}
		return file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	}

	/**
	 * Build the metadata-free version of an image.
	 *
	 * @param string $data File contents.
	 * @param string $mime MIME type.
	 * @return string|false Cleaned contents, or false if the file cannot be parsed.
	 */
	private function clean_data( $data, $mime ) {
		$this->dropped = false;
		switch ( $mime ) {
			case 'image/jpeg':
			case 'image/jpg':
				$clean = $this->jpeg_clean( $data );
				break;
			case 'image/png':
				$clean = $this->png_clean( $data );
				break;
			case 'image/webp':
				$clean = $this->webp_clean( $data );
				break;
			default:
				return $data;
		}
		// Rebuilding an index or header alone is not a removal: leave such files untouched.
		return false === $clean || $this->dropped ? $clean : $data;
	}

	/**
	 * Whether an Exif block holds only technical tags (orientation, resolution,
	 * colour space and pixel size), as added by image libraries to generated files.
	 *
	 * Each tag must have its expected type and count, and every non-zero byte of the
	 * block must belong to a tag, so that nothing can be hidden in unused space.
	 *
	 * @param string $tiff TIFF block, with or without the "Exif\0\0" prefix.
	 * @return bool
	 */
	private function exif_is_technical( $tiff ) {
		if ( 0 === strpos( $tiff, "Exif\x00\x00" ) ) {
			$tiff = substr( $tiff, 6 );
		}
		$len = strlen( $tiff );
		if ( $len < 14 || $len > 256 ) {
			return false;
		}
		$le = 'II' === substr( $tiff, 0, 2 );
		if ( ! $le && 'MM' !== substr( $tiff, 0, 2 ) ) {
			return false;
		}
		$word = $le ? 'v' : 'n';
		$long = $le ? 'V' : 'N';
		if ( 42 !== unpack( $word, substr( $tiff, 2, 2 ) )[1] ) {
			return false;
		}
		// Tag => array( allowed types, count ). Types: 3 short, 4 long, 5 rational, 7 undefined.
		$specs = array(
			array(
				0x0112 => array( array( 3 ), 1 ),
				0x011A => array( array( 5 ), 1 ),
				0x011B => array( array( 5 ), 1 ),
				0x0128 => array( array( 3 ), 1 ),
				0x0213 => array( array( 3 ), 1 ),
				0x8769 => array( array( 4 ), 1 ),
			),
			array(
				0x9000 => array( array( 7 ), 4 ),
				0x9101 => array( array( 7 ), 4 ),
				0xA000 => array( array( 7 ), 4 ),
				0xA001 => array( array( 3 ), 1 ),
				0xA002 => array( array( 3, 4 ), 1 ),
				0xA003 => array( array( 3, 4 ), 1 ),
			),
		);
		$ranges = array( array( 0, 8 ) ); // Used byte ranges as array( start, length ).
		$offset = unpack( $long, substr( $tiff, 4, 4 ) )[1];
		foreach ( $specs as $spec ) {
			if ( $offset < 8 || $offset + 2 > $len ) {
				return false;
			}
			$count = unpack( $word, substr( $tiff, $offset, 2 ) )[1];
			$end   = $offset + 2 + 12 * $count;
			if ( $end + 4 > $len || 0 !== unpack( $long, substr( $tiff, $end, 4 ) )[1] ) {
				return false; // A next directory holds an embedded thumbnail.
			}
			$ranges[] = array( $offset, $end + 4 - $offset );
			$sub      = 0;
			for ( $pos = $offset + 2; $pos < $end; $pos += 12 ) {
				$tag  = unpack( $word, substr( $tiff, $pos, 2 ) )[1];
				$type = unpack( $word, substr( $tiff, $pos + 2, 2 ) )[1];
				if ( ! isset( $spec[ $tag ] ) || ! in_array( $type, $spec[ $tag ][0], true ) || unpack( $long, substr( $tiff, $pos + 4, 4 ) )[1] !== $spec[ $tag ][1] ) {
					return false;
				}
				unset( $spec[ $tag ] ); // Each tag may appear once.
				if ( 3 === $type && "\x00\x00" !== substr( $tiff, $pos + 10, 2 ) ) {
					return false;
				}
				if ( 5 === $type ) {
					$value = unpack( $long, substr( $tiff, $pos + 8, 4 ) )[1];
					if ( $value + 8 > $len ) {
						return false;
					}
					$ranges[] = array( $value, 8 );
				}
				if ( 0x8769 === $tag ) {
					$sub = unpack( $long, substr( $tiff, $pos + 8, 4 ) )[1];
				}
			}
			if ( ! $sub ) {
				break;
			}
			$offset = $sub;
		}
		$rest = $tiff;
		foreach ( $ranges as $range ) {
			$rest = substr_replace( $rest, str_repeat( "\x00", $range[1] ), $range[0], $range[1] );
		}
		return '' === trim( $rest, "\x00" );
	}

	/**
	 * JPEG: cut the embedded thumbnail from a JFIF header, keeping the resolution.
	 *
	 * @param int    $code  Marker code.
	 * @param string $bytes Whole segment.
	 * @return string
	 */
	private function jpeg_trim_jfif( $code, $bytes ) {
		if ( 0xE0 !== $code || "JFIF\x00" !== substr( $bytes, 4, 5 ) || strlen( $bytes ) < 18 ) {
			return $bytes;
		}
		$plain = "\xFF\xE0\x00\x10" . substr( $bytes, 4, 12 ) . "\x00\x00";
		if ( $plain !== $bytes ) {
			$this->dropped = true;
		}
		return $plain;
	}

	/**
	 * JPEG: whether an XMP segment describes nothing but the HDR gain map.
	 *
	 * @param string $bytes Whole segment.
	 * @return bool
	 */
	private function jpeg_is_hdr_xmp( $bytes ) {
		$body = substr( $bytes, 4 );
		if ( 0 !== strpos( $body, "http://ns.adobe.com/xap/1.0/\x00" ) || false === strpos( $body, 'hdr-gain-map' ) ) {
			return false;
		}
		preg_match_all( '/[<\/\s]([A-Za-z][A-Za-z0-9]*):[A-Za-z]/', substr( $body, 29 ), $found );
		return ! array_diff( $found[1], array( 'x', 'rdf', 'xmlns', 'xml', 'hdrgm', 'Container', 'Item' ) );
	}

	/**
	 * Replace a file with its rewritten temporary copy, keeping the original permissions.
	 *
	 * @param string $tmp  Temporary file path.
	 * @param string $file Destination file path.
	 * @return bool
	 */
	private function replace_file( $tmp, $file ) {
		$perms = fileperms( $file );
		if ( false !== $perms ) {
			chmod( $tmp, $perms & 0777 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
		}
		if ( ! rename( $tmp, $file ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
			if ( file_exists( $tmp ) ) {
				wp_delete_file( $tmp );
			}
			return false;
		}
		return true;
	}

	// ================================================================
	// JPEG
	// ================================================================

	/**
	 * JPEG: split one image, from SOI to EOI, into its marker segments.
	 *
	 * @param string $data  File contents.
	 * @param int    $start Position of the SOI marker.
	 * @return array|false array( list of array( marker code, bytes ), end position ).
	 */
	private function jpeg_parse( $data, $start = 0 ) {
		$len = strlen( $data );
		if ( "\xFF\xD8" !== substr( $data, $start, 2 ) ) {
			return false;
		}
		$segments = array();
		$pos      = $start + 2;
		while ( $pos + 1 < $len ) {
			if ( "\xFF" !== $data[ $pos ] ) {
				return false;
			}
			$code = ord( $data[ $pos + 1 ] );
			if ( 0xFF === $code ) { // Fill byte.
				++$pos;
				continue;
			}
			if ( 0xD9 === $code ) {
				return array( $segments, $pos + 2 );
			}
			if ( 0x01 === $code || ( $code >= 0xD0 && $code <= 0xD7 ) ) {
				$segments[] = array( $code, substr( $data, $pos, 2 ) );
				$pos       += 2;
				continue;
			}
			if ( $pos + 4 > $len ) {
				return false;
			}
			$size = unpack( 'n', substr( $data, $pos + 2, 2 ) )[1];
			$end  = $pos + 2 + $size;
			if ( $size < 2 || $end > $len ) {
				return false;
			}
			if ( 0xDA === $code ) {
				// Include the entropy-coded data up to the next real marker.
				while ( true ) {
					$end = strpos( $data, "\xFF", $end );
					if ( false === $end || $end + 1 >= $len ) {
						return false;
					}
					$next = ord( $data[ $end + 1 ] );
					if ( 0x00 === $next || ( $next >= 0xD0 && $next <= 0xD7 ) ) {
						$end += 2;
					} elseif ( 0xFF === $next ) {
						++$end;
					} else {
						break;
					}
				}
			}
			$segments[] = array( $code, substr( $data, $pos, $end - $pos ) );
			$pos        = $end;
		}
		return false;
	}

	/**
	 * JPEG: whether a segment is needed to display the image correctly.
	 *
	 * @param int    $code  Marker code.
	 * @param string $bytes Whole segment.
	 * @return bool
	 */
	private function jpeg_keeps_segment( $code, $bytes ) {
		if ( 0xFE === $code ) {
			return false; // Comment.
		}
		if ( $code < 0xE0 || $code > 0xEF ) {
			return true;
		}
		$body = substr( $bytes, 4 );
		// Plain JFIF header without an embedded thumbnail.
		if ( 0xE0 === $code ) {
			return 14 === strlen( $body ) && 0 === strpos( $body, "JFIF\x00" ) && "\x00\x00" === substr( $body, 12, 2 );
		}
		if ( 0xE2 === $code ) {
			return 0 === strpos( $body, "ICC_PROFILE\x00" ) || 0 === strpos( $body, "urn:iso:std:iso:ts:21496:-1\x00" );
		}
		// Adobe APP14 carries the color transform needed to render some JPEGs.
		return 0xEE === $code && 0 === strpos( $body, 'Adobe' );
	}

	/**
	 * JPEG: build an APP1 XMP segment.
	 *
	 * @param string $attributes Attributes of rdf:Description.
	 * @param string $elements   Child elements.
	 * @return string
	 */
	private function jpeg_xmp_segment( $attributes, $elements ) {
		$body = "http://ns.adobe.com/xap/1.0/\x00"
			. '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">'
			. '<rdf:Description rdf:about="" xmlns:hdrgm="http://ns.adobe.com/hdr-gain-map/1.0/"' . $attributes . '>'
			. $elements . '</rdf:Description></rdf:RDF></x:xmpmeta>';
		return "\xFF\xE1" . pack( 'n', strlen( $body ) + 2 ) . $body;
	}

	/**
	 * JPEG: clean a HDR gain map image, keeping only its numeric HDR parameters.
	 *
	 * @param array $segments Parsed segments.
	 * @return string
	 */
	private function jpeg_clean_gain_map( $segments ) {
		$names  = '(Version|GainMapMin|GainMapMax|Gamma|OffsetSDR|OffsetHDR|HDRCapacityMin|HDRCapacityMax|BaseRenditionIsHDR)';
		$number = '(?:True|False|[-+0-9.eE]+)';
		$attrs  = array();
		$elems  = array();
		$head   = '';
		$rest   = '';
		foreach ( $segments as $segment ) {
			list( $code, $bytes ) = $segment;
			$bytes                = $this->jpeg_trim_jfif( $code, $bytes );
			if ( 0xE1 === $code && false !== strpos( $bytes, 'http://ns.adobe.com/xap/1.0/' ) ) {
				if ( ! $this->jpeg_is_hdr_xmp( $bytes ) ) {
					$this->dropped = true;
				}
				preg_match_all( '/hdrgm:' . $names . '=["\'](' . $number . ')["\']/', $bytes, $found, PREG_SET_ORDER );
				foreach ( $found as $m ) {
					$attrs[ $m[1] ] = ' hdrgm:' . $m[1] . '="' . $m[2] . '"';
				}
				// Per-channel values are written as a sequence of three numbers.
				preg_match_all( '/<hdrgm:' . $names . '>\s*<rdf:Seq>((?:\s*<rdf:li>' . $number . '<\/rdf:li>)+)\s*<\/rdf:Seq>/', $bytes, $found, PREG_SET_ORDER );
				foreach ( $found as $m ) {
					$elems[ $m[1] ] = '<hdrgm:' . $m[1] . '><rdf:Seq>' . preg_replace( '/\s+/', '', $m[2] ) . '</rdf:Seq></hdrgm:' . $m[1] . '>';
				}
				continue;
			}
			$technical = 0xE1 === $code && "Exif\x00\x00" === substr( $bytes, 4, 6 ) && $this->exif_is_technical( substr( $bytes, 4 ) );
			if ( ! $technical && ! $this->jpeg_keeps_segment( $code, $bytes ) && ! ( 0xE2 === $code && 0 === strpos( substr( $bytes, 4 ), "MPF\x00" ) ) ) {
				$this->dropped = true;
			}
			if ( $technical || $this->jpeg_keeps_segment( $code, $bytes ) ) {
				if ( $code >= 0xE0 && $code <= 0xEF ) {
					$head .= $bytes;
				} else {
					$rest .= $bytes;
				}
			}
		}
		$xmp = $attrs || $elems ? $this->jpeg_xmp_segment( implode( '', $attrs ), implode( '', $elems ) ) : '';
		return "\xFF\xD8" . $head . $xmp . $rest . "\xFF\xD9";
	}

	/**
	 * JPEG: find the HDR gain map appended after the primary image.
	 *
	 * @param string $data File contents.
	 * @param int    $from End of the primary image.
	 * @return string Cleaned gain map, or an empty string.
	 */
	private function jpeg_find_gain_map( $data, $from ) {
		$start = $from;
		while ( false !== ( $from = strpos( $data, "\xFF\xD8\xFF", $from ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
			$image = $this->jpeg_parse( $data, $from );
			if ( $image ) {
				$bytes = substr( $data, $from, $image[1] - $from );
				if ( false !== strpos( $bytes, 'http://ns.adobe.com/hdr-gain-map/1.0/' ) || false !== strpos( $bytes, 'urn:iso:std:iso:ts:21496:-1' ) ) {
					// Anything but padding around the gain map is removed.
					if ( '' !== trim( substr( $data, $start, $from - $start ) . substr( $data, $image[1] ), "\x00\xFF" ) ) {
						$this->dropped = true;
					}
					return $this->jpeg_clean_gain_map( $image[0] );
				}
			}
			$from += 2;
		}
		if ( strlen( $data ) > $start && '' !== trim( substr( $data, $start ), "\x00\xFF" ) ) {
			$this->dropped = true;
		}
		return '';
	}

	/**
	 * JPEG: build the two-image MPF index that points to the gain map.
	 *
	 * @param int $primary Size of the primary image.
	 * @param int $gain    Size of the gain map.
	 * @param int $offset  Gain map position relative to the MPF byte-order mark.
	 * @return string
	 */
	private function jpeg_mpf_segment( $primary, $gain, $offset ) {
		$body = "MPF\x00MM\x00\x2A" . pack( 'N', 8 ) . pack( 'n', 3 )
			. pack( 'nnN', 0xB000, 7, 4 ) . '0100'
			. pack( 'nnNN', 0xB001, 4, 1, 2 )
			. pack( 'nnNN', 0xB002, 7, 32, 50 )
			. pack( 'N', 0 )
			. pack( 'NNNnn', 0x00030000, $primary, 0, 0, 0 )
			. pack( 'NNNnn', 0, $gain, $offset, 0, 0 );
		return "\xFF\xE2" . pack( 'n', strlen( $body ) + 2 ) . $body;
	}

	/**
	 * JPEG: remove metadata, keeping colour data, Orientation and the HDR gain map.
	 * Anything else appended after the image (e.g. motion photo video) is dropped.
	 *
	 * @param string $data File contents.
	 * @return string|false
	 */
	private function jpeg_clean( $data ) {
		$image = $this->jpeg_parse( $data );
		if ( ! $image ) {
			return false;
		}
		$head = '';
		$rest = '';
		foreach ( $image[0] as $segment ) {
			list( $code, $bytes ) = $segment;
			$bytes                = $this->jpeg_trim_jfif( $code, $bytes );
			$kept                 = '';
			if ( 0xE1 === $code && "Exif\x00\x00" === substr( $bytes, 4, 6 ) ) {
				if ( $this->exif_is_technical( substr( $bytes, 4 ) ) ) {
					$kept = $bytes;
				} else {
					$orientation   = $this->exif_orientation( substr( $bytes, 4 ) );
					$kept          = $orientation ? $this->orientation_exif_segment( $orientation ) : '';
					$this->dropped = $this->dropped || $kept !== $bytes;
				}
			} elseif ( $this->jpeg_keeps_segment( $code, $bytes ) ) {
				$kept = $bytes;
			} elseif ( ! ( 0xE2 === $code && 0 === strpos( substr( $bytes, 4 ), "MPF\x00" ) ) && ! $this->jpeg_is_hdr_xmp( $bytes ) ) {
				$this->dropped = true;
			}
			// Application segments stay ahead of the image tables.
			if ( '' === $rest && $code >= 0xE0 ) {
				$head .= $kept;
			} else {
				$rest .= $kept;
			}
		}
		$rest .= "\xFF\xD9";
		$gain  = $this->jpeg_find_gain_map( $data, $image[1] );
		if ( '' === $gain ) {
			return "\xFF\xD8" . $head . $rest;
		}
		$head   .= $this->jpeg_xmp_segment(
			' hdrgm:Version="1.0" xmlns:Container="http://ns.google.com/photos/1.0/container/" xmlns:Item="http://ns.google.com/photos/1.0/container/item/"',
			'<Container:Directory><rdf:Seq><rdf:li rdf:parseType="Resource"><Container:Item Item:Semantic="Primary" Item:Mime="image/jpeg"/></rdf:li>'
			. '<rdf:li rdf:parseType="Resource"><Container:Item Item:Semantic="GainMap" Item:Mime="image/jpeg" Item:Length="' . strlen( $gain ) . '"/></rdf:li></rdf:Seq></Container:Directory>'
		);
		$primary = 2 + strlen( $head ) + strlen( $this->jpeg_mpf_segment( 0, 0, 0 ) ) + strlen( $rest );
		// The byte-order mark sits 8 bytes into the MPF segment.
		$mpf = $this->jpeg_mpf_segment( $primary, strlen( $gain ), $primary - ( 2 + strlen( $head ) + 8 ) );
		return "\xFF\xD8" . $head . $mpf . $rest . $gain;
	}

	/**
	 * Read the Orientation value (2-8) from an Exif payload.
	 *
	 * @param string $data Exif payload (starting with "Exif\0\0").
	 * @return int Orientation 2-8, or 0 if absent / normal / unreadable.
	 */
	private function exif_orientation( $data ) {
		$tiff = substr( $data, 6 );
		if ( strlen( $tiff ) < 8 ) {
			return 0;
		}
		$order = substr( $tiff, 0, 2 );
		if ( 'II' === $order ) {
			$short = 'v';
			$long  = 'V';
		} elseif ( 'MM' === $order ) {
			$short = 'n';
			$long  = 'N';
		} else {
			return 0;
		}
		$ifd = unpack( $long, substr( $tiff, 4, 4 ) )[1];
		if ( $ifd < 8 || strlen( $tiff ) < $ifd + 2 ) {
			return 0;
		}
		$count = unpack( $short, substr( $tiff, $ifd, 2 ) )[1];
		for ( $i = 0; $i < $count; $i++ ) {
			$pos = $ifd + 2 + ( $i * 12 );
			if ( strlen( $tiff ) < $pos + 12 ) {
				return 0;
			}
			if ( 0x0112 === unpack( $short, substr( $tiff, $pos, 2 ) )[1] ) {
				if ( 3 !== unpack( $short, substr( $tiff, $pos + 2, 2 ) )[1] ) {
					return 0;
				}
				$value = unpack( $short, substr( $tiff, $pos + 8, 2 ) )[1];
				return ( $value >= 2 && $value <= 8 ) ? $value : 0;
			}
		}
		return 0;
	}

	/**
	 * Build a minimal APP1 Exif segment that carries only the Orientation tag.
	 *
	 * @param int $orientation Orientation value (2-8).
	 * @return string
	 */
	private function orientation_exif_segment( $orientation ) {
		return "\xFF\xE1\x00\x22"
			. "Exif\x00\x00"
			. "MM\x00\x2A\x00\x00\x00\x08"
			. "\x00\x01"
			. "\x01\x12\x00\x03\x00\x00\x00\x01"
			. "\x00" . chr( $orientation ) . "\x00\x00"
			. "\x00\x00\x00\x00";
	}

	// ================================================================
	// PNG
	// ================================================================

	/**
	 * Reduce an Exif (TIFF) block to its Orientation tag.
	 *
	 * @param string $tiff TIFF block, with or without the "Exif\0\0" prefix.
	 * @return string Minimal TIFF block, or an empty string if not needed.
	 */
	private function minimal_tiff( $tiff ) {
		if ( 0 !== strpos( $tiff, "Exif\x00\x00" ) ) {
			$tiff = "Exif\x00\x00" . $tiff;
		}
		$orientation = $this->exif_orientation( $tiff );
		return $orientation ? substr( $this->orientation_exif_segment( $orientation ), 10 ) : '';
	}

	/**
	 * PNG: keep image, colour, size, transparency and animation chunks.
	 * Data after IEND is dropped.
	 *
	 * @param string $data File contents.
	 * @return string|false
	 */
	private function png_clean( $data ) {
		if ( "\x89PNG\r\n\x1a\n" !== substr( $data, 0, 8 ) ) {
			return false;
		}
		$preserved = array( 'cHRM', 'cICP', 'cLLi', 'gAMA', 'iCCP', 'mDCv', 'pHYs', 'bKGD', 'hIST', 'oFFs', 'sTER', 'sBIT', 'sRGB', 'tRNS', 'acTL', 'fcTL', 'fdAT' );
		$len       = strlen( $data );
		$out       = substr( $data, 0, 8 );
		$pos       = 8;
		while ( $pos + 12 <= $len ) {
			$size = unpack( 'N', substr( $data, $pos, 4 ) )[1];
			$type = substr( $data, $pos + 4, 4 );
			if ( $pos + 12 + $size > $len ) {
				return false;
			}
			$chunk = substr( $data, $pos, 12 + $size );
			$pos  += 12 + $size;
			if ( 'eXIf' === $type ) {
				$original = substr( $chunk, 8, $size );
				if ( $this->exif_is_technical( $original ) ) {
					$out .= $chunk;
					continue;
				}
				$tiff          = $this->minimal_tiff( $original );
				$this->dropped = $this->dropped || $tiff !== $original;
				if ( '' !== $tiff ) {
					$out .= pack( 'N', strlen( $tiff ) ) . 'eXIf' . $tiff . pack( 'N', crc32( 'eXIf' . $tiff ) );
				}
				continue;
			}
			// An upper-case first letter marks a critical chunk.
			if ( ctype_upper( $type[0] ) || in_array( $type, $preserved, true ) ) {
				$out .= $chunk;
			} else {
				$this->dropped = true;
			}
			if ( 'IEND' === $type ) {
				$this->dropped = $this->dropped || $pos < $len;
				return $out;
			}
		}
		return false;
	}

	// ================================================================
	// WebP
	// ================================================================

	/**
	 * WebP: keep image, animation and colour chunks, and fix the size and feature flags.
	 * Data after the RIFF container is dropped.
	 *
	 * @param string $data File contents.
	 * @return string|false
	 */
	private function webp_clean( $data ) {
		if ( 'RIFF' !== substr( $data, 0, 4 ) || 'WEBP' !== substr( $data, 8, 4 ) ) {
			return false;
		}
		$end = 8 + unpack( 'V', substr( $data, 4, 4 ) )[1];
		if ( $end > strlen( $data ) ) {
			return false;
		}
		$chunks = array();
		$exif   = '';
		$pos    = 12;
		while ( $pos < $end ) {
			if ( $pos + 8 > $end ) {
				return false;
			}
			$type = substr( $data, $pos, 4 );
			$size = unpack( 'V', substr( $data, $pos + 4, 4 ) )[1];
			if ( $pos + 8 + $size > $end ) {
				return false;
			}
			if ( 'EXIF' === $type ) {
				$original = substr( $data, $pos + 8, $size );
				if ( $this->exif_is_technical( $original ) ) {
					$exif = $original;
				} else {
					$exif          = $this->minimal_tiff( $original );
					$this->dropped = $this->dropped || $exif !== $original;
				}
				if ( '' !== $exif ) {
					$chunks[] = array( 'EXIF', $exif );
				}
			} elseif ( in_array( $type, array( 'VP8 ', 'VP8L', 'VP8X', 'ALPH', 'ANIM', 'ANMF', 'ICCP' ), true ) ) {
				$chunks[] = array( $type, substr( $data, $pos + 8, $size ) );
			} else {
				$this->dropped = true;
			}
			$pos += 8 + $size + ( $size % 2 );
		}
		$this->dropped = $this->dropped || strlen( $data ) > $end;
		$body          = 'WEBP';
		foreach ( $chunks as $chunk ) {
			list( $type, $payload ) = $chunk;
			if ( 'VP8X' === $type && strlen( $payload ) >= 10 ) {
				// Clear the XMP flag, and set the EXIF flag only if Orientation is kept.
				$payload[0] = chr( ( ord( $payload[0] ) & ~0x0C ) | ( '' !== $exif ? 0x08 : 0 ) );
			}
			$body .= $type . pack( 'V', strlen( $payload ) ) . $payload . ( strlen( $payload ) % 2 ? "\x00" : '' );
		}
		return 'RIFF' . pack( 'V', strlen( $body ) ) . $body;
	}

	/**
	 * Add the metadata status column to the media library list table.
	 *
	 * @param array $columns Existing columns.
	 * @return array
	 */
	public function add_media_column( $columns ) {
		$i18n                      = $this->get_i18n();
		$columns['exifify_status'] = '<span title="' . esc_attr( $i18n['colHeader'] ) . '">' . esc_html__( 'Metadata', 'exifify' ) . '</span>';
		return $columns;
	}

	/**
	 * Render the metadata status cell for a given attachment.
	 *
	 * @param string $column_name  Current column name.
	 * @param int    $attachment_id Attachment post ID.
	 */
	public function render_media_column( $column_name, $attachment_id ) {
		if ( 'exifify_status' !== $column_name ) {
			return;
		}
		$attachment_id = absint( $attachment_id );
		$mime          = get_post_mime_type( $attachment_id );
		$i18n          = $this->get_i18n();
		if ( ! $this->is_supported( $mime ) ) {
			echo '<span class="exifify-col-na" title="' . esc_attr( $i18n['colUnsupported'] ) . '">—</span>';
			return;
		}
		$meta = get_post_meta( $attachment_id, EXIFIFY_META_KEY, true );
		if ( ! $meta ) {
			echo '<span class="exifify-col-status">' . esc_html( $i18n['colPending'] ) . '</span>';
			return;
		}
		if ( ! empty( $meta['failed'] ) ) {
			echo '<span class="exifify-col-status">' . esc_html( $i18n['cardFailed'] ) . '</span>';
			return;
		}
		if ( ! empty( $meta['no_exif'] ) ) {
			$removed_at   = isset( $meta['removed_at'] ) ? sanitize_text_field( $meta['removed_at'] ) : '';
			$auto_removed = ! empty( $meta['auto_removed'] );
			$status       = ! empty( $meta['stripped_related'] ) ? $i18n['cardStripped'] : $i18n['cardClean'];
			echo '<span class="exifify-col-status">' . esc_html( $status ) . '</span>';
			echo '<span class="exifify-col-ts">' . ( $removed_at ? esc_html( $removed_at ) : '—' ) . '</span>';
			if ( ! empty( $removed_at ) ) {
				$by = $auto_removed ? $i18n['colByAuto'] : $i18n['colByManual'];
				echo '<span class="exifify-col-auto">' . esc_html( $by ) . '</span>';
			}
			return;
		}
		$removed_at   = isset( $meta['removed_at'] ) ? sanitize_text_field( $meta['removed_at'] ) : '';
		$auto_removed = ! empty( $meta['auto_removed'] );
		echo '<span class="exifify-col-status">' . esc_html( $i18n['cardStripped'] ) . '</span>';
		if ( ! empty( $removed_at ) ) {
			echo '<span class="exifify-col-ts">' . esc_html( $removed_at ) . '</span>';
		}
		$by = $auto_removed ? $i18n['colByAuto'] : $i18n['colByManual'];
		echo '<span class="exifify-col-auto">' . esc_html( $by ) . '</span>';
	}

	/**
	 * Register the metadata status column as sortable.
	 *
	 * @param array $columns Sortable columns.
	 * @return array
	 */
	public function sortable_media_column( $columns ) {
		$columns['exifify_status'] = 'exifify_status';
		return $columns;
	}

	/**
	 * Sort the media library by EXIFify status (failed, not processed, stripped, clean,
	 * unsupported), then newest first by removal time or, without one, upload time.
	 *
	 * @param array    $clauses Query clauses.
	 * @param WP_Query $query   Current query.
	 * @return array
	 */
	public function sort_media_by_exifify_status( $clauses, $query ) {
		global $wpdb;

		$post_type = $query->get( 'post_type' );
		if ( ! is_admin() || ! $query->is_main_query() || 'exifify_status' !== $query->get( 'orderby' ) || ( 'attachment' !== $post_type && ! ( is_array( $post_type ) && in_array( 'attachment', $post_type, true ) ) ) ) {
			return $clauses;
		}

		$alias = 'exifify_status_sort';
		if ( false === strpos( $clauses['join'], $alias ) ) {
			$clauses['join'] .= " LEFT JOIN {$wpdb->postmeta} AS {$alias} ON ( {$wpdb->posts}.ID = {$alias}.post_id AND {$alias}.meta_key = '" . esc_sql( EXIFIFY_META_KEY ) . "' )";
		}

		$order = 'ASC' === strtoupper( $query->get( 'order' ) ) ? 'ASC' : 'DESC';
		$types = "'" . implode( "','", array_map( 'esc_sql', self::$supported_types ) ) . "'";
		$removed_at_marker = 's:10:"removed_at";s:19:"';
		$engine_marker     = 's:6:"engine";s:';
		$engine_position   = "LOCATE('" . $engine_marker . "', {$alias}.meta_value)";
		$has_engine        = "( {$engine_position} > 0 AND SUBSTRING( {$alias}.meta_value, {$engine_position} + CHAR_LENGTH('" . $engine_marker . "'), 1) <> '0' )";
		$has_removed_at    = "{$alias}.meta_value LIKE '%" . $removed_at_marker . "%'";
		$has_history       = "( {$has_removed_at} AND {$has_engine} )";
		$no_exif           = "{$alias}.meta_value LIKE '%s:7:\"no_exif\";b:1;%'";
		$stripped_related  = "{$alias}.meta_value LIKE '%s:16:\"stripped_related\";b:1;%'";
		$timestamp         = "SUBSTRING( {$alias}.meta_value, LOCATE('" . $removed_at_marker . "', {$alias}.meta_value) + CHAR_LENGTH('" . $removed_at_marker . "'), 19 )";

		$clauses['orderby'] = "CASE
			WHEN {$wpdb->posts}.post_mime_type NOT IN ({$types}) THEN 4
			WHEN {$alias}.meta_id IS NULL THEN 1
			WHEN {$alias}.meta_value LIKE '%s:6:\"failed\";b:1;%' THEN 0
			WHEN {$no_exif} AND {$stripped_related} THEN 2
			WHEN {$no_exif} THEN 3
			ELSE 2
		END {$order},
		CASE WHEN {$has_history} THEN CAST({$timestamp} AS DATETIME) ELSE {$wpdb->posts}.post_date END DESC,
		{$wpdb->posts}.ID DESC";

		return $clauses;
	}

	/**
	 * Check whether a MIME type is supported by this plugin.
	 *
	 * @param string $mime MIME type to check.
	 * @return bool
	 */
	private function is_supported( $mime ) {
		return in_array( $mime, self::$supported_types, true );
	}

	/**
	 * Retrieve a plugin option value (uses cached options array).
	 *
	 * @param string $key      Option key.
	 * @param mixed  $fallback Default value if key is not set.
	 * @return mixed
	 */
	private function get_option( $key, $fallback = null ) {
		if ( null === $this->opts_cache ) {
			$this->opts_cache = get_option( 'exifify_options', array() );
			if ( ! is_array( $this->opts_cache ) ) {
				$this->opts_cache = array();
			}
		}
		$key = sanitize_key( $key );
		return isset( $this->opts_cache[ $key ] ) ? $this->opts_cache[ $key ] : $fallback;
	}

	/**
	 * Attempt metadata stripping.
	 *
	 * Only the native parser is used so preserved color information and Orientation
	 * are never lost through re-encoding.
	 *
	 * @param string $file File path.
	 * @param string $mime MIME type.
	 * @return string|false Engine name on success, STRIP_NONE if nothing needed removing, false on failure.
	 */
	private function attempt_strip( $file, $mime ) {
		$result = $this->strip_with_native( $file, $mime );
		if ( self::STRIP_DONE === $result ) {
			return 'native';
		}
		if ( self::STRIP_NONE === $result ) {
			return self::STRIP_NONE;
		}

		// Re-encoding fallbacks can discard the color profiles or Orientation we preserve.
		return false;
	}

	/**
	 * Strip an additional file (generated size or unscaled original) only if it actually contains metadata.
	 *
	 * @param string $file Full path to the file.
	 * @param string $mime MIME type of the file.
	 * @return string|false Engine name on success, STRIP_NONE if nothing to do, false on failure.
	 */
	private function strip_extra_file( $file, $mime ) {
		if ( ! $file || ! file_exists( $file ) || ! $this->is_supported( $mime ) ) {
			return self::STRIP_NONE;
		}
		return $this->attempt_strip( $file, $mime );
	}

	/**
	 * Strip the unscaled original that WordPress keeps next to a "-scaled" or "-rotated" main file.
	 *
	 * @param string $file     Full path to the main attached file.
	 * @param array  $metadata Attachment metadata.
	 * @return string|false Engine name on success, STRIP_NONE if nothing to do, false on failure.
	 */
	private function strip_original_image( $file, $metadata ) {
		if ( empty( $metadata['original_image'] ) || ! is_string( $metadata['original_image'] ) ) {
			return self::STRIP_NONE;
		}
		$original = trailingslashit( dirname( $file ) ) . wp_basename( $metadata['original_image'] );
		if ( $original === $file || ! file_exists( $original ) ) {
			return self::STRIP_NONE;
		}
		$check = wp_check_filetype( $original );
		$mime  = ! empty( $check['type'] ) ? $check['type'] : '';
		return $this->strip_extra_file( $original, $mime );
	}

	/**
	 * Mark an attachment as clean (no removable metadata found).
	 *
	 * @param int         $attachment_id Attachment post ID.
	 * @param string|null $removed_at    Timestamp string, or null.
	 * @param string      $engine        Engine name.
	 * @param bool        $auto_removed  Whether auto-removed.
	 * @param bool        $stripped_related Whether a related file was stripped during this pass.
	 */
	private function mark_as_clean( $attachment_id, $removed_at = null, $engine = '', $auto_removed = false, $stripped_related = false ) {
		$meta = array(
			'removed_at'   => $removed_at,
			'engine'       => $engine,
			'auto_removed' => (bool) $auto_removed,
			'no_exif'      => true,
		);
		if ( $stripped_related ) {
			$meta['stripped_related'] = true;
		}
		update_post_meta( absint( $attachment_id ), EXIFIFY_META_KEY, $meta );
	}

	/**
	 * Mark an attachment as stripped (metadata successfully removed).
	 *
	 * @param int    $attachment_id Attachment post ID.
	 * @param string $engine        Engine that performed the strip.
	 * @param bool   $auto          Whether this was an automatic strip on upload.
	 */
	private function mark_as_stripped( $attachment_id, $engine = '', $auto = false ) {
		update_post_meta(
			absint( $attachment_id ),
			EXIFIFY_META_KEY,
			array(
				'removed_at'   => current_time( 'Y-m-d H:i:s' ),
				'engine'       => sanitize_text_field( $engine ),
				'auto_removed' => (bool) $auto,
			)
		);
	}

	/**
	 * Mark an attachment as failed (metadata removal unsuccessful).
	 *
	 * @param int $attachment_id Attachment post ID.
	 */
	private function mark_as_failed( $attachment_id ) {
		update_post_meta(
			absint( $attachment_id ),
			EXIFIFY_META_KEY,
			array(
				'removed_at' => null,
				'engine'     => '',
				'failed'     => true,
			)
		);
	}

	/**
	 * Process attachment.
	 *
	 * @param int        $attachment_id Attachment ID.
	 * @param bool       $auto          Auto mode.
	 * @param bool       $is_upload     Upload context.
	 * @param array|null $metadata      Metadata.
	 * @return string 'removed', 'failed' or 'skipped'.
	 */
	private function process_attachment( $attachment_id, $auto = false, $is_upload = false, $metadata = null ) {
		$attachment_id = absint( $attachment_id );
		if ( ! $attachment_id ) {
			return 'skipped';
		}
		$file = get_attached_file( $attachment_id );
		$mime = sanitize_mime_type( get_post_mime_type( $attachment_id ) );
		if ( ! $file || ! $this->is_supported( $mime ) ) {
			return 'skipped';
		}
		if ( ! is_array( $metadata ) ) {
			$metadata = wp_get_attachment_metadata( $attachment_id );
		}
		if ( ! is_array( $metadata ) ) {
			$metadata = array();
		}

		$existing = get_post_meta( $attachment_id, EXIFIFY_META_KEY, true );
		$existing = is_array( $existing ) ? $existing : array();

		// 1. The unscaled original. WordPress strips most metadata while scaling, so the
		// "-scaled" main file can be clean while the original still carries everything.
		$orig_engine = $this->strip_original_image( $file, $metadata );

		// 2. The main file.
		$assessed    = ! empty( $existing['no_exif'] ) || ! empty( $existing['failed'] ) || ! empty( $existing['removed_at'] );
		$main        = 'skipped';
		$main_engine = '';

		// Always look at the file itself. The main file can be replaced after it was first
		// assessed (e.g. a rotated or scaled copy added during or after upload), so an earlier
		// "clean" or "removed" record must not stop metadata in the current file from being removed.
		// A missing or unreadable file is a failure, never "clean".
		$engine = $this->attempt_strip( $file, $mime );

		if ( self::STRIP_NONE === $engine ) {
			if ( ! $assessed ) {
				$this->mark_as_clean( $attachment_id );
			} elseif ( ! $is_upload && empty( $existing['no_exif'] ) ) {
				// Stripped or failed earlier and now verified clean.
				$this->mark_as_clean(
					$attachment_id,
					isset( $existing['removed_at'] ) ? $existing['removed_at'] : null,
					isset( $existing['engine'] ) ? $existing['engine'] : '',
					! empty( $existing['auto_removed'] )
				);
			}
		} elseif ( $engine ) {
			$main        = 'removed';
			$main_engine = $engine;
		} else {
			$main = 'failed';
		}

		// 3. Generated sizes. Always checked: they can carry metadata even when the main file is clean.
		$sizes_engine = '';
		$sizes_failed = false;
		if ( ! empty( $metadata['sizes'] ) && is_array( $metadata['sizes'] ) ) {
			$dir = trailingslashit( dirname( $file ) );
			foreach ( $metadata['sizes'] as $size ) {
				$size_file = isset( $size['file'] ) ? wp_basename( $size['file'] ) : '';
				if ( ! $size_file ) {
					continue;
				}
				$size_mime = isset( $size['mime-type'] ) ? sanitize_mime_type( $size['mime-type'] ) : $mime;
				$size_result = $this->strip_extra_file( $dir . $size_file, $size_mime );
				if ( false === $size_result ) {
					$sizes_failed = true;
				} elseif ( self::STRIP_NONE !== $size_result ) {
					$sizes_engine = $size_result;
				}
			}
		}

		// 4. Result.
		$orig_failed  = false === $orig_engine;
		$orig_removed = ! $orig_failed && self::STRIP_NONE !== $orig_engine;

		if ( 'failed' === $main || $orig_failed || $sizes_failed ) {
			$this->mark_as_failed( $attachment_id );
			// One upload can run this twice ('create' and 'update'), so count each attachment once.
			if ( $auto && ! get_post_meta( $attachment_id, EXIFIFY_FAIL_COUNTED_KEY, true ) ) {
				update_option( 'exifify_auto_failed_count', absint( get_option( 'exifify_auto_failed_count', 0 ) ) + 1 );
				update_post_meta( $attachment_id, EXIFIFY_FAIL_COUNTED_KEY, 1 );
			}
			return 'failed';
		}

		if ( 'removed' === $main || $orig_removed || $sizes_engine ) {
			$engine_used = $main_engine ? $main_engine : sanitize_text_field( $orig_removed ? $orig_engine : $sizes_engine );
			// $existing was read before processing; 'removed_at' covers records made before the counted flag existed.
			$counted = ! empty( $existing['removed_at'] ) || get_post_meta( $attachment_id, EXIFIFY_COUNTED_KEY, true );
			if ( 'removed' === $main ) {
				$this->mark_as_stripped( $attachment_id, $engine_used, $auto );
			} else {
				// Main file was already clean; only the original or a generated size needed work.
				$this->mark_as_clean( $attachment_id, current_time( 'Y-m-d H:i:s' ), $engine_used, $auto, true );
			}
			if ( ! $counted ) {
				update_option( 'exifify_count', absint( get_option( 'exifify_count', 0 ) ) + 1 );
				if ( $auto ) {
					update_option( 'exifify_auto_count', absint( get_option( 'exifify_auto_count', 0 ) ) + 1 );
				}
				update_post_meta( $attachment_id, EXIFIFY_COUNTED_KEY, 1 );
			}
			return 'removed';
		}

		if ( ! $is_upload && ! empty( $existing['stripped_related'] ) ) {
			$this->mark_as_clean(
				$attachment_id,
				isset( $existing['removed_at'] ) ? $existing['removed_at'] : null,
				isset( $existing['engine'] ) ? $existing['engine'] : '',
				! empty( $existing['auto_removed'] )
			);
		}

		return 'skipped';
	}

	/**
	 * Open file safely.
	 *
	 * @param string $file File path.
	 * @param string $mode fopen mode.
	 * @return resource|false
	 */
	private function safe_fopen( $file, $mode ) {
		$is_write_mode = false !== strpos( $mode, 'w' ) || false !== strpos( $mode, 'a' ) || false !== strpos( $mode, 'x' ) || false !== strpos( $mode, 'c' );

		if ( $is_write_mode ) {
			$directory = dirname( $file );
			if ( ! is_dir( $directory ) || ! wp_is_writable( $directory ) || ( file_exists( $file ) && ! wp_is_writable( $file ) ) ) {
				return false;
			}
		}

		return fopen( $file, $mode ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
	}

	/**
	 * Uninstall callback. Removes all plugin data from the database.
	 */
	public static function uninstall() {
		delete_option( 'exifify_options' );
		delete_option( 'exifify_count' );
		delete_option( 'exifify_auto_count' );
		delete_option( 'exifify_auto_failed_count' );
		delete_post_meta_by_key( EXIFIFY_META_KEY );
		delete_post_meta_by_key( EXIFIFY_COUNTED_KEY );
		delete_post_meta_by_key( EXIFIFY_FAIL_COUNTED_KEY );
	}

	/**
	 * AJAX handler: process a batch of attachments for bulk metadata stripping.
	 */
	public function ajax_bulk_process() {
		check_ajax_referer( 'exifify_bulk', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Permission denied.', 'exifify' ) ) );
			return;
		}
		$offset      = isset( $_POST['offset'] ) ? absint( $_POST['offset'] ) : 0;
		$limit       = 10;
		$attachments = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_mime_type' => self::$supported_types,
				'posts_per_page' => $limit,
				'offset'         => $offset,
				'fields'         => 'ids',
			)
		);
		$removed     = 0;
		$skipped     = 0;
		$failed      = 0;
		foreach ( $attachments as $id ) {
			$id     = absint( $id );
			$result = $this->process_attachment( $id, false, false );
			if ( 'removed' === $result ) {
				++$removed;
			} elseif ( 'failed' === $result ) {
				++$failed;
			} else {
				++$skipped;
			}
		}
		wp_send_json_success(
			array(
				'removed'     => $removed,
				'skipped'     => $skipped,
				'failed'      => $failed,
				'offset'      => $offset + $limit,
				'finished'    => count( $attachments ) < $limit,
				'total_count' => absint( get_option( 'exifify_count', 0 ) ),
			)
		);
	}

	/**
	 * AJAX handler: toggle one of the on/off settings.
	 */
	public function ajax_toggle_option() {
		check_ajax_referer( 'exifify_toggle', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Permission denied.', 'exifify' ) ) );
			return;
		}
		$allowed = array( 'auto_remove' );
		$option  = isset( $_POST['option'] ) ? sanitize_key( wp_unslash( $_POST['option'] ) ) : '';
		if ( ! in_array( $option, $allowed, true ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Error', 'exifify' ) ) );
			return;
		}
		$value = isset( $_POST['value'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['value'] ) );
		$opts  = get_option( 'exifify_options', array() );
		$opts  = is_array( $opts ) ? $opts : array();

		unset( $opts['strip_c2pa'] );
		$opts[ $option ] = $value;
		update_option( 'exifify_options', $opts );
		$this->opts_cache = null;
		wp_send_json_success(
			array(
				'option' => $option,
				'value'  => $value,
			)
		);
	}

	/**
	 * Register the EXIFify page under Tools in the admin menu.
	 */
	public function add_admin_menu() {
		add_management_page(
			__( 'EXIFify', 'exifify' ),
			__( 'EXIFify', 'exifify' ),
			'manage_options',
			'exifify',
			array( $this, 'render_tools_page' )
		);
	}

	/**
	 * Register plugin settings with the WordPress Settings API.
	 */
	public function register_settings() {
		register_setting( 'exifify_group', 'exifify_options', array( 'sanitize_callback' => array( $this, 'sanitize_options' ) ) );
	}

	/**
	 * Sanitize plugin options before saving.
	 *
	 * @param mixed $in Raw input array.
	 * @return array Sanitized options.
	 */
	public function sanitize_options( $in ) {
		if ( ! is_array( $in ) ) {
			$in = array();
		}
		// Keys missing from the input keep their current value (or the default) instead of being reset to false.
		$current = get_option( 'exifify_options', array() );
		$current = wp_parse_args(
			is_array( $current ) ? $current : array(),
			array(
				'auto_remove' => true,
			)
		);
		return array(
			'auto_remove' => array_key_exists( 'auto_remove', $in ) ? ! empty( $in['auto_remove'] ) : (bool) $current['auto_remove'],
		);
	}

	/**
	 * Enqueue admin CSS and JS on relevant admin pages.
	 *
	 * @param string $hook Current admin page hook suffix.
	 */
	public function enqueue_admin_scripts( $hook ) {
		if ( 'upload.php' === $hook || 'tools_page_exifify' === $hook ) {
			wp_enqueue_style( 'exifify-admin', EXIFIFY_URL . 'assets/admin.css', array(), EXIFIFY_VERSION );
		}
		if ( 'tools_page_exifify' !== $hook ) {
			return;
		}
		wp_enqueue_script( 'exifify-admin', EXIFIFY_URL . 'assets/admin.js', array( 'jquery' ), EXIFIFY_VERSION, true );

		wp_localize_script(
			'exifify-admin',
			'exifify',
			array(
				'nonce'       => wp_create_nonce( 'exifify_bulk' ),
				'toggleNonce' => wp_create_nonce( 'exifify_toggle' ),
				'ajaxUrl'     => esc_url( admin_url( 'admin-ajax.php' ) ),
				'i18n'        => $this->get_i18n(),
			)
		);
	}

	/**
	 * Add a "Tools" link to the plugin action links on the Plugins page.
	 *
	 * @param array $links Existing action links.
	 * @return array
	 */
	public function plugin_action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'tools.php?page=exifify' ) ) . '">' . esc_html__( 'Tools', 'exifify' ) . '</a>' );
		return $links;
	}

	/**
	 * Render the EXIFify Tools admin page.
	 */
	public function render_tools_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$opts            = get_option( 'exifify_options', array() );
		$count           = absint( get_option( 'exifify_count', 0 ) );
		$auto_count      = absint( get_option( 'exifify_auto_count', 0 ) );
		$auto_fail_count = absint( get_option( 'exifify_auto_failed_count', 0 ) );
		$i18n            = $this->get_i18n();
		$auto_on         = isset( $opts['auto_remove'] ) ? $opts['auto_remove'] : true;
		?>
		<div class="wrap" id="exifify-wrap">
			<h1><?php echo esc_html( $i18n['sectionTitle'] ); ?></h1>

			<details class="exif-setting-box">
				<summary style="cursor:pointer;font-weight:600;color:#5b9bd5;"><?php echo esc_html( $i18n['howTitle'] ); ?></summary>
				<p><?php echo esc_html( $i18n['howIntro'] ); ?></p>
				<h3><?php echo esc_html( $i18n['howRemoved'] ); ?></h3>
				<ul style="list-style:disc;padding-left:1.5em;">
					<li><?php echo esc_html( $i18n['howRemoved1'] ); ?></li>
					<li><?php echo esc_html( $i18n['howRemoved2'] ); ?></li>
					<li><?php echo esc_html( $i18n['howRemoved3'] ); ?></li>
					<li><?php echo esc_html( $i18n['howRemoved4'] ); ?></li>
				</ul>
				<h3><?php echo esc_html( $i18n['howKept'] ); ?></h3>
				<ul style="list-style:disc;padding-left:1.5em;">
					<li><?php echo esc_html( $i18n['howKept1'] ); ?></li>
					<li><?php echo esc_html( $i18n['howKept2'] ); ?></li>
				</ul>
				<h3><?php echo esc_html( $i18n['howStatus'] ); ?></h3>
				<ul style="list-style:disc;padding-left:1.5em;">
					<li><strong><?php echo esc_html( $i18n['cardStripped'] ); ?></strong> — <?php echo esc_html( $i18n['howStripped'] ); ?></li>
					<li><strong><?php echo esc_html( $i18n['cardClean'] ); ?></strong> — <?php echo esc_html( $i18n['howClean'] ); ?></li>
					<li><strong><?php echo esc_html( $i18n['cardFailed'] ); ?></strong> — <?php echo esc_html( $i18n['howFailed'] ); ?></li>
				</ul>
				<h3><?php echo esc_html( $i18n['howNote'] ); ?></h3>
				<ul style="list-style:disc;padding-left:1.5em;">
					<li><?php echo esc_html( $i18n['howNote1'] ); ?></li>
					<li><?php echo esc_html( $i18n['howNote2'] ); ?></li>
					<li><?php echo esc_html( $i18n['howNote3'] ); ?></li>
					<li><?php echo esc_html( $i18n['howNote4'] ); ?></li>
				</ul>
			</details>
			<hr>
			<h2>
				<button id="exifify-bulk-start" class="button button-primary" style="vertical-align:middle;">
					<?php echo esc_html( $i18n['btnScan'] ); ?>
				</button>
			</h2>
			<p>
				<?php
				printf(
					wp_kses(
						/* translators: %s: Media Library link */
						__( 'After scanning, check the Metadata column in the %s.', 'exifify' ),
						array( 'a' => array( 'href' => array() ) )
					),
					'<a href="' . esc_url( admin_url( 'upload.php' ) ) . '">' . esc_html__( 'Media Library', 'exifify' ) . '</a>'
				);
				?>
			</p>

			<div id="exifify-bulk-progress" style="margin-top:16px;">
				<div class="exif-progress-bar-wrap">
					<div class="exif-progress-bar" id="exifify-bar"></div>
				</div>
				<p id="exifify-bulk-label" style="margin-top:8px;color:#555;"></p>
				<div class="exif-bulk-summary">
					<div class="bulk-summary-card bulk-removed">
						<span class="bsc-num" id="bye-bsc-removed">0</span>
						<span class="bsc-label"><?php echo esc_html( $i18n['cardStripped'] ); ?></span>
					</div>
					<div class="bulk-summary-card bulk-skipped">
						<span class="bsc-num" id="bye-bsc-skipped">0</span>
						<span class="bsc-label"><?php echo esc_html( $i18n['cardClean'] ); ?></span>
					</div>
					<div class="bulk-summary-card bulk-failed">
						<span class="bsc-num" id="bye-bsc-failed">0</span>
						<span class="bsc-label"><?php echo esc_html( $i18n['cardFailed'] ); ?></span>
					</div>
				</div>
			</div>

			<hr>
			<form method="post" action="options.php">
				<?php settings_fields( 'exifify_group' ); ?>

				<h2 style="display:flex;align-items:center;gap:14px;flex-wrap:wrap;">
					<label for="exifify-toggle" style="display:flex;align-items:center;gap:10px;cursor:pointer;margin:0;">
						<span class="exif-toggle" style="flex-shrink:0;">
							<input type="hidden" name="exifify_options[auto_remove]" value="0">
							<input type="checkbox" name="exifify_options[auto_remove]" value="1"
									id="exifify-toggle" <?php checked( $auto_on ); ?>>
							<span class="exif-toggle-slider"></span>
						</span>
						<span id="exifify-toggle-label" style="font-size:1em;font-weight:600;">
							<?php echo esc_html( $auto_on ? $i18n['toggleOn'] : $i18n['toggleOff'] ); ?>
						</span>
					</label>
				</h2>
				<p id="exifify-toggle-notice" class="exif-toggle-notice" style="display:none;margin-top:0;"></p>

				<div class="exif-bulk-summary" style="margin-top:12px;">
					<div class="bulk-summary-card bulk-removed">
						<span class="bsc-num"><?php echo esc_html( number_format( $auto_count ) ); ?></span>
						<span class="bsc-label"><?php echo esc_html( $i18n['cardAutoStripped'] ); ?></span>
					</div>
					<div class="bulk-summary-card bulk-failed">
						<span class="bsc-num"><?php echo esc_html( number_format( $auto_fail_count ) ); ?></span>
						<span class="bsc-label"><?php echo esc_html( $i18n['cardAutoFailed'] ); ?></span>
					</div>
				</div>
			</form>

			<hr>
			<div class="exif-stats">
				<div class="stat-card primary">
					<span class="stat-num" id="exifify-total-count"><?php echo esc_html( number_format( $count ) ); ?></span>
					<span class="stat-label"><?php echo esc_html( $i18n['sectionTotal'] ); ?></span>
				</div>
			</div>
		</div>

		<div id="exifify-confirm-overlay" style="display:none;">
			<div id="exifify-confirm-box">
				<p id="exifify-confirm-msg"><?php echo esc_html( $i18n['confirmMsg'] ); ?></p>
				<div class="exif-confirm-buttons">
					<button id="exifify-confirm-ok" class="button button-primary"><?php echo esc_html( $i18n['btnRun'] ); ?></button>
					<button id="exifify-confirm-cancel" class="button"><?php echo esc_html( $i18n['btnCancel'] ); ?></button>
				</div>
			</div>
		</div>
		<?php
	}
}

// ================================================================
// Bootstrap
// ================================================================

add_action(
	'plugins_loaded',
	function () {
		new EXIFify();
	}
);

register_activation_hook(
	__FILE__,
	function () {
		if ( ! get_option( 'exifify_options' ) ) {
			add_option(
				'exifify_options',
				array(
					'auto_remove' => true,
				)
			);
		}
	}
);

register_uninstall_hook( __FILE__, array( 'EXIFify', 'uninstall' ) );
