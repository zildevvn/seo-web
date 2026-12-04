<?php
/**
 * Google Drive Client for Auto-Blog Image Sourcing (Service Account JWT).
 *
 * @package SEO_Web
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lists, matches, and downloads images from a shared Google Drive folder using the plugin's Service Account.
 */
class SEO_Web_Google_Drive {

	/**
	 * Option prefix storing used Drive file IDs per website.
	 *
	 * @var string
	 */
	const USED_FILES_OPTION_PREFIX = 'seo_web_drive_used_files_';

	/**
	 * Allowed image MIME types.
	 *
	 * @var string[]
	 */
	const ALLOWED_MIMES = array( 'image/jpeg', 'image/png', 'image/webp' );

	/**
	 * Max single image size (10 MB).
	 *
	 * @var int
	 */
	const MAX_FILE_BYTES = 10485760;

	/**
	 * Google API handler (provides Service Account JWT tokens).
	 *
	 * @var SEO_Web_Google_API
	 */
	private $google_api;

	/**
	 * Constructor.
	 *
	 * @param SEO_Web_Google_API|null $google_api Google API instance.
	 */
	public function __construct( SEO_Web_Google_API $google_api = null ) {
		$this->google_api = $google_api ? $google_api : new SEO_Web_Google_API();
	}

	/**
	 * Extract clean Google Drive Folder ID from raw ID or Drive URL.
	 *
	 * @param string $raw Folder ID or URL.
	 * @return string
	 */
	public static function parse_folder_id( $raw ) {
		$raw = trim( (string) $raw );
		if ( '' === $raw ) {
			return '';
		}
		if ( preg_match( '#/folders/([a-zA-Z0-9_\-]+)#', $raw, $m ) ) {
			return $m[1];
		}
		if ( preg_match( '/^[a-zA-Z0-9_\-]+$/', $raw ) ) {
			return $raw;
		}
		return preg_replace( '/[^a-zA-Z0-9_\-]/', '', $raw );
	}

