<?php
/**
 * Issue 02 Analyzer: Đẩy Top cho từ khóa/trang đang nằm trang 2 (Vị trí 11–20).
 *
 * @package SEO_Web
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Groups page-2 / near-page-1 keywords & URLs into a single actionable Issue 02 plan card.
 */
class SEO_Web_C02_Page2_Push_Analyzer implements SEO_Web_Analyzer_Interface {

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
		return 'c02_page2_push';
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_label() {
		return __( 'Issue 02: Đẩy Top từ khóa/trang ở Trang 2 (Vị trí 11–20)', 'seo-web' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function analyze( array $analytics_context ) {
		$rows = ! empty( $analytics_context['query_pages'] ) && is_array( $analytics_context['query_pages'] )
			? $analytics_context['query_pages']
			: ( ! empty( $analytics_context['top_queries'] ) && is_array( $analytics_context['top_queries'] ) ? $analytics_context['top_queries'] : array() );

		$targets = $this->filter_by_range( $rows, 11.0, 20.0, 15 );
		$range_note = __( 'Trang 2 (vị trí 11–20)', 'seo-web' );

		// Fallback to striking-distance 8–20 if no strict 11–20 rows exist.
		if ( empty( $targets ) ) {
			$targets    = $this->filter_by_range( $rows, 8.0, 20.0, 15 );
			$range_note = __( 'cận Trang 1 / Trang 2 (vị trí 8–20)', 'seo-web' );
		}

		if ( empty( $targets ) ) {
			return array();
		}

		usort(
			$targets,
			static function ( $a, $b ) {
				return $b['impressions'] <=> $a['impressions'];
			}
		);
		$targets = array_slice( $targets, 0, 6 );

		$urls            = array();
		$keywords_by_url = array();
		$total_imp       = 0;
		$total_clicks    = 0;
		$sum_pos         = 0.0;

		foreach ( $targets as &$t ) {
			$total_imp    += $t['impressions'];
			$total_clicks += $t['clicks'];
			$sum_pos      += $t['position'];
			$t['serp']     = SEO_Web_SERP_Lookup::lookup( $t['keyword'] ?? '', $t['url'] ?? '' );
			if ( ! empty( $t['url'] ) ) {
				$urls[] = $t['url'];
				if ( ! isset( $keywords_by_url[ $t['url'] ] ) ) {
					$keywords_by_url[ $t['url'] ] = $t['keyword'];
				}
			}
		}
		unset( $t );

		$count       = count( $targets );
		$avg_pos     = round( $sum_pos / $count, 1 );
		$live_checks = $this->checker->inspect_urls( $urls, $keywords_by_url, 5, ! empty( $analytics_context['force_refresh'] ) );
		$first       = $targets[0];

		$diagnosis = sprintf(
			/* translators: 1: count, 2: range note, 3: impressions, 4: avg position */
			__( 'Có %1$d từ khóa/trang đang đứng ở %2$s với tổng %3$s lượt hiển thị (vị trí TB %4$.1f). Chỉ cần bổ sung chiều sâu nội dung và liên kết nội bộ là có thể đẩy thẳng vào Trang 1.', 'seo-web' ),
			$count,
			$range_note,
			number_format_i18n( $total_imp ),
			$avg_pos
		);

		$steps = array(
			sprintf(
				__( 'Bước 1: Kiểm tra kết quả quét trang thực tế bên trên — nếu thiếu từ khóa "%s" trong H1 hoặc đoạn mở đầu, hãy chèn lại một cách tự nhiên ngay trong 100 từ đầu tiên.', 'seo-web' ),
				$first['keyword']
			),
			__( 'Bước 2: Bổ sung 1–2 mục H2 mới (hoặc cụm FAQ ngắn) giải đáp đúng ý định tìm kiếm phụ mà các đối thủ Top 3 đang có nhưng trang bạn còn thiếu.', 'seo-web' ),
			__( 'Bước 3: Tối ưu thêm ảnh minh họa (đặt tên file và thẻ Alt chứa từ khóa liên quan) và gắn 2–3 internal link từ các bài viết cùng chủ đề đang có nhiều lượt xem trỏ về các URL mục tiêu này.', 'seo-web' ),
			__( 'Bước 4: Cập nhật bài viết, xóa cache website và bấm Request Indexing trong Google Search Console để Google thu thập lại phiên bản nâng cấp.', 'seo-web' ),
		);

		$priority = $total_imp >= 300 ? 'high' : 'medium';
		$score    = ( 'high' === $priority ) ? 88 : 72;

		return array(
			array(
				'rule_type'      => $this->get_id(),
				'rule_label'     => $this->get_label(),
				'priority'       => $priority,
				'priority_score' => $score,
				'title'          => __( 'Issue 02: Đẩy Top cho từ khóa/trang đang nằm trang 2 (Vị trí 11–20)', 'seo-web' ),
				'target_url'     => 'group:c02_page2_push',
				'target_keyword' => '',
				'diagnosis'      => $diagnosis,
				'checklist'      => array(
					'code'        => 'Issue 02',
					'targets'     => $targets,
					'live_checks' => $live_checks,
					'steps'       => $steps,
				),
				'metrics'        => array(
					'targets_count'     => $count,
					'total_impressions' => $total_imp,
					'total_clicks'      => $total_clicks,
					'avg_position'      => $avg_pos,
				),
			),
		);
	}

	/**
	 * Filter query/page rows by position range and minimum impressions.
	 *
	 * @param array $rows    Source rows.
	 * @param float $min_pos Min position.
	 * @param float $max_pos Max position.
	 * @param int   $min_imp Min impressions.
	 * @return array
	 */
	private function filter_by_range( array $rows, $min_pos, $max_pos, $min_imp ) {
		$out = array();
		foreach ( $rows as $row ) {
			$position    = isset( $row['position'] ) ? (float) $row['position'] : 0.0;
			$impressions = isset( $row['impressions'] ) ? (int) $row['impressions'] : 0;
			$clicks      = isset( $row['clicks'] ) ? (int) $row['clicks'] : 0;
			$ctr         = isset( $row['ctr'] ) ? (float) $row['ctr'] : 0.0;
			$keyword     = isset( $row['query'] ) ? sanitize_text_field( $row['query'] ) : '';
			$url         = ! empty( $row['page'] ) ? esc_url_raw( $row['page'] ) : ( ! empty( $row['url'] ) ? esc_url_raw( $row['url'] ) : '' );

			if ( '' === $keyword || $position < $min_pos || $position > $max_pos || $impressions < $min_imp ) {
				continue;
			}

			$out[] = array(
				'url'         => $url,
				'keyword'     => $keyword,
				'position'    => round( $position, 1 ),
				'impressions' => $impressions,
				'clicks'      => $clicks,
				'ctr'         => round( $ctr, 2 ),
			);
		}
		return $out;
	}
}
