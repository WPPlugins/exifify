<?php
/**
 * Plugin Name: EXIFify
 * Description: One-click EXIF metadata stripping for your media library.
 * Version: 1.1.0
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

define( 'EXIFIFY_VERSION', '1.1.1' );
define( 'EXIFIFY_DIR', plugin_dir_path( __FILE__ ) );
define( 'EXIFIFY_URL', plugin_dir_url( __FILE__ ) );
define( 'EXIFIFY_META_KEY', '_exifify_removed' );

/**
 * Main EXIFify plugin class.
 *
 * Handles EXIF detection, removal, media library integration, admin UI, and AJAX processing.
 */
class EXIFify {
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
			'sectionTitle'     => __( 'EXIFify (Strip EXIF Metadata)', 'exifify' ),
			'sectionTotal'     => __( 'Total stripping operations', 'exifify' ),
			// Button / dialog.
			'btnScan'          => __( 'Scan & Strip', 'exifify' ),
			'btnRun'           => __( 'Run', 'exifify' ),
			'btnCancel'        => __( 'Cancel', 'exifify' ),
			'confirmMsg'       => __( 'Scan all images in the media library and strip EXIF. Are you sure?', 'exifify' ),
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
			'colHeader'        => __( 'EXIFify', 'exifify' ),
			// Toggle.
			'toggleOn'         => __( 'Auto-strip on upload', 'exifify' ),
			'toggleOff'        => __( 'Do not auto-strip', 'exifify' ),
			'toggleSaving'     => __( 'Saving…', 'exifify' ),
			'toggleSaved'      => __( 'Saved. Takes effect on next upload.', 'exifify' ),
			'toggleSaveFailed' => __( 'Save failed.', 'exifify' ),
			'iptcOn'           => __( 'Also strip IPTC / XMP', 'exifify' ),
			'iptcOff'          => __( 'Keep IPTC / XMP', 'exifify' ),
			'iptcSaved'        => __( 'Saved. Applies to new uploads. Run Scan & Strip to apply it to existing images.', 'exifify' ),
			'iptcSavedOff'     => __( 'Saved. IPTC and XMP will be kept from now on.', 'exifify' ),
			'descIptc'         => __( 'IPTC (caption, creator, copyright) and XMP (editing history, copies of camera and location data) are kept by default. Turn this on to remove them as well. Copyright information stored in these fields will also be removed.', 'exifify' ),
			// Description.
			'descScan'         => __( 'Scans all images in the media library, strips EXIF from unprocessed images, marking them as Stripped, and marks images without EXIF as Clean.', 'exifify' ),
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
	 * Hook: strip EXIF after WordPress generates attachment metadata on upload.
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
	 * Whether IPTC / XMP removal is enabled (default: off).
	 *
	 * @return bool
	 */
	private function strip_iptc_xmp_enabled() {
		return (bool) $this->get_option( 'strip_iptc_xmp', false );
	}

	/**
	 * Check whether a file contains metadata that would be removed.
	 *
	 * EXIF is always checked. IPTC / XMP are checked only when that option is on.
	 *
	 * @param string $file Full path to the image file.
	 * @param string $mime MIME type of the file.
	 * @return bool
	 */
	private function has_metadata( $file, $mime ) {
		if ( ! file_exists( $file ) ) {
			return false;
		}
		$ix = $this->strip_iptc_xmp_enabled();
		switch ( $mime ) {
			case 'image/jpeg':
			case 'image/jpg':
				return $this->jpeg_has_metadata( $file, $ix );
			case 'image/png':
				return $this->png_has_metadata( $file, $ix );
			case 'image/webp':
				return $this->webp_has_metadata( $file, $ix );
			default:
				return false;
		}
	}

