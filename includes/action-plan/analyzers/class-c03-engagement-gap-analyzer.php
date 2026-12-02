<?php
/**
 * Issue 03 Analyzer: Cải thiện giữ chân & nội dung cho trang traffic cao nhưng Engagement Rate thấp.
 *
 * @package SEO_Web
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Groups high-traffic, low-engagement landing pages into a single actionable Issue 03 plan card.
 */
class SEO_Web_C03_Engagement_Gap_Analyzer implements SEO_Web_Analyzer_Interface {

	/**
	 * Live page checker.
	 *
	 * @var SEO_Web_Live_Page_Checker
	 */
	private $checker;

	/**
	 * Constructor.
	 *
	 * @param SEO_Web_Live_Page_Checker|null $checker Optional live page checker.
	 */
	public function __construct( SEO_Web_Live_Page_Checker $checker = null ) {
		$this->checker = $checker ? $checker : new SEO_Web_Live_Page_Checker();
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_id() {
		return 'c03_engagement_gap';
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_label() {
		return __( 'Issue 03: Cải thiện giữ chân & nội dung (Engagement thấp)', 'seo-web' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function analyze( array $analytics_context ) {
		$pages = ! empty( $analytics_context['landing_pages'] ) && is_array( $analytics_context['landing_pages'] )
			? $analytics_context['landing_pages']
			: array();

		$targets = array();
		foreach ( $pages as $page ) {
			$clicks          = isset( $page['clicks'] ) ? (int) $page['clicks'] : 0;
			$impressions     = isset( $page['impressions'] ) ? (int) $page['impressions'] : 0;
			$position        = isset( $page['position'] ) ? (float) $page['position'] : 0.0;
			$sessions        = isset( $page['sessions'] ) ? (int) $page['sessions'] : 0;
			$engagement_rate = isset( $page['engagement_rate'] ) ? (float) $page['engagement_rate'] : 0.0;
			$avg_time        = isset( $page['avg_time_sec'] ) ? (int) $page['avg_time_sec'] : 0;
			$url             = ! empty( $page['full_url'] ) ? esc_url_raw( $page['full_url'] ) : ( ! empty( $page['page'] ) ? sanitize_text_field( $page['page'] ) : '' );

			if ( '' === $url || $sessions < 10 || ( $clicks < 5 && $sessions < 15 ) || $engagement_rate >= 45.0 ) {
				continue;
			}

			$targets[] = array(
				'url'             => $url,
				'path'            => ! empty( $page['page'] ) ? $page['page'] : $url,
				'clicks'          => $clicks,
				'impressions'     => $impressions,
				'position'        => round( $position, 1 ),
				'sessions'        => $sessions,
				'engagement_rate' => round( $engagement_rate, 1 ),
				'avg_time_sec'    => $avg_time,
			);
		}

		if ( empty( $targets ) ) {
			return array();
		}

		usort(
			$targets,
			static function ( $a, $b ) {
				return ( $b['sessions'] + $b['clicks'] ) <=> ( $a['sessions'] + $a['clicks'] );
			}
		);
		$targets = array_slice( $targets, 0, 6 );

		$urls           = array();
		$total_sessions = 0;
		$total_clicks   = 0;
		$sum_eng        = 0.0;

		$query_by_path = array();
		if ( ! empty( $analytics_context['query_pages'] ) && is_array( $analytics_context['query_pages'] ) ) {
			foreach ( $analytics_context['query_pages'] as $qp ) {
				$pg = (string) ( $qp['page'] ?? $qp['url'] ?? '' );
				$kw = (string) ( $qp['query'] ?? '' );
				if ( '' !== $pg && '' !== $kw ) {
					$p_key = untrailingslashit( strtolower( (string) wp_parse_url( $pg, PHP_URL_PATH ) ) );
					if ( '' === $p_key ) {
						$p_key = '/';
					}
					if ( ! isset( $query_by_path[ $p_key ] ) || (int) ( $qp['impressions'] ?? 0 ) > (int) $query_by_path[ $p_key ]['impressions'] ) {
						$query_by_path[ $p_key ] = array(
							'query'       => $kw,
							'impressions' => (int) ( $qp['impressions'] ?? 0 ),
						);
					}
				}
			}
		}

		foreach ( $targets as &$t ) {
			$total_sessions += $t['sessions'];
			$total_clicks   += $t['clicks'];
			$sum_eng        += $t['engagement_rate'];
			$t_path          = untrailingslashit( strtolower( (string) wp_parse_url( $t['url'], PHP_URL_PATH ) ) );
			if ( '' === $t_path ) {
				$t_path = '/';
			}
			$matched_kw = ! empty( $query_by_path[ $t_path ]['query'] ) ? $query_by_path[ $t_path ]['query'] : '';
			$t['keyword'] = $matched_kw;
			$t['serp']    = SEO_Web_SERP_Lookup::lookup( $matched_kw, $t['url'] );
			if ( preg_match( '#^https?://#i', $t['url'] ) ) {
				$urls[] = $t['url'];
			}
		}
		unset( $t );

		$count       = count( $targets );
		$avg_eng     = round( $sum_eng / $count, 1 );
		$live_checks = $this->checker->inspect_urls( $urls, array(), 5, ! empty( $analytics_context['force_refresh'] ) );

		$diagnosis = sprintf(
			/* translators: 1: count, 2: sessions, 3: clicks, 4: avg engagement rate */
			__( 'Phát hiện %1$d trang đích đang kéo tổng %2$s Organic Sessions (%3$s GSC Clicks) nhưng Engagement Rate trung bình chỉ đạt %4$.1f%% (dưới ngưỡng 45%%). Người đọc vào trang nhưng chưa tìm thấy câu trả lời nhanh hoặc bị ngợp bố cục.', 'seo-web' ),
			$count,
			number_format_i18n( $total_sessions ),
			number_format_i18n( $total_clicks ),
			$avg_eng
		);

		$steps = array(
			__( 'Bước 1: Kiểm tra đoạn mở đầu và cấu trúc H1/H2 ở bảng quét trang bên trên — đảm bảo 3–4 dòng đầu tiên trả lời thẳng vào nhu cầu tìm kiếm, tránh dẫn dắt dài dòng.', 'seo-web' ),
			__( 'Bước 2: Bổ sung mục lục điều hướng nhanh (Table of Contents), bảng tóm tắt/bảng giá hoặc nút CTA rõ ràng ngay phần trên màn hình (above-the-fold).', 'seo-web' ),
			__( 'Bước 3: Chia nhỏ các đoạn văn dài thành các mục H2/H3 dễ quét, bổ sung hình ảnh thực tế kèm Alt mô tả và liên kết nội bộ tới bài viết/dịch vụ liên quan để tăng thời gian ở lại trang.', 'seo-web' ),
			__( 'Bước 4: Kiểm tra tốc độ tải trên thiết bị di động (Core Web Vitals), xóa cache sau khi chỉnh sửa và theo dõi lại Engagement Rate sau 7–14 ngày.', 'seo-web' ),
		);

		$priority = ( $total_sessions >= 100 || $avg_eng < 30.0 ) ? 'high' : 'medium';
		$score    = ( 'high' === $priority ) ? 90 : 74;

		return array(
			array(
				'rule_type'      => $this->get_id(),
				'rule_label'     => $this->get_label(),
				'priority'       => $priority,
				'priority_score' => $score,
				'title'          => __( 'Issue 03: Cải thiện giữ chân & nội dung cho trang traffic cao nhưng Engagement Rate thấp', 'seo-web' ),
				'target_url'     => 'group:c03_engagement_gap',
				'target_keyword' => '',
				'diagnosis'      => $diagnosis,
				'checklist'      => array(
					'code'        => 'Issue 03',
					'targets'     => $targets,
					'live_checks' => $live_checks,
					'steps'       => $steps,
				),
				'metrics'        => array(
					'targets_count'   => $count,
					'total_sessions'  => $total_sessions,
					'total_clicks'    => $total_clicks,
					'engagement_rate' => $avg_eng,
				),
			),
		);
	}
}
