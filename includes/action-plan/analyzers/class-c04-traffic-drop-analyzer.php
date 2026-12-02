<?php
/**
 * Issue 04 Analyzer: Cứu trang giảm Click/Lượt xem so với kỳ trước.
 * Builds evidence-based, per-URL & per-Query tactical guides (Groups A–E + SERP Lookup).
 *
 * @package SEO_Web
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Groups pages with declining GSC clicks or impressions vs. the previous period into Issue 04.
 */
class SEO_Web_C04_Traffic_Drop_Analyzer implements SEO_Web_Analyzer_Interface {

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
		return 'c04_traffic_drop';
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_label() {
		return __( 'Issue 04: Cứu trang giảm Click/Lượt xem so với kỳ trước', 'seo-web' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function analyze( array $analytics_context ) {
		$declining = ! empty( $analytics_context['declining_pages'] ) && is_array( $analytics_context['declining_pages'] )
			? $analytics_context['declining_pages']
			: array();

		if ( empty( $declining ) ) {
			return array();
		}

		$targets = array_slice( $declining, 0, 6 );

		// Index supporting datasets by normalized path.
		$queries_by_path   = $this->index_queries_by_path( $analytics_context['query_pages'] ?? array() );
		$landing_by_path   = $this->index_landing_by_path( $analytics_context['landing_pages'] ?? array() );
		$crawl_by_path     = $this->index_crawl_by_path( $analytics_context['technical']['crawl']['pages'] ?? array() );
		$cannib_by_query   = $this->index_cannibalization_by_query( $analytics_context['content_intelligence']['cannibalization'] ?? array() );
		$healthy_sources   = $this->collect_healthy_internal_sources( $analytics_context['landing_pages'] ?? array(), $crawl_by_path );

		$urls            = array();
		$keywords_by_url = array();
		$total_curr      = 0;
		$total_prev      = 0;
		$total_drop      = 0;
		$total_imp_chg   = 0;

		foreach ( $targets as $t ) {
			$total_curr    += (int) ( $t['clicks'] ?? 0 );
			$total_prev    += (int) ( $t['prev_clicks'] ?? 0 );
			$total_drop    += (int) ( $t['clicks_diff'] ?? 0 );
			$total_imp_chg += (int) ( $t['impressions_diff'] ?? 0 );
			if ( ! empty( $t['url'] ) ) {
				$urls[]    = $t['url'];
				$path_key  = $this->normalize_path( $t['url'] );
				$url_qrows = $queries_by_path[ $path_key ] ?? array();
				if ( ! empty( $url_qrows[0]['query'] ) ) {
					$keywords_by_url[ $t['url'] ] = $url_qrows[0]['query'];
				}
			}
		}

		$count       = count( $targets );
		$drop_pct    = $total_prev > 0 ? round( ( ( $total_curr - $total_prev ) / $total_prev ) * 100, 1 ) : 0.0;
		$live_checks = $this->checker->inspect_urls( $urls, $keywords_by_url, 5, ! empty( $analytics_context['force_refresh'] ) );

		$url_guides = array();
		foreach ( $targets as $t ) {
			$url         = (string) ( $t['url'] ?? '' );
			$path_key    = $this->normalize_path( $url );
			$live        = $live_checks[ $url ] ?? array();
			$crawl       = $crawl_by_path[ $path_key ] ?? array();
			$landing     = $landing_by_path[ $path_key ] ?? array();
			$url_queries = array_slice( $queries_by_path[ $path_key ] ?? array(), 0, 4 );

			$url_guides[] = $this->build_url_guide(
				$t,
				$url_queries,
				$landing,
				$live,
				$crawl,
				$cannib_by_query,
				$healthy_sources
			);
		}

		$diagnosis = sprintf(
			/* translators: 1: page count, 2: prev clicks, 3: current clicks, 4: drop pct */
			__( 'Phát hiện %1$d trang giảm hiệu suất so với kỳ trước: tổng Clicks giảm từ %2$s xuống %3$s (%4$.1f%%). Hệ thống đã phân tích riêng từng URL theo Query thực tế, Live Page Check và dữ liệu Crawl bên dưới.', 'seo-web' ),
			$count,
			number_format_i18n( $total_prev ),
			number_format_i18n( $total_curr ),
			$drop_pct
		);

		$steps = array(
			__( 'Bước 1: Xem phân nhóm (A–E) và Query thực tế của từng URL trong danh sách chi tiết bên dưới; bấm "Tra cứu Top Google" để đối chiếu đối thủ đang đứng Top.', 'seo-web' ),
			__( 'Bước 2: Thực hiện đúng hành động được đề xuất riêng cho từng URL (cập nhật Title/Meta nếu thuộc Nhóm A, xử lý Content Gap nếu thuộc Nhóm B/C, tinh gọn/cập nhật nếu thuộc Nhóm D, phân định Intent nếu thuộc Nhóm E).', 'seo-web' ),
			__( 'Bước 3: Sau khi chỉnh sửa trên WordPress, xóa cache và gửi Request Indexing trong Google Search Console cho các URL đã cập nhật.', 'seo-web' ),
		);

		$priority = ( abs( $total_drop ) >= 30 || $drop_pct <= -35.0 ) ? 'high' : 'medium';
		$score    = ( 'high' === $priority ) ? 92 : 76;

		return array(
			array(
				'rule_type'      => $this->get_id(),
				'rule_label'     => $this->get_label(),
				'priority'       => $priority,
				'priority_score' => $score,
				'title'          => __( 'Issue 04: Cứu trang giảm Click/Lượt xem so với kỳ trước', 'seo-web' ),
				'target_url'     => 'group:c04_traffic_drop',
				'target_keyword' => '',
				'diagnosis'      => $diagnosis,
				'checklist'      => array(
					'code'        => 'Issue 04',
					'targets'     => $targets,
					'live_checks' => $live_checks,
					'steps'       => $steps,
					'url_guides'  => $url_guides,
				),
				'metrics'        => array(
					'targets_count'    => $count,
					'prev_clicks'      => $total_prev,
					'total_clicks'     => $total_curr,
					'clicks_diff'      => $total_drop,
					'impressions_diff' => $total_imp_chg,
				),
			),
		);
	}

	/**
	 * Build a concrete, evidence-based tactical guide for a single declining URL.
	 *
	 * @param array $target          Declining page metrics.
	 * @param array $url_queries     Real GSC queries for this URL.
	 * @param array $landing         Merged GSC+GA4 landing page row.
	 * @param array $live            Live Page Check result.
	 * @param array $crawl           Crawl result.
	 * @param array $cannib_by_query Cannibalization map keyed by lowercase query.
	 * @param array $healthy_sources Healthy crawled/high-traffic candidate source URLs.
	 * @return array
	 */
	private function build_url_guide( array $target, array $url_queries, array $landing, array $live, array $crawl, array $cannib_by_query, array $healthy_sources ) {
		$url       = (string) ( $target['url'] ?? '' );
		$path_key  = $this->normalize_path( $url );
		$page_type = $this->detect_page_type( $path_key );

		$curr_clicks = (int) ( $target['clicks'] ?? 0 );
		$prev_clicks = (int) ( $target['prev_clicks'] ?? 0 );
		$clicks_diff = (int) ( $target['clicks_diff'] ?? 0 );
		$clicks_pct  = (float) ( $target['clicks_pct'] ?? 0.0 );
		$curr_imp    = (int) ( $target['impressions'] ?? 0 );
		$prev_imp    = (int) ( $target['prev_impressions'] ?? 0 );
		$curr_pos    = (float) ( $target['position'] ?? 0.0 );
		$curr_ctr    = $curr_imp > 0 ? round( ( $curr_clicks / $curr_imp ) * 100, 2 ) : null;

		$sessions    = isset( $landing['sessions'] ) ? (int) $landing['sessions'] : null;
		$eng_rate    = ( isset( $landing['sessions'] ) && (int) $landing['sessions'] > 0 ) ? (float) $landing['engagement_rate'] : null;

		// Attach SERP lookup to each real query.
		$queries_with_serp = array();
		$cannib_match      = null;
		foreach ( $url_queries as $q ) {
			$kw    = (string) ( $q['query'] ?? '' );
			$kw_lc = mb_strtolower( $kw, 'UTF-8' );
			if ( ! $cannib_match && isset( $cannib_by_query[ $kw_lc ] ) ) {
				$cannib_match = $cannib_by_query[ $kw_lc ];
			}
			$queries_with_serp[] = array(
				'query'       => $kw,
				'clicks'      => (int) ( $q['clicks'] ?? 0 ),
				'impressions' => (int) ( $q['impressions'] ?? 0 ),
				'ctr'         => (float) ( $q['ctr'] ?? 0.0 ),
				'position'    => (float) ( $q['position'] ?? 0.0 ),
				'serp'        => SEO_Web_SERP_Lookup::lookup( $kw, $url ),
			);
		}

		$primary_query = $queries_with_serp[0] ?? null;
		$has_live      = ! empty( $live['fetched'] );
		$word_count    = $has_live ? (int) ( $live['word_count'] ?? 0 ) : ( ! empty( $crawl['fetched'] ) ? (int) ( $crawl['word_count'] ?? 0 ) : null );
		$h2_count      = $has_live ? (int) ( $live['h2_count'] ?? 0 ) : ( ! empty( $crawl['fetched'] ) ? (int) ( $crawl['h2_count'] ?? 0 ) : null );

		// Classify into Group A–E based on per-Query + per-URL + Live/Crawl + Cannibalization evidence.
		$classification = $this->classify_url_group(
			$queries_with_serp,
			$curr_pos,
			$clicks_diff,
			$has_live,
			$word_count,
			$h2_count,
			$cannib_match
		);

		$group_code  = $classification['code'];
		$group_label = $classification['label'];
		$focus_query = $classification['focus_query'] ?: $primary_query;

		// Build 7-row comparison checklist (Current Page vs Top 3-10).
		$comparison_table = $this->build_comparison_table( $live, $crawl, $focus_query );

		// Build 7 concrete action fields strictly from observed data.
		$action_detail = $this->build_action_detail(
			$group_code,
			$url,
			$page_type,
			$target,
			$focus_query,
			$queries_with_serp,
			$live,
			$crawl,
			$cannib_match,
			$healthy_sources,
			$eng_rate
		);

		$http_status = ! empty( $crawl['status_code'] ) ? (int) $crawl['status_code'] : ( ! empty( $live['http_code'] ) ? (int) $live['http_code'] : null );
		$canon_note  = ! empty( $crawl['fetched'] )
			? ( 'match' === ( $crawl['canonical_status'] ?? '' ) ? __( 'Khớp URL', 'seo-web' ) : ( 'mismatch' === ( $crawl['canonical_status'] ?? '' ) ? sprintf( __( 'Khác URL (%s)', 'seo-web' ), $crawl['canonical'] ) : __( 'Thiếu Canonical', 'seo-web' ) ) )
			: __( 'Chưa có dữ liệu crawl', 'seo-web' );

		return array(
			'url'              => $url,
			'path'             => $path_key,
			'page_type'        => $page_type,
			'group_code'       => $group_code,
			'group_label'      => $group_label,
			'metrics'          => array(
				'prev_clicks'      => $prev_clicks,
				'clicks'           => $curr_clicks,
				'clicks_diff'      => $clicks_diff,
				'clicks_pct'       => $clicks_pct,
				'prev_impressions' => $prev_imp,
				'impressions'      => $curr_imp,
				'ctr'              => $curr_ctr,
				'position'         => $curr_pos > 0 ? $curr_pos : null,
				'sessions'         => $sessions,
				'engagement_rate'  => $eng_rate,
			),
			'technical'        => array(
				'http_status' => $http_status,
				'canonical'   => $canon_note,
				'indexable'   => ( null !== $http_status && $http_status >= 200 && $http_status < 300 ) ? __( 'HTTP 2xx (Có thể lập chỉ mục)', 'seo-web' ) : ( null === $http_status ? __( 'Chưa kiểm tra được', 'seo-web' ) : sprintf( __( 'Cần kiểm tra HTTP %d', 'seo-web' ), $http_status ) ),
			),
			'queries'          => $queries_with_serp,
			'comparison_table' => $comparison_table,
			'action_detail'    => $action_detail,
		);
	}

	/**
	 * Classify URL into Group A–E using per-Query and per-URL evidence.
	 *
	 * @param array      $queries     Per-URL GSC queries.
	 * @param float      $page_pos    Page average position.
	 * @param int        $clicks_diff Click change vs previous period.
	 * @param bool       $has_live    Whether Live Page Check succeeded.
	 * @param int|null   $word_count  Word count or null if unavailable.
	 * @param int|null   $h2_count    H2 count or null if unavailable.
	 * @param array|null $cannib      Cannibalization match if any.
	 * @return array
	 */
	private function classify_url_group( array $queries, $page_pos, $clicks_diff, $has_live, $word_count, $h2_count, $cannib ) {
		if ( ! empty( $cannib ) ) {
			$focus = null;
			foreach ( $queries as $q ) {
				if ( mb_strtolower( $q['query'], 'UTF-8' ) === mb_strtolower( $cannib['query'], 'UTF-8' ) ) {
					$focus = $q;
					break;
				}
			}
			return array(
				'code'        => 'E',
				'label'       => __( 'Nhóm E – Cạnh tranh nội bộ (Cannibalization)', 'seo-web' ),
				'focus_query' => $focus,
			);
		}

		// Inspect per-query positions first (not just overall page average position).
		$top7_14_query = null;
		$deep_query    = null;
		foreach ( $queries as $q ) {
			$q_pos = (float) ( $q['position'] ?? 0.0 );
			$q_imp = (int) ( $q['impressions'] ?? 0 );
			if ( ! $top7_14_query && $q_pos >= 7.0 && $q_pos <= 14.0 && $q_imp >= 10 ) {
				$top7_14_query = $q;
			}
			if ( ! $deep_query && $q_pos > 40.0 && $q_imp >= 10 ) {
				$deep_query = $q;
			}
		}

		if ( $top7_14_query && $clicks_diff < 0 ) {
			return array(
				'code'        => 'A',
				'label'       => __( 'Nhóm A – Vị trí tốt (Top 7–14) nhưng giảm Click', 'seo-web' ),
				'focus_query' => $top7_14_query,
			);
		}

		if ( $deep_query || ( empty( $queries ) && $page_pos > 40.0 ) ) {
			return array(
				'code'        => 'B',
				'label'       => __( 'Nhóm B – Vị trí sâu (>40)', 'seo-web' ),
				'focus_query' => $deep_query,
			);
		}

		if ( null !== $word_count && ( $word_count < 450 || ( null !== $h2_count && $h2_count < 2 ) ) ) {
			return array(
				'code'        => 'C',
				'label'       => __( 'Nhóm C – Trang ngắn hoặc thiếu cấu trúc nội dung', 'seo-web' ),
				'focus_query' => $queries[0] ?? null,
			);
		}

		if ( null !== $word_count && $word_count >= 900 ) {
			return array(
				'code'        => 'D',
				'label'       => __( 'Nhóm D – Trang dài nhưng hiệu suất giảm', 'seo-web' ),
				'focus_query' => $queries[0] ?? null,
			);
		}

		if ( ! empty( $queries ) && $page_pos >= 1.0 && $page_pos <= 14.0 && $clicks_diff < 0 ) {
			return array(
				'code'        => 'A',
				'label'       => __( 'Nhóm A – Vị trí tốt (Trang 1–2) nhưng giảm Click', 'seo-web' ),
				'focus_query' => $queries[0],
			);
		}

		if ( ! $has_live && empty( $queries ) ) {
			return array(
				'code'        => 'insufficient',
				'label'       => __( 'Chưa đủ dữ liệu để kết luận phân nhóm', 'seo-web' ),
				'focus_query' => null,
			);
		}

		return array(
			'code'        => 'D',
			'label'       => __( 'Nhóm D – Hiệu suất giảm (Cần rà soát Intent & độ mới nội dung)', 'seo-web' ),
			'focus_query' => $queries[0] ?? null,
		);
	}

	/**
	 * Build 7-row comparison checklist (Current Page vs Top 3-10).
	 *
	 * @param array      $live        Live Page Check data.
	 * @param array      $crawl       Crawl data.
	 * @param array|null $focus_query Primary/focus query with SERP state.
	 * @return array[]
	 */
	private function build_comparison_table( array $live, array $crawl, $focus_query ) {
		$has_live  = ! empty( $live['fetched'] );
		$has_crawl = ! empty( $crawl['fetched'] );
		$serp      = ( $focus_query && ! empty( $focus_query['serp'] ) ) ? $focus_query['serp'] : null;
		$has_serp  = $serp && 'fetched' === ( $serp['status'] ?? '' ) && ! empty( $serp['results'] );

		$top_label = $has_serp
			? sprintf( __( '%1$d kết quả từ %2$s (mở đối chiếu trực tiếp)', 'seo-web' ), count( $serp['results'] ), $serp['source'] )
			: __( 'Chưa có dữ liệu SERP tự động — Dùng nút "Tra cứu Top Google" để đối chiếu', 'seo-web' );

		$title_curr = $has_live
			? sprintf( __( '"%1$s" (%2$d ký tự — %3$s)', 'seo-web' ), $live['title'] ?: __( 'Trống', 'seo-web' ), (int) $live['title_len'], $live['title_note'] )
			: __( 'Chưa lấy được HTML trang', 'seo-web' );

		$meta_curr = $has_live
			? sprintf( __( '%1$d ký tự — %2$s', 'seo-web' ), (int) $live['meta_len'], $live['meta_note'] )
			: __( 'Chưa lấy được HTML trang', 'seo-web' );

		$h1_curr = $has_live
			? sprintf( __( '%1$d thẻ H1: "%2$s"', 'seo-web' ), (int) $live['h1_count'], $live['h1_text'] ?: __( 'Không có', 'seo-web' ) )
			: __( 'Chưa lấy được HTML trang', 'seo-web' );

		$h2_sample = $has_live ? ( $live['h2_sample'] ?? array() ) : ( $crawl['h2_list'] ?? array() );
		$h2_curr   = $has_live
			? sprintf( __( '%1$d thẻ H2%2$s', 'seo-web' ), (int) $live['h2_count'], ! empty( $h2_sample ) ? ': ' . implode( ' | ', array_slice( $h2_sample, 0, 3 ) ) : '' )
			: __( 'Chưa lấy được HTML trang', 'seo-web' );

		$depth_curr = $has_live
			? sprintf( __( '~%s từ (chỉ là dữ liệu tham chiếu, không phải tiêu chí xếp hạng độc lập)', 'seo-web' ), number_format_i18n( (int) $live['word_count'] ) )
			: __( 'Chưa lấy được HTML trang', 'seo-web' );

		$intent_curr = ( $focus_query && $has_live )
			? sprintf(
				__( 'Query "%1$s": %2$s trong Title, %3$s trong mở bài', 'seo-web' ),
				$focus_query['query'],
				! empty( $live['keyword_in_title'] ) ? __( 'Có', 'seo-web' ) : __( 'Chưa thấy', 'seo-web' ),
				! empty( $live['keyword_in_intro'] ) ? __( 'Có', 'seo-web' ) : __( 'Chưa thấy', 'seo-web' )
			)
			: __( 'Chưa đủ dữ liệu đối chiếu Query/HTML', 'seo-web' );

		$broken_cnt = $has_crawl ? count( $crawl['broken_links'] ?? array() ) : null;
		$il_curr    = $has_crawl
			? sprintf( __( 'Đã crawl trang (Broken links nội bộ mẫu: %d)', 'seo-web' ), (int) $broken_cnt )
			: __( 'Chưa có dữ liệu crawl cho URL này', 'seo-web' );

		return array(
			array( 'criterion' => 'Title', 'current' => $title_curr, 'top' => $top_label, 'action' => __( 'Đánh giá Search Intent và mức độ hấp dẫn click so với Top 3–10', 'seo-web' ) ),
			array( 'criterion' => 'Meta Description', 'current' => $meta_curr, 'top' => $top_label, 'action' => __( 'Xác định thông tin/lợi ích hoặc CTA còn thiếu trên snippet', 'seo-web' ) ),
			array( 'criterion' => 'H1', 'current' => $h1_curr, 'top' => __( 'Đối chiếu H1 của 3 đối thủ Top đầu', 'seo-web' ), 'action' => __( 'Đánh giá mức độ khớp trực tiếp với Query chính', 'seo-web' ) ),
			array( 'criterion' => __( 'Cấu trúc H2', 'seo-web' ), 'current' => $h2_curr, 'top' => __( 'Đối chiếu mục lục H2 của Top 3–10', 'seo-web' ), 'action' => __( 'Chỉ bổ sung H2 mới nếu phát hiện khoảng trống chủ đề thực sự', 'seo-web' ) ),
			array( 'criterion' => __( 'Độ sâu nội dung', 'seo-web' ), 'current' => $depth_curr, 'top' => __( 'Đối chiếu phạm vi thông tin Top 3–10', 'seo-web' ), 'action' => __( 'Xác định Content Gap thực tế thay vì kéo dài chữ máy móc', 'seo-web' ) ),
			array( 'criterion' => 'Search Intent', 'current' => $intent_curr, 'top' => $top_label, 'action' => __( 'Kiểm tra loại trang có khớp ý định tìm kiếm (thông tin vs đặt dịch vụ)', 'seo-web' ) ),
			array( 'criterion' => 'Internal Links', 'current' => $il_curr, 'top' => __( 'Tham chiếu các trang cùng chủ đề đã crawl', 'seo-web' ), 'action' => __( 'Chỉ bổ sung liên kết từ trang nguồn có liên quan ngữ cảnh', 'seo-web' ) ),
		);
	}

	/**
	 * Build 7 concrete action fields grounded strictly in observed data.
	 *
	 * @return array
	 */
	private function build_action_detail( $group_code, $url, $page_type, array $target, $focus_query, array $queries, array $live, array $crawl, $cannib, array $healthy_sources, $eng_rate ) {
		$curr_clicks = (int) ( $target['clicks'] ?? 0 );
		$prev_clicks = (int) ( $target['prev_clicks'] ?? 0 );
		$clicks_pct  = (float) ( $target['clicks_pct'] ?? 0.0 );
		$curr_imp    = (int) ( $target['impressions'] ?? 0 );
		$prev_imp    = (int) ( $target['prev_impressions'] ?? 0 );
		$curr_pos    = (float) ( $target['position'] ?? 0.0 );

		$kw_text = $focus_query ? $focus_query['query'] : '';
		$has_live = ! empty( $live['fetched'] );

		$issue_parts = array(
			sprintf( __( 'Clicks giảm từ %1$s xuống %2$s (%3$.1f%%); Impressions: %4$s → %5$s; Vị trí TB trang: %6$.1f.', 'seo-web' ), number_format_i18n( $prev_clicks ), number_format_i18n( $curr_clicks ), $clicks_pct, number_format_i18n( $prev_imp ), number_format_i18n( $curr_imp ), $curr_pos ),
		);
		if ( $focus_query ) {
			$issue_parts[] = sprintf( __( 'Query nổi bật "%1$s": vị trí %2$.1f, %3$s Impressions, %4$s Clicks, CTR %5$.2f%%.', 'seo-web' ), $kw_text, $focus_query['position'], number_format_i18n( $focus_query['impressions'] ), number_format_i18n( $focus_query['clicks'] ), $focus_query['ctr'] );
		} else {
			$issue_parts[] = __( 'Chưa có dữ liệu Query chi tiết cho URL này trong 250 dòng Query×Page hàng đầu của GSC.', 'seo-web' );
		}
		if ( null !== $eng_rate ) {
			$issue_parts[] = sprintf( __( 'Engagement Rate (GA4): %.1f%%.', 'seo-web' ), $eng_rate );
		}

		// Internal link suggestion only when crawl/landing data actually provides a candidate different from current URL.
		$il_suggestion = __( 'Chưa có đủ dữ liệu crawl trang nguồn liên quan để đề xuất cụ thể URL chèn Internal Link.', 'seo-web' );
		foreach ( $healthy_sources as $src ) {
			if ( untrailingslashit( $src['url'] ) !== untrailingslashit( $url ) ) {
				$anchor        = $kw_text ?: ( $src['anchor_hint'] ?: __( 'xem chi tiết tại đây', 'seo-web' ) );
				$il_suggestion = sprintf(
					__( 'Trang nguồn gợi ý: %1$s (Clicks: %2$s) → trỏ về %3$s bằng anchor text tự nhiên xoay quanh "%4$s" tại đoạn giới thiệu hoặc mục liên quan trong bài.', 'seo-web' ),
					$src['url'],
					number_format_i18n( $src['clicks'] ),
					$url,
					$anchor
				);
				break;
			}
		}

		$priority = ( abs( (int) ( $target['clicks_diff'] ?? 0 ) ) >= 10 || $clicks_pct <= -35.0 ) ? 'High' : 'Medium';

		switch ( $group_code ) {
			case 'A':
				$hypothesis = __( 'Đã xác minh: Query đang ở vị trí tốt (Top 7–14) nhưng giảm Click. Giả thuyết cần kiểm tra qua nút "Tra cứu Top Google": Title/Meta hiện tại chưa đủ hấp dẫn hoặc SERP xuất hiện đối thủ/SERP Feature mới chiếm tỷ lệ click.', 'seo-web' );
				$action     = sprintf( __( 'Kiểm tra Title (%1$s) và Meta Description (%2$s) trên trang %3$s; mở SERP của "%4$s" để đối chiếu thông tin người dùng tìm kiếm.', 'seo-web' ), $has_live ? ( $live['title_len'] . ' ký tự' ) : 'chưa rõ', $has_live ? ( $live['meta_len'] . ' ký tự' ) : 'chưa rõ', $page_type, $kw_text );
				$content    = $kw_text
					? sprintf( __( 'Nếu khớp nội dung thực tế của %1$s, thử nghiệm Title đưa "%2$s" lên đầu kèm điểm khác biệt cụ thể (giá tham khảo, lịch trình, hoặc ưu đãi thực tế) và Meta Description nêu rõ lợi ích chính.', 'seo-web' ), $page_type, $kw_text )
					: __( 'Rà soát lại Title và Meta Description theo đúng từ khóa chính trên GSC.', 'seo-web' );
				$expected   = __( 'Cải thiện tỷ lệ nhấp (CTR) và phục hồi lượng Click từ nhóm từ khóa đang ở Top 7–14.', 'seo-web' );
				break;

			case 'B':
				$hypothesis = __( 'Đã xác minh: Query mục tiêu đang ở vị trí sâu (>40). Giả thuyết cần kiểm tra: trang hiện tại chưa đáp ứng đúng Search Intent hoặc còn khoảng trống nội dung lớn so với các kết quả Top 10 (chỉ thêm Internal Link sẽ không đủ nếu thiếu sự phù hợp nội dung).', 'seo-web' );
				$action     = __( 'Mở "Tra cứu Top Google" xem định dạng trang Top 10 (bài hướng dẫn, trang dịch vụ/tour hay danh mục), đối chiếu với loại trang hiện tại để xác định Content Gap thực tế trước khi sửa H2.', 'seo-web' );
				$content    = $kw_text
					? sprintf( __( 'Kiểm tra lại mức độ phù hợp của %1$s với Search Intent của "%2$s"; sau khi đối chiếu Top 3–10, chỉ bổ sung hoặc sắp xếp lại các thẻ H2 giải quyết đúng câu hỏi người dùng còn thiếu.', 'seo-web' ), $page_type, $kw_text )
					: __( 'Đối chiếu trang hiện tại với Top 10 để xác định chủ đề còn thiếu trước khi tái cấu trúc H2.', 'seo-web' );
				$expected   = __( 'Tăng mức độ liên quan theo đúng Search Intent để cải thiện dần thứ hạng từ ngoài Top 40.', 'seo-web' );
				break;

			case 'C':
				$wc_label   = $has_live ? sprintf( __( '~%d từ, %d thẻ H2', 'seo-web' ), (int) $live['word_count'], (int) $live['h2_count'] ) : __( 'chưa rõ', 'seo-web' );
				$hypothesis = sprintf( __( 'Đã xác minh qua Live Page Check: trang đang có nội dung ngắn hoặc thiếu cấu trúc (%s). Giả thuyết: trang chưa trả lời hết các câu hỏi phụ khiến người dùng quay lại SERP.', 'seo-web' ), $wc_label );
				$action     = __( 'Đối chiếu mục lục H2 của Top 3–10 để tìm các chủ đề người dùng quan tâm mà trang chưa đề cập; bổ sung thông tin thực tế phù hợp loại trang (giá, lịch trình, dịch vụ, so sánh hoặc FAQ).', 'seo-web' );
				$content    = $kw_text
					? sprintf( __( 'Trên trang %1$s cho "%2$s", kiểm tra bổ sung các phần thông tin thực tế (quy trình/lịch trình, chi phí minh bạch, câu hỏi thường gặp FAQ) nếu đúng với sản phẩm/dịch vụ thực tế.', 'seo-web' ), $page_type, $kw_text )
					: __( 'Bổ sung cấu trúc H2 giải đáp rõ ràng các thông tin thực tế còn thiếu theo Search Intent.', 'seo-web' );
				$expected   = __( 'Giảm tỷ lệ thoát, cải thiện mức độ đầy đủ thông tin và khả năng giữ chân người đọc.', 'seo-web' );
				break;

			case 'E':
				$comp_urls  = ! empty( $cannib['urls'] ) ? array_map( static function ( $u ) { return $u['url'] . ' (Pos ' . $u['position'] . ', ' . $u['clicks'] . ' clicks)'; }, $cannib['urls'] ) : array();
				$hypothesis = sprintf( __( 'Đã xác minh qua dữ liệu Query×Page: Query "%1$s" đang xuất hiện trên %2$d URL (%3$s). Không tự động redirect/canonical khi chưa xác minh vai trò riêng của từng trang.', 'seo-web' ), $cannib['query'] ?? $kw_text, (int) ( $cannib['url_count'] ?? 2 ), implode( '; ', $comp_urls ) );
				$action     = __( 'So sánh Click, Impression và Position giữa các URL cùng xuất hiện để chọn 1 URL chính cho Query này; xác định Search Intent riêng cho URL còn lại.', 'seo-web' );
				$content    = __( 'Phân định lại tiêu đề, H1 và trọng tâm nội dung giữa các URL trùng lặp (hoặc chỉ hợp nhất nội dung khi cả hai trang phục vụ cùng một ý định tìm kiếm).', 'seo-web' );
				$expected   = __( 'Tránh phân tán tín hiệu xếp hạng giữa các trang nội bộ và ổn định thứ hạng cho URL chính.', 'seo-web' );
				break;

			case 'insufficient':
				$hypothesis = __( 'Chưa đủ dữ liệu để kết luận nguyên nhân: chưa lấy được Query chi tiết từ GSC hoặc chưa fetch được HTML thực tế của trang.', 'seo-web' );
				$action     = __( 'Kiểm tra trực tiếp URL trên trình duyệt (HTTP status, nội dung hiển thị) và xem báo cáo trang này trong Google Search Console.', 'seo-web' );
				$content    = __( 'Chưa đề xuất sửa nội dung cụ thể cho đến khi xác minh được Query mục tiêu và trạng thái trang.', 'seo-web' );
				$priority   = 'Medium';
				$expected   = __( 'Xác định đúng nguyên nhân kỹ thuật hoặc nội dung trước khi thực hiện tối ưu.', 'seo-web' );
				break;

			case 'D':
			default:
				$wc_label   = $has_live ? sprintf( __( '~%d từ', 'seo-web' ), (int) $live['word_count'] ) : __( 'chưa rõ số từ', 'seo-web' );
				$hypothesis = sprintf( __( 'Đã xác minh: hiệu suất giảm trên trang có nội dung tương đối dài (%s). Không nên viết thêm chữ máy móc; cần kiểm tra giả thuyết nội dung lỗi thời, lan man hoặc lệch Search Intent hiện tại.', 'seo-web' ), $wc_label );
				$action     = __( 'Rà soát các đoạn thông tin cũ (năm, giá, chính sách), cắt bỏ phần trùng lặp/lan man, đưa câu trả lời trọng tâm lên đầu bài và đối chiếu lại Search Intent trên SERP.', 'seo-web' );
				$content    = $kw_text
					? sprintf( __( 'Kiểm tra 150 từ đầu tiên và các H2 hiện có trên trang %1$s xem đã đi thẳng vào nhu cầu của "%2$s" chưa; cân nhắc hợp nhất hoặc sắp xếp lại các mục trùng ý.', 'seo-web' ), $page_type, $kw_text )
					: __( 'Rà soát cập nhật số liệu thực tế, tinh gọn các đoạn trùng lặp và tái cấu trúc lại các mục H2.', 'seo-web' );
				$expected   = __( 'Nâng cao chất lượng trải nghiệm đọc, độ chính xác thông tin và phục hồi khả năng giữ top.', 'seo-web' );
				break;
		}

		return array(
			'issue'              => implode( ' ', $issue_parts ),
			'hypothesis'         => $hypothesis,
			'action'             => $action,
			'content_suggestion' => $content,
			'internal_link'      => $il_suggestion,
			'priority'           => $priority,
			'expected_outcome'   => $expected,
		);
	}

	/**
	 * Detect WordPress page type from URL path.
	 *
	 * @param string $path Normalized lowercase path.
	 * @return string
	 */
	private function detect_page_type( $path ) {
		if ( '/' === $path || '' === $path ) {
			return 'Homepage';
		}
		if ( preg_match( '#/(tour|tours|san-pham|product|combo|dat-tour|ticket)#i', $path ) ) {
			return 'Tour/Product';
		}
		if ( preg_match( '#/(category|danh-muc|tour-category|product-category|tag)/#i', $path ) ) {
			return 'Category';
		}
		if ( preg_match( '#/(location|destination|diem-den|dia-diem|tour-locations)/#i', $path ) ) {
			return 'Location';
		}
		if ( preg_match( '#/(blog|tin-tuc|cam-nang|guide|review|kinh-nghiem)/#i', $path ) || substr_count( $path, '-' ) >= 4 ) {
			return 'Blog Article';
		}
		return 'Landing Page';
	}

	private function index_queries_by_path( array $query_pages ) {
		$map = array();
		foreach ( $query_pages as $row ) {
			$page = (string) ( $row['page'] ?? $row['url'] ?? '' );
			if ( '' === $page || empty( $row['query'] ) ) {
				continue;
			}
			$path         = $this->normalize_path( $page );
			$map[ $path ][] = $row;
		}
		foreach ( $map as &$list ) {
			usort( $list, static function ( $a, $b ) { return ( (int) $b['impressions'] ) <=> ( (int) $a['impressions'] ); } );
		}
		unset( $list );
		return $map;
	}

	private function index_landing_by_path( array $landing_pages ) {
		$map = array();
		foreach ( $landing_pages as $row ) {
			$path = $this->normalize_path( (string) ( $row['full_url'] ?: ( $row['page'] ?? '' ) ) );
			$map[ $path ] = $row;
		}
		return $map;
	}

	private function index_crawl_by_path( array $crawl_pages ) {
		$map = array();
		foreach ( $crawl_pages as $row ) {
			if ( ! empty( $row['url'] ) ) {
				$map[ $this->normalize_path( $row['url'] ) ] = $row;
			}
		}
		return $map;
	}

	private function index_cannibalization_by_query( array $cannibalization ) {
		$map = array();
		foreach ( $cannibalization as $item ) {
			if ( ! empty( $item['query'] ) ) {
				$map[ mb_strtolower( $item['query'], 'UTF-8' ) ] = $item;
			}
		}
		return $map;
	}

	private function collect_healthy_internal_sources( array $landing_pages, array $crawl_by_path ) {
		$out = array();
		foreach ( $landing_pages as $p ) {
			$url = (string) ( $p['full_url'] ?? '' );
			if ( '' === $url || (int) ( $p['clicks'] ?? 0 ) < 5 ) {
				continue;
			}
			$path = $this->normalize_path( $url );
			if ( isset( $crawl_by_path[ $path ] ) && empty( $crawl_by_path[ $path ]['fetched'] ) ) {
				continue;
			}
			$out[] = array(
				'url'         => $url,
				'clicks'      => (int) $p['clicks'],
				'anchor_hint' => ! empty( $crawl_by_path[ $path ]['h1_text'] ) ? $crawl_by_path[ $path ]['h1_text'] : '',
			);
			if ( count( $out ) >= 5 ) {
				break;
			}
		}
		return $out;
	}

	private function normalize_path( $url_or_path ) {
		$path = wp_parse_url( trim( (string) $url_or_path ), PHP_URL_PATH );
		if ( null === $path || '' === $path ) {
			$path = '/';
		}
		$path = '/' . ltrim( $path, '/' );
		if ( '/' !== $path ) {
			$path = untrailingslashit( $path );
		}
		return strtolower( $path );
	}
}