	/**
	 * List image files in a shared Google Drive folder (with 20-minute Transient cache).
	 *
	 * @param string $folder_id     Google Drive Folder ID or URL.
	 * @param bool   $force_refresh Bypass cache when true.
	 * @return array|WP_Error List of normalized image items.
	 */
	public function list_folder_images( $folder_id, $force_refresh = false ) {
		$folder_id = self::parse_folder_id( $folder_id );
		if ( '' === $folder_id ) {
			return new WP_Error( 'missing_drive_folder', __( 'Chưa cấu hình Google Drive Folder ID.', 'seo-web' ) );
		}

		$cache_key = 'seo_web_drive_files_' . md5( $folder_id );
		if ( ! $force_refresh ) {
			$cached = get_transient( $cache_key );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}

		$token = $this->google_api->get_access_token( SEO_Web_Google_API::SCOPE_DRIVE );
		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$query    = sprintf( "'%s' in parents and trashed = false and mimeType contains 'image/'", addslashes( $folder_id ) );
		$endpoint = 'https://www.googleapis.com/drive/v3/files?q=' . rawurlencode( $query )
			. '&fields=' . rawurlencode( 'files(id,name,mimeType,size,modifiedTime)' )
			. '&pageSize=100&supportsAllDrives=true&includeItemsFromAllDrives=true';

		$response = wp_remote_get(
			$endpoint,
			array(
				'timeout' => 20,
				'headers' => array(
					'Authorization' => 'Bearer ' . $token,
					'Accept'        => 'application/json',
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( 200 !== $code || ! is_array( $body ) ) {
			$msg = ! empty( $body['error']['message'] ) ? $body['error']['message'] : sprintf( __( 'Google Drive API trả về HTTP %d.', 'seo-web' ), $code );
			return new WP_Error( 'drive_api_error', sanitize_text_field( $msg ) );
		}

		$files = array();
		foreach ( ( $body['files'] ?? array() ) as $f ) {
			$mime = (string) ( $f['mimeType'] ?? '' );
			$size = (int) ( $f['size'] ?? 0 );
			if ( empty( $f['id'] ) || ! in_array( $mime, self::ALLOWED_MIMES, true ) ) {
				continue;
			}
			if ( $size > self::MAX_FILE_BYTES ) {
				continue;
			}
			$name    = sanitize_text_field( (string) ( $f['name'] ?? 'image.jpg' ) );
			$base    = preg_replace( '/\.[a-zA-Z0-9]+$/', '', $name );
			$files[] = array(
				'id'           => sanitize_text_field( (string) $f['id'] ),
				'name'         => $name,
				'slug_name'    => sanitize_title( $base ),
				'mime_type'    => $mime,
				'size'         => $size,
				'modifiedTime' => (string) ( $f['modifiedTime'] ?? '' ),
			);
		}

		set_transient( $cache_key, $files, 20 * MINUTE_IN_SECONDS );
		return $files;
	}

	/**
	 * Pick distinct Drive images for each requested slot (featured + H2 sections), avoiding used images first.
	 *
	 * @param int    $web_id      Website ID.
	 * @param string $folder_id   Google Drive Folder ID.
	 * @param array  $slots       List of { key: string, query: string, alt: string }.
	 * @param bool   $allow_reuse Allow reusing previously used images if unused pool runs out.
	 * @return array|WP_Error { picked: array, warnings: string[] }
	 */
	public function pick_images_for_slots( $web_id, $folder_id, array $slots, $allow_reuse = false ) {
		$files = $this->list_folder_images( $folder_id, false );
		if ( is_wp_error( $files ) ) {
			return $files;
		}

		$warnings = array();
		if ( empty( $files ) ) {
			$warnings[] = __( 'Thư mục Google Drive không có ảnh hợp lệ (JPG/PNG/WEBP <= 10MB).', 'seo-web' );
			return array(
				'picked'   => array(),
				'warnings' => $warnings,
			);
		}

		$used_raw = get_option( self::USED_FILES_OPTION_PREFIX . intval( $web_id ), array() );
		$used_map = is_array( $used_raw ) ? array_flip( array_map( 'strval', $used_raw ) ) : array();

		$unused = array();
		$reused = array();
		foreach ( $files as $f ) {
			if ( isset( $used_map[ $f['id'] ] ) ) {
				$reused[] = $f;
			} else {
				$unused[] = $f;
			}
		}

		$chosen_in_post = array();
		$picked         = array();

		foreach ( $slots as $slot ) {
			$key   = (string) ( $slot['key'] ?? '' );
			$query = (string) ( $slot['query'] ?? '' );
			if ( '' === $key ) {
				continue;
			}

			$match = $this->find_best_candidate( $unused, $chosen_in_post, $query );
			if ( ! $match && $allow_reuse ) {
				$match = $this->find_best_candidate( $reused, $chosen_in_post, $query );
			}

			if ( $match ) {
				$chosen_in_post[ $match['id'] ] = true;
				$picked[ $key ]                 = $match;
			}
		}

		if ( count( $picked ) < count( $slots ) ) {
			$warnings[] = sprintf(
				__( 'Kho ảnh Google Drive chỉ đủ %1$d/%2$d ảnh khả dụng (đã chèn tối đa số ảnh có thể).', 'seo-web' ),
				count( $picked ),
				count( $slots )
			);
		}

		return array(
			'picked'   => $picked,
			'warnings' => $warnings,
		);
	}

	/**
	 * Score candidates by keyword/heading token overlap, falling back to first available candidate.
	 *
	 * @param array  $pool           Candidate files.
	 * @param array  $chosen_in_post Already chosen IDs in current article.
	 * @param string $query          Slot query (keyword / cluster / H2 heading).
	 * @return array|null
	 */
	private function find_best_candidate( array $pool, array $chosen_in_post, $query ) {
		$available = array();
		foreach ( $pool as $f ) {
			if ( ! isset( $chosen_in_post[ $f['id'] ] ) ) {
				$available[] = $f;
			}
		}
		if ( empty( $available ) ) {
			return null;
		}

		$q_slug = sanitize_title( $query );
		$tokens = array_filter(
			explode( '-', $q_slug ),
			function ( $t ) {
				return strlen( $t ) >= 3;
			}
		);

		$best       = $available[0];
		$best_score = -1;

		foreach ( $available as $cand ) {
			$fname = (string) $cand['slug_name'];
			$score = 0;
			if ( '' !== $q_slug && false !== strpos( $fname, $q_slug ) ) {
				$score += 100;
			}
			foreach ( $tokens as $tok ) {
				if ( false !== strpos( $fname, $tok ) ) {
					$score += 10;
				}
			}
			if ( $score > $best_score ) {
				$best_score = $score;
				$best       = $cand;
			}
		}

		return $best;
	}

	/**
	 * Download a Google Drive file binary to a temporary local path.
	 *
	 * @param string $file_id Google Drive file ID.
	 * @return string|WP_Error Local temp file path.
	 */
	public function download_file_to_temp( $file_id ) {
		$token = $this->google_api->get_access_token( SEO_Web_Google_API::SCOPE_DRIVE );
		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$endpoint = 'https://www.googleapis.com/drive/v3/files/' . rawurlencode( $file_id ) . '?alt=media&supportsAllDrives=true';
		$response = wp_remote_get(
			$endpoint,
			array(
				'timeout' => 45,
				'headers' => array(
					'Authorization' => 'Bearer ' . $token,
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = wp_remote_retrieve_body( $response );
		if ( 200 !== $code || '' === $body ) {
			return new WP_Error( 'drive_download_failed', sprintf( __( 'Không tải được file ảnh từ Google Drive (HTTP %d).', 'seo-web' ), $code ) );
		}

		$tmp = function_exists( 'wp_tempnam' ) ? wp_tempnam( 'seo-web-drive' ) : tempnam( sys_get_temp_dir(), 'seoweb_' );
		if ( ! $tmp ) {
			return new WP_Error( 'tmp_create_failed', __( 'Không tạo được file tạm để lưu ảnh Google Drive.', 'seo-web' ) );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		if ( false === file_put_contents( $tmp, $body ) ) {
			@unlink( $tmp );
			return new WP_Error( 'tmp_write_failed', __( 'Không ghi được dữ liệu ảnh vào file tạm.', 'seo-web' ) );
		}

		return $tmp;
	}

	/**
	 * Record Drive file IDs as used for a website (capped at latest 500 IDs).
	 *
	 * @param int   $web_id   Website ID.
	 * @param array $file_ids File IDs used.
	 * @return void
	 */
	public function mark_files_used( $web_id, array $file_ids ) {
		$web_id = intval( $web_id );
		if ( $web_id <= 0 || empty( $file_ids ) ) {
			return;
		}
		$key  = self::USED_FILES_OPTION_PREFIX . $web_id;
		$used = get_option( $key, array() );
		$used = is_array( $used ) ? $used : array();
		foreach ( $file_ids as $fid ) {
			$fid = sanitize_text_field( (string) $fid );
			if ( '' !== $fid && ! in_array( $fid, $used, true ) ) {
				$used[] = $fid;
			}
		}
		if ( count( $used ) > 500 ) {
			$used = array_slice( $used, -500 );
		}
		update_option( $key, array_values( $used ), false );
	}
}
