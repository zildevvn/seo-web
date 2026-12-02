<?php
/**
 * SERP Lookup Helper (Google Search URL + Optional Valid SERP Provider).
 *
 * @package SEO_Web
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Provides safe SERP lookup metadata without unstable scraping or fabricated results.
 */
class SEO_Web_SERP_Lookup {

	/**
	 * Build SERP lookup data for a real GSC query.
	 *
	 * @param string $query      Real GSC search query.
	 * @param string $target_url Optional target URL for provider context.
	 * @return array
	 */
	public static function lookup( $query, $target_url = '' ) {
		$clean_query = sanitize_text_field( trim( (string) $query ) );
		if ( '' === $clean_query ) {
			return array(
				'query'             => '',
				'google_search_url' => '',
				'status'            => 'no_query',
				'status_label'      => __( 'Chưa có Query GSC phù hợp', 'seo-web' ),
				'source'            => '',
				'checked_at'        => current_time( 'mysql' ),
				'results'           => array(),
			);
		}

		$google_url = 'https://www.google.com/search?q=' . rawurlencode( $clean_query );

		/**
		 * Optional filter for valid external SERP API providers.
		 * Expected return: null (not configured), WP_Error (failed), or array(
		 *   'source'  => 'Provider Name',
		 *   'results' => array( array( 'rank' => 1, 'title' => '', 'url' => '', 'snippet' => '', 'domain' => '' ), ... ),
		 * ).
		 */
		$provider_data = apply_filters( 'seo_web_serp_lookup_results', null, $clean_query, $target_url );

		if ( is_wp_error( $provider_data ) ) {
			return array(
				'query'             => $clean_query,
				'google_search_url' => $google_url,
				'status'            => 'error',
				'status_label'      => sprintf( __( 'Tra cứu SERP thất bại (%s) — Dùng nút mở Google Search', 'seo-web' ), $provider_data->get_error_message() ),
				'source'            => 'SERP API',
				'checked_at'        => current_time( 'mysql' ),
				'results'           => array(),
			);
		}

		if ( is_array( $provider_data ) && ! empty( $provider_data['results'] ) && is_array( $provider_data['results'] ) ) {
			$normalized = array();
			foreach ( array_slice( $provider_data['results'], 0, 10 ) as $idx => $item ) {
				$res_url = esc_url_raw( $item['url'] ?? '' );
				$domain  = ! empty( $item['domain'] )
					? sanitize_text_field( $item['domain'] )
					: (string) wp_parse_url( $res_url, PHP_URL_HOST );
				$normalized[] = array(
					'rank'    => isset( $item['rank'] ) ? intval( $item['rank'] ) : ( $idx + 1 ),
					'title'   => sanitize_text_field( $item['title'] ?? '' ),
					'url'     => $res_url,
					'snippet' => sanitize_text_field( $item['snippet'] ?? '' ),
					'domain'  => $domain,
				);
			}

			return array(
				'query'             => $clean_query,
				'google_search_url' => $google_url,
				'status'            => 'fetched',
				'status_label'      => __( 'Đã lấy dữ liệu SERP', 'seo-web' ),
				'source'            => sanitize_text_field( $provider_data['source'] ?? 'SERP API' ),
				'checked_at'        => current_time( 'mysql' ),
				'results'           => $normalized,
			);
		}

		return array(
			'query'             => $clean_query,
			'google_search_url' => $google_url,
			'status'            => 'search_only',
			'status_label'      => __( 'Chỉ mở Google Search (Chưa có nguồn dữ liệu SERP)', 'seo-web' ),
			'source'            => 'Google Search URL',
			'checked_at'        => current_time( 'mysql' ),
			'results'           => array(),
		);
	}
}