	/**
	 * Strip metadata with the native binary parsers (no re-encoding).
	 *
	 * @param string $file Full path to the image file.
	 * @param string $mime MIME type.
	 * @return string One of the STRIP_* constants.
	 */
	private function strip_with_native( $file, $mime ) {
		switch ( $mime ) {
			case 'image/jpeg':
			case 'image/jpg':
				return $this->jpeg_strip_metadata( $file );
			case 'image/png':
				return $this->png_strip_metadata( $file );
			case 'image/webp':
				return $this->webp_strip_metadata( $file );
			default:
				return self::STRIP_FAILED;
		}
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
	 * JPEG: read the next marker, skipping fill bytes.
	 *
	 * Direct PHP binary file I/O is intentional throughout the native parsers - WP_Filesystem does not support low-level binary stream operations.
	 *
	 * @param resource $fp File pointer.
	 * @return string|false One-byte marker code, or false at EOF.
	 */
	private function jpeg_read_marker( $fp ) {
		while ( ! feof( $fp ) ) {
			$byte = $this->read_bytes( $fp, 1 );
			if ( false === $byte ) {
				return false;
			}
			if ( "\xFF" !== $byte ) {
				continue;
			}
			do {
				$marker = $this->read_bytes( $fp, 1 );
				if ( false === $marker ) {
					return false;
				}
			} while ( "\xFF" === $marker );
			if ( "\x00" === $marker ) {
				continue;
			}
			return $marker;
		}
		return false;
	}

	/**
	 * JPEG: whether a marker is followed by a length field.
	 *
	 * @param string $marker One-byte marker code.
	 * @return bool
	 */
	private function jpeg_marker_has_length( $marker ) {
		$code = ord( $marker );
		return ! ( 0x01 === $code || ( $code >= 0xD0 && $code <= 0xD9 ) );
	}

	/**
	 * JPEG: whether a header segment is one that should be removed.
	 *
	 * @param string $marker   One-byte marker code.
	 * @param string $data     Start of the segment payload (at least the first 48 bytes).
	 * @param int    $data_len Full payload length.
	 * @param bool   $ix       Whether IPTC / XMP removal is enabled.
	 * @return bool
	 */
	private function jpeg_segment_is_target( $marker, $data, $data_len, $ix ) {
		if ( "\xE1" === $marker ) {
			if ( 0 === strpos( $data, "Exif\x00\x00" ) ) {
				// A block that only carries Orientation is what this plugin writes itself.
				return ! $this->is_orientation_only_exif( $data, $data_len );
			}
			if ( $ix && ( 0 === strpos( $data, "http://ns.adobe.com/xap/1.0/\x00" ) || 0 === strpos( $data, "http://ns.adobe.com/xmp/extension/\x00" ) ) ) {
				return true;
			}
			return false;
		}
		return $ix && "\xED" === $marker && 0 === strpos( $data, "Photoshop 3.0\x00" );
	}

	/**
	 * Whether an Exif payload is the minimal Orientation-only block written by this plugin.
	 *
	 * @param string $data     Exif payload (starting with "Exif\0\0").
	 * @param int    $data_len Full payload length.
	 * @return bool
	 */
	private function is_orientation_only_exif( $data, $data_len ) {
		if ( 32 !== $data_len || 32 !== strlen( $data ) ) {
			return false;
		}
		if ( 0 !== strpos( $data, "Exif\x00\x00MM\x00\x2A\x00\x00\x00\x08\x00\x01\x01\x12\x00\x03\x00\x00\x00\x01\x00" ) ) {
			return false;
		}
		$orientation = ord( $data[25] );
		return $orientation >= 2 && $orientation <= 8 && "\x00\x00\x00\x00\x00\x00" === substr( $data, 26, 6 );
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

	/**
	 * JPEG: scan the header segments for removable metadata.
	 *
	 * @param string $file Full path to the image file.
	 * @param bool   $ix   Whether IPTC / XMP removal is enabled.
	 * @return bool
	 */
	private function jpeg_has_metadata( $file, $ix ) {
		$fp = $this->safe_fopen( $file, 'rb' );
		if ( ! $fp ) {
			return false;
		}
		$soi = $this->read_bytes( $fp, 2 );
		if ( false === $soi || "\xFF\xD8" !== $soi ) {
			fclose( $fp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			return false;
		}
		$found = false;
		while ( true ) {
			$marker = $this->jpeg_read_marker( $fp );
			if ( false === $marker || "\xDA" === $marker || "\xD9" === $marker ) {
				break;
			}
			if ( ! $this->jpeg_marker_has_length( $marker ) ) {
				continue;
			}
			$len_bytes = $this->read_bytes( $fp, 2 );
			if ( false === $len_bytes ) {
				break;
			}
			$data_len = unpack( 'n', $len_bytes )[1] - 2;
			if ( $data_len < 0 ) {
				break;
			}
			$peek_len = min( $data_len, 48 );
			$peek     = $peek_len > 0 ? fread( $fp, $peek_len ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			if ( $this->jpeg_segment_is_target( $marker, $peek, $data_len, $ix ) ) {
				$found = true;
				break;
			}
			if ( $data_len > $peek_len ) {
				fseek( $fp, $data_len - $peek_len, SEEK_CUR );
			}
		}
		fclose( $fp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		return $found;
	}

	/**
	 * JPEG: rewrite header segments without re-encoding.
	 *
	 * Removes EXIF (APP1) and, when enabled, IPTC (APP13) and XMP (APP1).
	 * The Orientation tag is kept in a minimal Exif block so the image still displays upright.
	 *
	 * @param string $file Full path to the image file.
	 * @return string One of the STRIP_* constants.
	 */
	private function jpeg_strip_metadata( $file ) {
		$ix = $this->strip_iptc_xmp_enabled();
		if ( ! $this->jpeg_has_metadata( $file, $ix ) ) {
			return self::STRIP_NONE;
		}
		$in = $this->safe_fopen( $file, 'rb' );
		if ( ! $in ) {
			return self::STRIP_FAILED;
		}
		$tmp = $file . '.exifify_tmp';
		$out = $this->safe_fopen( $tmp, 'wb' );
		if ( ! $out ) {
			fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			return self::STRIP_FAILED;
		}
		$ok  = false;
		$soi = $this->read_bytes( $in, 2 );
		if ( false !== $soi && "\xFF\xD8" === $soi ) {
			fwrite( $out, "\xFF\xD8" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			while ( true ) {
				$marker = $this->jpeg_read_marker( $in );
				if ( false === $marker ) {
					break;
				}
				if ( "\xDA" === $marker ) {
					fwrite( $out, "\xFF\xDA" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
					$ok = false !== stream_copy_to_stream( $in, $out );
					break;
				}
				if ( ! $this->jpeg_marker_has_length( $marker ) ) {
					fwrite( $out, "\xFF" . $marker ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
					if ( "\xD9" === $marker ) {
						$ok = true;
						break;
					}
					continue;
				}
				$len_bytes = $this->read_bytes( $in, 2 );
				if ( false === $len_bytes ) {
					break;
				}
				$data_len = unpack( 'n', $len_bytes )[1] - 2;
				if ( $data_len < 0 ) {
					break;
				}
				$data = $data_len > 0 ? fread( $in, $data_len ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
				if ( strlen( $data ) !== $data_len ) {
					break;
				}
				if ( $this->jpeg_segment_is_target( $marker, $data, $data_len, $ix ) ) {
					if ( "\xE1" === $marker && 0 === strpos( $data, "Exif\x00\x00" ) ) {
						$orientation = $this->exif_orientation( $data );
						if ( $orientation >= 2 ) {
							fwrite( $out, $this->orientation_exif_segment( $orientation ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
						}
					}
					continue;
				}
				fwrite( $out, "\xFF" . $marker . $len_bytes . $data ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			}
		}
		fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		if ( ! $ok ) {
			wp_delete_file( $tmp );
			return self::STRIP_FAILED;
		}
		return $this->replace_file( $tmp, $file ) ? self::STRIP_DONE : self::STRIP_FAILED;
	}

	// ================================================================
	// PNG
	// ================================================================

	/**
	 * PNG: whether a chunk is one that should be removed.
	 *
	 * @param string $type Four-character chunk type.
	 * @param string $peek Start of the chunk data (keyword for text chunks).
	 * @param bool   $ix   Whether IPTC / XMP removal is enabled.
	 * @return bool
	 */
	private function png_chunk_is_target( $type, $peek, $ix ) {
		if ( 'eXIf' === $type ) {
			return true;
		}
		if ( ! in_array( $type, array( 'tEXt', 'zTXt', 'iTXt' ), true ) ) {
			return false;
		}
		$keywords = array( 'Raw profile type exif' );
		if ( $ix ) {
			$keywords = array_merge( $keywords, array( 'Raw profile type iptc', 'Raw profile type xmp', 'Raw profile type APP1', 'XML:com.adobe.xmp' ) );
		}
		foreach ( $keywords as $keyword ) {
			if ( 0 === strpos( $peek, $keyword . "\x00" ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * PNG: scan chunks for removable metadata.
	 *
	 * @param string $file Full path to the image file.
	 * @param bool   $ix   Whether IPTC / XMP removal is enabled.
	 * @return bool
	 */
	private function png_has_metadata( $file, $ix ) {
		$fp = $this->safe_fopen( $file, 'rb' );
		if ( ! $fp ) {
			return false;
		}
		$sig = $this->read_bytes( $fp, 8 );
		if ( false === $sig || "\x89PNG\r\n\x1a\n" !== $sig ) {
			fclose( $fp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			return false;
		}
		$found = false;
		while ( ! feof( $fp ) ) {
			$len_bytes = $this->read_bytes( $fp, 4 );
			if ( false === $len_bytes ) {
				break;
			}
			$chunk_len  = unpack( 'N', $len_bytes )[1];
			$chunk_type = $this->read_bytes( $fp, 4 );
			if ( false === $chunk_type ) {
				break;
			}
			$peek_len = in_array( $chunk_type, array( 'tEXt', 'zTXt', 'iTXt' ), true ) ? min( $chunk_len, 40 ) : 0;
			$peek     = $peek_len > 0 ? fread( $fp, $peek_len ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			if ( $this->png_chunk_is_target( $chunk_type, $peek, $ix ) ) {
				$found = true;
				break;
			}
			if ( 'IEND' === $chunk_type ) {
				break;
			}
			fseek( $fp, ( $chunk_len - $peek_len ) + 4, SEEK_CUR );
		}
		fclose( $fp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		return $found;
	}

	/**
	 * PNG: rewrite chunks without re-encoding.
	 *
	 * @param string $file Full path to the image file.
	 * @return string One of the STRIP_* constants.
	 */
	private function png_strip_metadata( $file ) {
		$ix = $this->strip_iptc_xmp_enabled();
		if ( ! $this->png_has_metadata( $file, $ix ) ) {
			return self::STRIP_NONE;
		}
		$in = $this->safe_fopen( $file, 'rb' );
		if ( ! $in ) {
			return self::STRIP_FAILED;
		}
		$tmp = $file . '.exifify_tmp';
		$out = $this->safe_fopen( $tmp, 'wb' );
		if ( ! $out ) {
			fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			return self::STRIP_FAILED;
		}
		$ok  = false;
		$sig = $this->read_bytes( $in, 8 );
		if ( false !== $sig && "\x89PNG\r\n\x1a\n" === $sig ) {
			fwrite( $out, $sig ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			while ( true ) {
				$len_bytes = $this->read_bytes( $in, 4 );
				if ( false === $len_bytes ) {
					break;
				}
				$chunk_len  = unpack( 'N', $len_bytes )[1];
				$chunk_type = $this->read_bytes( $in, 4 );
				if ( false === $chunk_type ) {
					break;
				}
				$peek_len = in_array( $chunk_type, array( 'tEXt', 'zTXt', 'iTXt' ), true ) ? min( $chunk_len, 40 ) : 0;
				$peek     = $peek_len > 0 ? fread( $in, $peek_len ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
				if ( strlen( $peek ) !== $peek_len ) {
					break;
				}
				$rest = ( $chunk_len - $peek_len ) + 4; // Remaining data plus CRC.
				if ( $this->png_chunk_is_target( $chunk_type, $peek, $ix ) ) {
					fseek( $in, $rest, SEEK_CUR );
					continue;
				}
				fwrite( $out, $len_bytes . $chunk_type . $peek ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
				if ( stream_copy_to_stream( $in, $out, $rest ) !== $rest ) {
					break;
				}
				if ( 'IEND' === $chunk_type ) {
					$ok = true;
					break;
				}
			}
		}
		fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		if ( ! $ok ) {
			wp_delete_file( $tmp );
			return self::STRIP_FAILED;
		}
		return $this->replace_file( $tmp, $file ) ? self::STRIP_DONE : self::STRIP_FAILED;
	}

	// ================================================================
	// WebP
	// ================================================================

	/**
	 * WebP: list the RIFF chunks (type, size, data offset) without reading their data.
	 *
	 * @param string $file Full path to the image file.
	 * @return array|false List of array( type, size, offset ), or false if not a valid WebP.
	 */
	private function webp_scan( $file ) {
		$fp = $this->safe_fopen( $file, 'rb' );
		if ( ! $fp ) {
			return false;
		}
		$filesize = filesize( $file );
		$head     = $this->read_bytes( $fp, 12 );
		if ( false === $head || 'RIFF' !== substr( $head, 0, 4 ) || 'WEBP' !== substr( $head, 8, 4 ) ) {
			fclose( $fp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			return false;
		}
		$chunks = array();
		$pos    = 12;
		while ( $pos + 8 <= $filesize ) {
			fseek( $fp, $pos );
			$hdr = $this->read_bytes( $fp, 8 );
			if ( false === $hdr ) {
				break;
			}
			$size = unpack( 'V', substr( $hdr, 4, 4 ) )[1];
			if ( $pos + 8 + $size > $filesize ) {
				fclose( $fp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				return false; // Truncated / malformed.
			}
			$chunks[] = array( substr( $hdr, 0, 4 ), $size, $pos + 8 );
			$pos     += 8 + $size + ( $size % 2 );
		}
		fclose( $fp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		return $chunks;
	}

	/**
	 * WebP: scan for removable metadata chunks.
	 *
	 * @param string $file Full path to the image file.
	 * @param bool   $ix   Whether IPTC / XMP removal is enabled.
	 * @return bool
	 */
	private function webp_has_metadata( $file, $ix ) {
		$chunks = $this->webp_scan( $file );
		if ( false === $chunks ) {
			return false;
		}
		foreach ( $chunks as $chunk ) {
			if ( 'EXIF' === $chunk[0] || ( $ix && 'XMP ' === $chunk[0] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * WebP: rewrite RIFF chunks, recalculate the container size and fix the VP8X feature flags.
	 *
	 * @param string $file Full path to the image file.
	 * @return string One of the STRIP_* constants.
	 */
	private function webp_strip_metadata( $file ) {
		$ix     = $this->strip_iptc_xmp_enabled();
		$chunks = $this->webp_scan( $file );
		if ( false === $chunks ) {
			return self::STRIP_FAILED;
		}
		$kept        = array();
		$drop_exif   = false;
		$drop_xmp    = false;
		$body_length = 0;
		foreach ( $chunks as $chunk ) {
			if ( 'EXIF' === $chunk[0] ) {
				$drop_exif = true;
				continue;
			}
			if ( $ix && 'XMP ' === $chunk[0] ) {
				$drop_xmp = true;
				continue;
			}
			$kept[]       = $chunk;
			$body_length += 8 + $chunk[1] + ( $chunk[1] % 2 );
		}
		if ( ! $drop_exif && ! $drop_xmp ) {
			return self::STRIP_NONE;
		}
		$in = $this->safe_fopen( $file, 'rb' );
		if ( ! $in ) {
			return self::STRIP_FAILED;
		}
		$tmp = $file . '.exifify_tmp';
		$out = $this->safe_fopen( $tmp, 'wb' );
		if ( ! $out ) {
			fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			return self::STRIP_FAILED;
		}
		$ok = true;
		fwrite( $out, 'RIFF' . pack( 'V', 4 + $body_length ) . 'WEBP' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		foreach ( $kept as $chunk ) {
			list( $type, $size, $offset ) = $chunk;
			fwrite( $out, $type . pack( 'V', $size ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			fseek( $in, $offset );
			if ( 'VP8X' === $type && $size >= 10 ) {
				$data = fread( $in, $size ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
				if ( strlen( $data ) !== $size ) {
					$ok = false;
					break;
				}
				$flags = ord( $data[0] );
				if ( $drop_exif ) {
					$flags &= ~0x08;
				}
				if ( $drop_xmp ) {
					$flags &= ~0x04;
				}
				$data[0] = chr( $flags );
				fwrite( $out, $data ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			} elseif ( $size > 0 && stream_copy_to_stream( $in, $out, $size ) !== $size ) {
				$ok = false;
				break;
			}
			if ( 1 === $size % 2 ) {
				fwrite( $out, "\x00" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			}
		}
		fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		if ( ! $ok ) {
			wp_delete_file( $tmp );
			return self::STRIP_FAILED;
		}
		return $this->replace_file( $tmp, $file ) ? self::STRIP_DONE : self::STRIP_FAILED;
	}

	/**
	 * Strip EXIF using exiftool as a fallback engine.
	 *
	 * @param string $file Full path to the image file.
	 * @return bool
	 */
	private function strip_with_exiftool( $file ) {
		$cmd  = sprintf( 'exiftool -all= -overwrite_original %s 2>&1', escapeshellarg( $file ) );
		$out  = array();
		$code = 0;
		exec( $cmd, $out, $code ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec
		return ( 0 === $code );
	}

	/**
	 * Strip EXIF by re-encoding via GD (last-resort fallback; causes quality loss).
	 *
	 * @param string $file Full path to the image file.
	 * @param string $mime MIME type.
	 * @return bool
	 */
	private function strip_with_gd( $file, $mime ) {
		$q = 90;
		if ( 'image/jpeg' === $mime || 'image/jpg' === $mime ) {
			$img = $this->create_image_safely(
				function () use ( $file ) {
					return imagecreatefromjpeg( $file );
				}
			);
			if ( false === $img ) {
				return false;
			}
			$ok = imagejpeg( $img, $file, $q );
			imagedestroy( $img );
			return (bool) $ok;
		}
		if ( 'image/png' === $mime ) {
			$img = $this->create_image_safely(
				function () use ( $file ) {
					return imagecreatefrompng( $file );
				}
			);
			if ( false === $img ) {
				return false;
			}
			imagesavealpha( $img, true );
			$ok = imagepng( $img, $file, 9 );
			imagedestroy( $img );
			return (bool) $ok;
		}
		if ( 'image/webp' === $mime && function_exists( 'imagecreatefromwebp' ) ) {
			$img = $this->create_image_safely(
				function () use ( $file ) {
					return imagecreatefromwebp( $file );
				}
			);
			if ( false === $img ) {
				return false;
			}
			$ok = imagewebp( $img, $file, $q );
			imagedestroy( $img );
			return (bool) $ok;
		}
		return false;
	}

	/**
	 * Strip EXIF using Imagick as a fallback engine.
	 *
	 * @param string $file Full path to the image file.
	 * @return bool
	 */
	private function strip_with_imagick( $file ) {
		if ( ! class_exists( 'Imagick' ) ) {
			return false;
		}
		try {
			$im = new Imagick( $file );
			$im->stripImage();
			$im->writeImage( $file );
			$im->destroy();
			return true;
		} catch ( Exception $e ) {
			return false;
		}
	}

	/**
	 * Add the EXIF status column to the media library list table.
	 *
	 * @param array $columns Existing columns.
	 * @return array
	 */
	public function add_media_column( $columns ) {
		$i18n                      = $this->get_i18n();
		$columns['exifify_status'] = '<span title="' . esc_attr( $i18n['colHeader'] ) . '">EXIF</span>';
		return $columns;
	}

	/**
	 * Render the EXIF status cell for a given attachment.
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
			echo '<span class="exifify-col-status">' . esc_html( $i18n['cardClean'] ) . '</span>';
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
	 * Register the EXIF status column as sortable.
	 *
	 * @param array $columns Sortable columns.
	 * @return array
	 */
	public function sortable_media_column( $columns ) {
		$columns['exifify_status'] = 'exifify_status';
		return $columns;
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
	 * Check whether exiftool is available on the server (result cached).
	 *
	 * @return bool
	 */
	private function exiftool_available() {
		static $cache = null;
		if ( null !== $cache ) {
			return $cache;
		}
		$out  = array();
		$code = 0;
		exec( 'exiftool -ver 2>&1', $out, $code ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec
		$cache = ( 0 === $code );
		return $cache;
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
	 * The native parser is tried first. If it reports that there is nothing to remove,
	 * no fallback runs, so files are never re-encoded needlessly.
	 *
	 * @param string $file File path.
	 * @param string $mime MIME type.
	 * @return string|false Engine name on success, STRIP_NONE if nothing needed removing, false on failure.
	 */
	private function attempt_strip( $file, $mime ) {
		$method = $this->get_option( 'method', 'auto' );

		// Native.
		if ( in_array( $method, array( 'auto', 'native' ), true ) ) {
			$result = $this->strip_with_native( $file, $mime );
			if ( self::STRIP_DONE === $result ) {
				return 'native';
			}
			if ( self::STRIP_NONE === $result ) {
				return self::STRIP_NONE;
			}
		}
		// exiftool.
		if ( in_array( $method, array( 'auto', 'exiftool' ), true ) && $this->exiftool_available() ) {
			if ( $this->strip_with_exiftool( $file ) ) {
				return 'exiftool';
			}
		}
		// Imagick.
		if ( in_array( $method, array( 'auto', 'imagick' ), true ) && extension_loaded( 'imagick' ) ) {
			if ( $this->strip_with_imagick( $file ) ) {
				return 'Imagick';
			}
		}
		// GD.
		if ( in_array( $method, array( 'auto', 'gd' ), true ) && extension_loaded( 'gd' ) ) {
			if ( $this->strip_with_gd( $file, $mime ) ) {
				return 'GD';
			}
		}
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
		if ( ! $this->has_metadata( $file, $mime ) ) {
			return self::STRIP_NONE;
		}
		if ( ! wp_is_writable( $file ) ) {
			return false;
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
	 * @param bool        $pre_cleaned   Whether already clean before processing.
	 */
	private function mark_as_clean( $attachment_id, $removed_at = null, $engine = '', $auto_removed = false, $pre_cleaned = false ) {
		$meta = array(
			'removed_at'   => $removed_at,
			'engine'       => $engine,
			'auto_removed' => (bool) $auto_removed,
			'no_exif'      => true,
			'ix'           => $this->strip_iptc_xmp_enabled(),
		);
		if ( $pre_cleaned ) {
			$meta['pre_cleaned'] = true;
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
				'ix'           => $this->strip_iptc_xmp_enabled(),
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
				'ix'         => $this->strip_iptc_xmp_enabled(),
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

		$ix_on    = $this->strip_iptc_xmp_enabled();
		$existing = get_post_meta( $attachment_id, EXIFIFY_META_KEY, true );
		$existing = is_array( $existing ) ? $existing : array();

		// 1. The unscaled original. WordPress strips most metadata while scaling, so the
		// "-scaled" main file can be clean while the original still carries everything.
		$orig_engine = $this->strip_original_image( $file, $metadata );

		// 2. The main file.
		$assessed    = ! empty( $existing['no_exif'] ) || ! empty( $existing['failed'] ) || ! empty( $existing['removed_at'] );
		$stale       = $assessed && $ix_on && empty( $existing['ix'] ); // Assessed before IPTC/XMP removal was turned on.
		$main        = 'skipped';
		$main_engine = '';
		$sizes_due   = false;

		// Always look at the file itself. The main file can be replaced after it was first
		// assessed (e.g. a rotated or scaled copy added during or after upload), so an earlier
		// "clean" or "removed" record must not stop metadata in the current file from being removed.
		$has_meta = $this->has_metadata( $file, $mime );

		if ( ! $has_meta && $assessed && ! $stale ) {
			if ( empty( $existing['no_exif'] ) && empty( $existing['failed'] ) ) {
				// Stripped earlier and now verified clean.
				$this->mark_as_clean(
					$attachment_id,
					$existing['removed_at'],
					isset( $existing['engine'] ) ? $existing['engine'] : '',
					! empty( $existing['auto_removed'] )
				);
			}
		} elseif ( ! $has_meta ) {
			$this->mark_as_clean(
				$attachment_id,
				isset( $existing['removed_at'] ) ? $existing['removed_at'] : null,
				isset( $existing['engine'] ) ? $existing['engine'] : '',
				! empty( $existing['auto_removed'] ),
				$is_upload && ! $assessed
			);
		} else {
			$sizes_due = true;
			$engine    = $this->attempt_strip( $file, $mime );
			if ( self::STRIP_NONE === $engine ) {
				$this->mark_as_clean( $attachment_id, null, '', false, $is_upload );
				$sizes_due = false;
			} elseif ( $engine ) {
				$main        = 'removed';
				$main_engine = $engine;
			} else {
				$main = 'failed';
			}
		}

		// 3. Generated sizes (only checked when the main file had metadata).
		if ( $sizes_due && ! empty( $metadata['sizes'] ) && is_array( $metadata['sizes'] ) ) {
			$dir = trailingslashit( dirname( $file ) );
			foreach ( $metadata['sizes'] as $size ) {
				$size_file = isset( $size['file'] ) ? wp_basename( $size['file'] ) : '';
				if ( ! $size_file ) {
					continue;
				}
				$size_mime = isset( $size['mime-type'] ) ? sanitize_mime_type( $size['mime-type'] ) : $mime;
				$this->strip_extra_file( $dir . $size_file, $size_mime );
			}
		}

		// 4. Result.
		$orig_failed  = false === $orig_engine;
		$orig_removed = ! $orig_failed && self::STRIP_NONE !== $orig_engine;

		if ( 'failed' === $main || $orig_failed ) {
			$this->mark_as_failed( $attachment_id );
			if ( $auto ) {
				update_option( 'exifify_auto_failed_count', absint( get_option( 'exifify_auto_failed_count', 0 ) ) + 1 );
			}
			return 'failed';
		}

		if ( 'removed' === $main || $orig_removed ) {
			$engine_used = $main_engine ? $main_engine : sanitize_text_field( $orig_engine );
			update_option( 'exifify_count', absint( get_option( 'exifify_count', 0 ) ) + 1 );
			if ( 'removed' === $main ) {
				$this->mark_as_stripped( $attachment_id, $engine_used, $auto );
			} else {
				// Main file was already clean; only the original needed work.
				$this->mark_as_clean( $attachment_id, current_time( 'Y-m-d H:i:s' ), $engine_used, $auto );
			}
			if ( $auto ) {
				update_option( 'exifify_auto_count', absint( get_option( 'exifify_auto_count', 0 ) ) + 1 );
			}
			return 'removed';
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
	 * Read exact number of bytes.
	 *
	 * @param resource $fp File pointer.
	 * @param int      $n  Number of bytes.
	 * @return string|false
	 */
	private function read_bytes( $fp, $n ) {
		$data = fread( $fp, $n ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
		if ( strlen( $data ) < $n ) {
			return false;
		}
		return $data;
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
	}

	/**
	 * Create an image resource without emitting warnings.
	 *
	 * @param callable $loader Image creation callback.
	 * @return resource|false
	 */
	private function create_image_safely( $loader ) {
		set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Suppress warnings from image processing functions.
			static function () {
				return true;
			}
		);
		try {
			return $loader();
		} finally {
			restore_error_handler();
		}
	}

	/**
	 * AJAX handler: process a batch of attachments for bulk EXIF stripping.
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
		$allowed = array( 'auto_remove', 'strip_iptc_xmp' );
		$option  = isset( $_POST['option'] ) ? sanitize_key( wp_unslash( $_POST['option'] ) ) : '';
		if ( ! in_array( $option, $allowed, true ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Error', 'exifify' ) ) );
			return;
		}
		$value = isset( $_POST['value'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['value'] ) );
		$opts  = get_option( 'exifify_options', array() );
		$opts  = is_array( $opts ) ? $opts : array();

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
				'auto_remove'    => true,
				'strip_iptc_xmp' => false,
			)
		);
		return array(
			'method'         => 'auto',
			'auto_remove'    => array_key_exists( 'auto_remove', $in ) ? ! empty( $in['auto_remove'] ) : (bool) $current['auto_remove'],
			'strip_iptc_xmp' => array_key_exists( 'strip_iptc_xmp', $in ) ? ! empty( $in['strip_iptc_xmp'] ) : (bool) $current['strip_iptc_xmp'],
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
		$iptc_on         = isset( $opts['strip_iptc_xmp'] ) ? (bool) $opts['strip_iptc_xmp'] : false;
		?>
		<div class="wrap" id="exifify-wrap">
			<h1><?php echo esc_html( $i18n['sectionTitle'] ); ?></h1>

			<div id="exifify-iptc-setting" class="exif-setting-box">
				<div class="exif-toggle-row">
					<label for="exifify-toggle-iptc">
						<span class="exif-toggle exif-toggle-small">
							<input type="checkbox" id="exifify-toggle-iptc" <?php checked( $iptc_on ); ?>>
							<span class="exif-toggle-slider"></span>
						</span>
						<span id="exifify-toggle-iptc-label">
							<?php echo esc_html( $iptc_on ? $i18n['iptcOn'] : $i18n['iptcOff'] ); ?>
						</span>
					</label>
				</div>
				<p class="description"><?php echo esc_html( $i18n['descIptc'] ); ?></p>
				<p id="exifify-toggle-iptc-notice" class="exif-toggle-notice" style="display:none;"></p>
			</div>

			<hr>
			<h2>
				<button id="exifify-bulk-start" class="button button-primary" style="vertical-align:middle;">
					<?php echo esc_html( $i18n['btnScan'] ); ?>
				</button>
			</h2>
			<p>
				<?php echo esc_html( $i18n['descScan'] ); ?>
				<?php
				printf(
					wp_kses(
						/* translators: %s: Media Library link */
						__( 'After scanning, check the EXIF column in the %s.', 'exifify' ),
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
				<input type="hidden" name="exifify_options[method]" value="auto">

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
					'method'         => 'auto',
					'auto_remove'    => true,
					'strip_iptc_xmp' => false,
				)
			);
		}
	}
);

register_uninstall_hook( __FILE__, array( 'EXIFify', 'uninstall' ) );
