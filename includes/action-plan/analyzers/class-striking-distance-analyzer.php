<?php
/**
 * Striking Distance Analyzer (Position 4.0 - 15.0).
 *
 * @package SEO_Web
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Identifies high-impression keywords ranking just outside Top 3.
 */
class SEO_Web_Striking_Distance_Analyzer implements SEO_Web_Analyzer_Interface {

	/**
	 * {@inheritdoc}
	 */
	public function get_id() {
		return 'striking_distance';
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_label() {
		return __( 'Từ khóa tiềm năng (Vị trí 4–15)', 'seo-web' );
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

			if ( '' === $keyword || $position < 4.0 || $position > 15.0 || $impressions < 20 ) {
				continue;
			}

			$score = 40;
			if ( $impressions >= 200 || $position <= 8.0 ) {
				$score = 85;
			} elseif ( $impressions >= 60 ) {
				$score = 65;
			}

			$priority = $score >= 80 ? 'high' : ( $score >= 60 ? 'medium' : 'low' );

			$diagnosis = sprintf(
				/* translators: 1: keyword, 2: position, 3: impressions, 4: clicks */
				__( 'Từ khóa "%1$s" đang ở vị trí trung bình %2$.1f với %3$s Impressions và %4$s Clicks. Đẩy từ khóa này vào Top 3 sẽ giúp tăng đáng kể lượng truy cập tìm kiếm.', 'seo-web' ),
				$keyword,
				$position,
				number_format_i18n( $impressions ),
				number_format_i18n( $clicks )
			);

			$target_label = ! empty( $url ) ? $url : __( 'trang đích tương ứng', 'seo-web' );

			$checklist = array(
				sprintf( __( 'Kiểm tra từ khóa "%1$s" đã xuất hiện tự nhiên trong thẻ H1 hoặc H2 chính của %2$s chưa.', 'seo-web' ), $keyword, $target_label ),
				sprintf( __( 'Bổ sung chiều sâu nội dung hoặc thêm mục FAQ ngắn gọn giải đáp các ý định tìm kiếm phụ quanh "%s".', 'seo-web' ), $keyword ),
				sprintf( __( 'Thêm 2–3 liên kết nội bộ (internal link) theo ngữ cảnh từ các bài viết liên quan có độ uy tín cao trỏ về bằng biến thể "%s".', 'seo-web' ), $keyword ),
			);

			$candidates[] = array(
				'rule_type'      => $this->get_id(),
				'rule_label'     => $this->get_label(),
				'priority'       => $priority,
				'priority_score' => $score,
				'title'          => sprintf( __( 'Đẩy từ khóa "%s" từ cuối trang 1/đầu trang 2 vào Top 3', 'seo-web' ), $keyword ),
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
