<?php
/**
 * Blog Publisher (Dual-Mode: Local wp_insert_post + Remote WordPress REST API).
 *
 * @package SEO_Web
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Publishes posts either locally via wp_insert_post() or remotely via WP REST API.
 */
class SEO_Web_Blog_Publisher {

	/**
	 * Blog settings handler.
	 *
	 * @var SEO_Web_Blog_Settings
	 */
	private $settings;

	/**
	 * Constructor.
	 *
	 * @param SEO_Web_Blog_Settings|null $settings Blog settings.
	 */
	public function __construct( SEO_Web_Blog_Settings $settings = null ) {
		$this->settings = $settings ? $settings : new SEO_Web_Blog_Settings();
	}

	/**
	 * Publish or create draft post according to the website's configured mode.
	 *
	 * @param int   $web_id    Website post ID.
	 * @param array $post_data Post payload (title, content, slug, status, categories, excerpt, seo_meta).
	 * @return array|WP_Error Normalized result (mode, post_id, status, permalink, edit_link).
	 */
	public function publish( $web_id, array $post_data, array $override = array() ) {
		$settings = $this->settings->get_settings( $web_id );
		$mode     = ! empty( $override['publish_mode'] ) ? sanitize_key( $override['publish_mode'] ) : ( $settings['publish_mode'] ?? 'local' );
		if ( ! in_array( $mode, SEO_Web_Blog_Settings::ALLOWED_MODES, true ) ) {
			$mode = 'local';
		}

		$title      = sanitize_text_field( (string) ( $post_data['title'] ?? '' ) );
		$content    = wp_kses_post( (string) ( $post_data['content'] ?? '' ) );
		$slug       = ! empty( $post_data['slug'] ) ? sanitize_title( $post_data['slug'] ) : sanitize_title( $title );
		$status     = in_array( $post_data['status'] ?? '', SEO_Web_Blog_Settings::ALLOWED_PUBLISH_STATUSES, true )
			? $post_data['status']
			: ( $settings['publish_status'] ?? 'draft' );
		$excerpt    = sanitize_textarea_field( (string) ( $post_data['excerpt'] ?? '' ) );
		$categories = ! empty( $post_data['categories'] ) && is_array( $post_data['categories'] )
			? array_values( array_filter( array_map( 'intval', $post_data['categories'] ) ) )
			: array();
		$seo_meta   = ! empty( $post_data['seo_meta'] ) && is_array( $post_data['seo_meta'] ) ? $post_data['seo_meta'] : array();

		if ( '' === $title || '' === trim( $content ) ) {
			return new WP_Error( 'empty_post', __( 'Tiêu đề hoặc nội dung bài viết đang trống.', 'seo-web' ) );
		}

		if ( 'rest_api' === $mode ) {
			return $this->publish_remote_rest( $web_id, $settings, compact( 'title', 'content', 'slug', 'status', 'excerpt', 'categories', 'seo_meta' ), $override );
		}

		return $this->publish_local( compact( 'title', 'content', 'slug', 'status', 'excerpt', 'categories', 'seo_meta' ) );
	}

	/**
	 * Publish directly on the current WordPress site using wp_insert_post().
	 *
	 * @param array $data Normalized post data.
	 * @return array|WP_Error
	 */
	private function publish_local( array $data ) {
		$post_arr = array(
			'post_type'    => 'post',
			'post_title'   => $data['title'],
			'post_name'    => $data['slug'],
			'post_content' => $data['content'],
			'post_excerpt' => $data['excerpt'],
			'post_status'  => $data['status'],
		);

		$post_id = wp_insert_post( $post_arr, true );
		if ( is_wp_error( $post_id ) ) {
			return $post_id;
		}

		if ( ! empty( $data['categories'] ) ) {
			wp_set_post_categories( $post_id, $data['categories'], false );
		}

		foreach ( array( 'rank_math_title', 'rank_math_description', 'rank_math_focus_keyword' ) as $meta_key ) {
			if ( ! empty( $data['seo_meta'][ $meta_key ] ) ) {
				update_post_meta( $post_id, $meta_key, sanitize_text_field( $data['seo_meta'][ $meta_key ] ) );
			}
		}

		$permalink = get_permalink( $post_id );
		$edit_link = get_edit_post_link( $post_id, 'raw' );

		return array(
			'mode'      => 'local',
			'post_id'   => (int) $post_id,
			'status'    => $data['status'],
			'permalink' => $permalink ? esc_url_raw( $permalink ) : '',
			'edit_link' => $edit_link ? esc_url_raw( $edit_link ) : '',
		);
	}

	/**
	 * Publish to a remote WordPress site via /wp-json/wp/v2/posts using Application Password.
	 *
	 * @param int   $web_id   Website ID.
	 * @param array $settings Website blog settings.
	 * @param array $data     Normalized post data.
	 * @return array|WP_Error
	 */
	private function publish_remote_rest( $web_id, array $settings, array $data, array $override = array() ) {
		$conn = $this->settings->resolve_connection_params( $web_id, $override );
		if ( is_wp_error( $conn ) ) {
			return $conn;
		}

		$site_url = $conn['site_url'];
		$username = trim( (string) ( $conn['remote_username'] ?? '' ) );
		$app_pw   = trim( (string) ( $conn['remote_app_password'] ?? '' ) );

		if ( '' === $username || '' === $app_pw ) {
			return new WP_Error( 'missing_rest_creds', __( 'Thiếu Username WordPress hoặc Application Password cho chế độ REST API.', 'seo-web' ) );
		}

		$payload = array(
			'title'   => $data['title'],
			'slug'    => $data['slug'],
			'content' => $data['content'],
			'excerpt' => $data['excerpt'],
			'status'  => $data['status'],
		);

		if ( ! empty( $data['categories'] ) ) {
			$payload['categories'] = $data['categories'];
		}

		if ( ! empty( $data['seo_meta'] ) ) {
			$meta_clean = array();
			foreach ( array( 'rank_math_title', 'rank_math_description', 'rank_math_focus_keyword' ) as $mk ) {
				if ( ! empty( $data['seo_meta'][ $mk ] ) ) {
					$meta_clean[ $mk ] = sanitize_text_field( $data['seo_meta'][ $mk ] );
				}
			}
			if ( ! empty( $meta_clean ) ) {
				$payload['meta'] = $meta_clean;
			}
		}

		$response = wp_remote_post(
			$site_url . '/wp-json/wp/v2/posts',
			array(
				'timeout' => 20,
				'headers' => $this->settings->build_rest_auth_headers( $username, $app_pw, true ),
				'body'    => wp_json_encode( $payload ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( $code < 200 || $code >= 300 || empty( $body['id'] ) ) {
			return new WP_Error( 'rest_publish_failed', $this->settings->format_rest_error( $code, $body ) );
		}

		$post_id   = (int) $body['id'];
		$permalink = ! empty( $body['link'] ) ? esc_url_raw( $body['link'] ) : '';
		$edit_link = $conn['admin_url'] . '/post.php?post=' . $post_id . '&action=edit';

		return array(
			'mode'      => 'rest_api',
			'post_id'   => $post_id,
			'status'    => (string) ( $body['status'] ?? $data['status'] ),
			'permalink' => $permalink,
			'edit_link' => esc_url_raw( $edit_link ),
		);
	}
}
