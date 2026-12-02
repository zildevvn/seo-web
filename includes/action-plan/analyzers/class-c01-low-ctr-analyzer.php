<?php
/**
 * Issue 01 Analyzer: Viết lại Title & Meta Description cho các trang/từ khóa hiển thị cao nhưng CTR thấp.
 *
 * @package SEO_Web
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Groups high-impression, low-CTR keywords/URLs into a single actionable Issue 01 plan card.
 */
class SEO_Web_C01_Low_CTR_Analyzer implements SEO_Web_Analyzer_Interface {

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
		return 'c01_low_ctr';
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_label() {
		return __( 'Issue 01: Tối ưu Title & Meta Description (CTR thấp)', 'seo-web' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function analyze( array $analytics_context ) {
		$rows = ! empty( $analytics_context['query_pages'] ) && is_array( $analytics_context['query_pages'] )
			? $analytics_context['query_pages']
			: ( ! empty( $analytics_context['top_queries'] ) && is_array( $analytics_context['top_queries'] ) ? $analytics_context['top_queries'] : array() );

		$targets = array();
		foreach ( $rows as $row ) {
			$position    = isset( $row['position'] ) ? (float) $row['position'] : 0.0;
			$impressions = isset( $row['impressions'] ) ? (int) $row['impressions'] : 0;
			$clicks      = isset( $row['clicks'] ) ? (int) $row['clicks'] : 0;
			$ctr         = isset( $row['ctr'] ) ? (float) $row['ctr'] : 0.0;
			$keyword     = isset( $row['query'] ) ? sanitize_text_field( $row['query'] ) : '';
			$url         = ! empty( $row['page'] ) ? esc_url_raw( $row['page'] ) : ( ! empty( $row['url'] ) ? esc_url_raw( $row['url'] ) : '' );

			if ( '' === $keyword || $position <= 0 || $position > 10.0 || $impressions < 30 ) {
				continue;
			}

			// Expected CTR benchmark by position bracket.
			$expected_ctr = 2.0;
			if ( $position <= 3.0 ) {
				$expected_ctr = 5.0;
			} elseif ( $position <= 5.0 ) {
				$expected_ctr = 3.5;
			}

			if ( $ctr >= $expected_ctr ) {
				continue;
			}

			$targets[] = array(
				'url'         => $url,
				'keyword'     => $keyword,
				'position'    => round( $position, 1 ),
				'impressions' => $impressions,
				'clicks'      => $clicks,
				'ctr'         => round( $ctr, 2 ),
				'expected'    => $expected_ctr,
			);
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
		$sum_ctr         = 0.0;
		$sum_pos         = 0.0;

		foreach ( $targets as &$t ) {
			$total_imp    += $t['impressions'];
			$total_clicks += $t['clicks'];
			$sum_ctr      += $t['ctr'];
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
		$avg_ctr     = round( $sum_ctr / $count, 2 );
		$avg_pos     = round( $sum_pos / $count, 1 );
		$live_checks = $this->checker->inspect_urls( $urls, $keywords_by_url, 5, ! empty( $analytics_context['force_refresh'] ) );

		$first_target  = $targets[0];
		$sample_target = ! empty( $first_target['url'] ) ? $first_target['url'] : $first_target['keyword'];

		$diagnosis = sprintf(
			/* translators: 1: target count, 2: total impressions, 3: avg ctr, 4: avg position */
			__( 'Phát hiện %1$d mục tiêu đang có tổng %2$s lượt hiển thị ở Trang 1 (vị trí TB %4$.1f) nhưng CTR trung bình chỉ đạt %3$.2f%%. Việc tối ưu lại Title & Meta Description sẽ kéo thêm lượt click ngay mà chưa cần tăng hạng.', 'seo-web' ),
			$count,
			number_format_i18n( $total_imp ),
			$avg_ctr,
			$avg_pos
		);

		$steps = array(
			sprintf(
				__( 'Bước 1: Đối chiếu kết quả kiểm tra thực tế bên trên — ưu tiên sửa ngay các URL có thẻ <title> quá dài (>65 ký tự), quá ngắn (<30 ký tự) hoặc thiếu Meta Description (bắt đầu từ %s).', 'seo-web' ),
				$sample_target
			),
			sprintf(
				__( 'Bước 2: Viết lại SEO Title (50–60 ký tự) đưa từ khóa chính (ví dụ "%s") lên đầu và thêm yếu tố kích thích click như năm mới, bảng giá, đánh giá thực tế hoặc lợi ích khác biệt.', 'seo-web' ),
				$first_target['keyword']
			),
			__( 'Bước 3: Cập nhật Meta Description (120–155 ký tự) nêu rõ giá trị nổi bật, giải đáp nhanh nhu cầu tìm kiếm và kết thúc bằng lời kêu gọi hành động (CTA) rõ ràng.', 'seo-web' ),
			__( 'Bước 4: Lưu bài viết trên WordPress, xóa cache (nếu dùng plugin cache) và gửi Request Indexing trong Google Search Console để Google cập nhật snippet mới nhanh hơn.', 'seo-web' ),
		);

		$priority = ( $total_imp >= 500 || $avg_pos <= 4.0 ) ? 'high' : 'medium';
		$score    = ( 'high' === $priority ) ? 95 : 78;

		return array(
			array(
				'rule_type'      => $this->get_id(),
				'rule_label'     => $this->get_label(),
				'priority'       => $priority,
				'priority_score' => $score,
				'title'          => __( 'Issue 01: Viết lại Title & Meta Description cho các trang/từ khóa hiển thị cao nhưng CTR thấp', 'seo-web' ),
				'target_url'     => 'group:c01_low_ctr',
				'target_keyword' => '',
				'diagnosis'      => $diagnosis,
				'checklist'      => array(
					'code'        => 'Issue 01',
					'targets'     => $targets,
					'live_checks' => $live_checks,
					'steps'       => $steps,
				),
				'metrics'        => array(
					'targets_count'     => $count,
					'total_impressions' => $total_imp,
					'total_clicks'      => $total_clicks,
					'avg_ctr'           => $avg_ctr,
					'avg_position'      => $avg_pos,
				),
			),
		);
	}
}
