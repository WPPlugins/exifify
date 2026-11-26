<?php
/**
 * Plugin Name: EXIFify
 * Description: One-click EXIF metadata stripping for your media library.
 * Version: 1.0.0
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

define( 'EXIFIFY_VERSION', '1.0.0' );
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
			add_filter( 'wp_generate_attachment_metadata', array( $this, 'after_generate_metadata' ), 10, 2 );
		}
		add_filter( 'manage_media_columns', array( $this, 'add_media_column' ) );
		add_action( 'manage_media_custom_column', array( $this, 'render_media_column' ), 10, 2 );
		add_filter( 'manage_upload_sortable_columns', array( $this, 'sortable_media_column' ) );
		add_action( 'wp_ajax_exifify_bulk', array( $this, 'ajax_bulk_process' ) );
		add_action( 'wp_ajax_exifify_toggle_auto', array( $this, 'ajax_toggle_auto_remove' ) );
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
			'sectionTotal'     => __( 'Total images stripped', 'exifify' ),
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
	 * Check whether a file contains EXIF metadata.
	 *
	 * @param string $file Full path to the image file.
	 * @param string $mime MIME type of the file.
	 * @return bool
	 */
	private function has_exif( $file, $mime ) {
		if ( ! file_exists( $file ) ) {
			return false;
		}
		switch ( $mime ) {
			case 'image/jpeg':
			case 'image/jpg':
				return $this->jpeg_has_exif( $file );
			case 'image/png':
				return $this->png_has_exif( $file );
			case 'image/webp':
				return $this->webp_has_exif( $file );
			default:
				return false;
		}
	}

	/**
	 * JPEG: scan APP1 segment for Exif header.
	 *
	 * Direct PHP binary file I/O is intentional here - WP_Filesystem does not support low-level binary stream operations required for EXIF parsing.
	 *
	 * @param string $file Full path to the image file.
	 * @return bool
	 */
	private function jpeg_has_exif( $file ) {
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
		while ( ! feof( $fp ) ) {
			$byte = $this->read_bytes( $fp, 1 );
			if ( false === $byte || "\xFF" !== $byte ) {
				continue;
			}
			$marker = $this->read_bytes( $fp, 1 );
			if ( false === $marker ) {
				break;
			}
			if ( "\xDA" === $marker ) {
				break;
			}
			$len_bytes = $this->read_bytes( $fp, 2 );
			if ( false === $len_bytes ) {
				break;
			}
			$data_len = unpack( 'n', $len_bytes )[1] - 2;
			if ( "\xE1" === $marker && $data_len >= 6 ) {
				$header = $this->read_bytes( $fp, 6 );
				if ( false !== $header && "Exif\x00\x00" === $header ) {
					$found = true;
					break;
				}
				if ( $data_len > 6 ) {
					fseek( $fp, $data_len - 6, SEEK_CUR );
				}
			} elseif ( $data_len > 0 ) {
				fseek( $fp, $data_len, SEEK_CUR );
			}
		}
		fclose( $fp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		return $found;
	}

	/**
	 * PNG: scan for EXIf chunk.
	 *
	 * Direct PHP binary file I/O is intentional - WP_Filesystem does not support low-level binary stream operations required for EXIF parsing.
	 *
	 * @param string $file Full path to the image file.
	 * @return bool
	 */
	private function png_has_exif( $file ) {
		$fp = $this->safe_fopen( $file, 'rb' );
		if ( ! $fp ) {
			return false;
		}
		$sig = $this->read_bytes( $fp, 8 );
		if ( false === $sig || "\x89PNG\r\n\x1a\n" !== $sig ) {
			fclose( $fp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			return false; }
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
			if ( 'eXIf' === $chunk_type ) {
				$found = true;
				break; }
			if ( ( 'tEXt' === $chunk_type || 'iTXt' === $chunk_type ) && $chunk_len > 0 ) {
				$read = min( $chunk_len, 512 );
				$data = fread( $fp, $read ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
				if ( false !== strpos( $data, 'Raw profile type exif' ) ) {
					$found = true;
					break; }
				if ( $chunk_len > $read ) {
					fseek( $fp, $chunk_len - $read, SEEK_CUR );
				}
			} else {
				fseek( $fp, $chunk_len, SEEK_CUR );
			}
			fseek( $fp, 4, SEEK_CUR );
			if ( 'IEND' === $chunk_type ) {
				break;
			}
		}
		fclose( $fp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		return $found;
	}

	/**
	 * WEBP: scan RIFF container for EXIF chunk.
	 *
	 * Direct PHP binary file I/O is intentional - WP_Filesystem does not support low-level binary stream operations required for EXIF parsing.
	 *
	 * @param string $file Full path to the image file.
	 * @return bool
	 */
	private function webp_has_exif( $file ) {
		$fp = $this->safe_fopen( $file, 'rb' );
		if ( ! $fp ) {
			return false;
		}
		$riff = $this->read_bytes( $fp, 4 );
		if ( false === $riff || 'RIFF' !== $riff ) {
			fclose( $fp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			return false;
		}
		fseek( $fp, 4, SEEK_CUR );
		$webp = $this->read_bytes( $fp, 4 );
		if ( false === $webp || 'WEBP' !== $webp ) {
			fclose( $fp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			return false;
		}
		$found = false;
		while ( ! feof( $fp ) ) {
			$chunk_type = $this->read_bytes( $fp, 4 );
			if ( false === $chunk_type ) {
				break;
			}
			$size_bytes = $this->read_bytes( $fp, 4 );
			if ( false === $size_bytes ) {
				break;
			}
			$chunk_size = unpack( 'V', $size_bytes )[1];
			if ( 'EXIF' === $chunk_type ) {
				$found = true;
				break;
			}
			fseek( $fp, $chunk_size + ( $chunk_size % 2 ), SEEK_CUR );
		}
		fclose( $fp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		return $found;
	}

	/**
	 * Strip EXIF from a file without updating any attachment meta.
	 *
	 * @param string $file Full path to the image file.
	 * @param string $mime MIME type.
	 * @return bool
	 */
	private function strip_exif_file_only( $file, $mime ) {
		if ( ! file_exists( $file ) || ! is_writable( $file ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable
			return false;
		}
		$engine = $this->attempt_strip( $file, $mime );
		return ( false !== $engine && ! empty( $engine ) );
	}

	/**
	 * Strip EXIF using the native binary parser (no re-encoding).
	 *
	 * @param string $file Full path to the image file.
	 * @param string $mime MIME type.
	 * @return bool
	 */
	private function strip_with_native( $file, $mime ) {
		switch ( $mime ) {
			case 'image/jpeg':
			case 'image/jpg':
				return $this->jpeg_strip_exif( $file );
			case 'image/png':
				return $this->png_strip_exif( $file );
			case 'image/webp':
				return $this->webp_strip_exif( $file );
			default:
				return false;
		}
	}

	/**
	 * JPEG: rewrite segments, no re-encoding.
	 *
	 * Direct PHP binary file I/O is intentional - WP_Filesystem does not support the binary stream operations required to rewrite image segments in-place.
	 *
	 * @param string $file Full path to the image file.
	 * @return bool
	 */
	private function jpeg_strip_exif( $file ) {
		$fp = $this->safe_fopen( $file, 'rb' );
		if ( ! $fp ) {
			return false;
		}
		$len_bytes = $this->read_bytes( $fp, 2 );
		if ( false === $len_bytes || "\xFF\xD8" !== $len_bytes ) {
			fclose( $fp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			return false; }
		$segments = array();
		$found    = false;
		while ( ! feof( $fp ) ) {
			$byte = $this->read_bytes( $fp, 1 );
			if ( false === $byte || "\xFF" !== $byte ) {
				continue;
			}
			$marker = $this->read_bytes( $fp, 1 );
			if ( false === $marker ) {
				break;
			}
			if ( "\xDA" === $marker ) {
				$segments[] = "\xFF\xDA" . stream_get_contents( $fp );
				break;
			}
			$len_bytes = $this->read_bytes( $fp, 2 );
			if ( false === $len_bytes ) {
				break;
			}
			$data_len = unpack( 'n', $len_bytes )[1] - 2;
			$data     = $data_len > 0 ? fread( $fp, $data_len ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			if ( "\xE1" === $marker && strlen( $data ) >= 6 && "Exif\x00\x00" === substr( $data, 0, 6 ) ) {
				$found = true;
				continue;
			}
			$segments[] = "\xFF" . $marker . $len_bytes . $data;
		}
		fclose( $fp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		if ( false === $found ) {
			return false;
		}
		$tmp = $file . '.exifify_tmp';
		$out = $this->safe_fopen( $tmp, 'wb' );
		if ( ! $out ) {
			return false;
		}
		fwrite( $out, "\xFF\xD8" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		foreach ( $segments as $seg ) {
			fwrite( $out, $seg ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		}
		if ( substr( end( $segments ), -2 ) !== "\xFF\xD9" ) {
			fwrite( $out, "\xFF\xD9" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		if ( ! rename( $tmp, $file ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
			if ( file_exists( $tmp ) ) {
				wp_delete_file( $tmp );
			}
			return false;
		}
		return true;
	}

	/**
	 * PNG: rewrite chunks, no re-encoding.
	 *
	 * Direct PHP binary file I/O is intentional - WP_Filesystem does not support the binary stream operations required to rewrite image chunks in-place.
	 *
	 * @param string $file Full path to the image file.
	 * @return bool
	 */
	private function png_strip_exif( $file ) {
		$fp = $this->safe_fopen( $file, 'rb' );
		if ( ! $fp ) {
			return false;
		}
		$sig = $this->read_bytes( $fp, 8 );
		if ( false === $sig || "\x89PNG\r\n\x1a\n" !== $sig ) {
			fclose( $fp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			return false;
		}
		$chunks = array();
		$found  = false;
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
			$data = $chunk_len > 0 ? fread( $fp, $chunk_len ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			$crc  = $this->read_bytes( $fp, 4 );
			if ( 'eXIf' === $chunk_type ) {
				$found = true;
				continue;
			}
			if ( ( 'tEXt' === $chunk_type || 'iTXt' === $chunk_type ) && false !== strpos( $data, 'Raw profile type exif' ) ) {
				$found = true;
				continue;
			}
			$chunks[] = $len_bytes . $chunk_type . $data . $crc;
			if ( 'IEND' === $chunk_type ) {
				break;
			}
		}
		fclose( $fp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		if ( false === $found ) {
			return false;
		}
		$tmp = $file . '.exifify_tmp';
		$out = $this->safe_fopen( $tmp, 'wb' );
		if ( ! $out ) {
			return false;
		}
		fwrite( $out, "\x89PNG\r\n\x1a\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		foreach ( $chunks as $chunk ) {
			fwrite( $out, $chunk ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		if ( ! rename( $tmp, $file ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
			if ( file_exists( $tmp ) ) {
				wp_delete_file( $tmp );
			}
			return false;
		}
		return true;
	}

	/**
	 * WEBP: rewrite RIFF chunks, recalculate container size.
	 *
	 * Direct PHP binary file I/O is intentional - WP_Filesystem does not support the binary stream operations required to rewrite RIFF container data.
	 *
	 * @param string $file Full path to the image file.
	 * @return bool
	 */
	private function webp_strip_exif( $file ) {
		$fp = $this->safe_fopen( $file, 'rb' );
		if ( ! $fp ) {
			return false;
		}
		$hdr = $this->read_bytes( $fp, 4 );
		if ( false === $hdr || 'RIFF' !== $hdr ) {
			fclose( $fp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			return false;
		}
		if ( false === $this->read_bytes( $fp, 4 ) ) {
			fclose( $fp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			return false;
		}
		$webph = $this->read_bytes( $fp, 4 );
		if ( false === $webph || 'WEBP' !== $webph ) {
			fclose( $fp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			return false;
		}
		$chunks = array();
		$found  = false;
		while ( ! feof( $fp ) ) {
			$chunk_type = $this->read_bytes( $fp, 4 );
			if ( false === $chunk_type ) {
				break;
			}
			$size_bytes = $this->read_bytes( $fp, 4 );
			if ( false === $size_bytes ) {
				break;
			}
			$chunk_size = unpack( 'V', $size_bytes )[1];
			$padded     = $chunk_size + ( $chunk_size % 2 );
			$data       = $padded > 0 ? fread( $fp, $padded ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			if ( 'EXIF' === $chunk_type ) {
				$found = true;
				continue;
			}
			$chunks[] = $chunk_type . pack( 'V', $chunk_size ) . substr( $data, 0, $chunk_size ) . ( 1 === $chunk_size % 2 ? "\x00" : '' );
		}
		fclose( $fp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		if ( false === $found ) {
			return false;
		}
		$chunks_bin = implode( '', $chunks );
		$tmp        = $file . '.exifify_tmp';
		$out        = $this->safe_fopen( $tmp, 'wb' );
		if ( ! $out ) {
			return false;
		}
		fwrite( $out, 'RIFF' . pack( 'V', 4 + strlen( $chunks_bin ) ) . 'WEBP' . $chunks_bin ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		if ( ! rename( $tmp, $file ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
			if ( file_exists( $tmp ) ) {
				wp_delete_file( $tmp );
			}
			return false;
		}
		return true;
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
	 * Attempt EXIF stripping.
	 *
	 * @param string $file File path.
	 * @param string $mime MIME type.
	 * @return string|false
	 */
	private function attempt_strip( $file, $mime ) {
		$method = $this->get_option( 'method', 'auto' );

		// Native.
		if ( in_array( $method, array( 'auto', 'native' ), true ) ) {
			if ( $this->strip_with_native( $file, $mime ) ) {
				return 'native';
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
	 * Mark an attachment as clean (no EXIF found).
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
		);
		if ( $pre_cleaned ) {
			$meta['pre_cleaned'] = true;
		}
		update_post_meta( absint( $attachment_id ), EXIFIFY_META_KEY, $meta );
	}

	/**
	 * Mark an attachment as stripped (EXIF successfully removed).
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
	 * Mark an attachment as failed (EXIF removal unsuccessful).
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
	 * @return string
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

		$existing = get_post_meta( $attachment_id, EXIFIFY_META_KEY, true );

		if ( ! empty( $existing['no_exif'] ) || ! empty( $existing['failed'] ) ) {
			return 'skipped';
		}

		if ( ! empty( $existing['removed_at'] ) ) {
			if ( ! $this->has_exif( $file, $mime ) ) {
				update_post_meta(
					$attachment_id,
					EXIFIFY_META_KEY,
					array(
						'removed_at'   => $existing['removed_at'],
						'engine'       => isset( $existing['engine'] ) ? $existing['engine'] : '',
						'auto_removed' => ! empty( $existing['auto_removed'] ),
						'no_exif'      => true,
					)
				);
			}
			return 'skipped';
		}

		if ( ! $this->has_exif( $file, $mime ) ) {
			$this->mark_as_clean( $attachment_id, null, '', false, $is_upload );
			return 'skipped';
		}

		$engine = $this->attempt_strip( $file, $mime );
		if ( $engine ) {
			update_option( 'exifify_count', absint( get_option( 'exifify_count', 0 ) ) + 1 );
			$this->mark_as_stripped( $attachment_id, $engine, $auto );
			if ( $auto ) {
				update_option( 'exifify_auto_count', absint( get_option( 'exifify_auto_count', 0 ) ) + 1 );
			}
			$status = 'removed';
		} else {
			$this->mark_as_failed( $attachment_id );
			if ( $auto ) {
				update_option( 'exifify_auto_failed_count', absint( get_option( 'exifify_auto_failed_count', 0 ) ) + 1 );
			}
			$status = 'failed';
		}

		if ( null === $metadata ) {
			$metadata = wp_get_attachment_metadata( $attachment_id );
		}
		if ( ! empty( $metadata['sizes'] ) ) {
			$upload_dir = wp_upload_dir();
			$base_dir   = rtrim( $upload_dir['basedir'], '/\\' );
			$file_path  = isset( $metadata['file'] ) ? $metadata['file'] : '';
			$sub_dir    = trim( dirname( $file_path ), '/\\' );
			foreach ( $metadata['sizes'] as $size ) {
				$size_file = isset( $size['file'] ) ? sanitize_file_name( $size['file'] ) : '';
				if ( ! $size_file ) {
					continue;
				}
				$thumb = $base_dir . '/' . ( $sub_dir ? ( $sub_dir . '/' ) : '' ) . $size_file;
				if ( file_exists( $thumb ) ) {
					$this->strip_exif_file_only( $thumb, isset( $size['mime-type'] ) ? sanitize_mime_type( $size['mime-type'] ) : $mime );
				}
			}
		}

		return $status;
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
	 * AJAX handler: toggle the auto-remove on upload setting.
	 */
	public function ajax_toggle_auto_remove() {
		check_ajax_referer( 'exifify_toggle_auto', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Permission denied.', 'exifify' ) ) );
			return;
		}
		$value               = isset( $_POST['value'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['value'] ) );
		$opts                = get_option( 'exifify_options', array() );
		$opts['auto_remove'] = $value;
		update_option( 'exifify_options', $opts );
		$this->opts_cache = null;
		wp_send_json_success( array( 'auto_remove' => $value ) );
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
		return array(
			'method'      => 'auto',
			'auto_remove' => ! empty( $in['auto_remove'] ),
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
				'toggleNonce' => wp_create_nonce( 'exifify_toggle_auto' ),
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
					'method'      => 'auto',
					'auto_remove' => true,
				)
			);
		}
	}
);

register_uninstall_hook( __FILE__, array( 'EXIFify', 'uninstall' ) );
