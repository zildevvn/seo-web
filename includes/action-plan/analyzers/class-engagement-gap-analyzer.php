<?php
/**
 * Engagement Gap Analyzer (GSC Traffic vs. GA4 Organic Engagement Rate < 40%).
 *
 * @package SEO_Web
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Identifies landing pages attracting organic traffic but suffering low engagement.
 */
class SEO_Web_Engagement_Gap_Analyzer implements SEO_Web_Analyzer_Interface {

	/**
	 * {@inheritdoc}
	 */
	public function get_id() {
		return 'engagement_gap';
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_label() {
		return __( 'Tương tác thấp (Engagement Gap)', 'seo-web' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function analyze( array $analytics_context ) {
		$pages = ! empty( $analytics_context['landing_pages'] ) && is_array( $analytics_context['landing_pages'] )
			? $analytics_context['landing_pages']
			: array();

		$candidates = array();
		foreach ( $pages as $page ) {
			$clicks          = isset( $page['clicks'] ) ? (int) $page['clicks'] : 0;
			$impressions     = isset( $page['impressions'] ) ? (int) $page['impressions'] : 0;
			$position        = isset( $page['position'] ) ? (float) $page['position'] : 0.0;
			$sessions        = isset( $page['sessions'] ) ? (int) $page['sessions'] : 0;
			$engagement_rate = isset( $page['engagement_rate'] ) ? (float) $page['engagement_rate'] : 0.0;
			$avg_time        = isset( $page['avg_time_sec'] ) ? (int) $page['avg_time_sec'] : 0;
			$url             = ! empty( $page['full_url'] ) ? esc_url_raw( $page['full_url'] ) : ( ! empty( $page['page'] ) ? sanitize_text_field( $page['page'] ) : '' );

			if ( '' === $url || $sessions < 10 || ( $clicks < 10 && $sessions < 15 ) || $engagement_rate >= 40.0 ) {
				continue;
			}

			$score = 55;
			if ( ( $clicks >= 50 || $sessions >= 50 ) && $engagement_rate < 25.0 ) {
				$score = 92;
			} elseif ( $engagement_rate < 35.0 ) {
				$score = 72;
			}

			$priority = $score >= 80 ? 'high' : ( $score >= 60 ? 'medium' : 'low' );

			$diagnosis = sprintf(
				/* translators: 1: url, 2: sessions, 3: clicks, 4: engagement rate */
				__( 'Trang %1$s có %2$s Organic Sessions trên GA4 (%3$s Clicks trên GSC) nhưng Engagement Rate chỉ đạt %4$.1f%% (dưới ngưỡng 40%%), cho thấy nội dung chưa khớp ý định tìm kiếm hoặc trải nghiệm đầu trang chưa tốt.', 'seo-web' ),
				$url,
				number_format_i18n( $sessions ),
				number_format_i18n( $clicks ),
				$engagement_rate
			);

			$checklist = array(
				sprintf( __( 'Kiểm tra phần đầu trang (above-the-fold) và đoạn mở đầu trên %s để đảm bảo khớp ngay với ý định tìm kiếm.', 'seo-web' ), $url ),
				__( 'Thêm mục lục điều hướng nhanh, nút CTA rõ ràng hoặc bảng so sánh trực quan để giảm tỷ lệ thoát nhanh.', 'seo-web' ),
				__( 'Kiểm tra Core Web Vitals trên thiết bị di động và tốc độ tải trang để người dùng không rời trang trước khi nội dung hiển thị.', 'seo-web' ),
			);

			$candidates[] = array(
				'rule_type'      => $this->get_id(),
				'rule_label'     => $this->get_label(),
				'priority'       => $priority,
				'priority_score' => $score,
				'title'          => sprintf( __( 'Khắc phục tương tác tự nhiên thấp tại %s', 'seo-web' ), ! empty( $page['page'] ) ? $page['page'] : $url ),
				'target_url'     => $url,
				'target_keyword' => '',
				'diagnosis'      => $diagnosis,
				'checklist'      => $checklist,
				'metrics'        => array(
					'clicks'          => $clicks,
					'impressions'     => $impressions,
					'position'        => round( $position, 1 ),
					'sessions'        => $sessions,
					'engagement_rate' => round( $engagement_rate, 1 ),
					'avg_time_sec'    => $avg_time,
				),
			);
		}

		usort(
			$candidates,
			static function ( $a, $b ) {
				return ( $b['metrics']['sessions'] + $b['metrics']['clicks'] ) <=> ( $a['metrics']['sessions'] + $a['metrics']['clicks'] );
			}
		);

		return array_slice( $candidates, 0, 15 );
	}
}
