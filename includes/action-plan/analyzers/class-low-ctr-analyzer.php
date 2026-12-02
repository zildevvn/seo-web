<?php
/**
 * Low CTR Analyzer (Position <= 5.0, CTR < 3%).
 *
 * @package SEO_Web
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Identifies top-ranking keywords/URLs underperforming on click-through rate.
 */
class SEO_Web_Low_CTR_Analyzer implements SEO_Web_Analyzer_Interface {

	/**
	 * {@inheritdoc}
	 */
	public function get_id() {
		return 'low_ctr';
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_label() {
		return __( 'CTR thấp (Top 5)', 'seo-web' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function analyze( array $analytics_context ) {
		$rows = ! empty( $analytics_context['query_pages'] ) && is_array( $analytics_context['query_pages'] )
			? $analytics_context['query_pages']
			: ( ! empty( $analytics_context['top_queries'] ) && is_array( $analytics_context['top_queries'] ) ? $analytics_context['top_queries'] : array() );

		$candidates = array();
		foreach ( $rows as $row ) {
			$position    = isset( $row['position'] ) ? (float) $row['position'] : 0.0;
			$impressions = isset( $row['impressions'] ) ? (int) $row['impressions'] : 0;
			$clicks      = isset( $row['clicks'] ) ? (int) $row['clicks'] : 0;
			$ctr         = isset( $row['ctr'] ) ? (float) $row['ctr'] : 0.0;
			$keyword     = isset( $row['query'] ) ? sanitize_text_field( $row['query'] ) : '';
			$url         = isset( $row['url'] ) ? esc_url_raw( $row['url'] ) : '';

			if ( '' === $keyword || $position <= 0 || $position > 5.0 || $ctr >= 3.0 || $impressions < 30 ) {
				continue;
			}

			$score = 50;
			if ( $position <= 3.0 && $impressions >= 150 ) {
				$score = 90;
			} elseif ( $impressions >= 60 ) {
				$score = 70;
			}

			$priority = $score >= 80 ? 'high' : ( $score >= 60 ? 'medium' : 'low' );

			$diagnosis = sprintf(
				/* translators: 1: keyword, 2: position, 3: ctr, 4: impressions */
				__( 'Từ khóa "%1$s" đã đạt thứ hạng %2$.1f nhưng CTR chỉ đạt %3$.2f%% trên %4$s Impressions (thấp hơn mức chuẩn 3.0%% của nhóm Top 5).', 'seo-web' ),
				$keyword,
				$position,
				$ctr,
				number_format_i18n( $impressions )
			);

			$target_label = ! empty( $url ) ? $url : __( 'URL mục tiêu', 'seo-web' );

			$checklist = array(
				sprintf( __( 'Viết lại SEO Title cho %1$s để đưa "%2$s" lên đầu kèm điểm khác biệt rõ ràng về giá trị.', 'seo-web' ), $target_label, $keyword ),
				sprintf( __( 'Cập nhật Meta Description nêu bật lợi ích cụ thể và lời kêu gọi hành động (CTA) phù hợp với "%s".', 'seo-web' ), $keyword ),
				__( 'Kiểm tra bổ sung Schema (FAQ/Review/Giá) hoặc cập nhật năm mới/thông tin ưu đãi để tăng độ nổi bật trên SERP.', 'seo-web' ),
			);

			$candidates[] = array(
				'rule_type'      => $this->get_id(),
				'rule_label'     => $this->get_label(),
				'priority'       => $priority,
				'priority_score' => $score,
				'title'          => sprintf( __( 'Cải thiện CTR cho từ khóa Top 5 "%s"', 'seo-web' ), $keyword ),
				'target_url'     => $url,
				'target_keyword' => $keyword,
				'diagnosis'      => $diagnosis,
				'checklist'      => $checklist,
				'metrics'        => array(
					'position'    => round( $position, 1 ),
					'impressions' => $impressions,
					'clicks'      => $clicks,
					'ctr'         => round( $ctr, 2 ),
				),
			);
		}

		usort(
			$candidates,
			static function ( $a, $b ) {
				return $b['metrics']['impressions'] <=> $a['metrics']['impressions'];
			}
		);

		return array_slice( $candidates, 0, 15 );
	}
}
