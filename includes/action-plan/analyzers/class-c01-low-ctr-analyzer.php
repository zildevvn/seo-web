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
	 * Shared Layer 1 SEO analysis engine.
	 *
	 * @var SEO_Web_SEO_Analysis_Engine
	 */
	private $engine;

	/**
	 * Constructor.
	 *
	 * @param SEO_Web_Live_Page_Checker|null   $checker Optional live page checker.
	 * @param SEO_Web_SEO_Analysis_Engine|null $engine  Optional Layer 1 analysis engine.
	 */
	public function __construct( SEO_Web_Live_Page_Checker $checker = null, SEO_Web_SEO_Analysis_Engine $engine = null ) {
		$this->checker = $checker ? $checker : new SEO_Web_Live_Page_Checker();
		$this->engine  = $engine ? $engine : new SEO_Web_SEO_Analysis_Engine( $this->checker );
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

		$rows_by_url = SEO_Web_SEO_Analysis_Engine::index_queries_by_url( $rows );
		$candidates  = array();

		foreach ( $rows_by_url as $bucket ) {
			// Pass 1 (without live crawl): Technical/GSC grouping & CTR pre-filter via Layer 1.
			$pre = $this->engine->analyze_url(
				$bucket['url'],
				$analytics_context,
				array(
					'url_queries'     => $bucket['queries'],
					'skip_live_check' => true,
				)
			);
			$p   = $pre['ctr_position']['primary'];
			if ( ! $p['has_enough_data'] || ! $p['is_page1'] || $p['ctr'] >= $p['expected_ctr'] ) {
				continue;
			}

			$candidates[] = array(
				'url'           => $bucket['url'],
				'queries'       => $bucket['queries'],
				'focus_keyword' => $pre['focus_keyword']['keyword'],
				'impressions'   => $p['impressions'],
				'clicks'        => $p['clicks'],
				'ctr'           => $p['ctr'],
				'position'      => $p['weighted_position'],
				'expected'      => $p['expected_ctr'],
				'variant_imp'   => $pre['ctr_position']['variant_related']['impressions'],
				'variant_ctr'   => $pre['ctr_position']['variant_related']['ctr'],
			);
		}

		if ( empty( $candidates ) ) {
			return array();
		}

		usort(
			$candidates,
			static function ( $a, $b ) {
				return $b['impressions'] <=> $a['impressions'];
			}
		);
		$candidates = array_slice( $candidates, 0, 6 );

		$urls            = array();
		$keywords_by_url = array();
		foreach ( $candidates as $c ) {
			if ( ! empty( $c['url'] ) ) {
				$urls[]                      = $c['url'];
				$keywords_by_url[ $c['url'] ] = $c['focus_keyword'];
			}
		}

		$live_checks     = $this->checker->inspect_urls( $urls, $keywords_by_url, 5, ! empty( $analytics_context['force_refresh'] ) );
		$targets         = array();
		$tech_blockers   = 0;
		$total_imp       = 0;
		$total_clicks    = 0;
		$sum_ctr         = 0.0;
		$sum_pos         = 0.0;

		foreach ( $candidates as $c ) {
			// Pass 2 (5-step Layer 1 full evaluation with live technical check + SERP intent).
			$analysis = $this->engine->analyze_url(
				$c['url'],
				$analytics_context,
				array(
					'url_queries' => $c['queries'],
					'live_check'  => $live_checks[ $c['url'] ] ?? array(),
					'lookup_serp' => true,
				)
			);
			$verdict  = $analysis['title_meta_evaluation'];
			if ( 'keep' === $verdict['action'] || 'needs_more_gsc_data' === $verdict['action'] ) {
				continue;
			}
			if ( 'fix_technical_first' === $verdict['action'] ) {
				++$tech_blockers;
			}

			$total_imp    += $c['impressions'];
			$total_clicks += $c['clicks'];
			$sum_ctr      += $c['ctr'];
			$sum_pos      += $c['position'];

			$targets[] = array(
				'url'           => $c['url'],
				'keyword'       => $c['focus_keyword'],
				'position'      => $c['position'],
				'impressions'   => $c['impressions'],
				'clicks'        => $c['clicks'],
				'ctr'           => $c['ctr'],
				'expected'      => $c['expected'],
				'variant_imp'   => $c['variant_imp'],
				'variant_ctr'   => $c['variant_ctr'],
				'intent'        => $analysis['search_intent']['intent'],
				'verdict'       => $verdict['action'],
				'verdict_note'  => $verdict['reason'],
				'serp'          => $analysis['search_intent']['serp'],
			);
		}

		if ( empty( $targets ) ) {
			return array();
		}

		$count       = count( $targets );
		$avg_ctr     = round( $sum_ctr / $count, 2 );
		$avg_pos     = round( $sum_pos / $count, 1 );
		$first_target  = $targets[0];
		$sample_target = ! empty( $first_target['url'] ) ? $first_target['url'] : $first_target['keyword'];
		$thresholds    = SEO_Web_SEO_Analysis_Engine::get_thresholds();

		$diagnosis = sprintf(
			/* translators: 1: target count, 2: total impressions, 3: avg ctr, 4: avg position */
			__( 'Phát hiện %1$d URL có nhóm truy vấn chính (primary) đạt tổng %2$s lượt hiển thị ở Trang 1 (vị trí TB %4$.1f) nhưng CTR trung bình chỉ đạt %3$.2f%%. Cần đối chiếu kỹ thuật, Focus Keyword và Search Intent trước khi điều chỉnh Title/Meta.', 'seo-web' ),
			$count,
			number_format_i18n( $total_imp ),
			$avg_ctr,
			$avg_pos
		);

		$has_optimize  = false;
		$has_rank_only = false;
		foreach ( $targets as $tg ) {
			if ( 'optimize' === ( $tg['verdict'] ?? '' ) ) {
				$has_optimize = true;
			} elseif ( 'improve_ranking_intent' === ( $tg['verdict'] ?? '' ) ) {
				$has_rank_only = true;
			}
		}

		if ( $tech_blockers > 0 && ! $has_optimize ) {
			$steps = array(
				sprintf(
					__( 'Bước 1 (Kiểm tra kỹ thuật trong WP Admin): Mở WP Admin -> Posts/Pages -> Chỉnh sửa %s, kiểm tra thẻ meta robots (gỡ noindex nếu có), canonical và trạng thái HTTP 200.', 'seo-web' ),
					$sample_target
				),
				__( 'Bước 2 (Đối chiếu lại sau khi mở index): Chỉ đánh giá lại Title/Meta khi trang đã được Google index bình thường, không vội sửa snippet khi nguyên nhân gốc là lỗi kỹ thuật.', 'seo-web' ),
				__( 'Bước 3 (Xóa cache & GSC URL Inspection): Sau khi khắc phục lỗi kỹ thuật, xóa cache website và vào Google Search Console -> URL Inspection -> Test Live URL -> Request Indexing.', 'seo-web' ),
			);
		} elseif ( $has_rank_only && ! $has_optimize ) {
			$steps = array(
				sprintf(
					__( 'Bước 1 (Kiểm tra nội dung & Intent): Mở WP Admin -> Posts/Pages -> Chỉnh sửa %s; giữ nguyên Title/Meta nếu đã chứa Focus Keyword ("%s") và đạt chuẩn độ dài.', 'seo-web' ),
					$sample_target,
					$first_target['keyword']
				),
				sprintf(
					__( 'Bước 2 (Bổ sung Internal Link cùng chủ đề): Chọn 2-3 bài viết liên quan trong cùng chuyên mục/cluster và chèn Internal Link trỏ về %s với Anchor Text chứa tự nhiên từ khóa mục tiêu.', 'seo-web' ),
					$sample_target
				),
				__( 'Bước 3 (Xóa cache & GSC): Nếu có cập nhật nội dung hoặc internal link thực tế, lưu bài, xóa cache và gửi Request Indexing trong Google Search Console; theo dõi lại vị trí & CTR sau 14 ngày.', 'seo-web' ),
			);
		} else {
			$steps = array(
				$tech_blockers > 0
					? sprintf(
						__( 'Bước 1 (Kỹ thuật): Phát hiện %d URL có cảnh báo kỹ thuật (noindex hoặc lỗi HTTP) — vào WP Admin -> Posts/Pages xử lý index/canonical trước khi sửa Title/Meta.', 'seo-web' ),
						$tech_blockers
					)
					: sprintf(
						__( 'Bước 1 (Đối chiếu trong WP Admin): Mở WP Admin -> Posts/Pages -> Chỉnh sửa %s, kiểm tra thẻ <title> (%d-%d ký tự) và Meta Description (%d-%d ký tự) thực tế ở bảng trên.', 'seo-web' ),
						$sample_target,
						intval( $thresholds['title_min_len'] ),
						intval( $thresholds['title_max_len'] ),
						intval( $thresholds['meta_min_len'] ),
						intval( $thresholds['meta_max_len'] )
					),
				sprintf(
					__( 'Bước 2 (Title theo Focus Keyword & Search Intent): Đưa Focus Keyword ("%s") vào tự nhiên ở phần đầu Title và phản ánh đúng Search Intent (%s) của trang thay vì chạy theo query biến thể/nhiễu.', 'seo-web' ),
					$first_target['keyword'],
					$first_target['intent']
				),
				__( 'Bước 3 (Meta Description & Internal Link): Viết Meta Description súc tích đúng trọng tâm nội dung thực tế của trang (chỉ thêm giá, năm hoặc CTA khi trang có dữ liệu đó), đồng thời kiểm tra bổ sung Internal Link từ bài cùng chủ đề.', 'seo-web' ),
				__( 'Bước 4 (Cập nhật, Xóa cache & GSC): Chỉ khi có chỉnh sửa thực tế, lưu bài viết -> xóa cache -> mở Google Search Console -> URL Inspection -> Request Indexing và theo dõi CTR nhóm primary sau 14 ngày.', 'seo-web' ),
			);
		}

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
